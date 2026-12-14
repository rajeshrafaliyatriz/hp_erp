<?php

namespace App\Console\Commands;

use App\Services\Lms\LmsSidebar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One module for capability: every capability screen under "Capability Intelligence", in the order a person works through them (14 Dec 2026, owner's instruction).
 *
 * Before this, the capability screens sat in three modules: the library, framework, explorer and audit screens under Capability Intelligence; Employee Profiles, Development and
 * Career Paths, Certifications, My Certifications, My Capability and Capability Progress under Talent Management; Competency Assessments, My Competency Assessment and the Capability
 * Gap Inbox under the LMS. All fifteen go under the Capability Intelligence root (level 2, one flat list), administrators' screens first, the "My ..." screens of a signed-in person last:
 *
 *   Dashboard, Capability Library, Competency Library, Competency Framework, Capability Explorer, Employee Profiles, Competency Assessments, Capability Gap Inbox,
 *   Development & Career Paths, Capability Progress, Certifications, Audit & Activity Center, My Capability, My Competency Assessment, My Certifications
 *
 *   php artisan capability:group-sidebar                                 DRY RUN (the default): the tree it would make, every profile whose sidebar changes, and what each would need; only SELECT is sent
 *   php artisan capability:group-sidebar --connection=live --apply       saves a before-image (storage/app/capability-sidebar/), then changes the rows in ONE transaction and checks, inside it, that no profile lost a screen
 *   php artisan capability:group-sidebar --rollback=<file>               puts the menu rows back and removes the rights rows this run added
 *
 * WHAT NEVER CHANGES: an `access_link` (so every URL, every screen, and every right and gate that is keyed by link keeps working), a menu row's `status` (a status 0 row loses its rights on the
 * next Role & Permissions save, memory g2g-menu-hide-wipes-rights), and any row this file does not list (the hidden Platform Services row, the legacy rows). Only parent_id, level and
 * sort_order move. Rows are found by `access_link`, never by id.
 *
 * THE RIGHTS, because a screen shows only when EVERY ancestor is viewable (tblmenumasterG2gController::displaySidebarMenu, replayed by LmsSidebar::visible): a profile that could view a moved screen
 * under Talent Management or the LMS but holds no view on the Capability Intelligence root would lose it, so that one right is added (view only; a new row carries the profile's own organisation
 * text, never used to find or scope anything: memory g2g-rights-table-traps). It is added ONLY WHEN IT REVEALS NOTHING ELSE the profile could not see before, and never over an individual DENY.
 * A profile that cannot be given the right without that is BLOCKED, listed by name. Where the only obstacle is a screen the profile already holds a view right on but could not see (its
 * ancestor was never granted), --accept-reveals gives the right anyway: the rights table says it was meant to see it. An individual DENY always blocks. --apply refuses while any profile is
 * blocked, until --accept-blocked says the loss is wanted. Every profile of every organisation is
 * measured in the same run, because a menu row is shared by all of them. Rights rows are never deleted by --apply.
 *
 * Without --connection the command runs only on the dev host (or the sqlite test database); any other host, DB3 included, must be named, as product-master:isolate-tenants does.
 * Exit code: 0 done or nothing to do, 1 the change or the restore could not be completed, 2 the command could not run.
 */
class CapabilityGroupSidebarCommand extends Command
{
    public const ROOT = '/module/capability-intelligence';

    public const FORMAT = 'capability-sidebar-group-before-image/1';

    /** The rows that go under the root, in display order (sort_order 1..n). The first six and the audit screen are already there. */
    public const ORDER = [
        '/module/capability-intelligence/dashboard',
        '/module/capability-intelligence/capability-library',
        '/module/capability-intelligence/competency-library',
        '/module/capability-intelligence/competency-framework',
        '/module/capability-intelligence/capability-explorer',
        '/module/talent-management/employee-profiles',
        '/module/lms/assessments',
        '/module/lms/training-and-records/capability-gap-inbox',
        '/module/talent-management/development-and-career-paths',
        '/module/talent-management/capability-progress',
        '/module/talent-management/certifications',
        '/module/capability-intelligence/audit',
        '/module/talent-management/my-capability',
        '/module/lms/learning/my-assessment',
        '/module/talent-management/my-certifications',
    ];

