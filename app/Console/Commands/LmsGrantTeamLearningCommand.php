<?php

namespace App\Console\Commands;

use App\Services\Lms\LmsSidebar;
use App\Support\RoleKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives the people who run a team the LMS entries they need (S5, owner decision D6, 9 Dec 2026). The sidebar is decided by `tblgroupwise_rights_g2g` and nothing else, so this is a data change
 * and it needs the owner's word per organisation: the dry run prints counts per profile so each organisation can be approved on its own.
 *
 *   REPORTING MANAGER, DEPARTMENT HEAD, EXECUTIVE   VIEW on Learn (Overview, My Learning, Learning Catalog, Sessions & Calendar, Certificates & Records) and on Team Learning > Team Progress,
 *                                                   with the LMS root and the Learn / Team Learning groups they need to be seen.
 *   HR MANAGER, HR EXECUTIVE, ADMINISTRATOR         VIEW on Team Learning > Team Progress (they already hold the learner screens).
 *   View only: it never writes add / edit / delete, and it never touches a profile of any other role.
 *
 *   php artisan lms:grant-team-learning --tenant=6                     DRY RUN (the default): every profile, every row, counts per profile and per role; only SELECT is sent
 *   php artisan lms:grant-team-learning --all                          DRY RUN of every organisation (never combined with --apply)
 *   php artisan lms:grant-team-learning --tenant=6 --apply             saves a before-image, changes the rows in ONE transaction, saves a summary (needs lms:restructure-sidebar --apply first)
 *   php artisan lms:grant-team-learning --rollback=<image.json> --apply     puts back exactly what the image recorded
 *   --connection=<name>                                                without it only the dev host (or the sqlite test database) is used; any other host must be named AND the owner must have said go
 *   --image-dir=<directory>                                            where the before-image and the summary are written (default Docs/lms-audit/_evidence/sidebar)
 *
 * The dry run plans against the TARGET tree (LmsSidebar::plan), so it gives the same answer before and after lms:restructure-sidebar has been applied. --apply needs the tree to be restructured.
 *
 * The rules, each one a trap that bit before (memory g2g-rights-table-traps, g2g-role-key-null-on-app-host, g2g-leaf-only-grant, g2g-menu-hide-wipes-rights):
 *   - Profiles are found THROUGH RoleKey (role_key, or the exact legacy name where the column is NULL), never by a `role_key` filter alone. A profile RoleKey cannot resolve is never touched.
 *   - A rights row is found by profile + menu ONLY. `sub_institute_id` on a rights row is text: an id, NULL, or a list. It is never used to find, scope or count anything. A NEW row is stamped with the same text
 *     the profile's other rows carry (else the organisation id), exactly like the rows the Role & Permissions screen writes.
 *   - It changes `can_view` and nothing else (a new row is view-only). It never changes a menu row (status 0 on a menu wipes its rights on the next Role & Permissions save).
 *   - An individual override on the row (`right_view` deny) is never touched: a deny still wins. Those profiles are listed.
 *   - A screen only shows if EVERY ancestor menu row is viewable too. The ancestors a group of screens needs are given VIEW ONLY IF THAT REVEALS NOTHING ELSE: the sidebar rule is replayed with the grants and
 *     every leaf the profile would newly see beyond the screens being granted is listed, and then NOTHING is written for that group (a leaf row without its ancestor is dormant, so a half grant only plants
 *     dormant rows). Measured, not assumed (memory g2g-leaf-only-grant: one ancestor would have revealed a report to ~2,000 people).
 *   - Re-running changes nothing.
 */
class LmsGrantTeamLearningCommand extends Command
{
    public const FORMAT = 'lms-grant-team-learning/1';

    /** The line-management roles: the learner screens and the team screens. */
    public const LINE_MANAGERS = ['reporting_manager', 'department_head', 'executive'];

    /** HR and administrators: the team screens only. */
    public const HR_AND_ADMIN = ['hr_manager', 'hr_executive', 'administrator'];

    /** access link => name. The learner screens a manager needs to take their own part (Simulation, My Competency Assessment and the training operations stay out). */
    public const LEARNER_SCREENS = [
        LmsSidebar::OVERVIEW => 'Overview',
        LmsSidebar::MY_LEARNING => 'My Learning',
        LmsSidebar::CATALOG => 'Learning Catalog',
        LmsSidebar::SESSIONS => 'Sessions & Calendar',
        LmsSidebar::CERTIFICATES => 'Certificates & Records',
    ];

