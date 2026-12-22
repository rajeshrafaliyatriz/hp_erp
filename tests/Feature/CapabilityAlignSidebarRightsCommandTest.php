<?php

namespace Tests\Feature;

use App\Console\Commands\CapabilityAlignSidebarRightsCommand as Cmd;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Lining the SIDEBAR up with the server (QF28, owner's answer "Align all three", 5 Dec 2026): Employees lose six HR-only screens, managers get what an employee keeps, the HR Executive follows the HR Manager - by
 * changing `can_view` on `tblgroupwise_rights_g2g` and nothing else. Dry run unless --apply; profiles found THROUGH RoleKey; rows found by profile + menu only (the tenant stamp is text, NULL or a list); an individual
 * allow / deny override is never touched; a before-image is saved first and --rollback puts back exactly what was changed. Runs on in-memory tables with sentinel ids.
 */
class CapabilityAlignSidebarRightsCommandTest extends TestCase
{
    private const T6 = 6701;

    private const T7 = 6702;

    /** link => menu id */
    private array $menu = [];

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->imageDir = sys_get_temp_dir() . '/align-sidebar-test-' . bin2hex(random_bytes(4));

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('menu_name')->nullable();
            $t->string('access_link')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable()->default(0);
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->tinyInteger('dashboard_right')->default(0);
            $t->tinyInteger('is_mobile')->default(0);
            $t->string('right_view')->nullable();
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        // the parent rows a screen needs before it shows: 2 Capability Intelligence, 3 Talent Management, 4 LMS, 75 Training & Records (under 4)
        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 2, 'menu_name' => 'Capability Intelligence', 'access_link' => null, 'parent_id' => 0, 'status' => 1],
            ['id' => 3, 'menu_name' => 'Talent Management', 'access_link' => null, 'parent_id' => 0, 'status' => 1],
            ['id' => 4, 'menu_name' => 'LMS', 'access_link' => null, 'parent_id' => 0, 'status' => 1],
            ['id' => 75, 'menu_name' => 'Training & Records', 'access_link' => null, 'parent_id' => 4, 'status' => 1],
        ]);
        $links = array_values(array_unique(array_merge(array_keys(Cmd::EMPLOYEE_HIDE), array_keys(Cmd::MANAGER_ADD), array_keys(Cmd::HR_EXECUTIVE_FOLLOWS))));
        $i = 401;
        foreach ($links as $link) {
            $parent = str_contains($link, '/capability-intelligence/') ? 2 : (str_contains($link, '/talent-management/') ? 3 : (str_contains($link, '/training-and-records/') ? 75 : 4));
            DB::table('tblmenumaster_g2g')->insert(['id' => $i, 'menu_name' => $link, 'access_link' => $link, 'parent_id' => $parent, 'status' => 1]);
            $this->menu[$link] = $i++;
        }

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 11, 'sub_institute_id' => self::T6, 'name' => 'HR', 'role_key' => 'hr_manager'],
            ['id' => 13, 'sub_institute_id' => self::T6, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 14, 'sub_institute_id' => self::T6, 'name' => 'HR Executive', 'role_key' => 'hr_executive'],
            ['id' => 15, 'sub_institute_id' => self::T6, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager'],
            ['id' => 16, 'sub_institute_id' => self::T6, 'name' => 'Department Head', 'role_key' => 'department_head'],
            ['id' => 17, 'sub_institute_id' => self::T6, 'name' => 'Auditor', 'role_key' => 'auditor'],
            // tenant 7: the HR profile has role_key NULL and the legacy name "HR" (the application host); an "Employee" whose role_key is NULL cannot be resolved at all
            ['id' => 21, 'sub_institute_id' => self::T7, 'name' => 'HR', 'role_key' => null],
            ['id' => 23, 'sub_institute_id' => self::T7, 'name' => 'Employee', 'role_key' => null],
            ['id' => 24, 'sub_institute_id' => self::T7, 'name' => 'HR Executive', 'role_key' => 'hr_executive'],
        ]);
        DB::table('tbluser')->insert([
            ['sub_institute_id' => self::T6, 'user_profile_id' => 13, 'status' => 1],
            ['sub_institute_id' => self::T6, 'user_profile_id' => 13, 'status' => 0],
        ]);

        // Employee 13: view on the six HR-only screens (one row stamped NULL, one with a list - the stamp is never used) and on two screens it keeps
        $n = 0;
        foreach (array_keys(Cmd::EMPLOYEE_HIDE) as $link) {
            $this->rights(13, $this->menu[$link], '1000', $n === 0 ? null : ($n === 1 ? self::T6 . ',' . self::T7 : (string) self::T6));
            $n++;
        }
        $this->rights(13, $this->menu['/module/capability-intelligence/competency-library'], '1000', (string) self::T6);
        $this->rights(13, $this->menu['/module/talent-management/my-capability'], '1000', (string) self::T6);

        // Manager 15: already sees My Capability and My Certifications; Explorer exists with view OFF; Competency Library has view off WITH an individual deny; nothing else
        $this->rights(15, $this->menu['/module/talent-management/my-capability'], '1000', (string) self::T6);
        $this->rights(15, $this->menu['/module/talent-management/my-certifications'], '1000', (string) self::T6);
        $this->rights(15, $this->menu['/module/capability-intelligence/capability-explorer'], '0000', (string) self::T6);
        $this->rights(15, $this->menu['/module/capability-intelligence/competency-library'], '0000', (string) self::T6, 'deny');
        // Manager 16: no rows at all

        // HR Manager 11 views everything the HR Executive follows EXCEPT the register (view off) and the Gap Inbox (no row)
        foreach (array_keys(Cmd::HR_EXECUTIVE_FOLLOWS) as $link) {
            if ($link === '/module/talent-management/certifications') {
                $this->rights(11, $this->menu[$link], '0000', (string) self::T6);
            } elseif ($link !== '/module/lms/training-and-records/capability-gap-inbox') {
                $this->rights(11, $this->menu[$link], '1000', (string) self::T6);
            }
        }
        // tenant 7: the legacy-named HR views the Dashboard and the Competency Library; the "Employee" with no role_key and an Auditor hold rights that must never be touched
        $this->rights(21, $this->menu['/module/capability-intelligence/dashboard'], '1000', (string) self::T7);
        $this->rights(21, $this->menu['/module/capability-intelligence/competency-library'], '1000', null);
        $this->rights(23, $this->menu['/module/capability-intelligence/dashboard'], '1000', (string) self::T7);
        $this->rights(17, $this->menu['/module/capability-intelligence/dashboard'], '1000', (string) self::T6);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    private function rights(int $profile, int $menu, string $vaed, ?string $stamp, ?string $rightView = null): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert([
            'profile_id' => $profile, 'menu_id' => $menu, 'can_view' => (int) $vaed[0], 'can_add' => (int) $vaed[1], 'can_edit' => (int) $vaed[2], 'can_delete' => (int) $vaed[3],
            'sub_institute_id' => $stamp, 'right_view' => $rightView, 'created_at' => now(),
        ]);
    }

    /** one rights row for a profile + screen link (the first), as an array, or null */
    private function row(int $profile, string $link): ?array
    {
        $r = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $this->menu[$link])->orderBy('id')->first();

        return $r ? (array) $r : null;
    }

    private function snapshot(): array
    {
        return DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return array{0:int,1:string} exit code and output */
    private function align(array $args): array
    {
        $code = Artisan::call('capability:align-sidebar-rights', $args + ['--image-dir' => $this->imageDir]);

        return [$code, Artisan::output()];
    }

    public function test_it_is_a_dry_run_unless_apply_and_writes_nothing(): void
    {
        $before = $this->snapshot();

        [$code, $out] = $this->align(['--tenant' => self::T6 . ',' . self::T7]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], glob($this->imageDir . '/*') ?: [], 'a dry run saves no image either');
    }

    public function test_an_employee_loses_exactly_the_six_screens_and_nothing_else(): void
    {
        $this->align(['--tenant' => (string) self::T6, '--apply' => true]);

        foreach (array_keys(Cmd::EMPLOYEE_HIDE) as $link) {
            $row = $this->row(13, $link);
            $this->assertSame(0, (int) $row['can_view'], $link);
            $this->assertSame([0, 0, 0], [(int) $row['can_add'], (int) $row['can_edit'], (int) $row['can_delete']], 'only view is changed: ' . $link);
        }
        // what an employee keeps is untouched
        $this->assertSame(1, (int) $this->row(13, '/module/capability-intelligence/competency-library')['can_view']);
        $this->assertSame(1, (int) $this->row(13, '/module/talent-management/my-capability')['can_view']);
    }

    public function test_managers_gain_what_an_employee_keeps_but_not_plans_and_paths(): void
    {
        $this->align(['--tenant' => (string) self::T6, '--apply' => true]);

        // manager 15: the existing view-off Explorer row is turned on; the two it had stay; two missing rows are inserted view-only with the stamp its other rows carry
        $this->assertSame(1, (int) $this->row(15, '/module/capability-intelligence/capability-explorer')['can_view']);
        $lib = $this->row(15, '/module/capability-intelligence/capability-library');
        $this->assertSame([1, 0, 0, 0, 0, 0], [(int) $lib['can_view'], (int) $lib['can_add'], (int) $lib['can_edit'], (int) $lib['can_delete'], (int) $lib['dashboard_right'], (int) $lib['is_mobile']]);
        $this->assertSame((string) self::T6, $lib['sub_institute_id']);
        $this->assertNotNull($this->row(15, '/module/talent-management/capability-progress'));
        // manager 16 (no rows at all): every one of the six, stamped with the organisation id
        foreach (array_keys(Cmd::MANAGER_ADD) as $link) {
            $this->assertSame(1, (int) $this->row(16, $link)['can_view'], $link);
        }
        $this->assertSame((string) self::T6, $this->row(16, '/module/talent-management/my-capability')['sub_institute_id']);
        // Development & Career Paths is not offered: the server would show a manager every colleague's plans
        $this->assertNull($this->row(15, '/module/talent-management/development-and-career-paths'));
        $this->assertNull($this->row(16, '/module/talent-management/development-and-career-paths'));
    }

    public function test_the_hr_executive_follows_the_hr_manager_of_the_same_organisation_found_through_rolekey(): void
    {
        $this->align(['--tenant' => self::T6 . ',' . self::T7, '--apply' => true]);

        foreach (array_keys(Cmd::HR_EXECUTIVE_FOLLOWS) as $link) {
            $row = $this->row(14, $link);
            if ($link === '/module/talent-management/certifications' || $link === '/module/lms/training-and-records/capability-gap-inbox') {
                $this->assertNull($row, "the HR Manager cannot view it, so the executive does not either: {$link}");
            } else {
                $this->assertSame(1, (int) $row['can_view'], $link);
            }
        }
        // tenant 7: the HR profile has role_key NULL (legacy name "HR"); the executive follows exactly its two screens
        $this->assertSame(1, (int) $this->row(24, '/module/capability-intelligence/dashboard')['can_view']);
        $this->assertSame(1, (int) $this->row(24, '/module/capability-intelligence/competency-library')['can_view']);
        $this->assertNull($this->row(24, '/module/lms/assessments'));
    }

    public function test_a_screen_only_shows_when_its_parents_do_so_the_missing_parents_are_given_view(): void
    {
        $this->align(['--tenant' => (string) self::T6, '--apply' => true]);

        // managers: Capability Intelligence (2) and Talent Management (3) are what their new rows hang under - view-only, stamped like their other rows
        foreach ([15, 16] as $manager) {
            foreach ([2, 3] as $parentId) {
                $row = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $manager)->where('menu_id', $parentId)->first();
                $this->assertNotNull($row, "manager {$manager} needs parent {$parentId}");
                $this->assertSame([1, 0, 0, 0], [(int) $row->can_view, (int) $row->can_add, (int) $row->can_edit, (int) $row->can_delete]);
                $this->assertSame((string) self::T6, $row->sub_institute_id);
            }
        }
        // the HR Executive follows HR on Assessments (under LMS 4) but not on the Gap Inbox, so LMS is given and Training & Records (75) is not
        $this->assertNotNull(DB::table('tblgroupwise_rights_g2g')->where('profile_id', 14)->where('menu_id', 4)->first());
        $this->assertNull(DB::table('tblgroupwise_rights_g2g')->where('profile_id', 14)->where('menu_id', 75)->first());
        // an employee never gains a parent
        $this->assertNull(DB::table('tblgroupwise_rights_g2g')->where('profile_id', 13)->where('menu_id', 2)->first());
    }

    public function test_a_parent_is_not_granted_when_it_would_also_reveal_a_dormant_row(): void
    {
        // profile 16 already holds view on a row under Talent Management (3) that nothing shows today because 3 is not viewable (live: payroll, expenses, attendance rows)
        DB::table('tblmenumaster_g2g')->insert(['id' => 900, 'menu_name' => 'Expense Management', 'access_link' => '/module/x/expenses', 'parent_id' => 3, 'status' => 1]);
        $this->rights(16, 900, '1000', (string) self::T6);

        [, $out] = $this->align(['--tenant' => (string) self::T6, '--apply' => true]);

        $this->assertNull(DB::table('tblgroupwise_rights_g2g')->where('profile_id', 16)->where('menu_id', 3)->first(), 'Talent Management is not granted: it would expose Expense Management');
        $this->assertStringContainsString('NOT granted: it would also reveal Expense Management (900)', $out);
        // the other parent, which reveals nothing else, is still granted
        $this->assertNotNull(DB::table('tblgroupwise_rights_g2g')->where('profile_id', 16)->where('menu_id', 2)->first());
        // and manager 15, who has no such row, gets both
        $this->assertNotNull(DB::table('tblgroupwise_rights_g2g')->where('profile_id', 15)->where('menu_id', 3)->first());
    }

    public function test_an_individual_override_is_never_touched(): void
    {
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 13)->where('menu_id', $this->menu['/module/capability-intelligence/dashboard'])->update(['right_view' => 'allow']);

        [, $out] = $this->align(['--tenant' => (string) self::T6, '--apply' => true]);

        $this->assertSame(1, (int) $this->row(13, '/module/capability-intelligence/dashboard')['can_view'], 'an individual allow still lets the employee in');
        $this->assertStringContainsString('individual allow stays', $out);
        $deny = $this->row(15, '/module/capability-intelligence/competency-library');
        $this->assertSame([0, 'deny'], [(int) $deny['can_view'], $deny['right_view']], 'an individual deny still wins');
        $this->assertStringContainsString('individual deny stays', $out);
    }

    public function test_only_named_organisations_change_and_a_profile_roleKey_cannot_resolve_is_never_touched(): void
    {
        $before = $this->snapshot();

        $this->align(['--tenant' => (string) self::T6, '--apply' => true]);

        // tenant 7 was not named: its HR Executive got nothing
        $this->assertNull($this->row(24, '/module/capability-intelligence/dashboard'));
        // an "Employee" with no role_key cannot be resolved (the legacy names do not include it): untouched even when its organisation IS named
        $this->align(['--tenant' => (string) self::T7, '--apply' => true]);
        $this->assertSame(1, (int) $this->row(23, '/module/capability-intelligence/dashboard')['can_view']);
        // an Auditor is a role this command does not touch
        $this->assertSame(1, (int) $this->row(17, '/module/capability-intelligence/dashboard')['can_view']);
        // rows stamped NULL or with a list were found by profile + menu: the employee's first two screens (NULL, list) changed like the others
        $this->assertSame(0, (int) $this->row(13, array_keys(Cmd::EMPLOYEE_HIDE)[0])['can_view']);
        $this->assertSame(0, (int) $this->row(13, array_keys(Cmd::EMPLOYEE_HIDE)[1])['can_view']);
        $this->assertNotSame($before, $this->snapshot());
    }

    public function test_rollback_puts_back_exactly_what_was_changed_and_leaves_an_edited_inserted_row(): void
    {
        $before = $this->snapshot();
        $this->align(['--tenant' => self::T6 . ',' . self::T7, '--apply' => true]);
        $images = glob($this->imageDir . '/*-before.json') ?: [];
        $this->assertCount(1, $images);
        $this->assertNotSame($before, $this->snapshot());

        // somebody gave the executive's new Dashboard row add rights after the run: the rollback must not delete that row
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 14)->where('menu_id', $this->menu['/module/capability-intelligence/dashboard'])->update(['can_add' => 1]);

        [$code] = $this->align(['--rollback' => $images[0], '--apply' => true]);
        $this->assertSame(0, $code);

        $after = $this->snapshot();
        $keptRow = array_values(array_filter($after, fn ($r) => (int) $r['profile_id'] === 14 && (int) $r['menu_id'] === $this->menu['/module/capability-intelligence/dashboard']));
        $this->assertCount(1, $keptRow, 'the edited inserted row stays');
        // every row that existed before is exactly as it was; the only extra row is the edited one
        $this->assertSame($before, array_values(array_filter($after, fn ($r) => (int) $r['id'] !== (int) $keptRow[0]['id'])));
    }

    public function test_apply_needs_named_organisations_and_a_second_run_changes_nothing(): void
    {
        [$code] = $this->align(['--apply' => true]);
        $this->assertSame(2, $code, '--apply without --tenant is refused');
        [$code] = $this->align(['--all' => true, '--apply' => true]);
        $this->assertSame(2, $code, '--all is a dry run only');

        $this->align(['--tenant' => self::T6 . ',' . self::T7, '--apply' => true]);
        $afterFirst = $this->snapshot();
        [, $out] = $this->align(['--tenant' => self::T6 . ',' . self::T7, '--apply' => true]);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($afterFirst, $this->snapshot());
    }

    public function test_it_refuses_when_a_screen_has_no_single_menu_row(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', $this->menu['/module/lms/assessments'])->delete();

        [$code, $out] = $this->align(['--tenant' => (string) self::T6, '--apply' => true]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('There is no menu row with the address /module/lms/assessments', $out);
        $this->assertSame(1, (int) $this->row(13, '/module/capability-intelligence/dashboard')['can_view'], 'nothing was written');
    }
}
