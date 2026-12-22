<?php

namespace App\Console\Commands;

use App\Support\RoleKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Takes the LMS ADMINISTRATION menus away from Employee profiles (LMS-006, 9 Dec 2026).
 *
 * Measured on both hosts: 8 of the 10 Employee profiles that hold the LMS also hold VIEW on Administration, Course Builder and Administration &
 * Governance, so employees saw admin screens in their sidebar (194 active people on live). The routes behind Course Builder now ask for the ADD / EDIT right
 * (LMS-034), so the hole is closed whether or not this runs; this command removes the menu entries that no longer lead anywhere an employee may act.
 *
 *   php artisan lms:cleanup-employee-admin-rights --tenant=6,7          DRY RUN (the default): every profile, every row, before -> after; only SELECT is sent
 *   php artisan lms:cleanup-employee-admin-rights --all                 DRY RUN of every organisation (never combined with --apply)
 *   php artisan lms:cleanup-employee-admin-rights --tenant=6 --apply    saves a before-image, changes the rows in ONE transaction, saves a summary
 *   php artisan lms:cleanup-employee-admin-rights --rollback=<before-image.json> --apply     puts back exactly what the image recorded
 *   --connection=<name>     without it only the default (dev / sqlite test) connection is used; the live host must be named AND the owner must have said go
 *   --image-dir=<directory> where the before-image and the summary are written (default Docs/lms-audit/_evidence/rights-cleanup)
 *
 * The traps this respects (memory g2g-rights-table-traps, g2g-role-key-null-on-app-host, g2g-menu-hide-wipes-rights):
 *   - Profiles are found THROUGH RoleKey (role_key, or the exact legacy name where it is NULL), never by a role_key filter alone; a profile RoleKey cannot resolve is never touched.
 *   - A rights row is found by profile + menu ONLY. `sub_institute_id` on a rights row is text and is never used to find or scope anything.
 *   - It changes `can_view` from 1 to 0 and nothing else; it never changes a menu row (status 0 on a menu would wipe its rights on the next Role & Permissions save).
 *   - An individual override on the row (`right_view` allow / deny) is reported, never changed.
 *   - Menus are found by access link, never by id (ids differ between hosts). Re-running changes nothing.
 */
class LmsCleanupEmployeeAdminRightsCommand extends Command
{
    public const FORMAT = 'lms-cleanup-employee-admin-rights/1';

    /** access link => name */
    public const ADMIN_MENUS = [
        '/module/lms/administration' => 'Administration',
        '/module/lms/administration/course-builder' => 'Course Builder',
        '/module/lms/administration/administration-and-governance' => 'Administration & Governance',
    ];

    protected $signature = 'lms:cleanup-employee-admin-rights
        {--tenant= : Organisation ids to change, comma separated (required with --apply)}
        {--all : Dry run of every organisation (cannot be combined with --apply)}
        {--apply : Write the changes (default: show what would be written)}
        {--rollback= : Path of a before-image written by an earlier --apply (needs --apply)}
        {--connection= : Connection name. Without it only the default connection is used}
        {--image-dir= : Directory for the before-image and the summary}';

    protected $description = 'Dry run by default: Employee profiles lose VIEW on the three LMS Administration menus. --apply writes (before-image first); --rollback restores.';

