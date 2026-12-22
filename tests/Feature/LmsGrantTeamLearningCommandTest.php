<?php

/**
 * S5 / track B1 - `lms:grant-team-learning`: managers get Learn and Team Learning, HR and administrators get Team Learning, view only, per organisation.
 *
 * Same fixture as the restructure test (tests/Support/BuildsLmsSidebarWorld.php: the live menu and live-shaped profiles) with the line-management and HR profiles added. The world is restructured first
 * (the Team Learning rows exist), and "who sees what" is asked of the REAL displaySidebarMenu.
 *
 * Runs on PHPUnit's in-memory SQLite; nothing here touches a real database.
 */

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLmsSidebarWorld;
use Tests\TestCase;

class LmsGrantTeamLearningCommandTest extends TestCase
{
    use BuildsLmsSidebarWorld;

    private string $dir;

    private const TEAM = '/module/lms/team-learning/team-progress';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSidebarWorld();
        $this->dir = sys_get_temp_dir() . '/lms-grant-' . uniqid();

        $profile = function (string $label, int $id, string $name, ?string $role, int $tenant, $deleted = null): void {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'name' => $name, 'role_key' => $role, 'sub_institute_id' => $tenant, 'deleted_at' => $deleted]);
            $this->p[$label] = $id;
        };
        $profile('department_head', 201, 'Department Head', 'department_head', 6);
        $this->givePrivileges(201, [76, 84], '6');                         // dormant rows: Administration + Course Builder, with no LMS root: granting the root would reveal them
        $profile('executive', 202, 'Executive', 'executive', 6);
        $profile('executive_deny', 203, 'Executive (deny)', 'executive', 6);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => 4, 'profile_id' => 203, 'can_view' => 0, 'right_view' => 'deny', 'sub_institute_id' => '6']);
        $profile('legacy_admin', 204, 'Administrator', null, 6);           // no role_key: administrator by its exact legacy name
        $this->givePrivileges(204, [4, 74, 75, 80, 81, 82, 83, 182, 209], '6');
        $profile('auditor', 205, 'Auditor', 'auditor', 6);
        $profile('recruiter', 206, 'Recruiter', 'recruiter', 6);
        $profile('unresolved', 207, 'Mystery', null, 6);
        $profile('manager_with_stamp', 208, 'Reporting Manager', 'reporting_manager', 6);
        $this->givePrivileges(208, [125], '6,9');                          // an unrelated row whose organisation text is a LIST
        $profile('deleted_manager', 209, 'Old Manager', 'reporting_manager', 6, '2026-01-01 00:00:00');
        $profile('t7_manager', 210, 'Reporting Manager', 'reporting_manager', 7);
        $profile('hr_deny_on_team', 211, 'HR', 'hr_manager', 6);
        $this->givePrivileges(211, [4, 74, 75, 80, 81, 82, 83, 182, 209], '6');

        foreach (['manager', 'department_head', 'executive', 'hr', 'admin', 'hr_deny_on_team'] as $label) {
            DB::table('tbluser')->insert(['user_name' => $label . 'x', 'first_name' => $label, 'email' => $label . '@x.test', 'sub_institute_id' => 6, 'user_profile_id' => $this->p[$label], 'status' => 1]);
        }
        DB::table('tbluser')->insert(['user_name' => 'gone', 'first_name' => 'gone', 'email' => 'g@x.test', 'sub_institute_id' => 6, 'user_profile_id' => $this->p['manager'], 'status' => 0]);
    }

    private function restructure(): void
    {
        $code = Artisan::call('lms:restructure-sidebar', ['--apply' => true, '--accept-drift' => true, '--image-dir' => $this->dir . '/restructure']);
        $this->assertSame(0, $code, Artisan::output());
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/grant/*') ?: [], glob($this->dir . '/restructure/*') ?: []) as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/grant');
        @rmdir($this->dir . '/restructure');
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function run_(array $options = []): array
    {
        $code = Artisan::call('lms:grant-team-learning', $options + ['--image-dir' => $this->dir . '/grant']);

        return [$code, Artisan::output()];
    }

    private function snapshot(): string
    {
        return json_encode([DB::table('tblmenumaster_g2g')->orderBy('id')->get()->all(), DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->all()]);
    }

    private function menuId(string $link): int
    {
        return (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id');
    }

    private function rights(string $label, int $menu)
    {
        return DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p[$label])->where('menu_id', $menu)->orderBy('id')->get();
    }

    private function gained(string $label, array $before, array $after): array
    {
        return array_values(array_diff($after[$label], $before[$label]));
    }

    // ------------------------------------------------------------------ the dry run

    public function test_a_dry_run_prints_counts_per_profile_and_per_role_and_writes_nothing(): void
    {
        $this->restructure();
        $before = $this->snapshot();

        [$code, $out] = $this->run_(['--tenant' => '6']);

        $this->assertSame(0, $code, $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], glob($this->dir . '/grant/*') ?: []);
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertStringContainsString('tenant 6  profile ' . $this->p['manager'] . ' "Reporting Manager" (reporting_manager, 1 active user(s)): ', $out, 'per profile, with the people on it (the inactive one is not counted)');
        $this->assertStringContainsString('tenant 6  reporting_manager', $out);
        $this->assertStringContainsString('tenant 6  hr_manager', $out);
        $this->assertStringContainsString('group(s) NOT granted', $out);
        // roles it does not touch do not appear at all
        foreach (['employee', 'auditor', 'recruiter'] as $role) {
            $this->assertStringNotContainsString("tenant 6  {$role} ", $out);
        }
        $this->assertStringNotContainsString('tenant 7', $out, 'only the organisation asked for');
    }

    public function test_a_dry_run_works_before_the_restructure_and_apply_refuses_until_it_has_run(): void
    {
        $before = $this->snapshot();

        [$code, $out] = $this->run_(['--tenant' => '6']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('planned against the TARGET tree', $out);
        $this->assertStringContainsString('Team Learning (new row)', $out);
        $this->assertSame($before, $this->snapshot());

        [$code, $out] = $this->run_(['--tenant' => '6', '--apply' => true]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('has not been restructured', $out);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_needs_a_tenant_and_refuses_all(): void
    {
        $this->restructure();
        $before = $this->snapshot();

        $this->assertSame(2, $this->run_(['--apply' => true])[0]);
        $this->assertSame(2, $this->run_(['--apply' => true, '--all' => true])[0]);
        $this->assertSame(2, $this->run_(['--tenant' => 'six'])[0]);
        $this->assertSame(2, $this->run_(['--connection' => 'nowhere', '--tenant' => '6'])[0]);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, $this->run_(['--all' => true])[0], '--all is allowed as a dry run');
    }

    // ------------------------------------------------------------------ who gets what

    public function test_managers_get_learn_and_team_progress_and_hr_and_administrators_get_team_progress(): void
    {
        $this->restructure();
        $before = $this->everyonesLeaves();
        $deletedRowsBefore = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['deleted_manager'])->orderBy('id')->get()->all();

        [$code, $out] = $this->run_(['--tenant' => '6', '--apply' => true]);
        $this->assertSame(0, $code, $out);
        $after = $this->everyonesLeaves();

        $learner = [
            '/module/lms/learning/learning-dashboard', '/module/lms/learning/my-learning', '/module/lms/learning/learning-catalog',
            '/module/lms/training-and-records/sessions-and-calendar', '/module/lms/training-and-records/certifications-and-records',
        ];
        foreach (['manager', 'manager_with_stamp', 'executive'] as $label) {
            $this->assertEqualsCanonicalizing(array_merge($learner, [self::TEAM]), $after[$label], "{$label}: the learner screens and Team Progress, nothing else");
        }

        // HR, administrators and HR executives keep exactly what they had and gain Team Progress
        foreach (['hr', 'admin', 'legacy_admin', 'hrexec_a', 'hrexec_b', 'simulation_only', 'admin_learning_only', 'hr_deny_on_team'] as $label) {
            $this->assertSame([self::TEAM], $this->gained($label, $before, $after), "{$label} gains Team Progress and only that");
            $this->assertSame([], array_values(array_diff($before[$label], $after[$label])), "{$label} loses nothing");
        }

        // the people it does not name, and the other organisation, see exactly what they saw
        foreach (['employee', 'auditor', 'recruiter', 'unresolved', 't7_manager', 't7_employee', 't7_legacy_null_stamp', 'leaf_without_learn'] as $label) {
            $this->assertSame($before[$label], $after[$label], "{$label}: untouched");
        }
        // A DELETED profile is not in that loop: since 1d1f3dd99 (14 Dec 2026) the sidebar answers only for a live profile (sidebarProfileId), and for a deleted one it answers with the CALLER's own
        // leaves, which do gain Team Progress. What "untouched" means for a deleted profile is that no row of the rights table that names it was added, changed or removed.
        $this->assertSame($deletedRowsBefore, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['deleted_manager'])->orderBy('id')->get()->all(), 'deleted_manager: untouched');
        $this->assertSame([], $after['auditor']);
        $this->assertSame([], $after['t7_manager'], 'the other organisation is not touched by --tenant=6');
    }

    public function test_the_trees_read_as_designed_for_a_manager_and_for_hr(): void
    {
        $this->restructure();
        $this->run_(['--tenant' => '6', '--apply' => true]);

        $this->assertSame(['LMS' => [
            'Learn' => ['Overview' => null, 'My Learning' => null, 'Learning Catalog' => null, 'Sessions & Calendar' => null, 'Certificates & Records' => null],
            'Team Learning' => ['Team Progress' => null],
        ]], $this->sidebar($this->p['manager'])['tree']);

        $this->assertSame(['LMS' => [
            'Learn' => ['Overview' => null, 'My Learning' => null, 'Learning Catalog' => null, 'Sessions & Calendar' => null, 'Certificates & Records' => null, 'Simulation Learning' => null, 'My Competency Assessment' => null],
            'Team Learning' => ['Team Progress' => null],
            'Training Operations' => ['Assignments' => null, 'Capability Gap Inbox' => null],
            'Administration' => ['Course Builder' => null, 'Administration & Governance' => null],
            'Competency Assessments' => null,
        ]], $this->sidebar($this->p['admin'])['tree']);
    }

    public function test_every_row_it_writes_is_view_only_and_stamped_like_the_profiles_other_rows(): void
    {
        $this->restructure();
        $existing = DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->keyBy('id');

        $this->run_(['--tenant' => '6', '--apply' => true]);

        $new = 0;
        foreach (DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get() as $row) {
            if (! isset($existing[$row->id])) {
                $new++;
                $this->assertSame([1, 0, 0, 0, 0, 0, null], [(int) $row->can_view, (int) $row->can_add, (int) $row->can_edit, (int) $row->can_delete, (int) $row->dashboard_right, (int) $row->is_mobile, $row->right_view], "new row {$row->id} is view-only");

                continue;
            }
            $was = (array) $existing[$row->id];
            $now = (array) $row;
            unset($was['can_view'], $now['can_view']);
            $this->assertSame($was, $now, "row {$row->id}: only can_view may ever change");
        }
        $this->assertGreaterThan(20, $new);

        // a profile with no rights row at all is stamped with the organisation; one whose rows carry a list is stamped with that list, as the Role & Permissions screen would
        $this->assertSame('6', $this->rights('manager', $this->menuId('/module/lms/learning/my-learning'))[0]->sub_institute_id);
        $this->assertSame('6,9', $this->rights('manager_with_stamp', $this->menuId('/module/lms/learning/my-learning'))[0]->sub_institute_id);
        $this->assertSame('6', $this->rights('hrexec_b', $this->menuId(self::TEAM))[0]->sub_institute_id);
    }

    public function test_a_parent_is_not_given_when_it_would_reveal_something_else_and_nothing_is_written_for_that_group(): void
    {
        $this->restructure();
        $sidebarBefore = $this->sidebar($this->p['department_head'])['leaves'];
        $this->assertSame([], $sidebarBefore, 'dormant rows: Administration and Course Builder are held but the LMS root is not');

        [$code, $out] = $this->run_(['--tenant' => '6', '--apply' => true]);
        $this->assertSame(0, $code, $out);

        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['department_head'])->whereNotIn('menu_id', [76, 84])->count(), 'not a single dormant leaf row planted');
        $this->assertSame([], $this->sidebar($this->p['department_head'])['leaves'], 'and the dormant Course Builder did not come alive');
        $this->assertStringContainsString('profile ' . $this->p['department_head'] . ' "Department Head" (department_head, 1 active user(s)): 2 group(s) NOT granted', $out);
        $this->assertStringContainsString('would also reveal Course Builder (84)', $out);
    }

    public function test_an_individual_deny_stays_and_the_group_is_reported(): void
    {
        $this->restructure();

        [$code, $out] = $this->run_(['--tenant' => '6', '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $rows = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['executive_deny'])->get();
        $this->assertCount(1, $rows, 'nothing was added for the profile with a deny on the LMS root');
        $this->assertSame([0, 'deny'], [(int) $rows[0]->can_view, $rows[0]->right_view]);
        $this->assertStringContainsString('an individual deny on LMS (4) stays and still wins', $out);
        $this->assertSame([], $this->sidebar($this->p['executive_deny'])['leaves']);
    }

    public function test_an_hr_profile_with_a_deny_on_a_parent_it_needs_is_left_alone(): void
    {
        $this->restructure();
        // the HR profile 211 holds Learn but a deny sits on its Team Learning group row
        $teamGroup = $this->menuId('/module/lms/team-learning');
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $teamGroup, 'profile_id' => $this->p['hr_deny_on_team'], 'can_view' => 0, 'right_view' => 'deny', 'sub_institute_id' => '6']);

        [$code, $out] = $this->run_(['--tenant' => '6', '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['hr_deny_on_team'])->where('menu_id', $this->menuId(self::TEAM))->count());
        $this->assertNotContains(self::TEAM, $this->sidebar($this->p['hr_deny_on_team'])['leaves']);
    }

    // ------------------------------------------------------------------ organisations, roles, safety

    public function test_each_organisation_is_its_own_decision(): void
    {
        $this->restructure();
        $before = $this->everyonesLeaves();

        $this->run_(['--tenant' => '7', '--apply' => true]);
        $after = $this->everyonesLeaves();

        $this->assertNotSame([], $after['t7_manager'], 'organisation 7 was approved: its manager now sees the screens');
        foreach (['manager', 'hr', 'admin', 'executive'] as $label) {
            $this->assertSame($before[$label], $after[$label], "{$label} is in organisation 6 and was not named");
        }
    }

    public function test_the_roles_are_found_through_rolekey_not_through_the_role_key_column(): void
    {
        $this->restructure();

        $this->run_(['--tenant' => '6', '--apply' => true]);

        // the profile named "Administrator" with an empty role_key is an administrator by its exact legacy name and is given Team Progress
        $this->assertCount(1, $this->rights('legacy_admin', $this->menuId(self::TEAM)));
        // a profile whose role cannot be resolved (empty role_key, a name nobody maps) is never touched
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['unresolved'])->count());
        // a deleted profile is never touched
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->p['deleted_manager'])->count());
    }

    public function test_a_row_that_exists_with_view_off_is_turned_on_in_place_and_the_rollback_turns_it_off_again(): void
    {
        $this->restructure();
        $learn = DB::table('tblgroupwise_rights_g2g')->insertGetId(['menu_id' => 74, 'profile_id' => $this->p['manager'], 'can_view' => 0, 'can_add' => 0, 'sub_institute_id' => '6']);
        $original = $this->snapshot();

        $this->run_(['--tenant' => '6', '--apply' => true]);

        $this->assertSame(1, $this->rights('manager', 74)->count(), 'the existing row is used, not a second one');
        $this->assertSame([$learn, 1], [(int) $this->rights('manager', 74)[0]->id, (int) $this->rights('manager', 74)[0]->can_view]);
        $image = glob($this->dir . '/grant/grant-team-learning-*-before.json')[0];
        $this->assertSame([$learn], array_map(fn ($r) => (int) $r['id'], json_decode(file_get_contents($image), true)['rows']), 'the row is in the image whole, as it was');

        $this->run_(['--rollback' => $image, '--apply' => true]);
        $this->assertSame($original, $this->snapshot());
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->restructure();
        $this->run_(['--tenant' => '6', '--apply' => true]);
        $once = $this->snapshot();
        $images = glob($this->dir . '/grant/*');

        [$code, $out] = $this->run_(['--tenant' => '6', '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($once, $this->snapshot());
        $this->assertSame($images, glob($this->dir . '/grant/*'));
    }

    public function test_the_rollback_puts_back_exactly_what_the_image_recorded(): void
    {
        $this->restructure();
        $original = $this->snapshot();

        $this->run_(['--tenant' => '6', '--apply' => true]);
        $this->assertNotSame($original, $this->snapshot());
        $image = glob($this->dir . '/grant/grant-team-learning-*-before.json');
        $this->assertCount(1, $image);
        $decoded = json_decode(file_get_contents($image[0]), true);
        $this->assertSame('lms-grant-team-learning/1', $decoded['format']);
        $this->assertSame([6], $decoded['tenants']);
        $this->assertNotEmpty($decoded['inserts']);

        [$dry, $out] = $this->run_(['--rollback' => $image[0]]);
        $this->assertSame(0, $dry);
        $this->assertStringContainsString('Nothing was written', $out);

        [$code, $out] = $this->run_(['--rollback' => $image[0], '--apply' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertSame($original, $this->snapshot(), 'rights and menu rows are exactly as they were');
    }

    public function test_the_rollback_of_the_restructure_is_blocked_until_this_one_is_rolled_back_first(): void
    {
        $this->restructure();
        $this->run_(['--tenant' => '6', '--apply' => true]);
        $restructureImage = glob($this->dir . '/restructure/restructure-sidebar-*-before.json')[0];
        $before = $this->snapshot();

        $code = Artisan::call('lms:restructure-sidebar', ['--rollback' => $restructureImage, '--apply' => true, '--image-dir' => $this->dir . '/restructure']);

        $this->assertSame(2, $code, Artisan::output());
        $this->assertSame($before, $this->snapshot());
    }
}
