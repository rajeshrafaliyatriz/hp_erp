<?php

/**
 * S5 / track B1 - `lms:restructure-sidebar`: regroup the LMS sidebar (Learn / Team Learning / Training Operations / Administration / Competency Assessments) WITHOUT changing who sees what.
 *
 * The fixture is the live menu (31 rows copied from Docs/lms-audit/_evidence/db-live.json) with profiles shaped like rights_by_profile_name plus the awkward ones (see tests/Support/BuildsLmsSidebarWorld.php).
 * The oracle for "who sees what" is the REAL displaySidebarMenu, so the command is measured against the sidebar and not against its own model of it.
 *
 * Runs on PHPUnit's in-memory SQLite; nothing here touches a real database.
 */

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLmsSidebarWorld;
use Tests\TestCase;

class LmsRestructureSidebarCommandTest extends TestCase
{
    use BuildsLmsSidebarWorld;

    private string $dir;

    private int $rightsBefore = 0;

    /** the three profiles the restructure cannot keep exactly as they are: see test_the_three_profiles_that_cannot_be_kept_are_listed_and_blocked_unless_accepted */
    private const DRIFT = ['dormant_leaf', 'deny_on_learn', 'would_gain'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSidebarWorld();
        $this->dir = sys_get_temp_dir() . '/lms-restructure-' . uniqid();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function run_(array $options = []): array
    {
        $code = Artisan::call('lms:restructure-sidebar', $options + ['--image-dir' => $this->dir]);

        return [$code, Artisan::output()];
    }

    private function snapshot(): string
    {
        return json_encode([
            DB::table('tblmenumaster_g2g')->orderBy('id')->get()->all(),
            DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->all(),
        ]);
    }

    private function menu(string $link): object
    {
        return DB::table('tblmenumaster_g2g')->where('access_link', $link)->first();
    }

    private function rightsRow(int $profile, int $menu)
    {
        return DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menu)->orderBy('id')->get();
    }

    // ------------------------------------------------------------------ the dry run

    public function test_a_dry_run_prints_the_tree_before_and_after_and_writes_nothing(): void
    {
        $before = $this->snapshot();

        [$code, $out] = $this->run_();

        $this->assertSame(0, $code, $out);
        $this->assertSame($before, $this->snapshot(), 'a dry run changes no row');
        $this->assertSame([], glob($this->dir . '/*') ?: [], 'and saves no image');
        foreach (['LMS sidebar BEFORE', 'LMS sidebar AFTER', 'Learning [74]', 'Learn [74]', 'Team Learning [new] order 2  seen by 0  NEW', 'Team Progress [new]', 'Training Operations [75]', 'Competency Assessments [155]',
            'Certificates & Records [83]', 'My Competency Assessment [301]', 'Overview [80]', 'Simulation Learning [481]', 'DRY RUN'] as $needle) {
            $this->assertStringContainsString($needle, $out);
        }
        $this->assertStringContainsString('Nothing was written', $out);
        // the hidden legacy rows show as hidden and are not in the plan
        $this->assertStringContainsString('Assesment library [77] order 4  (hidden)', $out);
        // the three profiles that cannot be kept are named in the dry run, by id
        foreach (self::DRIFT as $label) {
            $this->assertStringContainsString('profile ' . $this->p[$label] . ' ', $out, $label);
        }
    }

    // ------------------------------------------------------------------ the new shape