    protected $signature = 'capability:group-sidebar
        {--apply : Change the menu rows and add the root right (default: show what would change)}
        {--rollback= : A before-image file written by an --apply run: put the menu rows back and remove the rights it added}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--accept-reveals : Give the root right even where it also shows a screen the profile holds a view right on but could not see before (an unfilled ancestor)}
        {--accept-blocked : Apply even though some profile cannot keep a screen it has today (it is listed in the before-image)}';

    protected $description = 'Dry run by default: put every capability screen under Capability Intelligence in working order. --apply saves a before-image first; --rollback puts it back.';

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
     *   root_id: ?int, rows: array<int,array<string,mixed>>, after: array<int,array<string,mixed>>, moved: list<int>,
     *   menu: list<array{id:int, old: array<string,mixed>, set: array<string,mixed>}>,
     *   inserts: list<array<string,mixed>>, updates: list<array<string,mixed>>, blocked: list<array<string,mixed>>,
     *   profiles: int, lines: list<string>, problems: list<string>, before_leaves: array<int,list<int>>
     * }
     */
    private function plan($db): array
    {
        $rows = LmsSidebar::rows($db);
        $out = ['root_id' => null, 'rows' => $rows, 'after' => $rows, 'moved' => [], 'menu' => [], 'inserts' => [], 'updates' => [], 'blocked' => [], 'profiles' => 0, 'lines' => [], 'problems' => [], 'before_leaves' => []];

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

        foreach (self::ORDER as $i => $link) {
            $id = $byLink[$link] ?? null;
            if ($id === null) {
                $out['problems'][] = "The row {$link} was not found: that screen is skipped.";

                continue;
            }
            $want = ['parent_id' => $rootId, 'level' => $rootLevel + 1, 'sort_order' => $i + 1];
            $set = [];
            foreach ($want as $column => $value) {
                if ((string) ($rows[$id][$column] ?? '') !== (string) $value) {
                    $set[$column] = $value;
                }
            }
            $out['moved'][] = $id;
            if ($set !== []) {
                $out['menu'][] = ['id' => $id, 'old' => array_intersect_key($rows[$id], $set), 'set' => $set];
                $out['after'][$id] = array_merge($rows[$id], $set);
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

            // Which ancestor does the profile now miss? Whatever the moved screens now hang under that it does not yet hold.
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
            foreach ($grants as $m => $g) {
                if ($g['state'] === 'update') {
                    foreach ($g['ids'] as $rid) {
                        $out['updates'][] = ['id' => $rid, 'profile' => $pid, 'menu' => $m];
                    }
                } elseif ($g['state'] === 'insert') {
                    $out['inserts'][] = ['profile' => $pid, 'menu' => $m, 'stamp' => $stamp];
                }
            }
            $out['lines'][] = sprintf(
                '%s: %s the right to view %s (keeps %s)%s',
                $label,
                $grants !== [] && ($grants[array_key_first($grants)]['state'] ?? '') === 'update' ? 'switch on' : 'add',
                LmsSidebar::names($out['after'], array_keys($grants)),
                LmsSidebar::names($out['after'], array_keys($lost)),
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

        foreach ($plan['menu'] as $m) {
            $this->line(sprintf('  menu row %d "%s": %s', $m['id'], (string) ($plan['rows'][$m['id']]['menu_name'] ?? ''), json_encode($m['set'], JSON_UNESCAPED_UNICODE)));
        }
        $this->line('  The module after this run:');
        $kids = array_filter($plan['after'], fn ($r) => (int) ($r['parent_id'] ?? 0) === $plan['root_id'] && (int) ($r['status'] ?? 0) === 1);
        usort($kids, fn ($a, $b) => [(int) $a['sort_order'], (int) $a['id']] <=> [(int) $b['sort_order'], (int) $b['id']]);
        foreach ($kids as $k) {
            $this->line(sprintf('    %2d  %s  [%s]', (int) $k['sort_order'], (string) $k['menu_name'], (string) $k['access_link']));
        }
        foreach ($plan['lines'] as $l) {
            $this->line('  ' . $l);
        }
        foreach ($plan['blocked'] as $b) {
            $this->line('  BLOCKED ' . $b['label'] . ': ' . $b['why']);
        }

        $this->line(sprintf(
            '%d profile(s) measured. %d menu row(s) would move, %d right(s) would be added, %d right(s) switched on, %d profile(s) BLOCKED.',
            $plan['profiles'], count($plan['menu']), count($plan['inserts']), count($plan['updates']), count($plan['blocked'])
        ));
        if ($plan['menu'] === [] && $plan['inserts'] === [] && $plan['updates'] === []) {
            $this->line('Nothing to do: the capability screens are already under Capability Intelligence.');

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
            'menu' => $plan['menu'],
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
            $db->transaction(function () use ($db, $plan, $accepted, &$added): void {
                foreach ($plan['menu'] as $m) {
                    $db->table('tblmenumaster_g2g')->where('id', $m['id'])->update($m['set']);
                }
                foreach ($plan['updates'] as $u) {
                    // only a row still in the state the plan saw is changed
                    $db->table('tblgroupwise_rights_g2g')->where('id', $u['id'])->where('can_view', 0)->update(['can_view' => 1]);
                }
                foreach ($plan['inserts'] as $i) {
                    if ($db->table('tblgroupwise_rights_g2g')->where('profile_id', $i['profile'])->where('menu_id', $i['menu'])->exists()) {
                        continue;
                    }
                    $added[] = (int) $db->table('tblgroupwise_rights_g2g')->insertGetId([
                        'menu_id' => $i['menu'], 'profile_id' => $i['profile'], 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0,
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
        if (! $this->save($path, $image)) {
            $this->line("WARNING: the changes are made but the added rights' ids could not be written to {$path}: ids " . implode(',', $added));
        }
        $again = $this->plan($db);
        $left = count($again['menu']) + count($again['inserts']) + count($again['updates']);
        $this->line($left === 0
            ? sprintf('DONE: %d menu row(s) moved, %d right(s) added, %d switched on; no profile lost a screen. Running it again changes nothing.', count($plan['menu']), count($added), count($plan['updates']))
            : "INCOMPLETE: a second look still finds {$left} change(s) to make. See the before-image {$path}.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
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
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT || ! is_array($image['menu'] ?? null)) {
            $this->error("{$path} is not a before-image written by this command.");

            return self::INVALID;
        }
        $added = array_map('intval', (array) ($image['rights_added'] ?? []));
        try {
            $db->transaction(function () use ($db, $image, $added): void {
                foreach ($image['menu'] as $m) {
                    $db->table('tblmenumaster_g2g')->where('id', (int) $m['id'])->update((array) $m['old']);
                }
                foreach ((array) ($image['rights_updated'] ?? []) as $r) {
                    $db->table('tblgroupwise_rights_g2g')->where('id', (int) $r['id'])->update(['can_view' => (int) ($r['old']['can_view'] ?? 0)]);
                }
                if ($added !== []) {
                    $db->table('tblgroupwise_rights_g2g')->whereIn('id', $added)->delete();
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was restored)');

            return self::FAILURE;
        }
        $this->line(sprintf('UNDONE: %d menu row(s) put back, %d added right(s) removed, %d right(s) put back.', count($image['menu']), count($added), count((array) ($image['rights_updated'] ?? []))));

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