    public function handle(): int
    {
        $connection = (string) ($this->option('connection') ?: config('database.default'));
        $db = DB::connection($connection);
        $apply = (bool) $this->option('apply');
        $dir = (string) ($this->option('image-dir') ?: base_path('Docs/lms-audit/_evidence/rights-cleanup'));

        if ($this->option('rollback')) {
            return $this->rollback($db, (string) $this->option('rollback'), $apply);
        }

        $tenants = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('tenant')))));
        if ($apply && ($this->option('all') || $tenants === [])) {
            $this->error('--apply needs --tenant=<ids> and cannot be combined with --all.');

            return 1;
        }
        if (!$apply && !$this->option('all') && $tenants === []) {
            $this->error('Name --tenant=<ids> or --all for a dry run.');

            return 1;
        }

        $menuIds = [];
        foreach (self::ADMIN_MENUS as $link => $name) {
            $id = $db->table('tblmenumaster_g2g')->where('access_link', $link)->value('id');
            if ($id) {
                $menuIds[(int) $id] = $name;
            }
        }
        if ($menuIds === []) {
            $this->warn('None of the three menus exists on this connection; nothing to do.');

            return 0;
        }

        $changes = [];
        $overrides = [];
        $profiles = $db->table('tbluserprofilemaster')->whereNull('deleted_at')->get(['id', 'name', 'role_key', 'sub_institute_id']);
        foreach ($profiles as $profile) {
            if (RoleKey::fromProfile($profile) !== 'employee') {
                continue;
            }
            if ($tenants !== [] && !in_array((int) $profile->sub_institute_id, $tenants, true)) {
                continue;
            }
            foreach ($menuIds as $menuId => $menuName) {
                $row = $db->table('tblgroupwise_rights_g2g')->where('profile_id', $profile->id)->where('menu_id', $menuId)->first();
                if (!$row || (int) $row->can_view !== 1) {
                    continue;
                }
                $line = ['rights_row_id' => (int) $row->id, 'profile_id' => (int) $profile->id, 'tenant' => (int) $profile->sub_institute_id, 'menu_id' => $menuId, 'menu' => $menuName, 'can_view_before' => 1, 'can_view_after' => 0];
                if (in_array($row->right_view ?? null, ['allow', 'deny'], true)) {
                    $overrides[] = $line + ['right_view' => $row->right_view];
                    continue;
                }
                $changes[] = $line;
            }
        }

        $this->info(($apply ? 'APPLY' : 'DRY RUN') . " on connection '{$connection}': " . count($changes) . ' rights row(s) to change, ' . count($overrides) . ' with an individual override (reported, not changed).');
        foreach ($changes as $c) {
            $this->line(sprintf('  profile %d (tenant %d)  %-30s can_view 1 -> 0', $c['profile_id'], $c['tenant'], $c['menu']));
        }
        foreach ($overrides as $o) {
            $this->line(sprintf('  profile %d (tenant %d)  %-30s individual override %s: NOT changed', $o['profile_id'], $o['tenant'], $o['menu'], $o['right_view']));
        }

        if (!$apply || $changes === []) {
            return 0;
        }

        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            $this->error("Cannot create {$dir}; nothing was changed.");

            return 1;
        }
        $stamp = date('Ymd-His');
        $imagePath = "{$dir}/before-image-{$stamp}.json";
        file_put_contents($imagePath, json_encode(['format' => self::FORMAT, 'connection' => $connection, 'taken_at' => date('c'), 'rows' => $changes], JSON_PRETTY_PRINT));

        $db->transaction(function () use ($db, $changes) {
            foreach ($changes as $c) {
                $db->table('tblgroupwise_rights_g2g')->where('id', $c['rights_row_id'])->where('can_view', 1)->update(['can_view' => 0]);
            }
        });

        file_put_contents("{$dir}/summary-{$stamp}.json", json_encode(['format' => self::FORMAT, 'connection' => $connection, 'applied_at' => date('c'), 'changed' => count($changes), 'overrides_reported' => count($overrides), 'before_image' => basename($imagePath)], JSON_PRETTY_PRINT));
        $this->info('Changed ' . count($changes) . " row(s). Before-image: {$imagePath}");

        return 0;
    }

    private function rollback($db, string $path, bool $apply): int
    {
        if (!is_file($path)) {
            $this->error("No such before-image: {$path}");

            return 1;
        }
        $image = json_decode((string) file_get_contents($path), true);
        if (!is_array($image) || ($image['format'] ?? null) !== self::FORMAT) {
            $this->error('This is not a before-image of this command.');

            return 1;
        }
        $this->info(($apply ? 'ROLLBACK' : 'DRY RUN of rollback') . ': ' . count($image['rows']) . ' row(s).');
        if (!$apply) {
            return 0;
        }
        $db->transaction(function () use ($db, $image) {
            foreach ($image['rows'] as $r) {
                $db->table('tblgroupwise_rights_g2g')->where('id', $r['rights_row_id'])->update(['can_view' => (int) $r['can_view_before']]);
            }
        });
        $this->info('Restored.');

        return 0;
    }
}
