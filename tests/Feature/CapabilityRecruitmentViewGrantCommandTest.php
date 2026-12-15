<?php

namespace Tests\Feature;

use App\Services\Lms\LmsSidebar;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `php artisan capability:grant-recruitment-view` (15 Dec 2026): the Recruitment view for the profiles the owner names, because Candidate Assessments now lives in a tab of Recruitment.
 *
 * Proved here: with no --profiles it only lists who holds Competency Assessments but not Recruitment; a dry run writes nothing; --apply writes exactly one view-only row per named profile, stamped
 * with that profile's own organisation, and nothing else (no other profile, no add / edit / delete); the named profile then SEES Recruitment in the sidebar's own rule; a switched-off row is switched on
 * (and back off by --rollback); a profile whose role the server refuses, that cannot see Talent Management, that carries an individual deny, or that does not exist is REFUSED and --apply then writes nothing
 * at all; a grant that would also reveal another screen needs --accept-reveals; --apply without --profiles is refused; a second run changes nothing; --rollback removes exactly the rows it added and leaves a
 * row somebody has since given more rights alone.
 */
class CapabilityRecruitmentViewGrantCommandTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rec-view-' . bin2hex(random_bytes(4));
        File::makeDirectory($this->storage . '/app', 0775, true);
        $this->app->useStoragePath($this->storage);

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('page_type')->nullable();
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->string('menu_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->integer('can_view')->default(0);
            $t->integer('can_add')->default(0);
            $t->integer('can_edit')->default(0);
            $t->integer('can_delete')->default(0);
            $t->integer('dashboard_right')->default(0);
            $t->integer('is_mobile')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->string('created_at')->nullable();
            $t->string('right_view')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $m = fn (int $id, string $name, int $parent, int $level, string $link, int $sort) => ['id' => $id, 'menu_name' => $name, 'parent_id' => $parent, 'level' => $level, 'access_link' => $link, 'sort_order' => $sort, 'status' => 1];
        DB::table('tblmenumaster_g2g')->insert([
            $m(3, 'Talent Management', 0, 1, '/module/talent-management', 3),
            $m(46, 'Talent Dashboard', 3, 2, '/module/talent-management/talent-dashboard', 1),
            $m(47, 'Recruitment', 3, 2, '/module/talent-management/recruitment', 2),
            $m(4, 'LMS', 0, 1, '/module/lms', 4),
            $m(155, 'Competency Assessments', 4, 2, '/module/lms/assessments', 9),
        ]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 48, 'name' => 'HR Executive', 'role_key' => 'hr_executive', 'sub_institute_id' => '6'],
            ['id' => 54, 'name' => 'HR Executive', 'role_key' => 'hr_executive', 'sub_institute_id' => '7'],
            ['id' => 60, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager', 'sub_institute_id' => '6'],
            ['id' => 61, 'name' => 'HR Executive without Talent Management', 'role_key' => 'hr_executive', 'sub_institute_id' => '6'],
            ['id' => 62, 'name' => 'HR Executive with a deny', 'role_key' => 'hr_executive', 'sub_institute_id' => '6'],
            ['id' => 63, 'name' => 'HR Executive with a switched-off row', 'role_key' => 'hr_executive', 'sub_institute_id' => '6'],
            ['id' => 64, 'name' => 'HR', 'role_key' => 'hr_manager', 'sub_institute_id' => '6'],
            ['id' => 65, 'name' => 'HR Executive holding the report screen', 'role_key' => 'hr_executive', 'sub_institute_id' => '6'],
        ]);

        $rights = [];
        $next = 1;
        $add = function (int $profile, int $menu, int $view = 1, ?string $deny = null, string $stamp = '6', int $edit = 0) use (&$rights, &$next) {
            $rights[] = ['id' => $next++, 'menu_id' => $menu, 'profile_id' => $profile, 'can_view' => $view, 'can_add' => 0, 'can_edit' => $edit, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => $stamp, 'created_at' => null, 'right_view' => $deny];
        };
        // 48 (organisation 6) and 54 (organisation 7): Talent Management, LMS and Competency Assessments, NOT Recruitment
        foreach ([3, 4, 155] as $id) {
            $add(48, $id);
            $add(54, $id, 1, null, '7');
        }
        foreach ([3, 4, 155] as $id) {
            $add(60, $id);
        }
        // 61 holds Competency Assessments but cannot see Talent Management
        foreach ([4, 155] as $id) {
            $add(61, $id);
        }
        // 62 carries an individual deny on Recruitment
        foreach ([3, 4, 155] as $id) {
            $add(62, $id);
        }
        $add(62, 47, 0, 'deny');
        // 63 has a Recruitment row that is simply switched off
        foreach ([3, 4, 155] as $id) {
            $add(63, $id);
        }
        $add(63, 47, 0);
        // 64 already holds Recruitment
        foreach ([3, 4, 155, 47] as $id) {
            $add(64, $id);
        }
        // 65 holds a screen that will hang under Recruitment (menu 470, added by the tests that need it) but not Recruitment itself
        foreach ([3, 4, 155, 470] as $id) {
            $add(65, $id);
        }
        DB::table('tblgroupwise_rights_g2g')->insert($rights);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function run_(array $options = []): array
    {
        $code = Artisan::call('capability:grant-recruitment-view', $options);

        return [$code, Artisan::output()];
    }

    private function snapshot(): array
    {
        return DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function viewOn(int $profile, int $menu): ?array
    {
        $row = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menu)->first();

        return $row === null ? null : (array) $row;
    }

    private function sees(int $profile, int $menu): bool
    {
        $rows = LmsSidebar::rows(DB::connection());
        $tenant = (int) DB::table('tbluserprofilemaster')->where('id', $profile)->value('sub_institute_id');
        $held = LmsSidebar::held(DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), $tenant);

        return ! empty(LmsSidebar::visible($rows, $held, $tenant, 3)['leaves'][$menu]);
    }

    public function test_without_profiles_it_only_lists_who_is_missing_the_recruitment_view(): void
    {
        $before = $this->snapshot();
        [$code, $out] = $this->run_();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('profile 48 "HR Executive" (hr_executive, organisation 6)', $out);
        $this->assertStringContainsString('profile 54 "HR Executive" (hr_executive, organisation 7)', $out);
        $this->assertStringNotContainsString('profile 64', $out, 'a profile that already holds Recruitment is not listed');
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_dry_run_for_named_profiles_writes_nothing(): void
    {
        $before = $this->snapshot();
        [$code, $out] = $this->run_(['--profiles' => '48,54']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('2 right(s) would be added', $out);
        $this->assertStringContainsString('Nothing was written. Add --apply', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse($this->sees(48, 47));
    }

    public function test_apply_writes_one_view_only_row_per_named_profile_stamped_with_its_own_organisation_and_nothing_else(): void
    {
        $before = $this->snapshot();
        [$code, $out] = $this->run_(['--profiles' => '48,54', '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('DONE: 2 right(s) added', $out);
        $after = $this->snapshot();
        $this->assertCount(count($before) + 2, $after);
        $this->assertSame($before, array_slice($after, 0, count($before)), 'no existing row changed');
        foreach ([48 => '6', 54 => '7'] as $profile => $stamp) {
            $row = $this->viewOn($profile, 47);
            $this->assertNotNull($row, "profile {$profile} has a Recruitment row");
            $this->assertSame([1, 0, 0, 0, 0, $stamp], [(int) $row['can_view'], (int) $row['can_add'], (int) $row['can_edit'], (int) $row['can_delete'], (int) $row['dashboard_right'], (string) $row['sub_institute_id']]);
            $this->assertTrue($this->sees($profile, 47), "profile {$profile} now sees Recruitment in the sidebar's own rule");
        }
        $this->assertNull($this->viewOn(60, 47), 'a profile that was not named is untouched');
        $this->assertCount(1, File::glob($this->storage . '/app/capability-sidebar/recruitment-view-*.json'), 'the before-image was saved');
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->run_(['--profiles' => '48,54', '--apply' => true]);
        $after = $this->snapshot();
        [$code, $out] = $this->run_(['--profiles' => '48,54', '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($after, $this->snapshot());
    }

    public function test_a_profile_that_should_not_get_the_right_is_refused_with_a_reason_and_apply_then_writes_nothing_at_all(): void
    {
        $before = $this->snapshot();
        [$code, $out] = $this->run_(['--profiles' => '48,60,61,62,999']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('profile 60', $out);
        $this->assertStringContainsString('403 on every candidate-assessment request for role "reporting_manager"', $out);
        $this->assertStringContainsString('profile 61', $out);
        $this->assertStringContainsString('cannot see Talent Management', $out);
        $this->assertStringContainsString('profile 62', $out);
        $this->assertStringContainsString('individual deny', $out);
        $this->assertStringContainsString('there is no such profile', $out);

        [$applyCode, $applyOut] = $this->run_(['--profiles' => '48,60,61,62,999', '--apply' => true]);
        $this->assertSame(1, $applyCode);
        $this->assertStringContainsString('Refusing to apply while a named profile is REFUSED', $applyOut);
        $this->assertSame($before, $this->snapshot(), 'one refused profile stops the whole run: nothing was written, not even for profile 48');
    }

    public function test_apply_without_profiles_is_refused(): void
    {
        $before = $this->snapshot();
        [$code, $out] = $this->run_(['--apply' => true]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('--apply needs --profiles', $out);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_switched_off_row_is_switched_on_and_rollback_switches_it_back_off(): void
    {
        $row = $this->viewOn(63, 47);
        [$code, $out] = $this->run_(['--profiles' => '63', '--apply' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(1, (int) $this->viewOn(63, 47)['can_view']);
        $this->assertTrue($this->sees(63, 47));
        $this->assertSame((int) $row['id'], (int) $this->viewOn(63, 47)['id'], 'the existing row was switched on; no second row was written');

        $image = File::glob($this->storage . '/app/capability-sidebar/recruitment-view-*.json')[0];
        [$undoCode, $undoOut] = $this->run_(['--rollback' => $image]);
        $this->assertSame(0, $undoCode, $undoOut);
        $this->assertSame(0, (int) $this->viewOn(63, 47)['can_view']);
    }

    public function test_rollback_removes_exactly_the_rows_it_added_and_leaves_one_that_was_given_more_rights(): void
    {
        $before = $this->snapshot();
        $this->run_(['--profiles' => '48,54', '--apply' => true]);
        $image = File::glob($this->storage . '/app/capability-sidebar/recruitment-view-*.json')[0];
        // somebody gave profile 54 the right to edit in the meantime
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 54)->where('menu_id', 47)->update(['can_edit' => 1]);

        [$code, $out] = $this->run_(['--rollback' => $image]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 right(s) removed', $out);
        $this->assertNull($this->viewOn(48, 47), 'the row it added is gone');
        $this->assertNotNull($this->viewOn(54, 47), 'a row that now holds more than the view is left alone');
        $this->assertStringContainsString('left alone', $out);
        $this->assertCount(count($before) + 1, $this->snapshot());
    }

    private function hangAScreenUnderRecruitment(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => 470, 'menu_name' => 'Recruitment Reports', 'parent_id' => 47, 'level' => 3, 'access_link' => '/module/talent-management/recruitment/reports', 'sort_order' => 1, 'status' => 1]);
    }

    public function test_a_grant_that_would_also_show_another_screen_needs_accept_reveals(): void
    {
        $this->hangAScreenUnderRecruitment();
        $before = $this->snapshot();
        [$code, $out] = $this->run_(['--profiles' => '65', '--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('would also show Recruitment Reports (470)', $out);
        $this->assertSame($before, $this->snapshot());

        [$okCode, $okOut] = $this->run_(['--profiles' => '65', '--apply' => true, '--accept-reveals' => true]);
        $this->assertSame(0, $okCode, $okOut);
        $this->assertTrue($this->sees(65, 470), 'the screen under Recruitment now shows, through the folder');
        $this->assertNotNull($this->viewOn(65, 47));
    }

    public function test_when_screens_hang_under_recruitment_a_profile_that_cannot_see_any_is_refused_because_the_grant_alone_would_show_nothing(): void
    {
        $this->hangAScreenUnderRecruitment();
        $before = $this->snapshot();
        [$code, $out] = $this->run_(['--profiles' => '48', '--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has screens under it that this profile cannot see', $out);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_profile_that_already_holds_the_view_is_reported_and_left_alone(): void
    {
        $before = $this->snapshot();
        [$code, $out] = $this->run_(['--profiles' => '64', '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('already holds the view on Recruitment', $out);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_list_and_the_grant_ignore_a_menu_that_is_not_recruitment(): void
    {
        // The grant is found by the screen's ADDRESS, not by an id that may differ between hosts.
        DB::table('tblmenumaster_g2g')->where('id', 47)->update(['access_link' => '/module/talent-management/somewhere-else']);
        [$code, $out] = $this->run_(['--profiles' => '48', '--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('There is no menu row for /module/talent-management/recruitment', $out);
        $this->assertNull($this->viewOn(48, 47));
    }
}
