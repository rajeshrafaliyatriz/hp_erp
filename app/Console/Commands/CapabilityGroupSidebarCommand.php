<?php

namespace App\Console\Commands;

use App\Services\Lms\LmsSidebar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One module for capability, in folders a person can read (14 Dec 2026, owner's instruction, twice: first "one module", then "properly categorise").
 *
 * The capability screens used to sit in three modules, and the first version of this command put all fifteen in one flat list. Flat was not enough: administrators' screens and a signed-in
 * person's own "My ..." screens were mixed, and the three rows that still carried an icon were drawn pushed to the right (the sidebar draws an icon only at the first level, so it looked like a
 * third level). The final shape is the Capability Intelligence root with one direct screen, four folders and one more direct screen, every name in plain words:
 *
 *   Capability Intelligence
 *     Dashboard
 *     Capability Model           Roles, Tasks & Skills | Competencies | Frameworks & Requirements | Role Explorer          (define what good looks like; HR/admin edit, everyone reads)
 *     Assess & Review            Competency Assessments | Employee Profiles | Capability Progress                         (find out where people stand)
 *     Gaps & Development         Gap Inbox | Development & Career Paths | Certifications                                  (close the gaps)
 *     Approvals & Audit Trail
 *     My Growth                  My Capability | My Competency Assessment | My Certifications                              (every employee's own screens)
 *
 *   php artisan capability:group-sidebar                                 DRY RUN (the default): the tree it would make, every profile whose sidebar changes, and what each would need; only SELECT is sent
 *   php artisan capability:group-sidebar --connection=live --apply       saves a before-image (storage/app/capability-sidebar/), then changes the rows in ONE transaction and checks, inside it, that no profile lost a screen
 *   php artisan capability:group-sidebar --rollback=<file>               puts the menu rows back, removes the folder rows and the rights rows this run added
 *
 * It reaches the same final shape from any earlier state (the original three modules, the flat list of the first version, or already finished) and a second run changes nothing.
 *
 * WHAT NEVER CHANGES: an `access_link` of a screen (so every URL, every gate and every right keyed by link keeps working: a folder's address is new and leads nowhere, a folder only opens and closes),
 * a menu row's `status` (a status 0 row loses its rights on the next Role & Permissions save, memory g2g-menu-hide-wipes-rights), and any row this file does not list (the hidden Platform Services row,
 * the legacy rows). What moves: parent_id, level, sort_order; what is renamed: only the six names in RENAME; what is cleared: an icon on a listed row (it was only ever drawn as misplaced padding).
 * Rows are found by `access_link`, never by id. A folder is created only when no row has its address; its id is whatever the database gives, and nothing depends on it.
 *
 * THE RIGHTS, because a screen shows only when EVERY ancestor is viewable (tblmenumasterG2gController::displaySidebarMenu, replayed by LmsSidebar::visible): a profile that could view a screen before must
 * still see it, so it gets the view-only right on the Capability Intelligence root and on each new folder that holds a screen it can view (a new row carries the profile's own organisation text, never used
 * to find or scope anything: memory g2g-rights-table-traps). A right is added ONLY WHEN IT REVEALS NOTHING ELSE the profile could not see before, and never over an individual DENY. A profile that cannot be given
 * the right without that is BLOCKED, listed by name. Where the only obstacle is a screen the profile already holds a view right on but could not see (its ancestor was never granted), --accept-reveals gives the
 * right anyway: the rights table says it was meant to see it. An individual DENY always blocks. --apply refuses while any profile is blocked, until --accept-blocked says the loss is wanted. Every profile of
 * every organisation is measured in the same run, because a menu row is shared by all of them. Rights rows are never deleted by --apply.
 *
 * Without --connection the command runs only on the dev host (or the sqlite test database); any other host, DB3 included, must be named, as product-master:isolate-tenants does.
 * Exit code: 0 done or nothing to do, 1 the change or the restore could not be completed, 2 the command could not run.
 */
class CapabilityGroupSidebarCommand extends Command
{
    public const ROOT = '/module/capability-intelligence';

    public const FORMAT = 'capability-sidebar-group-before-image/2';

    /** Screens that stay directly under the root: address => sort_order under the root. */
    public const ROOT_SCREENS = [
        '/module/capability-intelligence/dashboard' => 1,
        '/module/capability-intelligence/audit' => 5,
    ];

    /**
     * The folders, in order: address, name, sort_order under the root, and the screens inside in display order. The folder addresses are new rows and lead nowhere.
     *
     * @var list<array{link:string, name:string, sort:int, screens:list<string>}>
     */
    public const FOLDERS = [
        [
            'link' => '/module/capability-intelligence/capability-model', 'name' => 'Capability Model', 'sort' => 2,
            'screens' => [
                '/module/capability-intelligence/capability-library',
                '/module/capability-intelligence/competency-library',
                '/module/capability-intelligence/competency-framework',
                '/module/capability-intelligence/capability-explorer',
            ],
        ],
        [
            'link' => '/module/capability-intelligence/assess-and-review', 'name' => 'Assess & Review', 'sort' => 3,
            'screens' => [
                '/module/lms/assessments',
                '/module/talent-management/employee-profiles',
                '/module/talent-management/capability-progress',
            ],
        ],
        [
            'link' => '/module/capability-intelligence/gaps-and-development', 'name' => 'Gaps & Development', 'sort' => 4,
            'screens' => [
                '/module/lms/training-and-records/capability-gap-inbox',
                '/module/talent-management/development-and-career-paths',
                '/module/talent-management/certifications',
            ],
        ],
        [
            'link' => '/module/capability-intelligence/my-growth', 'name' => 'My Growth', 'sort' => 6,
            'screens' => [
                '/module/talent-management/my-capability',
                '/module/lms/learning/my-assessment',
                '/module/talent-management/my-certifications',
            ],
        ],
    ];

    /** Names in plain words, where the old one was jargon or two screens shared one word: address => new name. */
    public const RENAME = [
        '/module/capability-intelligence/capability-library' => 'Roles, Tasks & Skills',
        '/module/capability-intelligence/competency-library' => 'Competencies',
        '/module/capability-intelligence/competency-framework' => 'Frameworks & Requirements',
        '/module/capability-intelligence/capability-explorer' => 'Role Explorer',
        '/module/capability-intelligence/audit' => 'Approvals & Audit Trail',
        '/module/lms/training-and-records/capability-gap-inbox' => 'Gap Inbox',
    ];

    protected $signature = 'capability:group-sidebar
        {--apply : Change the menu rows and add the folders and rights (default: show what would change)}
        {--rollback= : A before-image file written by an --apply run: put the menu rows back, remove the folders and rights it added}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--accept-reveals : Give the right even where it also shows a screen the profile holds a view right on but could not see before (an unfilled ancestor)}
        {--accept-blocked : Apply even though some profile cannot keep a screen it has today (it is listed in the before-image)}';

    protected $description = 'Dry run by default: put every capability screen under Capability Intelligence, in folders, in plain words. --apply saves a before-image first; --rollback puts it back.';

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
        $rollback = $this->option('rollback');
        $rollback = is_string($rollback) && $rollback !== '' ? $rollback : null;
        if ($apply && $rollback !== null) {
            $this->error('--apply and --rollback are two different runs: do one, check, then the other.');

            return self::INVALID;
        }
        $db = DB::connection($explicit);
        $schema = Schema::connection($explicit);
        foreach (['tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'tbluserprofilemaster'] as $table) {
            if (! $schema->hasTable($table)) {
                $this->error("This connection has no {$table}. Nothing was done.");

                return self::INVALID;
            }
        }

        $this->line('capability:group-sidebar - ' . ($rollback !== null ? 'ROLLBACK of ' . $rollback : ($apply ? 'APPLY' : 'DRY RUN (nothing is written)')) . ' on connection ' . ($explicit ?? config('database.default')));

        return $rollback !== null ? $this->undo($db, $rollback) : $this->group($db, $apply);
    }

    // ------------------------------------------------------------------ the plan

    /**
     * @return array{
     *   root_id: ?int, rows: array<int,array<string,mixed>>, after: array<int,array<string,mixed>>,
     *   folders: array<int,array<string,mixed>>, menu: list<array{id:int, old: array<string,mixed>, set: array<string,mixed>}>,
     *   inserts: list<array<string,mixed>>, updates: list<array<string,mixed>>, blocked: list<array<string,mixed>>,
     *   profiles: int, lines: list<string>, problems: list<string>, before_leaves: array<int,list<int>>
     * }
     */
    private function plan($db): array
    {
        $rows = LmsSidebar::rows($db);
        $out = ['root_id' => null, 'rows' => $rows, 'after' => $rows, 'folders' => [], 'menu' => [], 'inserts' => [], 'updates' => [], 'blocked' => [], 'profiles' => 0, 'lines' => [], 'problems' => [], 'before_leaves' => []];

        $byLink = [];
        foreach ($rows as $id => $row) {
            $link = (string) ($row['access_link'] ?? '');
            if ($link !== '' && ! isset($byLink[$link])) {
                $byLink[$link] = (int) $id;
            }
        }
        $rootId = $byLink[self::ROOT] ?? null;
        if ($rootId === null) {
            $out['problems'][] = 'No menu row has the address ' . self::ROOT . '.';

            return $out;
        }
        $out['root_id'] = $rootId;
        $rootLevel = (int) ($rows[$rootId]['level'] ?? 1);

        /** Records what one existing row must become; writes nothing. */
        $change = function (int $id, array $want) use (&$out, $rows): void {
            $set = [];
            foreach ($want as $column => $value) {
                $now = $rows[$id][$column] ?? null;
                if ($column === 'icon' && ($now === null || $now === '') && ($value === null || $value === '')) {
                    continue;
                }
                if ((string) $now !== (string) $value) {
                    $set[$column] = $value;
                }
            }
            if ($set !== []) {
                $out['menu'][] = ['id' => $id, 'old' => array_intersect_key($rows[$id], $set), 'set' => $set];
                $out['after'][$id] = array_merge($rows[$id], $set);
            }
        };

        // ---- the screens that stay directly under the root
        foreach (self::ROOT_SCREENS as $link => $sort) {
            $id = $byLink[$link] ?? null;
            if ($id === null) {
                $out['problems'][] = "The row {$link} was not found: that screen is skipped.";

                continue;
            }
            $change($id, ['parent_id' => $rootId, 'level' => $rootLevel + 1, 'sort_order' => $sort, 'menu_name' => self::RENAME[$link] ?? $rows[$id]['menu_name'], 'icon' => null]);
        }

        // ---- the folders: an existing row with the address is kept, otherwise a new one is planned under a temporary negative id
        $folderId = [];
        $n = 0;
        foreach (self::FOLDERS as $folder) {
            $existing = $byLink[$folder['link']] ?? null;
            if ($existing !== null) {
                $folderId[$folder['link']] = $existing;
                $change($existing, ['menu_name' => $folder['name'], 'parent_id' => $rootId, 'level' => $rootLevel + 1, 'sort_order' => $folder['sort']]);

                continue;
            }
            $tmp = --$n;
            $values = [
                'menu_name' => $folder['name'], 'parent_id' => $rootId, 'level' => $rootLevel + 1, 'page_type' => null, 'access_link' => $folder['link'], 'icon' => '',
                'status' => 1, 'sort_order' => $folder['sort'], 'sub_institute_id' => null, 'menu_type' => null,
            ];
            $folderId[$folder['link']] = $tmp;
            $out['folders'][$tmp] = $values;
            $out['after'][$tmp] = $values + ['id' => $tmp];
        }

        // ---- the screens inside each folder
        foreach (self::FOLDERS as $folder) {
            foreach ($folder['screens'] as $i => $link) {
                $id = $byLink[$link] ?? null;
                if ($id === null) {
                    $out['problems'][] = "The row {$link} was not found: that screen is skipped.";

                    continue;
                }
                $change($id, [
                    'parent_id' => $folderId[$folder['link']], 'level' => $rootLevel + 2, 'sort_order' => $i + 1,
                    'menu_name' => self::RENAME[$link] ?? $rows[$id]['menu_name'], 'icon' => null,
                ]);
            }
        }

        // ---- every profile, measured with the sidebar's own rule, before and after
        $rightsRows = [];
        foreach ($db->table('tblgroupwise_rights_g2g')->orderBy('id')->get() as $r) {
            $rightsRows[(int) $r->profile_id][(int) $r->menu_id][] = (array) $r;
        }
        $profiles = $db->table('tbluserprofilemaster')->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'sub_institute_id']);
        foreach ($profiles as $profile) {
            $pid = (int) $profile->id;
            $menus = $rightsRows[$pid] ?? [];
            if ($menus === []) {
                continue;
            }
            $tenant = (int) $profile->sub_institute_id;
            $held = LmsSidebar::held(array_merge([], ...array_values($menus)), $tenant);
            $before = $this->leaves($rows, $held, $tenant);
            $out['profiles']++;
            $out['before_leaves'][$pid] = array_keys($before);

            $lost = array_diff_key($before, $this->leaves($out['after'], $held, $tenant));
            if ($lost === []) {
                continue;
            }

            // Which ancestors does the profile now miss? The root, and the folders, that its screens now hang under and that it does not yet hold.
            $needed = [];
            foreach (array_keys($lost) as $leaf) {
                foreach (LmsSidebar::ancestors($out['after'], (int) $leaf) as $ancestor) {
                    if (empty($held[$ancestor])) {
                        $needed[$ancestor] = true;
                    }
                }
            }
            $label = sprintf('profile %d "%s" (organisation %d)', $pid, (string) $profile->name, $tenant);
            $grants = [];
            $denied = [];
            foreach (array_keys($needed) as $m) {
                $g = LmsSidebar::viewGrant($menus[$m] ?? [], $tenant);
                $g['state'] === 'override' ? $denied[] = $m : $grants[$m] = $g;
            }
            $held2 = $held;
            foreach (array_keys($grants) as $m) {
                $held2[$m] = true;
            }
            $after2 = $this->leaves($out['after'], $held2, $tenant);
            $stillLost = array_diff_key($before, $after2);
            $reveals = array_values(array_diff(array_keys($after2), array_keys($before)));

            if ($denied !== []) {
                $out['blocked'][] = ['profile' => $pid, 'why' => 'an individual deny on ' . LmsSidebar::names($out['after'], $denied) . ' stays and still wins; it would lose ' . LmsSidebar::names($out['after'], array_keys($lost)), 'label' => $label];

                continue;
            }
            $acceptReveals = (bool) $this->option('accept-reveals');
            if ($reveals !== [] && ! $acceptReveals) {
                $out['blocked'][] = ['profile' => $pid, 'why' => 'the right on ' . LmsSidebar::names($out['after'], array_keys($grants)) . ' would also reveal ' . LmsSidebar::names($out['after'], $reveals) . '; without it it would lose ' . LmsSidebar::names($out['after'], array_keys($lost)), 'label' => $label];

                continue;
            }
            if ($stillLost !== []) {
                $out['blocked'][] = ['profile' => $pid, 'why' => 'still loses ' . LmsSidebar::names($out['after'], array_keys($stillLost)) . ' even with the right', 'label' => $label];

                continue;
            }

            $stamp = $this->stamp($menus, $tenant);
            $kind = [];
            foreach ($grants as $m => $g) {
                if ($g['state'] === 'update') {
                    foreach ($g['ids'] as $rid) {
                        $out['updates'][] = ['id' => $rid, 'profile' => $pid, 'menu' => $m];
                    }
                    $kind['switch on'] = true;
                } elseif ($g['state'] === 'insert') {
                    $out['inserts'][] = ['profile' => $pid, 'menu' => $m, 'stamp' => $stamp];
                    $kind['add'] = true;
                }
            }
            $out['lines'][] = sprintf(
                '%s: %s the right to view %s (keeps %d screen(s))%s',
                $label,
                implode(' and ', array_keys($kind)),
                LmsSidebar::names($out['after'], array_keys($grants)),
                count($lost),
                $reveals !== [] ? '; ALSO SHOWS ' . LmsSidebar::names($out['after'], $reveals) . ', which it already holds a view right on' : ''
            );
        }

        return $out;
    }

    /**
     * Every screen (a visible row with no visible child) a profile's sidebar would show, over all the modules.
     *
     * @param  array<int,array<string,mixed>>  $menuRows
     * @param  array<int,bool>  $held
     * @return array<int,true>
     */
    private function leaves(array $menuRows, array $held, int $tenant): array
    {
        $leaves = [];
        foreach ($menuRows as $row) {
            if ((int) ($row['parent_id'] ?? 0) === 0) {
                $leaves += LmsSidebar::visible($menuRows, $held, $tenant, (int) $row['id'])['leaves'];
            }
        }

        return $leaves;
    }

    /** The organisation text the profile's first rights row carries, else the organisation id (a new row is stamped like the rows the Role & Permissions screen writes). */
    private function stamp(array $menus, int $tenant): string
    {
        $first = null;
        foreach ($menus as $rows) {
            foreach ($rows as $r) {
                if ($first === null || (int) $r['id'] < (int) $first['id']) {
                    $first = $r;
                }
            }
        }
        $text = $first['sub_institute_id'] ?? null;

        return $text !== null && $text !== '' ? (string) $text : (string) $tenant;
    }

    // ------------------------------------------------------------------ dry run and apply

    private function group($db, bool $apply): int
    {
        $plan = $this->plan($db);
        foreach ($plan['problems'] as $p) {
            $this->line('  NOTE: ' . $p);
        }
        if ($plan['root_id'] === null) {
            return $apply ? self::FAILURE : self::SUCCESS;
        }

        foreach ($plan['folders'] as $values) {
            $this->line(sprintf('  new folder "%s" [%s]', $values['menu_name'], $values['access_link']));
        }
        foreach ($plan['menu'] as $m) {
            $this->line(sprintf('  menu row %d "%s": %s', $m['id'], (string) ($plan['rows'][$m['id']]['menu_name'] ?? ''), json_encode($m['set'], JSON_UNESCAPED_UNICODE)));
        }
        $this->line('  The module after this run:');
        $this->printTree($plan['after'], $plan['root_id'], 1);
        // a folder that does not exist yet has a temporary negative id in the plan: say so in words
        $words = fn (string $line): string => preg_replace('/\(-\d+\)/', '(new folder)', $line);
        foreach ($plan['lines'] as $l) {
            $this->line('  ' . $words($l));
        }
        foreach ($plan['blocked'] as $b) {
            $this->line('  BLOCKED ' . $words($b['label'] . ': ' . $b['why']));
        }

        $this->line(sprintf(
            '%d profile(s) measured. %d folder(s) would be created, %d menu row(s) would change, %d right(s) would be added, %d right(s) switched on, %d profile(s) BLOCKED.',
            $plan['profiles'], count($plan['folders']), count($plan['menu']), count($plan['inserts']), count($plan['updates']), count($plan['blocked'])
        ));
        if ($plan['folders'] === [] && $plan['menu'] === [] && $plan['inserts'] === [] && $plan['updates'] === []) {
            $this->line('Nothing to do: the capability screens are already in their folders under Capability Intelligence.');

            return self::SUCCESS;
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply to do it (a before-image is saved first).');

            return self::SUCCESS;
        }
        if ($plan['blocked'] !== [] && ! $this->option('accept-blocked')) {
            $this->error('Refusing to apply: the profiles listed as BLOCKED would lose a screen they have today. Decide for them first, or run again with --accept-blocked.');

            return self::FAILURE;
        }

        $path = $this->folder() . '/capability-sidebar-' . now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.json';
        $image = [
            'format' => self::FORMAT, 'taken_at' => now()->toIso8601String(), 'connection' => $this->option('connection') ?: config('database.default'),
            'menu' => $plan['menu'], 'folders_added' => [], 'folders_planned' => array_values(array_map(fn ($f) => $f['access_link'], $plan['folders'])),
            'rights_updated' => array_map(fn (array $u) => ['id' => $u['id'], 'old' => (array) $db->table('tblgroupwise_rights_g2g')->where('id', $u['id'])->first()], $plan['updates']),
            'rights_added' => [], 'blocked' => $plan['blocked'], 'screens_before' => $plan['before_leaves'],
        ];
        if (! $this->save($path, $image)) {
            $this->error("The before-image could not be saved to {$path}, so nothing was changed.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$path} (undo with --rollback={$path})");

        $accepted = array_column($plan['blocked'], 'profile');
        try {
            $added = [];
            $createdFolders = [];
            $db->transaction(function () use ($db, $plan, $accepted, &$added, &$createdFolders): void {
                // 1. the folders; a temporary negative id in the plan becomes the id the database gives
                $real = [];
                foreach ($plan['folders'] as $tmp => $values) {
                    $real[$tmp] = (int) $db->table('tblmenumaster_g2g')->insertGetId($values + ['created_at' => now(), 'updated_at' => now()]);
                    $createdFolders[] = $real[$tmp];
                }
                $resolve = fn (int $id): int => $id < 0 ? $real[$id] : $id;
                // 2. the menu rows
                foreach ($plan['menu'] as $m) {
                    $set = $m['set'];
                    if (isset($set['parent_id'])) {
                        $set['parent_id'] = $resolve((int) $set['parent_id']);
                    }
                    $db->table('tblmenumaster_g2g')->where('id', $m['id'])->update($set);
                }
                // 3. the rights
                foreach ($plan['updates'] as $u) {
                    // only a row still in the state the plan saw is changed
                    $db->table('tblgroupwise_rights_g2g')->where('id', $u['id'])->where('can_view', 0)->update(['can_view' => 1]);
                }
                foreach ($plan['inserts'] as $i) {
                    $menuId = $resolve((int) $i['menu']);
                    if ($db->table('tblgroupwise_rights_g2g')->where('profile_id', $i['profile'])->where('menu_id', $menuId)->exists()) {
                        continue;
                    }
                    $added[] = (int) $db->table('tblgroupwise_rights_g2g')->insertGetId([
                        'menu_id' => $menuId, 'profile_id' => $i['profile'], 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0,
                        'sub_institute_id' => $i['stamp'], 'created_at' => now(),
                    ]);
                }
                // The check that matters, made on the rows as they now are and inside the transaction: no measured profile may have lost a screen (except one the owner accepted).
                $lost = $this->screensLost($db, $plan['before_leaves'], $accepted);
                if ($lost !== []) {
                    throw new \RuntimeException('after the change, ' . count($lost) . ' profile(s) would lose a screen: ' . implode('; ', array_slice($lost, 0, 5)));
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was changed)');

            return self::FAILURE;
        }
        $image['rights_added'] = $added;
        $image['folders_added'] = $createdFolders;
        if (! $this->save($path, $image)) {
            $this->line("WARNING: the changes are made but the new ids could not be written to {$path}: folders " . implode(',', $createdFolders) . '; rights ' . implode(',', $added));
        }
        $again = $this->plan($db);
        $left = count($again['folders']) + count($again['menu']) + count($again['inserts']) + count($again['updates']);
        $this->line($left === 0
            ? sprintf('DONE: %d folder(s) created, %d menu row(s) changed, %d right(s) added, %d switched on; no profile lost a screen. Running it again changes nothing.', count($createdFolders), count($plan['menu']), count($added), count($plan['updates']))
            : "INCOMPLETE: a second look still finds {$left} change(s) to make. See the before-image {$path}.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Prints the children of a row, indented by depth, in display order. */
    private function printTree(array $rows, int $parent, int $depth): void
    {
        $kids = array_filter($rows, fn ($r) => (int) ($r['parent_id'] ?? 0) === $parent && (int) ($r['status'] ?? 0) === 1);
        usort($kids, fn ($a, $b) => [(int) $a['sort_order'], (int) $a['id']] <=> [(int) $b['sort_order'], (int) $b['id']]);
        foreach ($kids as $k) {
            $this->line(sprintf('%s%2d  %s', str_repeat('  ', $depth + 1), (int) $k['sort_order'], (string) $k['menu_name']));
            $this->printTree($rows, (int) $k['id'], $depth + 1);
        }
    }

    /**
     * Profiles that, on the rows as they are now, no longer show a screen they showed before.
     *
     * @param  array<int,list<int>>  $before  profile id => screen ids it showed
     * @param  list<int>  $except  profiles whose loss was accepted
     * @return list<string>
     */
    private function screensLost($db, array $before, array $except): array
    {
        $rows = LmsSidebar::rows($db);
        $rightsRows = [];
        foreach ($db->table('tblgroupwise_rights_g2g')->whereIn('profile_id', array_keys($before))->orderBy('id')->get() as $r) {
            $rightsRows[(int) $r->profile_id][(int) $r->menu_id][] = (array) $r;
        }
        $tenants = $db->table('tbluserprofilemaster')->whereIn('id', array_keys($before))->pluck('sub_institute_id', 'id');
        $lost = [];
        foreach ($before as $pid => $screens) {
            if (in_array((int) $pid, $except, true)) {
                continue;
            }
            $tenant = (int) ($tenants[$pid] ?? 0);
            $held = LmsSidebar::held(array_merge([], ...array_values($rightsRows[$pid] ?? [])), $tenant);
            $missing = array_diff($screens, array_keys($this->leaves($rows, $held, $tenant)));
            if ($missing !== []) {
                $lost[] = sprintf('profile %d loses %s', $pid, LmsSidebar::names($rows, $missing));
            }
        }

        return $lost;
    }

    // ------------------------------------------------------------------ the way back

    private function undo($db, string $path): int
    {
        $image = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $formats = ['capability-sidebar-group-before-image/1', self::FORMAT];
        if (! is_array($image) || ! in_array($image['format'] ?? null, $formats, true) || ! is_array($image['menu'] ?? null)) {
            $this->error("{$path} is not a before-image written by this command.");

            return self::INVALID;
        }
        $added = array_map('intval', (array) ($image['rights_added'] ?? []));
        $folders = array_map('intval', (array) ($image['folders_added'] ?? []));
        try {
            $db->transaction(function () use ($db, $image, $added, $folders): void {
                foreach ($image['menu'] as $m) {
                    $db->table('tblmenumaster_g2g')->where('id', (int) $m['id'])->update((array) $m['old']);
                }
                foreach ((array) ($image['rights_updated'] ?? []) as $r) {
                    $db->table('tblgroupwise_rights_g2g')->where('id', (int) $r['id'])->update(['can_view' => (int) ($r['old']['can_view'] ?? 0)]);
                }
                if ($added !== []) {
                    $db->table('tblgroupwise_rights_g2g')->whereIn('id', $added)->delete();
                }
                // Only the folder rows this run created, and only if nothing hangs under them any more.
                foreach ($folders as $folderId) {
                    if (! $db->table('tblmenumaster_g2g')->where('parent_id', $folderId)->whereNull('deleted_at')->exists()) {
                        $db->table('tblgroupwise_rights_g2g')->where('menu_id', $folderId)->delete();
                        $db->table('tblmenumaster_g2g')->where('id', $folderId)->delete();
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was restored)');

            return self::FAILURE;
        }
        $this->line(sprintf('UNDONE: %d menu row(s) put back, %d added right(s) removed, %d folder(s) removed, %d right(s) put back.', count($image['menu']), count($added), count($folders), count((array) ($image['rights_updated'] ?? []))));

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ plumbing

    private function folder(): string
    {
        return rtrim(storage_path('app/capability-sidebar'), '/\\');
    }

    private function save(string $path, array $image): bool
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        return file_put_contents($path, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false;
    }
}
