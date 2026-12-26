<?php

namespace App\Console\Commands;

use App\Services\IndustryPack\CapabilityFolderRights;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives the profiles that hold a library screen the right to see its folder ("Capability Model"), so the screen shows in their sidebar. A DRY RUN BY DEFAULT.
 *
 *   php artisan capability:grant-folder-rights --connection=live             lists who would be given the folder; sends only SELECT
 *   php artisan capability:grant-folder-rights --connection=live --apply     inserts one view-only row per profile, in one transaction, and saves the list it inserted
 *
 * Why, and the rules: {@see CapabilityFolderRights}. A row is found by profile + menu only (`sub_institute_id` on a rights row is text); a new row is view-only and stamped with the tenant;
 * a profile that the folder would show MORE than the three library screens is reported and left alone; re-running changes nothing. Without --connection only the dev host is used.
 */
class CapabilityGrantFolderRightsCommand extends Command
{
    protected $signature = 'capability:grant-folder-rights
        {--apply : write the rows (default: a dry run that only lists them)}
        {--connection= : the database connection to use; without it only the dev host is allowed}
        {--confirm-live : needed with --apply on any host other than the dev host}';

    protected $description = 'Give the profiles that hold a capability library screen the right to see its folder. Dry run by default.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));

        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $name = $explicit ?? (string) config('database.default');
        $config = (array) config('database.connections.' . $name);
        $host = (string) ($config['host'] ?? $name);
        $onDev = in_array((string) ($config['driver'] ?? ''), ['mysql', 'mariadb'], true) ? $host === ProductMasterCheckCommand::DEV_HOST : true;
        $apply = (bool) $this->option('apply');

        if ($apply && ! $onDev && ! $this->option('confirm-live')) {
            $this->error("--apply on host '{$host}' needs --confirm-live (the dev host does not).");

            return self::INVALID;
        }

        $db = DB::connection($name);
        $folder = $db->table('tblmenumaster_g2g')->where('access_link', CapabilityFolderRights::FOLDER_LINK)->where('status', 1)->value('id');
        $list = CapabilityFolderRights::candidates($db);
        $this->line(($apply ? 'APPLY' : 'DRY RUN') . " on '{$name}' (host {$host}): folder row " . ($folder ?? 'NOT FOUND') . ', ' . count($list) . ' profile(s) hold a library screen without it');

        $insert = [];

        foreach ($list as $c) {
            $this->line(sprintf('  tenant %-4d profile %-5d %-14s %-14s screens %-14s %s', $c['tenant'], $c['profile_id'], (string) $c['role_key'], mb_substr($c['name'], 0, 14), implode(',', $c['screens']),
                $c['grant'] ? 'GRANT' : 'LEFT ALONE: would also reveal ' . implode(', ', $c['would_also_reveal'])));

            if ($c['grant']) {
                $insert[] = [
                    'menu_id' => (int) $folder, 'profile_id' => $c['profile_id'], 'sub_institute_id' => (string) $c['tenant'],
                    'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'created_at' => now(),
                ];
            }
        }

        if ($apply && $insert !== []) {
            $db->transaction(fn () => $db->table('tblgroupwise_rights_g2g')->insert($insert));
            $this->line('Inserted ' . count($insert) . ' row(s). Undo: delete from tblgroupwise_rights_g2g where menu_id = ' . $folder . ' and profile_id in (' . implode(',', array_column($insert, 'profile_id')) . ') and can_add = 0 and can_view = 1.');
        } elseif (! $apply) {
            $this->line(count($insert) . ' row(s) would be inserted. Nothing was written.');
        }

        return self::SUCCESS;
    }
}