    public function test_apply_gives_the_tree_its_new_names_parents_and_order(): void
    {
        [$code, $out] = $this->run_(['--apply' => true, '--accept-drift' => true]);
        $this->assertSame(0, $code, $out);

        $row = fn (string $link) => (array) $this->menu($link);
        $learn = $row('/module/lms/learning');
        $team = $row('/module/lms/team-learning');
        $training = $row('/module/lms/training-and-records');
        $admin = $row('/module/lms/administration');
        $assessments = $row('/module/lms/assessments');

        $this->assertSame(['Learn', 4, 2, 1], [$learn['menu_name'], (int) $learn['parent_id'], (int) $learn['level'], (int) $learn['sort_order']]);
        $this->assertSame(['Team Learning', 4, 2, 2, 1, null], [$team['menu_name'], (int) $team['parent_id'], (int) $team['level'], (int) $team['sort_order'], (int) $team['status'], $team['sub_institute_id']]);
        $this->assertSame(['Training Operations', 4, 3], [$training['menu_name'], (int) $training['parent_id'], (int) $training['sort_order']]);
        $this->assertSame(['Administration', 4, 7], [$admin['menu_name'], (int) $admin['parent_id'], (int) $admin['sort_order']]);
        $this->assertSame(['Competency Assessments', 4, 2, 9], [$assessments['menu_name'], (int) $assessments['parent_id'], (int) $assessments['level'], (int) $assessments['sort_order']]);

        $progress = $row('/module/lms/team-learning/team-progress');
        $this->assertSame(['Team Progress', (int) $team['id'], 3, 1, 1, 'page'], [$progress['menu_name'], (int) $progress['parent_id'], (int) $progress['level'], (int) $progress['sort_order'], (int) $progress['status'], $progress['page_type']]);
        $this->assertSame('mdi mdi-alpha-s-circle', $progress['icon']);

        // the leaves, by link: name, parent, order
        $expected = [
            '/module/lms/learning/learning-dashboard' => ['Overview', 74, 1],
            '/module/lms/learning/my-learning' => ['My Learning', 74, 2],
            '/module/lms/learning/learning-catalog' => ['Learning Catalog', 74, 3],
            '/module/lms/training-and-records/sessions-and-calendar' => ['Sessions & Calendar', 74, 4],
            '/module/lms/training-and-records/certifications-and-records' => ['Certificates & Records', 74, 5],
            '/module/lms/simulation-learning' => ['Simulation Learning', 74, 6],
            '/module/lms/learning/my-assessment' => ['My Competency Assessment', 74, 7],
            '/module/lms/training-and-records/assignments' => ['Assignments', 75, 1],
            '/module/lms/training-and-records/capability-gap-inbox' => ['Capability Gap Inbox', 75, 2],
            '/module/lms/administration/course-builder' => ['Course Builder', 76, 1],
            '/module/lms/administration/administration-and-governance' => ['Administration & Governance', 76, 2],
        ];
        foreach ($expected as $link => [$name, $parent, $sort]) {
            $r = $row($link);
            $this->assertSame([$name, $parent, $sort, 3], [$r['menu_name'], (int) $r['parent_id'], (int) $r['sort_order'], (int) $r['level']], $link);
        }
    }

    public function test_no_two_siblings_share_a_sort_number_and_nothing_else_about_a_row_moved(): void
    {
        $originals = DB::table('tblmenumaster_g2g')->orderBy('id')->get()->keyBy('id')->map(fn ($r) => (array) $r)->all();

        $this->run_(['--apply' => true, '--accept-drift' => true]);

        $siblings = [];
        foreach (DB::table('tblmenumaster_g2g')->get() as $r) {
            $siblings[(int) $r->parent_id][] = (int) $r->sort_order;
        }
        foreach ($siblings as $parent => $orders) {
            $this->assertSame(count($orders), count(array_unique($orders)), "the children of menu {$parent} have distinct sort numbers (hidden rows included): " . implode(',', $orders));
        }

        // access links NEVER change, and neither do status, icon, page_type, menu_type or the organisation list of an existing row
        foreach (DB::table('tblmenumaster_g2g')->orderBy('id')->get() as $after) {
            if (! isset($originals[$after->id])) {
                continue;
            }
            foreach (['access_link', 'status', 'icon', 'page_type', 'menu_type', 'sub_institute_id'] as $column) {
                $this->assertSame($originals[$after->id][$column], $after->{$column}, "row {$after->id} {$column}");
            }
        }
        $this->assertSame(count($originals) + 2, DB::table('tblmenumaster_g2g')->count());

        // the hidden legacy rows and their children are exactly as they were: never re-parented, re-ordered, renamed or un-hidden
        foreach ([77, 78, 79, 327, 86, 87, 88, 89, 90, 91, 92, 125, 151, 152, 153] as $id) {
            $now = (array) DB::table('tblmenumaster_g2g')->where('id', $id)->first();
            $this->assertSame($originals[$id], $now, "row {$id} is not touched");
        }
    }

    // ------------------------------------------------------------------ visibility is preserved, as the REAL sidebar sees it

