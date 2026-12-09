<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * LMS-006: Employee profiles lose VIEW on the three LMS Administration menus, and nothing else changes.
 */
class LmsCleanupEmployeeAdminRightsCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('access_link')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->string('sub_institute_id')->nullable();
            $t->string('right_view')->nullable();
        });

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 76, 'access_link' => '/module/lms/administration'],
            ['id' => 84, 'access_link' => '/module/lms/administration/course-builder'],
            ['id' => 85, 'access_link' => '/module/lms/administration/administration-and-governance'],
            ['id' => 209, 'access_link' => '/module/lms/learning/my-learning'],
        ]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 6],
            ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 7],
            ['id' => 3, 'name' => 'HR', 'role_key' => 'hr_manager', 'sub_institute_id' => 6],
            ['id' => 4, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 6],
            ['id' => 5, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 6],
        ]);
        foreach ([1, 2, 3, 4, 5] as $profile) {
            foreach ([76, 84, 85, 209] as $menu) {
                DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $menu, 'profile_id' => $profile, 'can_view' => 1, 'sub_institute_id' => (string) DB::table('tbluserprofilemaster')->where('id', $profile)->value('sub_institute_id')]);
            }
        }
        // profile 5 carries an individual override on Course Builder: reported, never changed
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 5)->where('menu_id', 84)->update(['right_view' => 'allow']);

        $this->dir = sys_get_temp_dir() . '/lms-cleanup-' . uniqid();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function canView(int $profile, int $menu): int
    {
        return (int) DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menu)->value('can_view');
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->artisan('lms:cleanup-employee-admin-rights', ['--tenant' => '6', '--image-dir' => $this->dir])->assertExitCode(0);

        $this->assertSame(1, $this->canView(1, 84));
        $this->assertSame([], glob($this->dir . '/*') ?: []);
    }

    public function test_apply_needs_a_tenant_and_refuses_all(): void
    {
        $this->artisan('lms:cleanup-employee-admin-rights', ['--apply' => true, '--image-dir' => $this->dir])->assertExitCode(1);
        $this->artisan('lms:cleanup-employee-admin-rights', ['--apply' => true, '--all' => true, '--image-dir' => $this->dir])->assertExitCode(1);
        $this->assertSame(1, $this->canView(1, 84));
    }

    public function test_apply_takes_the_three_admin_menus_from_employees_of_that_tenant_only(): void
    {
        $this->artisan('lms:cleanup-employee-admin-rights', ['--tenant' => '6', '--apply' => true, '--image-dir' => $this->dir])->assertExitCode(0);

        foreach ([76, 84, 85] as $menu) {
            $this->assertSame(0, $this->canView(1, $menu), "employee of tenant 6 loses menu {$menu}");
            $this->assertSame(1, $this->canView(2, $menu), 'employee of tenant 7 is untouched');
            $this->assertSame(1, $this->canView(3, $menu), 'HR is untouched');
            $this->assertSame(1, $this->canView(4, $menu), 'the administrator is untouched');
        }
        $this->assertSame(1, $this->canView(1, 209), 'My Learning stays');
        $this->assertSame(1, $this->canView(5, 84), 'an individual override is reported, not changed');
        $this->assertSame(0, $this->canView(5, 76), 'the other rows of that profile still change');
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->artisan('lms:cleanup-employee-admin-rights', ['--tenant' => '6', '--apply' => true, '--image-dir' => $this->dir])->assertExitCode(0);
        $before = DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->toJson();
        $this->artisan('lms:cleanup-employee-admin-rights', ['--tenant' => '6', '--apply' => true, '--image-dir' => $this->dir])->assertExitCode(0);

        $this->assertSame($before, DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->toJson());
    }

    public function test_the_rollback_puts_back_exactly_what_the_image_recorded(): void
    {
        $original = DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->toJson();
        $this->artisan('lms:cleanup-employee-admin-rights', ['--tenant' => '6', '--apply' => true, '--image-dir' => $this->dir])->assertExitCode(0);
        $image = glob($this->dir . '/before-image-*.json')[0];

        $this->artisan('lms:cleanup-employee-admin-rights', ['--rollback' => $image, '--apply' => true])->assertExitCode(0);

        $this->assertSame($original, DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->toJson());
    }
}
