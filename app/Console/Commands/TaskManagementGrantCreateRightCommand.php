<?php

namespace App\Console\Commands;

use App\Services\TaskManagement\TaskCreateRight;
use App\Support\RoleKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ticks "Add" on the Task Management Dashboard row of Role and Permissions for the roles the owner named (31 Dec 2026: "the administrators, HR and the managers"). That tick IS the right to create a
 * task (App\Services\TaskManagement\TaskCreateRight): without it the "Create task" button of the Needs-your-attention card and the "Assign Task" buttons are not offered. It is a data change on
 * `tblgroupwise_rights_g2g`, the table the Role and Permissions screen itself writes, so it needs the owner's word per run: the dry run prints every profile.
 *
 *   ADMINISTRATOR, HR MANAGER, HR EXECUTIVE, REPORTING MANAGER, DEPARTMENT HEAD, EXECUTIVE   Add on the Task Management Dashboard row.
 *   Everybody else (employee, auditor, recruiter, a profile no role can be read from) is never touched.
 *
 *   php artisan task-management:grant-create-right --all                       DRY RUN (the default): every profile of every organisation, counts per role; only SELECT is sent
 *   php artisan task-management:grant-create-right --tenant=6,7 --apply         saves a before-image, changes the rows in ONE transaction, saves a summary, then reads the plan again
 *   php artisan task-management:grant-create-right --rollback=<image.json> --apply   puts back exactly what the image recorded
 *   --connection=<name>                                                         without it only the dev host (or the sqlite test database) is used; any other host must be named AND the owner must have said go
 *   --image-dir=<directory>                                                     where the before-image and the summary are written (default Docs/week-2026-12-28/evidence-s3/task-create-right)
 *
 * The rules, each one a trap that bit before (memory g2g-rights-table-traps, g2g-role-key-null-on-app-host, g2g-menu-hide-wipes-rights, g2g-leaf-only-grant):
 *   - The row is found by its address (never by a numeric id: the two databases number their rows differently). Exactly one live row must carry it, else nothing is done.
 *   - Profiles are found THROUGH RoleKey (role_key, or the exact legacy name where the column is NULL). A profile RoleKey cannot resolve is never touched.
 *   - A rights row is found by profile + menu ONLY, and the row that is changed is the one MenuRight::can reads (the organisation's own stamped row, else the first). `sub_institute_id` on a rights
 *     row is text (an id, NULL or a list): it is never used to scope or count anything. A NEW row is stamped with the text the profile's other rights rows carry (else the organisation id), like the
 *     rows the Role and Permissions screen writes.
 *   - It changes `can_add` and nothing else. A new row is ADD ONLY (view, edit and delete off): it does NOT put the Task Management module in anybody's sidebar. The server asks for Add on this row
 *     directly (TaskCreateRight), so a manager who does not see the module still gets the card's "Create task".
 *   - An administrator always holds the right (config menu_rights_enforcement.administrator_bypass): an existing row is ticked so the matrix tells the truth, and NO row is added for an
 *     administrator who has none.
 *   - An individual DENY (`right_add` = deny) on the row is never touched: a deny wins. Those profiles are listed and left to a person.
 *   - It never changes a menu row and writes no event, no audit row and no message: it sends nothing and records nothing but the rights rows and its own before-image.
 *   - Re-running changes nothing.
 */
class TaskManagementGrantCreateRightCommand extends Command
{
    public const FORMAT = 'task-management-grant-create-right/1';

    /** The roles that get the right (the owner's word of 31 Dec 2026). */
    public const ROLES = ['administrator', 'hr_manager', 'hr_executive', 'reporting_manager', 'department_head', 'executive'];

    protected $signature = 'task-management:grant-create-right
        {--tenant= : Organisation ids to change, comma separated (required with --apply)}
        {--all : Dry run of every organisation (cannot be combined with --apply)}
        {--apply : Write the changes (default: show what would be written)}
        {--rollback= : Path of a before-image written by an earlier --apply: puts back exactly those rights (needs --apply)}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/week-2026-12-28/evidence-s3/task-create-right)}';

    protected $description = 'Dry run by default: tick Add on the Task Management Dashboard row (the right to create a task) for administrators, HR and managers, per organisation. --apply writes (before-image first); --rollback restores.';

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
        $schema = $db->getSchemaBuilder();
        $needs = [
            'tblmenumaster_g2g' => ['id', 'access_link', 'deleted_at'],
            'tblgroupwise_rights_g2g' => ['id', 'menu_id', 'profile_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile', 'sub_institute_id', 'created_at', 'right_add'],
            'tbluserprofilemaster' => ['id', 'name', 'role_key', 'sub_institute_id', 'deleted_at'],
            'tbluser' => ['id', 'user_profile_id', 'status', 'deleted_at'],
        ];
        foreach ($needs as $table => $columns) {
            if (! $schema->hasTable($table) || ! $schema->hasColumns($table, $columns)) {
                $this->error("This connection has no usable {$table}. Nothing was done.");

                return self::INVALID;
            }
        }

        $rollback = $this->option('rollback');
        if (is_string($rollback) && $rollback !== '') {
            return $this->rollback($db, $explicit, $rollback, $apply);
        }

        $menuId = $this->menuId($db);
        if (is_string($menuId)) {
            $this->error($menuId);

            return self::INVALID;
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

        $this->line('task-management:grant-create-right - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' on connection ' . ($explicit ?? config('database.default')) . ", menu row {$menuId}");

        $plan = $this->plan($db, $menuId, $tenants);
        foreach ($plan['tenants'] as $tenant => $entries) {
            foreach ($entries as $e) {
                $this->line(sprintf('tenant %d  profile %d "%s" (%s, %d active user(s)): %s', $tenant, $e['profile_id'], $e['name'], $e['role'], $e['active_users'], $e['result']));
            }
        }
        $this->summaryTable($plan);

        $changes = count($plan['updates']) + count($plan['inserts']);
        if ($changes === 0) {
            $this->line('Nothing to do. Nothing was written.');

            return self::SUCCESS;
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply (with --tenant=...) to write them; a before-image is saved first.');

            return self::SUCCESS;
        }

        // ---- apply: before-image, then ONE transaction
        $ids = array_map(fn ($u) => $u['id'], $plan['updates']);
        $stamp = now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $beforePath = $this->folder() . "/grant-create-right-{$stamp}-before.json";
        $before = [
            'format' => self::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'), 'where' => $this->where($explicit),
            'menu_id' => $menuId, 'tenants' => array_keys($plan['tenants']),
            'rows' => $ids === [] ? [] : $db->table('tblgroupwise_rights_g2g')->whereIn('id', $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'inserts' => array_map(fn ($i) => ['profile_id' => $i['profile_id'], 'menu_id' => $i['menu_id'], 'stamp' => $i['stamp']], $plan['inserts']),
        ];
        if (! $this->save($beforePath, $before)) {
            $this->error("The before-image could not be saved to {$beforePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$beforePath}");

        $done = ['updated' => 0, 'inserted' => 0, 'skipped' => 0];
        try {
            $db->transaction(function () use ($db, $plan, &$done): void {
                foreach ($plan['updates'] as $u) {
                    // only a row still in the state the plan saw is changed (not ticked, and not an individual deny)
                    $n = $db->table('tblgroupwise_rights_g2g')->where('id', $u['id'])->where('can_add', 0)->where(fn ($q) => $q->whereNull('right_add')->orWhere('right_add', '<>', 'deny'))->update(['can_add' => 1]);
                    $done[$n > 0 ? 'updated' : 'skipped']++;
                }
                foreach ($plan['inserts'] as $i) {
                    if ($db->table('tblgroupwise_rights_g2g')->where('profile_id', $i['profile_id'])->where('menu_id', $i['menu_id'])->exists()) {
                        $done['skipped']++;

                        continue;
                    }
                    $db->table('tblgroupwise_rights_g2g')->insert([
                        'menu_id' => $i['menu_id'], 'profile_id' => $i['profile_id'], 'can_view' => 0, 'can_add' => 1, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0,
                        'sub_institute_id' => $i['stamp'], 'created_at' => now(),
                    ]);
                    $done['inserted']++;
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was written)');
            @unlink($beforePath);

            return self::FAILURE;
        }

        // Read it again from the database: a second pass must find nothing left to do (except what waits for a person).
        $after = $this->plan($db, $menuId, array_keys($plan['tenants']));
        $left = count($after['updates']) + count($after['inserts']);
        $summaryPath = $this->folder() . "/grant-create-right-{$stamp}-summary.json";
        $this->save($summaryPath, [
            'format' => self::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'), 'where' => $this->where($explicit),
            'menu_id' => $menuId, 'tenants' => array_keys($plan['tenants']), 'rows_updated' => $done['updated'], 'rows_inserted' => $done['inserted'], 'skipped_meanwhile' => $done['skipped'],
            'updated_ids' => $ids, 'left_to_do_after' => $left, 'blocked_after' => $after['blocked'], 'people_who_gained' => $plan['people_gaining'],
            'undo' => "php artisan task-management:grant-create-right --rollback={$beforePath} --apply" . ($explicit ? " --connection={$explicit}" : ''),
        ]);
        $this->line("Summary saved to {$summaryPath}");
        $this->line(sprintf('DONE: %d row(s) updated, %d row(s) inserted, %d skipped (changed meanwhile). Read again: %d left to do, %d waiting for a person. To undo: --rollback=%s --apply', $done['updated'], $done['inserted'], $done['skipped'], $left, $after['blocked'], $beforePath));

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return int|string the ONE live menu row that carries the address, or the refusal */
    private function menuId($db): int|string
    {
        $ids = $db->table('tblmenumaster_g2g')->where('access_link', TaskCreateRight::ACCESS_LINK)->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (count($ids) !== 1) {
            return count($ids) . ' live menu row(s) carry ' . TaskCreateRight::ACCESS_LINK . ': exactly one is needed to know where to tick, so a person decides. Nothing was done.';
        }

        return $ids[0];
    }

    /** @return list<int>|string the organisations to look at, or a refusal */
    private function tenants($db): array|string
    {
        $given = $this->option('tenant');
        if (is_string($given) && trim($given) !== '') {
            foreach (explode(',', $given) as $t) {
                if (! ctype_digit(trim($t)) || (int) trim($t) <= 0) {
                    return '--tenant must be whole numbers above 0 (organisation ids), comma separated.';
                }
            }

            return array_values(array_unique(array_map('intval', explode(',', $given))));
        }
        if ((bool) $this->option('all')) {
            return $db->table('tbluserprofilemaster')->whereNull('deleted_at')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($t) => (int) $t)->filter(fn ($t) => $t > 0)->values()->all();
        }

        return 'Name the organisations with --tenant=6,7, or look at all of them with --all (dry run).';
    }

    /**
     * What to write, profile by profile. Reads only.
     *
     * @param  list<int>  $tenants
     * @return array{tenants: array<int,list<array<string,mixed>>>, by_role: array<string,array<string,int>>, updates: list<array<string,mixed>>, inserts: list<array<string,mixed>>, blocked: int, people_gaining: int}
     */
    private function plan($db, int $menuId, array $tenants): array
    {
        $out = ['tenants' => [], 'by_role' => [], 'updates' => [], 'inserts' => [], 'blocked' => 0, 'people_gaining' => 0];
        $bypass = (bool) config('menu_rights_enforcement.administrator_bypass', true);

        foreach ($tenants as $tenant) {
            $wanted = [];
            foreach ($db->table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'role_key']) as $profile) {
                $role = RoleKey::fromProfile($profile);   // through RoleKey: role_key, or the exact legacy name where it is NULL
                if (in_array($role, self::ROLES, true)) {
                    $wanted[(int) $profile->id] = ['name' => (string) $profile->name, 'role' => $role];
                }
            }
            if ($wanted === []) {
                continue;
            }

            $rowsOf = [];
            foreach ($db->table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->whereIn('profile_id', array_keys($wanted))->orderBy('id')->get() as $r) {
                $rowsOf[(int) $r->profile_id][] = (array) $r;
            }
            $users = $db->table('tbluser')->whereIn('user_profile_id', array_keys($wanted))->where('status', 1)->whereNull('deleted_at')
                ->selectRaw('user_profile_id, COUNT(*) as n')->groupBy('user_profile_id')->pluck('n', 'user_profile_id');
            $stamps = $this->stamps($db, array_keys($wanted));

            foreach ($wanted as $pid => $w) {
                $rows = $rowsOf[$pid] ?? [];
                // the row MenuRight::can reads: the organisation's own stamped row, else the first
                $row = null;
                foreach ($rows as $candidate) {
                    if ((string) $candidate['sub_institute_id'] === (string) $tenant) {
                        $row = $candidate;
                        break;
                    }
                }
                $row ??= $rows[0] ?? null;
                $active = (int) ($users[$pid] ?? 0);

                if ($row !== null && $row['right_add'] === 'deny') {
                    $result = 'NOT changed: an individual deny on Add (a person decides)';
                    $kind = 'blocked';
                } elseif ($row !== null && (int) $row['can_add'] === 1) {
                    $result = 'already right';
                    $kind = 'already';
                } elseif ($row !== null) {
                    $result = 'Add turned on (row ' . $row['id'] . ')';
                    $kind = 'update';
                    $out['updates'][] = ['id' => (int) $row['id'], 'profile_id' => $pid];
                } elseif ($w['role'] === 'administrator' && $bypass) {
                    $result = 'no row, none added: an administrator always holds it';
                    $kind = 'admin_no_row';
                } else {
                    $stamp = $stamps[$pid] ?? (string) $tenant;
                    $result = "new ADD-ONLY row (stamp '{$stamp}')";
                    $kind = 'insert';
                    $out['inserts'][] = ['profile_id' => $pid, 'menu_id' => $menuId, 'stamp' => $stamp];
                }

                if (in_array($kind, ['update', 'insert'], true)) {
                    $out['people_gaining'] += $active;
                }
                if ($kind === 'blocked') {
                    $out['blocked']++;
                }
                $key = $w['role'];
                $t = $out['by_role'][$key] ?? ['profiles' => 0, 'users' => 0, 'already' => 0, 'update' => 0, 'insert' => 0, 'blocked' => 0, 'admin_no_row' => 0, 'gaining' => 0];
                $t['profiles']++;
                $t['users'] += $active;
                $t[$kind]++;
                $t['gaining'] += in_array($kind, ['update', 'insert'], true) ? $active : 0;
                $out['by_role'][$key] = $t;
                $out['tenants'][$tenant][] = ['profile_id' => $pid, 'name' => $w['name'], 'role' => $w['role'], 'active_users' => $active, 'result' => $result];
            }
        }
        ksort($out['by_role']);

        return $out;
    }

    private function summaryTable(array $plan): void
    {
        $rows = [];
        $sum = ['profiles' => 0, 'users' => 0, 'already' => 0, 'update' => 0, 'insert' => 0, 'blocked' => 0, 'admin_no_row' => 0, 'gaining' => 0];
        foreach ($plan['by_role'] as $role => $t) {
            $rows[] = [$role, $t['profiles'], $t['users'], $t['already'], $t['update'], $t['insert'], $t['blocked'], $t['admin_no_row'], $t['gaining']];
            foreach ($sum as $k => $_) {
                $sum[$k] += $t[$k];
            }
        }
        $rows[] = ['TOTAL', $sum['profiles'], $sum['users'], $sum['already'], $sum['update'], $sum['insert'], $sum['blocked'], $sum['admin_no_row'], $sum['gaining']];
        $this->table(['role', 'profiles', 'active people', 'already right', 'Add turned on', 'new add-only row', 'deny: a person', 'admin, no row', 'people who gain it'], $rows);
    }

    /** @return array<int,string> profile id => the organisation text its first rights row carries */
    private function stamps($db, array $profileIds): array
    {
        $out = [];
        foreach (array_chunk($profileIds, 500) as $chunk) {
            $first = $db->table('tblgroupwise_rights_g2g')->whereIn('profile_id', $chunk)->selectRaw('profile_id, MIN(id) as first_id')->groupBy('profile_id')->pluck('first_id', 'profile_id');
            if ($first->isEmpty()) {
                continue;
            }
            $texts = $db->table('tblgroupwise_rights_g2g')->whereIn('id', $first->values()->all())->pluck('sub_institute_id', 'id');
            foreach ($first as $pid => $rid) {
                $text = $texts[$rid] ?? null;
                if ($text !== null && $text !== '') {
                    $out[(int) $pid] = (string) $text;
                }
            }
        }

        return $out;
    }

    private function rollback($db, ?string $explicit, string $path, bool $apply): int
    {
        $image = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT || ($image['kind'] ?? null) !== 'before-image' || ! is_array($image['rows'] ?? null) || ! is_array($image['inserts'] ?? null)) {
            $this->error("{$path} is not a before-image written by this command. Nothing was done.");

            return self::INVALID;
        }

        // A before-image holds the ids of ONE database: replayed on another it would change rows there that are not these.
        $took = is_array($image['where'] ?? null) ? $image['where'] : null;
        $here = $this->where($explicit);
        if ($took === null || (string) ($took['host'] ?? '') !== $here['host'] || (string) ($took['database'] ?? '') !== $here['database']) {
            $this->error('This before-image was taken on ' . ($took === null ? 'a database it does not name' : (string) ($took['host'] ?? '') . ' / ' . (string) ($took['database'] ?? '')) . ", and this is {$here['host']} / {$here['database']}. Its ids belong to that database only: run the rollback there. Nothing was changed.");

            return self::INVALID;
        }

        $this->line('task-management:grant-create-right ROLLBACK - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - ' . count($image['rows']) . ' row(s) to restore and ' . count($image['inserts']) . ' inserted row(s) to remove, from the image taken ' . ($image['taken_at'] ?? '?'));

        $restorable = [];
        foreach ($image['rows'] as $r) {
            // a row goes back only while it still holds what this command gave it
            $now = $db->table('tblgroupwise_rights_g2g')->where('id', $r['id'])->first();
            $ok = $now !== null && (int) $now->can_add === 1 && (int) $r['can_add'] === 0;
            $this->line(sprintf('  row %d: can_add -> %d %s', $r['id'], $r['can_add'], $ok ? '' : '(skipped: it no longer holds what this command gave it)'));
            if ($ok) {
                $restorable[] = $r;
            }
        }
        $removable = [];
        foreach ($image['inserts'] as $i) {
            $exists = $this->exactAddOnly($db, (int) $i['profile_id'], (int) $i['menu_id'])->exists();
            $this->line(sprintf('  profile %d menu %d: remove the add-only row this command inserted %s', $i['profile_id'], $i['menu_id'], $exists ? '' : '(skipped: it is gone or somebody has edited it)'));
            if ($exists) {
                $removable[] = $i;
            }
        }
        if (! $apply) {
            $this->line(count($restorable) . ' row(s) would be put back, ' . count($removable) . ' inserted row(s) removed. Nothing was written. Add --apply to put the rights back.');

            return self::SUCCESS;
        }

        $restored = 0;
        $removed = 0;
        try {
            $db->transaction(function () use ($db, $restorable, $removable, &$restored, &$removed): void {
                foreach ($restorable as $r) {
                    $restored += $db->table('tblgroupwise_rights_g2g')->where('id', $r['id'])->where('can_add', 1)->update(['can_add' => (int) $r['can_add']]);
                }
                foreach ($removable as $i) {
                    $removed += $this->exactAddOnly($db, (int) $i['profile_id'], (int) $i['menu_id'])->delete();
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was changed)');

            return self::FAILURE;
        }
        $this->line("DONE: {$restored} row(s) put back as the image recorded them, {$removed} inserted row(s) removed.");

        return self::SUCCESS;
    }

    /** The row this command inserts, exactly as it inserts it: only a row still like that is removed by a rollback. */
    private function exactAddOnly($db, int $profileId, int $menuId)
    {
        return $db->table('tblgroupwise_rights_g2g')->where('profile_id', $profileId)->where('menu_id', $menuId)
            ->where('can_view', 0)->where('can_add', 1)->where('can_edit', 0)->where('can_delete', 0)->where('dashboard_right', 0)->where('is_mobile', 0)
            ->whereNull('right_view')->whereNull('right_add')->whereNull('right_edit')->whereNull('right_delete');
    }

    /** @return array{host: string, database: string} which database this is: a before-image holds ids of ONE database */
    private function where(?string $explicit): array
    {
        $config = (array) config('database.connections.' . ($explicit ?? config('database.default')), []);

        return ['host' => (string) ($config['host'] ?? ''), 'database' => (string) ($config['database'] ?? '')];
    }

    private function folder(): string
    {
        $given = $this->option('image-dir');

        return rtrim(is_string($given) && $given !== '' ? $given : base_path('Docs/week-2026-12-28/evidence-s3/task-create-right'), '/\\');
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