    public function test_every_profile_sees_the_same_leaves_after_except_the_three_listed(): void
    {
        $before = $this->everyonesLeaves();
        $this->run_(['--apply' => true, '--accept-drift' => true]);
        $after = $this->everyonesLeaves();
        unset($before['deleted'], $after['deleted']);   // a deleted profile is nobody's: the command never looks at it, so the sidebar for its id is not a promise

        foreach ($before as $label => $leaves) {
            if (in_array($label, self::DRIFT, true)) {
                continue;
            }
            $this->assertSame($leaves, $after[$label], "profile '{$label}' sees the same LMS leaves after as before");
        }

        // the sanity of the oracle itself: these profiles do see something, and the restructure is not vacuous
        $this->assertCount(6, $before['employee'], 'Overview, My Learning, Catalog, Assignments, Sessions, Certificates');
        $this->assertCount(12, $before['admin'], '4 Learning + 4 Training & Records + 2 Administration + Assessments + Simulation Learning');
        $this->assertSame([], $before['manager']);

        // the leaf that did not exist before is seen by nobody: no right is written for the new rows
        foreach ($after as $label => $leaves) {
            $this->assertNotContains('/module/lms/team-learning/team-progress', $leaves, $label);
        }
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', [(int) $this->menu('/module/lms/team-learning')->id, (int) $this->menu('/module/lms/team-learning/team-progress')->id])->count());
    }

    public function test_the_employee_and_admin_trees_read_in_the_new_order(): void
    {
        $this->run_(['--apply' => true, '--accept-drift' => true]);

        $this->assertSame([
            'LMS' => [
                'Learn' => ['Overview' => null, 'My Learning' => null, 'Learning Catalog' => null, 'Sessions & Calendar' => null, 'Certificates & Records' => null],
                'Training Operations' => ['Assignments' => null],
            ],
        ], $this->sidebar($this->p['employee'])['tree']);

        $this->assertSame([
            'LMS' => [
                'Learn' => ['Overview' => null, 'My Learning' => null, 'Learning Catalog' => null, 'Sessions & Calendar' => null, 'Certificates & Records' => null, 'Simulation Learning' => null, 'My Competency Assessment' => null],
                'Training Operations' => ['Assignments' => null, 'Capability Gap Inbox' => null],
                'Administration' => ['Course Builder' => null, 'Administration & Governance' => null],
                'Competency Assessments' => null,
            ],
        ], $this->sidebar($this->p['admin'])['tree']);
    }

    public function test_the_three_profiles_that_cannot_be_kept_are_listed_and_blocked_unless_accepted(): void
    {
        $sessions = '/module/lms/training-and-records/sessions-and-calendar';
        $before = $this->everyonesLeaves();
        $original = $this->snapshot();

        [$code, $out] = $this->run_(['--apply' => true]);
        $this->assertSame(1, $code, 'refused: some profiles would lose or gain a leaf');
        $this->assertSame($original, $this->snapshot(), 'a refused apply writes nothing');
        $this->assertSame([], glob($this->dir . '/*') ?: [], 'and saves no image');
        $this->assertStringContainsString('Fix those rights first, or run again with --accept-drift', $out);
        $this->assertStringContainsString('profile ' . $this->p['dormant_leaf'] . ' "Intern": Learn NOT granted - it would also reveal My Learning (209); it loses Sessions & Calendar (82)', $out);
        $this->assertStringContainsString('profile ' . $this->p['deny_on_learn'] . ' "Contractor": NOT repaired - an individual deny on Learn (74)', $out);
        $this->assertStringContainsString('profile ' . $this->p['would_gain'] . ' "Visitor": would newly see Sessions & Calendar (82)', $out);

        [$code, $out] = $this->run_(['--apply' => true, '--accept-drift' => true]);
        $this->assertSame(0, $code, $out);
        $after = $this->everyonesLeaves();
        $this->assertSame(array_values(array_diff($before['dormant_leaf'], [$sessions])), $after['dormant_leaf'], 'it keeps what it can and loses exactly Sessions & Calendar, as listed');
        $this->assertSame(array_values(array_diff($before['deny_on_learn'], [$sessions])), $after['deny_on_learn']);
        $this->assertSame(array_merge($before['would_gain'], [$sessions]), $after['would_gain'], 'and gains exactly Sessions & Calendar, as listed');
    }

    public function test_a_world_without_the_awkward_profiles_applies_with_no_flag_at_all(): void
    {
        foreach (self::DRIFT as $label) {
            DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p[$label])->delete();
        }
        $before = $this->everyonesLeaves();

        [$code, $out] = $this->run_(['--apply' => true]);