    /** access link => name. */
    public const TEAM_SCREENS = [
        LmsSidebar::TEAM_PROGRESS => 'Team Progress',
    ];

    protected $signature = 'lms:grant-team-learning
        {--tenant= : Organisation ids to change, comma separated (required with --apply)}
        {--all : Dry run of every organisation (cannot be combined with --apply)}
        {--apply : Write the changes (default: show what would be written)}
        {--rollback= : Path of a before-image written by an earlier --apply: puts back exactly those rights (needs --apply)}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/lms-audit/_evidence/sidebar)}';

    protected $description = 'Dry run by default: managers get Learn and Team Learning, HR and administrators get Team Learning (view only), per organisation. --apply writes (before-image first); --rollback restores.';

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
        foreach (['tblmenumaster_g2g' => ['id', 'menu_name', 'parent_id', 'level', 'access_link', 'status', 'sort_order'], 'tblgroupwise_rights_g2g' => ['id', 'menu_id', 'profile_id', 'can_view'], 'tbluserprofilemaster' => ['id', 'name', 'sub_institute_id'], 'tbluser' => ['id', 'user_profile_id', 'sub_institute_id', 'status']] as $table => $columns) {
            if (! LmsSidebar::canRead($db, $table, $columns)) {
                $this->error("This connection has no usable {$table}. Nothing was done.");

                return self::INVALID;
            }
        }

        $rollback = $this->option('rollback');
        if (is_string($rollback) && $rollback !== '') {
            return $this->rollback($db, $rollback, $apply);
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

        $rows = LmsSidebar::rows($db);
        $plan = LmsSidebar::plan($rows);
        if ($plan['error'] !== null) {
            $this->error($plan['error']);

            return self::INVALID;
        }
        $restructured = LmsSidebar::isRestructured($plan);
        if ($apply && ! $restructured) {
            $this->error('The LMS sidebar has not been restructured on this connection (run lms:restructure-sidebar --apply first: the Team Learning rows do not exist yet). Nothing was done.');

            return self::INVALID;
        }

        $this->line('lms:grant-team-learning - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' on connection ' . ($explicit ?? config('database.default'))
            . ($restructured ? '' : ' (planned against the TARGET tree: the Team Learning rows do not exist here yet)'));

        $result = $this->planGrants($db, $plan, $tenants);
        foreach ($result['tenants'] as $tenant => $profiles) {
            foreach ($profiles as $p) {
                $this->line(sprintf('tenant %d  profile %d "%s" (%s, %d active user(s)): %s', $tenant, $p['profile_id'], $p['name'], $p['role'], $p['active_users'], $p['summary']));
                foreach ($p['lines'] as $l) {
                    $this->line('    ' . $l);
                }
            }
        }
        foreach ($result['by_role'] as $key => $t) {
            [$tenant, $role] = explode('|', $key);
            $this->line(sprintf(
                'tenant %d  %-18s %d profile(s), %d active user(s): %d new view-only row(s), %d row(s) turned on, %d already right, %d group(s) NOT granted (would reveal something else or an individual deny)',
                $tenant, $role, $t['profiles'], $t['users'], $t['insert'], $t['update'], $t['already'], $t['blocked']
            ));
        }
        $changes = $result['insert'] + $result['update'];
        $this->line(sprintf(
            '  %d profile(s) in %d organisation(s): %d new view-only row(s), %d row(s) turned on, %d profile(s) already right, %d group(s) NOT granted',
            $result['profiles'], count($result['tenants']), $result['insert'], $result['update'], $result['already_profiles'], $result['blocked']
        ));

        if ($changes === 0) {
            $this->line('Nothing to do. Nothing was written.');

            return self::SUCCESS;
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply (with --tenant=...) to write them; a before-image is saved first.');

            return self::SUCCESS;
        }

        // ---- apply: before-image, then ONE transaction
        $updates = $result['updates'];
        $inserts = $result['inserts'];
        $ids = array_map(fn ($u) => $u['id'], $updates);
        $stamp = now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $beforePath = $this->folder() . "/grant-team-learning-{$stamp}-before.json";
        $before = [
            'format' => self::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'), 'tenants' => array_keys($result['tenants']),
            'rows' => $ids === [] ? [] : $db->table('tblgroupwise_rights_g2g')->whereIn('id', $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'inserts' => array_map(fn ($i) => ['profile_id' => $i['profile_id'], 'menu_id' => $i['menu_id']], $inserts),
        ];
        if (! $this->save($beforePath, $before)) {
            $this->error("The before-image could not be saved to {$beforePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$beforePath}");

        $done = ['updated' => 0, 'inserted' => 0];
        try {
            $db->transaction(function () use ($db, $updates, $inserts, &$done): void {
                foreach ($updates as $u) {
                    // only a row still in the state the plan saw is changed
                    $done['updated'] += $db->table('tblgroupwise_rights_g2g')->where('id', $u['id'])->where('can_view', 0)->update(['can_view' => 1]);
                }
                foreach ($inserts as $i) {
                    if ($db->table('tblgroupwise_rights_g2g')->where('profile_id', $i['profile_id'])->where('menu_id', $i['menu_id'])->exists()) {
                        continue;
                    }
                    $db->table('tblgroupwise_rights_g2g')->insert([
                        'menu_id' => $i['menu_id'], 'profile_id' => $i['profile_id'], 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0,
                        'sub_institute_id' => $i['stamp'], 'created_at' => now(),
                    ]);
                    $done['inserted']++;
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was written)');

            return self::FAILURE;
        }

        $summaryPath = $this->folder() . "/grant-team-learning-{$stamp}-summary.json";
        $this->save($summaryPath, [
            'format' => self::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'), 'tenants' => array_keys($result['tenants']),
            'rows_updated' => $done['updated'], 'rows_inserted' => $done['inserted'], 'updated_ids' => $ids,
            'undo' => "php artisan lms:grant-team-learning --rollback={$beforePath} --apply" . ($explicit ? " --connection={$explicit}" : ''),
        ]);
        $this->line("Summary saved to {$summaryPath}");
        $this->line(sprintf('DONE: %d row(s) updated, %d row(s) inserted. Running it again changes nothing. To undo: --rollback=%s --apply', $done['updated'], $done['inserted'], $beforePath));

        return $done['updated'] === count($updates) && $done['inserted'] === count($inserts) ? self::SUCCESS : self::FAILURE;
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
     * The rights to write, profile by profile. Reads only.
     *
     * @param  list<int>  $tenants
     * @return array{tenants: array<int,list<array>>, by_role: array<string,array<string,int>>, profiles:int, insert:int, update:int, already_profiles:int, blocked:int, updates:list<array>, inserts:list<array>}
     */
    private function planGrants($db, array $plan, array $tenants): array
    {
        $tree = $plan['after'];
        $rootId = (int) $plan['root_id'];
        $idOf = [];
        foreach ($tree as $id => $row) {
            $link = (string) ($row['access_link'] ?? '');
            if ($link !== '') {
                $idOf[$link] = (int) $id;
            }
        }

        $menuIds = [];
        foreach ($tree as $id => $row) {
            if ($id > 0 && ($id === $rootId || in_array($rootId, LmsSidebar::ancestors($tree, (int) $id), true))) {
                $menuIds[] = (int) $id;
            }
        }

        $out = ['tenants' => [], 'by_role' => [], 'profiles' => 0, 'insert' => 0, 'update' => 0, 'already_profiles' => 0, 'blocked' => 0, 'updates' => [], 'inserts' => []];

        foreach ($tenants as $tenant) {
            $profiles = $db->table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'role_key']);
            $wanted = [];
            foreach ($profiles as $profile) {
                $role = RoleKey::fromProfile($profile);   // through RoleKey: role_key, or the exact legacy name where it is NULL
                if (in_array($role, array_merge(self::LINE_MANAGERS, self::HR_AND_ADMIN), true)) {
                    $wanted[(int) $profile->id] = ['profile' => $profile, 'role' => $role];
                }
            }
            if ($wanted === []) {
                continue;
            }

            $byProfile = [];
            foreach (array_chunk($menuIds, 500) as $chunk) {
                foreach ($db->table('tblgroupwise_rights_g2g')->whereIn('profile_id', array_keys($wanted))->whereIn('menu_id', $chunk)->orderBy('id')->get() as $r) {
                    $byProfile[(int) $r->profile_id][(int) $r->menu_id][] = (array) $r;
                }
            }
            $users = $db->table('tbluser')->whereIn('user_profile_id', array_keys($wanted))->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')
                ->selectRaw('user_profile_id, COUNT(*) as n')->groupBy('user_profile_id')->pluck('n', 'user_profile_id');
            $stamps = $this->stamps($db, array_keys($wanted));

            foreach ($wanted as $pid => $w) {
                $menus = $byProfile[$pid] ?? [];
                $held = LmsSidebar::held(array_merge([], ...array_values($menus)), $tenant);
                $stampText = $stamps[$pid] ?? (string) $tenant;
                $groups = in_array($w['role'], self::LINE_MANAGERS, true)
                    ? ['learner screens' => self::LEARNER_SCREENS, 'team screens' => self::TEAM_SCREENS]
                    : ['team screens' => self::TEAM_SCREENS];

                $entry = ['profile_id' => $pid, 'name' => (string) $w['profile']->name, 'role' => $w['role'], 'active_users' => (int) ($users[$pid] ?? 0), 'lines' => [], 'summary' => '', 'insert' => 0, 'update' => 0, 'already' => 0, 'blocked' => 0];

                foreach ($groups as $groupName => $screens) {
                    $this->planGroup($tree, $rootId, $idOf, $tenant, $pid, $menus, $held, $stampText, $groupName, $screens, $entry, $out);
                }

                $parts = [];
                if ($entry['insert'] > 0) {
                    $parts[] = $entry['insert'] . ' new view-only row(s)';
                }
                if ($entry['update'] > 0) {
                    $parts[] = $entry['update'] . ' row(s) turned on';
                }
                if ($entry['blocked'] > 0) {
                    $parts[] = $entry['blocked'] . ' group(s) NOT granted';
                }
                $entry['summary'] = $parts === [] ? 'already right' : implode(', ', $parts);
                if ($entry['insert'] + $entry['update'] + $entry['blocked'] === 0) {
                    $out['already_profiles']++;
                }

                $key = $tenant . '|' . $w['role'];
                $t = $out['by_role'][$key] ?? ['profiles' => 0, 'users' => 0, 'insert' => 0, 'update' => 0, 'already' => 0, 'blocked' => 0];
                $out['by_role'][$key] = [
                    'profiles' => $t['profiles'] + 1, 'users' => $t['users'] + $entry['active_users'], 'insert' => $t['insert'] + $entry['insert'], 'update' => $t['update'] + $entry['update'],
                    'already' => $t['already'] + $entry['already'], 'blocked' => $t['blocked'] + $entry['blocked'],
                ];
                $out['profiles']++;
                $out['tenants'][$tenant][] = $entry;
            }
        }
        ksort($out['by_role']);

        return $out;
    }

    /**
     * One group of screens for one profile: the screens plus the ancestors they need, given only if that reveals nothing else.
     *
     * @param  array<int, array<string,mixed>>  $tree
     * @param  array<string,int>  $idOf
     * @param  array<int, list<array<string,mixed>>>  $menus  the profile's rights rows by menu id
     * @param  array<int,bool>  $held
     * @param  array<string,string>  $screens
     */
    private function planGroup(array $tree, int $rootId, array $idOf, int $tenant, int $pid, array $menus, array &$held, string $stampText, string $groupName, array $screens, array &$entry, array &$out): void
    {
        $leafIds = [];
        foreach (array_keys($screens) as $link) {
            if (isset($idOf[$link])) {
                $leafIds[] = $idOf[$link];
            }
        }
        if ($leafIds === []) {
            return;
        }

        $base = LmsSidebar::visible($tree, $held, $tenant, $rootId);
        if (array_diff($leafIds, array_keys($base['leaves'])) === []) {
            $entry['already']++;
            $entry['lines'][] = "{$groupName}: already visible";

            return;
        }

        // the screens and the ancestors they need that the profile does not yet hold
        $needed = [];
        foreach ($leafIds as $leaf) {
            foreach (array_merge([$leaf], LmsSidebar::ancestors($tree, $leaf)) as $m) {
                if (empty($held[$m])) {
                    $needed[$m] = true;
                }
            }
        }
        $grants = [];
        $overridden = [];
        foreach (array_keys($needed) as $m) {
            $g = LmsSidebar::viewGrant($menus[$m] ?? [], $tenant);
            $g['state'] === 'override' ? $overridden[] = $m : $grants[$m] = $g;
        }

        $held2 = $held;
        foreach (array_keys($grants) as $m) {
            $held2[$m] = true;
        }
        $v2 = LmsSidebar::visible($tree, $held2, $tenant, $rootId);
        $reveals = array_values(array_diff(array_keys($v2['leaves']), array_keys($base['leaves']), $leafIds));

        if ($overridden !== []) {
            $entry['blocked']++;
            $out['blocked']++;
            $entry['lines'][] = "{$groupName}: NOT granted - an individual deny on " . LmsSidebar::names($tree, $overridden) . ' stays and still wins';

            return;
        }
        if ($reveals !== []) {
            $entry['blocked']++;
            $out['blocked']++;
            $entry['lines'][] = "{$groupName}: NOT granted - the parent rows it needs ({$this->parentNames($tree, $grants, $leafIds)}) would also reveal " . LmsSidebar::names($tree, $reveals);

            return;
        }

        $inserted = [];
        $turnedOn = [];
        foreach ($grants as $m => $g) {
            $name = ($tree[$m]['menu_name'] ?? 'menu') . ' (' . ($m > 0 ? $m : 'new row') . ')';
            if ($g['state'] === 'insert') {
                $entry['insert']++;
                $out['insert']++;
                $out['inserts'][] = ['profile_id' => $pid, 'menu_id' => $m, 'stamp' => $stampText];
                $inserted[] = $name;
            } else {
                foreach ($g['ids'] as $rid) {
                    $entry['update']++;
                    $out['update']++;
                    $out['updates'][] = ['id' => $rid, 'profile_id' => $pid, 'menu_id' => $m];
                    $turnedOn[] = "{$name} row {$rid}";
                }
            }
        }
        if ($inserted !== []) {
            $entry['lines'][] = "{$groupName}: NEW view-only row on " . implode(', ', $inserted) . " (organisation stamp '{$stampText}')";
        }
        if ($turnedOn !== []) {
            $entry['lines'][] = "{$groupName}: view turned on for " . implode(', ', $turnedOn);
        }
        $held = $held2;
    }

    /** @param array<int,array> $grants */
    private function parentNames(array $tree, array $grants, array $leafIds): string
    {
        $parents = array_values(array_diff(array_keys($grants), $leafIds));

        return $parents === [] ? 'none' : LmsSidebar::names($tree, $parents);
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

    private function rollback($db, string $path, bool $apply): int
    {
        $image = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT || ($image['kind'] ?? null) !== 'before-image' || ! is_array($image['rows'] ?? null) || ! is_array($image['inserts'] ?? null)) {
            $this->error("{$path} is not a before-image written by this command. Nothing was done.");

            return self::INVALID;
        }
        $this->line('lms:grant-team-learning ROLLBACK - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - ' . count($image['rows']) . ' row(s) to restore and ' . count($image['inserts']) . ' inserted row(s) to remove, from the image taken ' . ($image['taken_at'] ?? '?'));
        foreach ($image['rows'] as $r) {
            $this->line(sprintf('  row %d: can_view -> %d', $r['id'], $r['can_view']));
        }
        foreach ($image['inserts'] as $i) {
            $this->line(sprintf('  profile %d menu %d: remove the view-only row this command inserted (only if it is still exactly that)', $i['profile_id'], $i['menu_id']));
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply to put the rights back.');

            return self::SUCCESS;
        }
        $restored = 0;
        $removed = 0;
        try {
            $db->transaction(function () use ($db, $image, &$restored, &$removed): void {
                foreach ($image['rows'] as $r) {
                    $restored += $db->table('tblgroupwise_rights_g2g')->where('id', $r['id'])->update(['can_view' => (int) $r['can_view']]);
                }
                foreach ($image['inserts'] as $i) {
                    // only a row that is still exactly the view-only row this command wrote is removed; a row somebody has since edited stays
                    $removed += $db->table('tblgroupwise_rights_g2g')->where('profile_id', $i['profile_id'])->where('menu_id', $i['menu_id'])
                        ->where('can_view', 1)->where('can_add', 0)->where('can_edit', 0)->where('can_delete', 0)->where('dashboard_right', 0)->whereNull('right_view')->delete();
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was changed)');

            return self::FAILURE;
        }
        $this->line("DONE: {$restored} row(s) put back as the image recorded them, {$removed} inserted row(s) removed.");

        return self::SUCCESS;
    }

    private function folder(): string
    {
        $given = $this->option('image-dir');

        return rtrim(is_string($given) && $given !== '' ? $given : base_path('Docs/lms-audit/_evidence/sidebar'), '/\\');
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
