<?php

namespace App\Console\Commands;

use App\Support\RoleKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lines the SIDEBAR up with what the server now answers (QF28, 5 Dec 2026; owner's decision "Align all three" under DEC14 = A). What a person sees in the sidebar is decided by `tblgroupwise_rights_g2g` and nothing else
 * (lib/gtg-nav-visibility.ts in the front end has no callers), so this is a data change and it needs the owner's word per database. Measured before it existed (dev = live): an Employee could see the Dashboard, Assessments,
 * the Certifications register, the Gap Inbox, the Competency Framework and Employee Profiles - screens the server refuses them - while a Reporting Manager, Department Head or HR Executive saw almost none of the capability screens.
 *
 *   EMPLOYEE        loses VIEW on the six screens the server refuses an employee (EMPLOYEE_HIDE); everything else is untouched.
 *   MANAGERS        (reporting_manager, department_head) gain VIEW on what an employee keeps (MANAGER_ADD). Development & Career Paths is NOT in it: the server shows a manager every colleague's plans until the team view (DA4).
 *   HR EXECUTIVE    gains VIEW on a capability screen wherever the HR Manager of the SAME organisation has it (HR_EXECUTIVE_FOLLOWS). View only: add / edit / delete stay a separate decision.
 *
 *   php artisan capability:align-sidebar-rights --tenant=6,7            DRY RUN (the default): every profile, every row, before -> after; only SELECT is sent
 *   php artisan capability:align-sidebar-rights --all                   DRY RUN of every organisation (never combined with --apply)
 *   php artisan capability:align-sidebar-rights --tenant=6,7 --apply    saves a before-image, changes the rows in ONE transaction, saves a summary
 *   php artisan capability:align-sidebar-rights --rollback=<before-image.json> --apply     puts back exactly what the image recorded (updated rows restored, rows this command inserted deleted)
 *   --connection=<name>                                                 without it only the dev host (or the sqlite test database) is used; any other host must be named
 *   --image-dir=<directory>                                             where the before-image and the summary are written (default Docs/capability-intelligence/_evidence/sidebar-rights)
 *
 * The rules, each one a trap that bit before (memory g2g-rights-table-traps, g2g-role-key-null-on-app-host, g2g-leaf-only-grant, g2g-menu-hide-wipes-rights):
 *   - Profiles are found THROUGH RoleKey (role_key, or the exact legacy name where the column is NULL), never by a `role_key` filter alone. A profile RoleKey cannot resolve is never touched.
 *   - A rights row is found by profile + menu ONLY. `sub_institute_id` on a rights row is text: an id, NULL, or a list. It is never used to find, scope or count anything. A NEW row is stamped with the same text the profile's
 *     other rows carry (else the organisation id), exactly like the rows the Role & Permissions screen writes.
 *   - It changes `can_view` and nothing else (a new row is view-only: add / edit / delete / dashboard_right / is_mobile 0). It never changes a menu row (status 0 on a menu wipes its rights - g2g-menu-hide-wipes-rights).
 *   - An individual override on the row (`right_view` allow / deny) is never touched: a deny still wins, an allow still lets the person in. Those rows are reported, not changed.
 *   - Screens are found by access link, never by a menu id (the ids differ between hosts).
 *   - A screen only shows if EVERY ancestor menu row is viewable too (tblmenumasterG2gController::displaySidebarMenu). So for a profile that gains a screen, a missing parent (Capability Intelligence, Talent
 *     Management, LMS, Training & Records) is given view as well - but ONLY if that reveals nothing else: if the profile also holds viewable rows under that parent which this command is not granting
 *     (dormant rows - payroll, expenses, attendance on live), the parent is NOT granted and the dry run says which rows it would have exposed (memory g2g-leaf-only-grant).
 *   - Re-running changes nothing.
 */
class CapabilityAlignSidebarRightsCommand extends Command
{
    public const FORMAT = 'capability-align-sidebar-rights/1';

    /** access link => name. The server refuses an employee on each: Dashboard / Assessments / the register (QF23-QF24), the Gap Inbox (admin + HR only), the Framework screen and Employee Profiles (not an employee's screens under DEC14). */
    public const EMPLOYEE_HIDE = [
        '/module/capability-intelligence/dashboard' => 'Dashboard',
        '/module/lms/assessments' => 'Assessments',
        '/module/talent-management/certifications' => 'Certifications (register)',
        '/module/lms/training-and-records/capability-gap-inbox' => 'Capability Gap Inbox',
        '/module/capability-intelligence/competency-framework' => 'Competency Framework',
        '/module/talent-management/employee-profiles' => 'Employee Profiles',
    ];

    /** access link => name. What an employee keeps, for the two line-management profiles. */
    public const MANAGER_ADD = [
        '/module/talent-management/my-capability' => 'My Capability',
        '/module/talent-management/my-certifications' => 'My Certifications',
        '/module/capability-intelligence/capability-explorer' => 'Capability Explorer',
        '/module/capability-intelligence/competency-library' => 'Competency Library',
        '/module/capability-intelligence/capability-library' => 'Capability Library',
        '/module/talent-management/capability-progress' => 'Capability Progress',
    ];

    /** access link => name. The capability screens (and the three "My" pages) an HR Executive follows the HR Manager on. */
    public const HR_EXECUTIVE_FOLLOWS = [
        '/module/capability-intelligence/dashboard' => 'Dashboard',
        '/module/capability-intelligence/competency-library' => 'Competency Library',
        '/module/capability-intelligence/capability-library' => 'Capability Library',
        '/module/capability-intelligence/competency-framework' => 'Competency Framework',
        '/module/capability-intelligence/capability-explorer' => 'Capability Explorer',
        '/module/talent-management/employee-profiles' => 'Employee Profiles',
        '/module/talent-management/development-and-career-paths' => 'Development & Career Paths',
        '/module/talent-management/capability-progress' => 'Capability Progress',
        '/module/lms/training-and-records/capability-gap-inbox' => 'Capability Gap Inbox',
        '/module/lms/assessments' => 'Assessments',
        '/module/talent-management/certifications' => 'Certifications (register)',
        '/module/talent-management/my-capability' => 'My Capability',
        '/module/talent-management/my-certifications' => 'My Certifications',
        '/module/lms/learning/my-assessment' => 'My Assessment',
    ];

    protected $signature = 'capability:align-sidebar-rights
        {--tenant= : Organisation ids to change, comma separated (required with --apply)}
        {--all : Dry run of every organisation (cannot be combined with --apply)}
        {--apply : Write the changes (default: show what would be written)}
        {--rollback= : Path of a before-image written by an earlier --apply: puts back exactly those rights (needs --apply)}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/capability-intelligence/_evidence/sidebar-rights)}';

    protected $description = 'Dry run by default: line the sidebar up with the server - Employees lose six HR-only screens, managers and the HR Executive gain the capability screens they can use. --apply writes (before-image first); --rollback restores.';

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

        $menus = $this->menus($db);
        if (is_string($menus)) {
            $this->error($menus);

            return self::INVALID;
        }

        $this->line('capability:align-sidebar-rights - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' on connection ' . ($explicit ?? config('database.default')));

        [$plan, $totals] = $this->plan($db, $tenants, $menus);
        foreach ($plan as $tenant => $profiles) {
            foreach ($profiles as $p) {
                $this->line(sprintf('tenant %d  profile %d "%s" (%s, %d active user(s))', $tenant, $p['profile_id'], $p['name'], $p['role'], $p['active_users']));
                foreach ($p['lines'] as $l) {
                    $this->line('    ' . $l);
                }
            }
        }
        $this->line(sprintf(
            '  %d profile(s) in %d organisation(s): %d row(s) would change (%d view off, %d view on, %d new view-only rows), %d already right, %d left alone (an individual allow / deny override), %d HR Executive screen(s) skipped (their HR Manager cannot view it), %d parent(s) NOT granted because they would reveal other rows',
            $totals['profiles'], count($plan), $totals['hide'] + $totals['turn_on'] + $totals['insert'], $totals['hide'], $totals['turn_on'], $totals['insert'], $totals['already'], $totals['override'], $totals['hr_missing'], $totals['blocked']
        ));

        $changes = $totals['hide'] + $totals['turn_on'] + $totals['insert'];
        if ($changes === 0) {
            $this->line('Nothing to do. Nothing was written.');

            return self::SUCCESS;
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply (with --tenant=...) to write them; a before-image is saved first.');

            return self::SUCCESS;
        }

        // ---- apply: before-image, then ONE transaction
        $updates = [];
        $inserts = [];
        foreach ($plan as $profiles) {
            foreach ($profiles as $p) {
                foreach ($p['updates'] as $u) {
                    $updates[] = $u;
                }
                foreach ($p['inserts'] as $i) {
                    $inserts[] = $i;
                }
            }
        }
        $ids = array_map(fn ($u) => $u['id'], $updates);
        $stamp = now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $beforePath = $this->folder() . "/align-sidebar-rights-{$stamp}-before.json";
        $before = [
            'format' => self::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'), 'tenants' => array_keys($plan),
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
                    // Re-read inside the transaction: only a row still in the state the plan saw is changed.
                    $done['updated'] += $db->table('tblgroupwise_rights_g2g')->where('id', $u['id'])->where('can_view', $u['from'])->update(['can_view' => $u['to']]);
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

        $summaryPath = $this->folder() . "/align-sidebar-rights-{$stamp}-summary.json";
        $this->save($summaryPath, [
            'format' => self::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'), 'tenants' => array_keys($plan),
            'rows_updated' => $done['updated'], 'rows_inserted' => $done['inserted'], 'updated_ids' => $ids,
            'undo' => "php artisan capability:align-sidebar-rights --rollback={$beforePath} --apply" . ($explicit ? " --connection={$explicit}" : ''),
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

    /** @return array<string,array{id:int,name:string}>|string access link => menu id + name, or a refusal */
    private function menus($db): array|string
    {
        $out = [];
        foreach (array_merge(self::EMPLOYEE_HIDE, self::MANAGER_ADD, self::HR_EXECUTIVE_FOLLOWS) as $link => $name) {
            if (isset($out[$link])) {
                continue;
            }
            $rows = $db->table('tblmenumaster_g2g')->where('access_link', $link)->whereNull('deleted_at')->orderBy('id')->get(['id']);
            if ($rows->count() !== 1) {
                return ($rows->isEmpty() ? "There is no menu row with the address {$link}" : "More than one menu row has the address {$link}") . ' on this connection. Nothing was done.';
            }
            $out[$link] = ['id' => (int) $rows->first()->id, 'name' => $name];
        }

        return $out;
    }

    /**
     * @param  list<int>  $tenants
     * @param  array<string,array{id:int,name:string}>  $menus
     * @return array{0: array<int,list<array>>, 1: array<string,int>}
     */
    private function plan($db, array $tenants, array $menus): array
    {
        $parent = $db->table('tblmenumaster_g2g')->whereNull('deleted_at')->pluck('parent_id', 'id')->map(fn ($v) => (int) $v)->all();
        $menuNames = $db->table('tblmenumaster_g2g')->whereNull('deleted_at')->pluck('menu_name', 'id')->all();
        $chain = function (int $id) use ($parent): array {   // ancestors, nearest first
            $out = [];
            for ($cur = $parent[$id] ?? 0; $cur > 0 && count($out) < 8; $cur = $parent[$cur] ?? 0) {
                $out[] = $cur;
            }

            return $out;
        };
        $plan = [];
        $totals = ['profiles' => 0, 'hide' => 0, 'turn_on' => 0, 'insert' => 0, 'already' => 0, 'override' => 0, 'hr_missing' => 0, 'blocked' => 0];

        foreach ($tenants as $tenant) {
            $profiles = $db->table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'role_key']);
            $roles = [];
            foreach ($profiles as $profile) {
                $roles[(int) $profile->id] = RoleKey::fromProfile($profile);   // through RoleKey: role_key, or the exact legacy name where it is NULL
            }
            $hrManagers = array_keys(array_filter($roles, fn ($r) => $r === 'hr_manager'));

            foreach ($profiles as $profile) {
                $role = $roles[(int) $profile->id];
                if (! in_array($role, ['employee', 'reporting_manager', 'department_head', 'hr_executive'], true)) {
                    continue;   // unresolved, or a role this command does not touch
                }
                $totals['profiles']++;
                $entry = [
                    'profile_id' => (int) $profile->id, 'name' => (string) $profile->name, 'role' => $role, 'lines' => [], 'updates' => [], 'inserts' => [],
                    'active_users' => (int) $db->table('tbluser')->where('user_profile_id', $profile->id)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->count(),
                ];
                $stamp = $db->table('tblgroupwise_rights_g2g')->where('profile_id', $profile->id)->orderBy('id')->value('sub_institute_id');
                $stamp = $stamp === null || $stamp === '' ? (string) $tenant : (string) $stamp;

                if ($role === 'employee') {
                    foreach (self::EMPLOYEE_HIDE as $link => $name) {
                        $this->hide($db, $entry, $totals, (int) $profile->id, $menus[$link]['id'], $name);
                    }
                } else {
                    $screens = $role === 'hr_executive' ? self::HR_EXECUTIVE_FOLLOWS : self::MANAGER_ADD;
                    foreach ($screens as $link => $name) {
                        $menuId = $menus[$link]['id'];
                        if ($role === 'hr_executive') {
                            $hrHas = false;
                            foreach ($hrManagers as $hid) {
                                $hrHas = $hrHas || $db->table('tblgroupwise_rights_g2g')->where('profile_id', $hid)->where('menu_id', $menuId)->where('can_view', 1)->exists();
                            }
                            if (! $hrHas) {
                                $totals['hr_missing']++;
                                $entry['lines'][] = sprintf('%-28s (%d) the HR Manager cannot view it here: not touched', $name, $menuId);

                                continue;
                            }
                        }
                        $this->grant($db, $entry, $totals, (int) $profile->id, $menuId, $name, $stamp);
                    }
                    $this->ancestors($db, $entry, $totals, (int) $profile->id, array_map(fn ($l) => $menus[$l]['id'], array_keys($screens)), $chain, $menuNames, $stamp);
                }
                $plan[$tenant][] = $entry;
            }
        }

        return [$plan, $totals];
    }

    /**
     * Gives view on the parent menu rows a granted screen needs - only when that reveals nothing else. Every viewable row this profile holds under a parent that is not one of this command's own screens would
     * appear the moment the parent is viewable, so such a parent is left alone and the rows it would have exposed are listed.
     *
     * @param  list<int>  $leafIds  the menu ids of this group's screens
     */
    private function ancestors($db, array &$entry, array &$totals, int $profileId, array $leafIds, callable $chain, array $menuNames, string $stamp): void
    {
        $willView = $db->table('tblgroupwise_rights_g2g')->where('profile_id', $profileId)->where('can_view', 1)->pluck('menu_id')->map(fn ($v) => (int) $v)->all();
        foreach ($entry['updates'] as $u) {
            if ($u['to'] === 1) {
                $willView[] = $u['menu_id'];
            }
        }
        foreach ($entry['inserts'] as $i) {
            $willView[] = $i['menu_id'];
        }
        $willView = array_values(array_unique($willView));

        $needed = [];
        foreach ($leafIds as $leaf) {
            if (! in_array($leaf, $willView, true)) {
                continue;
            }
            foreach ($chain($leaf) as $a) {
                if (! in_array($a, $willView, true)) {
                    $needed[$a] = true;
                }
            }
        }
        foreach (array_keys($needed) as $a) {
            $reveals = array_values(array_filter($willView, fn ($m) => ! in_array($m, $leafIds, true) && in_array($a, $chain($m), true)));
            $name = ($menuNames[$a] ?? 'menu') . ' (parent)';
            if ($reveals !== []) {
                $totals['blocked']++;
                $entry['lines'][] = sprintf('%-28s (%d) NOT granted: it would also reveal %s', $name, $a, implode(', ', array_map(fn ($m) => ($menuNames[$m] ?? 'menu') . " ({$m})", $reveals)));

                continue;
            }
            $this->grant($db, $entry, $totals, $profileId, $a, $name, $stamp);
        }
    }

    private function hide($db, array &$entry, array &$totals, int $profileId, int $menuId, string $name): void
    {
        $label = sprintf('%-28s (%d)', $name, $menuId);
        $rows = $db->table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', $profileId)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            $totals['already']++;
            $entry['lines'][] = "{$label} no rights row: already not visible";

            return;
        }
        foreach ($rows as $row) {
            if ((int) $row->can_view !== 1) {
                $totals['already']++;
                $entry['lines'][] = "{$label} row {$row->id} {$this->letters($row)}: view is already off";
            } elseif (($row->right_view ?? null) === 'allow') {
                $totals['override']++;
                $entry['lines'][] = "{$label} row {$row->id} {$this->letters($row)}: an individual allow stays and still lets them in: not touched";
            } else {
                $totals['hide']++;
                $entry['updates'][] = ['id' => (int) $row->id, 'from' => 1, 'to' => 0, 'menu_id' => $menuId];
                $entry['lines'][] = "{$label} row {$row->id} {$this->letters($row)} -> view off";
            }
        }
    }

    private function grant($db, array &$entry, array &$totals, int $profileId, int $menuId, string $name, string $stamp): void
    {
        $label = sprintf('%-28s (%d)', $name, $menuId);
        $rows = $db->table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', $profileId)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            $totals['insert']++;
            $entry['inserts'][] = ['profile_id' => $profileId, 'menu_id' => $menuId, 'stamp' => $stamp];
            $entry['lines'][] = "{$label} no rights row -> NEW view-only row (organisation stamp '{$stamp}')";

            return;
        }
        foreach ($rows as $row) {
            if ((int) $row->can_view === 1) {
                $totals['already']++;
                $entry['lines'][] = "{$label} row {$row->id} {$this->letters($row)}: already visible";
            } elseif (($row->right_view ?? null) === 'deny') {
                $totals['override']++;
                $entry['lines'][] = "{$label} row {$row->id} {$this->letters($row)}: an individual deny stays and still wins: not touched";
            } else {
                $totals['turn_on']++;
                $entry['updates'][] = ['id' => (int) $row->id, 'from' => 0, 'to' => 1, 'menu_id' => $menuId];
                $entry['lines'][] = "{$label} row {$row->id} {$this->letters($row)} -> view on";
            }
        }
    }

    private function letters(object $row): string
    {
        return ((int) $row->can_view === 1 ? 'v' : '-') . ((int) $row->can_add === 1 ? 'a' : '-') . ((int) $row->can_edit === 1 ? 'e' : '-') . ((int) $row->can_delete === 1 ? 'd' : '-');
    }

    private function rollback($db, string $path, bool $apply): int
    {
        $image = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT || ($image['kind'] ?? null) !== 'before-image' || ! is_array($image['rows'] ?? null) || ! is_array($image['inserts'] ?? null)) {
            $this->error("{$path} is not a before-image written by this command. Nothing was done.");

            return self::INVALID;
        }
        $this->line('capability:align-sidebar-rights ROLLBACK - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - ' . count($image['rows']) . ' row(s) to restore and ' . count($image['inserts']) . ' inserted row(s) to remove, from the image taken ' . ($image['taken_at'] ?? '?'));
        foreach ($image['rows'] as $r) {
            $now = $db->table('tblgroupwise_rights_g2g')->where('id', $r['id'])->first();
            $this->line(sprintf('  row %d: %s -> %s', $r['id'], $now ? $this->letters($now) : '(row gone)', $this->letters((object) $r)));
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

        return rtrim(is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/sidebar-rights'), '/\\');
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
