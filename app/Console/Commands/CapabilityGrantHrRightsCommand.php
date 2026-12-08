<?php

namespace App\Console\Commands;

use App\Support\RoleKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives the HR Manager profile add / edit / delete on the six Capability screens, so the matrix lock on the capability write endpoints (QF20-QF25, decisions DEC22 / DEC22a / DEC22b, 5 Dec 2026)
 * does not stop HR doing the work it does today. Measured before this existed (dev = live): the HR Manager holds VIEW ONLY on all six screens in every organisation, because the endpoints were
 * open to everybody and the matrix was never consulted. Docs/capability-intelligence/09-GATE-SWEEP-PROPOSAL.md.
 *
 *   php artisan capability:grant-hr-rights --tenant=6,7            DRY RUN (the default): prints each HR Manager profile, its active users and every row's rights before -> after; only SELECT is sent
 *   php artisan capability:grant-hr-rights --all                   DRY RUN of every organisation (never combined with --apply)
 *   php artisan capability:grant-hr-rights --tenant=6,7 --apply    saves a before-image, then updates the rows in ONE transaction, then saves a summary
 *   php artisan capability:grant-hr-rights --rollback=<before-image.json> --apply     puts back exactly the rights the image recorded
 *   --connection=<name>                                            without it only the dev host (or the sqlite test database) is used; any other host must be named
 *   --image-dir=<directory>                                        where the before-image and the summary are written (default Docs/capability-intelligence/_evidence/rights-grant)
 *
 * The rules, each one a trap that bit before (memory g2g-rights-table-traps, g2g-role-key-null-on-app-host, g2g-leaf-only-grant):
 *   - The HR Manager is found THROUGH RoleKey (role_key, or the legacy profile name where the column is NULL - it is NULL on the application host), never by a `role_key` filter alone.
 *   - A row is found by profile + menu ONLY. `tblgroupwise_rights_g2g.sub_institute_id` is text: an id, NULL, or a list. It is never used to find, scope or count anything here.
 *   - It only UPDATES rows that exist and already let the profile VIEW the screen. It never inserts a row and never turns on `can_view`: whether HR sees a screen at all is the sidebar's decision (QF28).
 *   - Additive: it sets can_add / can_edit / can_delete from 0 to 1 and nothing else. `right_*` (the individual allow / deny overrides) are never touched, so an individual deny still wins. Re-running changes nothing.
 *   - The screens are found by access link, never by a menu id (the ids differ between dev and live).
 */
class CapabilityGrantHrRightsCommand extends Command
{
    public const FORMAT = 'capability-grant-hr-rights/1';

    /** access link => the name shown to people. The same six screens the matrix lock names. */
    public const SCREENS = [
        '/module/capability-intelligence/competency-library' => 'Competency Library',
        '/module/capability-intelligence/capability-library' => 'Capability Library',
        '/module/capability-intelligence/competency-framework' => 'Competency Framework',
        '/module/talent-management/development-and-career-paths' => 'Development & Career Paths',
        '/module/talent-management/certifications' => 'Certifications',
        '/module/lms/assessments' => 'Assessments',
    ];

    private const WRITES = ['can_add', 'can_edit', 'can_delete'];