        $this->assertSame(0, $code, $out);
        $after = $this->everyonesLeaves();
        unset($before['deleted'], $after['deleted']);   // a deleted profile is nobody's and is never looked at
        $this->assertSame($before, $after, 'every profile of the fixture sees exactly what it saw');
    }

    // ------------------------------------------------------------------ the rights it writes

    public function test_learn_is_given_only_where_that_reveals_nothing_else(): void
    {
        $this->rightsBefore = DB::table('tblgroupwise_rights_g2g')->count();
        $this->run_(['--apply' => true, '--accept-drift' => true]);

        // a profile that held the old parent and the leaves but not Learn: a NEW view-only row, stamped like its other rows
        $row = $this->rightsRow($this->p['leaf_without_learn'], 74);
        $this->assertCount(1, $row);
        $this->assertSame([1, 0, 0, 0, 0, 0, '6'], [(int) $row[0]->can_view, (int) $row[0]->can_add, (int) $row[0]->can_edit, (int) $row[0]->can_delete, (int) $row[0]->dashboard_right, (int) $row[0]->is_mobile, $row[0]->sub_institute_id]);

        // Simulation Learning moved under Learn: the profile that held only the old parent chain gets Learn so it keeps its one screen
        $this->assertCount(1, $this->rightsRow($this->p['simulation_only'], 74));
        $this->assertSame(1, (int) $this->rightsRow($this->p['simulation_only'], 74)[0]->can_view);

        // a row with no organisation stamp anywhere: the new row is stamped with the organisation id (as the Role & Permissions screen would)
        $legacy = $this->rightsRow($this->p['t7_legacy_null_stamp'], 74);
        $this->assertCount(1, $legacy);
        $this->assertSame('7', $legacy[0]->sub_institute_id);

        // two rows for Learn: the one stamped with the organisation wins in the sidebar, so THAT row is turned on and the other is left alone
        $dup = $this->rightsRow($this->p['duplicate_rows'], 74);
        $this->assertCount(2, $dup);
        $this->assertSame([['99', 1], ['6', 1]], [[$dup[0]->sub_institute_id, (int) $dup[0]->can_view], [$dup[1]->sub_institute_id, (int) $dup[1]->can_view]]);

        // the dormant leaf: Learn is NOT given, because that would reveal My Learning
        $this->assertCount(0, $this->rightsRow($this->p['dormant_leaf'], 74));
        // the individual deny stays exactly as it was
        $deny = $this->rightsRow($this->p['deny_on_learn'], 74);
        $this->assertCount(1, $deny);
        $this->assertSame([0, 'deny'], [(int) $deny[0]->can_view, $deny[0]->right_view]);

        // nobody else got a thing: the full profiles, the other organisation's Employee, the manager and the deleted profile keep exactly the rows they had for Learn
        $holdsLearn = ['employee' => 1, 'admin' => 1, 'hr' => 1, 'admin_learning_only' => 1, 'hrexec_a' => 1, 'hrexec_b' => 0, 't7_employee' => 1, 'manager' => 0, 'deleted' => 0, 'would_gain' => 1];
        foreach ($holdsLearn as $label => $rows) {
            $this->assertSame($rows, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p[$label])->where('menu_id', 74)->count(), "{$label}: rights rows for Learn exactly as before");
        }
        $this->assertSame($this->rightsBefore + 3, DB::table('tblgroupwise_rights_g2g')->count(), 'three new rows in all (leaf_without_learn, simulation_only, t7_legacy_null_stamp); one row turned on (duplicate_rows)');
    }

    // ------------------------------------------------------------------ safety

    public function test_running_it_again_changes_nothing(): void
    {
        $this->run_(['--apply' => true, '--accept-drift' => true]);
        $once = $this->snapshot();
        $images = glob($this->dir . '/*');

        [$code, $out] = $this->run_(['--apply' => true, '--accept-drift' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($once, $this->snapshot());
        $this->assertSame($images, glob($this->dir . '/*'), 'no second image is written for a run that wrote nothing');
    }

    public function test_the_rollback_puts_back_exactly_what_the_image_recorded(): void
    {
        $original = $this->snapshot();
        $this->run_(['--apply' => true, '--accept-drift' => true]);
        $this->assertNotSame($original, $this->snapshot());

        $image = glob($this->dir . '/restructure-sidebar-*-before.json');
        $this->assertCount(1, $image);
        $decoded = json_decode(file_get_contents($image[0]), true);
        $this->assertSame('lms-restructure-sidebar/1', $decoded['format']);
        $this->assertCount(12, $decoded['menu_rows'], 'every menu row it touched is in the image, whole');
        $this->assertSame(['/module/lms/team-learning', '/module/lms/team-learning/team-progress'], $decoded['menu_inserts']);

        [$dry, $out] = $this->run_(['--rollback' => $image[0]]);
        $this->assertSame(0, $dry);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertNotSame($original, $this->snapshot(), 'a rollback without --apply changes nothing');

        [$code, $out] = $this->run_(['--rollback' => $image[0], '--apply' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('2 created row(s) removed', $out);

        $restored = json_decode($this->snapshot(), true);
        $wanted = json_decode($original, true);
        // updated_at of a touched menu row is put back too
        $this->assertSame($wanted, $restored, 'menu rows and rights rows are exactly as they were');
        $this->assertSame(0, DB::table('tblmenumaster_g2g')->whereIn('access_link', ['/module/lms/team-learning', '/module/lms/team-learning/team-progress'])->count());
    }

    public function test_the_rollback_refuses_while_rights_exist_on_the_new_rows(): void
    {
        $this->run_(['--apply' => true, '--accept-drift' => true]);
        $image = glob($this->dir . '/restructure-sidebar-*-before.json')[0];
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => (int) $this->menu('/module/lms/team-learning')->id, 'profile_id' => $this->p['hr'], 'can_view' => 1, 'sub_institute_id' => '6']);
        $before = $this->snapshot();

        [$code, $out] = $this->run_(['--rollback' => $image, '--apply' => true]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('Roll that back first', $out);
        $this->assertSame($before, $this->snapshot(), 'nothing was changed');
    }

    public function test_a_rollback_leaves_a_right_somebody_edited_since(): void
    {
        $this->run_(['--apply' => true, '--accept-drift' => true]);
        $image = glob($this->dir . '/restructure-sidebar-*-before.json')[0];
        // an administrator gave the profile more than view on Learn after the command ran
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['leaf_without_learn'])->where('menu_id', 74)->update(['can_add' => 1]);

        $this->run_(['--rollback' => $image, '--apply' => true]);

        $this->assertSame(1, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['leaf_without_learn'])->where('menu_id', 74)->count(), 'an edited row is not removed');
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['simulation_only'])->where('menu_id', 74)->count(), 'a row still exactly as it was written is removed');
    }

    public function test_a_bad_image_a_missing_row_an_ambiguous_row_and_an_unknown_connection_do_nothing(): void
    {
        $before = $this->snapshot();

        file_put_contents($bad = sys_get_temp_dir() . '/not-an-image-' . uniqid() . '.json', '{"format":"something-else"}');
        [$code] = $this->run_(['--rollback' => $bad, '--apply' => true]);
        $this->assertSame(2, $code);
        @unlink($bad);

        [$code, $out] = $this->run_(['--connection' => 'nowhere']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString("no database connection named 'nowhere'", $out);

        DB::table('tblmenumaster_g2g')->where('id', 75)->delete();
        [$code, $out] = $this->run_(['--apply' => true, '--accept-drift' => true]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('no menu row with the address /module/lms/training-and-records', $out);

        DB::table('tblmenumaster_g2g')->insert(['id' => 75, 'menu_name' => 'Training & Records', 'parent_id' => 4, 'level' => 2, 'access_link' => '/module/lms/training-and-records', 'status' => 1, 'sort_order' => 2]);
        DB::table('tblmenumaster_g2g')->insert(['id' => 900, 'menu_name' => 'Twin', 'parent_id' => 4, 'level' => 2, 'access_link' => '/module/lms/learning', 'status' => 1, 'sort_order' => 50]);
        $now = $this->snapshot();
        [$code, $out] = $this->run_(['--apply' => true, '--accept-drift' => true]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('More than one menu row has the address /module/lms/learning', $out);
        $this->assertSame($now, $this->snapshot());
        $this->assertNotSame($before, $now);
    }

    public function test_a_row_that_a_host_does_not_have_is_skipped_not_invented(): void
    {
        // some hosts missed the newest rows (live missed five migrations): no Simulation Learning, no Capability Gap Inbox
        DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', [481, 475])->delete();
        DB::table('tblmenumaster_g2g')->whereIn('id', [481, 475])->delete();

        [$code, $out] = $this->run_(['--apply' => true, '--accept-drift' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('skipped /module/lms/simulation-learning', $out);
        $this->assertStringContainsString('skipped /module/lms/training-and-records/capability-gap-inbox', $out);
        $this->assertSame(0, DB::table('tblmenumaster_g2g')->whereIn('access_link', ['/module/lms/simulation-learning', '/module/lms/training-and-records/capability-gap-inbox'])->count());
        $this->assertSame(6, (int) $this->menu('/module/lms/learning/my-assessment')->sort_order, 'the order is still dense: Overview, My Learning, Catalog, Sessions, Certificates, then this');
    }
}