    protected $signature = 'capability:grant-hr-rights
        {--tenant= : Organisation ids to change, comma separated (required with --apply)}
        {--all : Dry run of every organisation (cannot be combined with --apply)}
        {--apply : Write the changes (default: show what would be written)}
        {--rollback= : Path of a before-image written by an earlier --apply: puts back exactly those rights (needs --apply)}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/capability-intelligence/_evidence/rights-grant)}';

    protected $description = 'Dry run by default: give the HR Manager add, edit and delete on the six Capability screens where it can already view them. --apply writes (before-image first); --rollback restores.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        $db = DB::connection($explicit);
        $schema = Schema::connection($explicit);
        foreach (['tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'tbluserprofilemaster', 'tbluser'] as $table) {
            if (! $schema->hasTable($table)) {
                $this->error("This connection has no {$table}. Nothing was done.");

                return self::INVALID;
            }
        }

        $rollback = $this->option('rollback');
        if (is_string($rollback) && $rollback !== '') {
            return $this->rollback($db, $explicit, $rollback, $apply);
        }

        $tenants = $this->tenants($db);
        if (is_string($tenants)) {
            $this->error($tenants);

            return self::INVALID;
        }
        if ($apply && (bool) $this->option('all')) {
            $this->error('--all is a dry run only. Name the organisations to change with --tenant=6,7.');

            return self::INVALID;
        }

        $menus = $this->menus($db);
        if (is_string($menus)) {
            $this->error($menus);

            return self::INVALID;
        }

        $this->line('capability:grant-hr-rights - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' on connection ' . ($explicit ?? config('database.default')));
        $this->line('  screens: ' . implode(', ', array_map(fn ($id, $name) => "{$name} ({$id})", array_keys($menus), $menus)));

        [$plan, $totals] = $this->plan($db, $tenants, array_keys($menus), $menus);

        foreach ($plan as $tenant => $profiles) {
            foreach ($profiles as $p) {
                $this->line(sprintf('tenant %d  profile %d "%s" (%s, %d active user(s))', $tenant, $p['profile_id'], $p['name'], $p['role'], $p['active_users']));
                foreach ($p['lines'] as $l) {
                    $this->line('    ' . $l);
                }
            }
        }
        $this->line(sprintf('  %d HR Manager profile(s) in %d organisation(s); %d row(s) would change, %d already have the rights, %d are not touched (HR cannot view the screen there: %d missing, %d view off), %d have an individual deny (left as it is)',
            $totals['profiles'], count($plan), $totals['change'], $totals['already'], $totals['missing'] + $totals['no_view'], $totals['missing'], $totals['no_view'], $totals['deny']));

        if ($totals['change'] === 0) {
            $this->line('Nothing to do. Nothing was written.');

            return self::SUCCESS;
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply (with --tenant=...) to write them; a before-image is saved first.');

            return self::SUCCESS;
        }

        // ---- apply: before-image, then ONE transaction
        $ids = [];
        foreach ($plan as $profiles) {
            foreach ($profiles as $p) {
                foreach ($p['change_ids'] as $id) {
                    $ids[] = $id;
                }
            }
        }
        $stamp = now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $beforePath = $this->folder() . "/grant-hr-rights-{$stamp}-before.json";
        $before = [
            'format' => self::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'),
            'tenants' => array_keys($plan), 'rows' => $db->table('tblgroupwise_rights_g2g')->whereIn('id', $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
        if (! $this->save($beforePath, $before)) {
            $this->error("The before-image could not be saved to {$beforePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$beforePath}");

        $changed = 0;
        try {
            $db->transaction(function () use ($db, $ids, &$changed): void {
                foreach ($ids as $id) {
                    // Re-read inside the transaction: only a 0 becomes a 1, and only on a row that still lets the profile view the screen.
                    $changed += $db->table('tblgroupwise_rights_g2g')->where('id', $id)->where('can_view', 1)->update(['can_add' => 1, 'can_edit' => 1, 'can_delete' => 1]);
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was written)');

            return self::FAILURE;
        }

        $summaryPath = $this->folder() . "/grant-hr-rights-{$stamp}-summary.json";
        $this->save($summaryPath, [
            'format' => self::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'), 'tenants' => array_keys($plan),
            'rows_changed' => $changed, 'row_ids' => $ids, 'undo' => "php artisan capability:grant-hr-rights --rollback={$beforePath} --apply" . ($explicit ? " --connection={$explicit}" : ''),
        ]);
        $this->line("Summary saved to {$summaryPath}");
        $this->line(sprintf('DONE: %d row(s) changed (ids %s). Running it again changes nothing. To undo: --rollback=%s --apply', $changed, implode(', ', $ids), $beforePath));

        return $changed === count($ids) ? self::SUCCESS : self::FAILURE;
    }

    /** --tenant as a list of ids, or null when it was not given. */
    private function tenantOption(): ?array
    {
        $given = $this->option('tenant');
        if (! is_string($given) || trim($given) === '') {
            return null;
        }

        return array_values(array_unique(array_map('intval', explode(',', $given))));
    }

    /** @return list<int>|string the organisations to look at, or a refusal */
    private function tenants($db): array|string
    {
        $named = $this->tenantOption();
        if ($named !== null) {
            foreach (explode(',', (string) $this->option('tenant')) as $t) {
                if (! ctype_digit(trim($t)) || (int) trim($t) <= 0) {
                    return '--tenant must be whole numbers above 0 (organisation ids), comma separated.';
                }
            }

            return $named;
        }
        if ((bool) $this->option('all')) {
            return $db->table('tbluserprofilemaster')->whereNull('deleted_at')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($t) => (int) $t)->filter(fn ($t) => $t > 0)->values()->all();
        }

        return 'Name the organisations with --tenant=6,7, or look at all of them with --all (dry run).';
    }

    /** @return array<int,string>|string menu id => screen name, or a refusal */
    private function menus($db): array|string
    {
        $out = [];
        foreach (self::SCREENS as $link => $name) {
            $rows = $db->table('tblmenumaster_g2g')->where('access_link', $link)->whereNull('deleted_at')->orderBy('id')->get(['id']);
            if ($rows->count() !== 1) {
                return ($rows->isEmpty() ? "There is no menu row with the address {$link}" : "More than one menu row has the address {$link}") . ' on this connection. Nothing was done.';
            }
            $out[(int) $rows->first()->id] = $name;
        }

        return $out;
    }

    /**
     * @param  list<int>  $tenants
     * @param  list<int>  $menuIds
     * @param  array<int,string>  $names
     * @return array{0: array<int,list<array>>, 1: array<string,int>}
     */
    private function plan($db, array $tenants, array $menuIds, array $names): array
    {
        $plan = [];
        $totals = ['profiles' => 0, 'change' => 0, 'already' => 0, 'missing' => 0, 'no_view' => 0, 'deny' => 0];

        foreach ($tenants as $tenant) {
            $profiles = $db->table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'role_key']);
            foreach ($profiles as $profile) {
                // Through RoleKey: role_key, or the legacy name where the column is NULL.
                if (RoleKey::fromProfile($profile) !== 'hr_manager') {
                    continue;
                }
                $totals['profiles']++;
                $entry = [
                    'profile_id' => (int) $profile->id, 'name' => (string) $profile->name, 'role' => 'hr_manager', 'change_ids' => [], 'lines' => [],
                    'active_users' => (int) $db->table('tbluser')->where('user_profile_id', $profile->id)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->count(),
                ];

                foreach ($menuIds as $menuId) {
                    $label = sprintf('%-28s (%d)', $names[$menuId], $menuId);
                    $rows = $db->table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', $profile->id)->orderBy('id')->get();
                    if ($rows->isEmpty()) {
                        $totals['missing']++;
                        $entry['lines'][] = "{$label} no rights row: not touched (HR cannot view this screen)";

                        continue;
                    }
                    foreach ($rows as $row) {
                        $now = $this->letters($row);
                        if ((int) $row->can_view !== 1) {
                            $totals['no_view']++;
                            $entry['lines'][] = "{$label} row {$row->id} {$now}: view is off: not touched";

                            continue;
                        }
                        $deny = array_filter(['add' => $row->right_add ?? null, 'edit' => $row->right_edit ?? null, 'delete' => $row->right_delete ?? null], fn ($v) => $v === 'deny');
                        $needs = array_filter(self::WRITES, fn ($c) => (int) $row->{$c} !== 1);
                        if ($needs === []) {
                            $totals['already']++;
                            $entry['lines'][] = "{$label} row {$row->id} {$now}: already has the rights";

                            continue;
                        }
                        $totals['change']++;
                        $entry['change_ids'][] = (int) $row->id;
                        $after = 'v' . 'aed';
                        $note = $deny === [] ? '' : '   (an individual deny on ' . implode(', ', array_keys($deny)) . ' stays and still wins)';
                        $totals['deny'] += $deny === [] ? 0 : 1;
                        $entry['lines'][] = "{$label} row {$row->id} {$now} -> {$after}{$note}";
                    }
                }
                $plan[$tenant][] = $entry;
            }
        }

        return [$plan, $totals];
    }

    private function letters(object $row): string
    {
        return ((int) $row->can_view === 1 ? 'v' : '-') . ((int) $row->can_add === 1 ? 'a' : '-') . ((int) $row->can_edit === 1 ? 'e' : '-') . ((int) $row->can_delete === 1 ? 'd' : '-');
    }

    private function rollback($db, ?string $explicit, string $path, bool $apply): int
    {
        $image = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT || ($image['kind'] ?? null) !== 'before-image' || ! is_array($image['rows'] ?? null)) {
            $this->error("{$path} is not a before-image written by this command. Nothing was done.");

            return self::INVALID;
        }
        $this->line('capability:grant-hr-rights ROLLBACK - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - ' . count($image['rows']) . ' row(s) from the image taken ' . ($image['taken_at'] ?? '?'));
        foreach ($image['rows'] as $r) {
            $now = $db->table('tblgroupwise_rights_g2g')->where('id', $r['id'])->first();
            $this->line(sprintf('  row %d: %s -> %s', $r['id'], $now ? $this->letters($now) : '(row gone)', $this->letters((object) $r)));
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply to put the rights back.');

            return self::SUCCESS;
        }
        $restored = 0;
        try {
            $db->transaction(function () use ($db, $image, &$restored): void {
                foreach ($image['rows'] as $r) {
                    $restored += $db->table('tblgroupwise_rights_g2g')->where('id', $r['id'])->update(['can_add' => (int) $r['can_add'], 'can_edit' => (int) $r['can_edit'], 'can_delete' => (int) $r['can_delete']]);
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was changed)');

            return self::FAILURE;
        }
        $this->line("DONE: {$restored} row(s) put back as the image recorded them.");

        return self::SUCCESS;
    }

    private function folder(): string
    {
        $given = $this->option('image-dir');

        return rtrim(is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/rights-grant'), '/\\');
    }

    private function save(string $path, array $data): bool
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        return @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false
            && json_decode((string) file_get_contents($path), true) === json_decode(json_encode($data), true);
    }
}
