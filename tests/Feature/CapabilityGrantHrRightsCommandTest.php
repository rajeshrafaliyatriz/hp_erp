<?php

namespace Tests\Feature;

use App\Console\Commands\CapabilityGrantHrRightsCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Giving the HR Manager add / edit / delete on the six Capability screens (decisions DEC22a / DEC22b, 5 Dec 2026), so the matrix lock does not stop HR working.
 *
 * `php artisan capability:grant-hr-rights` is a dry run unless --apply, is additive (only a 0 becomes a 1 on can_add / can_edit / can_delete), finds the HR Manager THROUGH RoleKey (the legacy name
 * "HR" where role_key is NULL, as on the application host), finds rows by profile + menu only (the tenant stamp on a rights row is text, NULL or a list), never inserts a row and never turns on
 * can_view, saves a before-image first, and can put back exactly what it changed. Runs on in-memory tables with sentinel ids.
 */
class CapabilityGrantHrRightsCommandTest extends TestCase
{
    private const T6 = 6601;

    private const T7 = 6602;

    private const T8 = 6603;

    /** menu ids by link, in the order of CapabilityGrantHrRightsCommand::SCREENS */
    private array $menus = [];

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->imageDir = sys_get_temp_dir() . '/grant-hr-rights-test-' . bin2hex(random_bytes(4));

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('menu_name')->nullable();
            $t->string('access_link')->nullable();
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
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        $i = 301;
        foreach (array_keys(CapabilityGrantHrRightsCommand::SCREENS) as $link) {
            DB::table('tblmenumaster_g2g')->insert(['id' => $i, 'menu_name' => $link, 'access_link' => $link, 'status' => 1]);
            $this->menus[$link] = $i++;
        }

        // tenant 6: HR (role_key set), Admin, Employee, HR Executive (no rows)
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 11, 'sub_institute_id' => self::T6, 'name' => 'HR', 'role_key' => 'hr_manager'],
            ['id' => 12, 'sub_institute_id' => self::T6, 'name' => 'Admin', 'role_key' => 'administrator'],
            ['id' => 13, 'sub_institute_id' => self::T6, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 14, 'sub_institute_id' => self::T6, 'name' => 'HR Executive', 'role_key' => 'hr_executive'],
            // tenant 7: HR whose role_key is NULL (the application host) - found through the legacy name; its rows are stamped NULL / the tenant / a list, like live
            ['id' => 21, 'sub_institute_id' => self::T7, 'name' => 'HR', 'role_key' => null],
            // tenant 8: a department-style profile whose name merely contains "hr"
            ['id' => 31, 'sub_institute_id' => self::T8, 'name' => 'HR Interns', 'role_key' => null],
        ]);
        DB::table('tbluser')->insert([
            ['sub_institute_id' => self::T6, 'user_profile_id' => 11, 'status' => 1],
            ['sub_institute_id' => self::T6, 'user_profile_id' => 11, 'status' => 0],
            ['sub_institute_id' => self::T7, 'user_profile_id' => 21, 'status' => 1],
        ]);

        foreach ($this->menus as $link => $menuId) {
            $this->row(11, $menuId, '1000', (string) self::T6);                      // HR t6: view only on all six
            $this->row(12, $menuId, '1111', (string) self::T6);                      // Admin: full
            $this->row(13, $menuId, '1000', (string) self::T6);                      // Employee: view only
            $this->row(21, $menuId, '1000', $menuId % 2 === 0 ? null : (string) self::T7);   // HR t7: stamp NULL on some rows, the tenant on the others
            $this->row(31, $menuId, '1000', (string) self::T8);                      // "HR Interns": must NOT be treated as the HR Manager
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    private function row(int $profile, int $menu, string $vaed, ?string $stamp, array $individual = []): int
    {
        return (int) DB::table('tblgroupwise_rights_g2g')->insertGetId(array_merge([
            'menu_id' => $menu, 'profile_id' => $profile, 'can_view' => (int) $vaed[0], 'can_add' => (int) $vaed[1], 'can_edit' => (int) $vaed[2], 'can_delete' => (int) $vaed[3], 'sub_institute_id' => $stamp,
        ], $individual));
    }

    /** @return array<int,array<string,mixed>> every rights row, by id */
    private function snapshot(): array
    {
        return DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->keyBy('id')->all();
    }

    private function letters(int $profile, int $menu): string
    {
        $r = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menu)->first();

        return $r ? ((int) $r->can_view ? 'v' : '-') . ((int) $r->can_add ? 'a' : '-') . ((int) $r->can_edit ? 'e' : '-') . ((int) $r->can_delete ? 'd' : '-') : 'none';
    }

    private function run_(array $args)
    {
        return $this->artisan('capability:grant-hr-rights', array_merge(['--image-dir' => $this->imageDir], $args));
    }

    public function test_a_dry_run_is_the_default_and_writes_nothing(): void
    {
        $before = $this->snapshot();

        $this->run_(['--tenant' => '6601,6602'])->expectsOutputToContain('DRY RUN (nothing is written)')->expectsOutputToContain('12 row(s) would change')->assertExitCode(0);

        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(is_dir($this->imageDir), 'a dry run saves no image');
    }

    public function test_apply_gives_the_hr_manager_add_edit_delete_where_it_could_already_view(): void
    {
        $this->run_(['--tenant' => '6601,6602', '--apply' => true])->expectsOutputToContain('DONE: 12 row(s) changed')->assertExitCode(0);

        foreach ($this->menus as $menu) {
            $this->assertSame('vaed', $this->letters(11, $menu), 'HR tenant 6');
            $this->assertSame('vaed', $this->letters(21, $menu), 'HR tenant 7 - found through the legacy name, role_key is NULL');
        }
    }

    public function test_nobody_else_is_touched(): void
    {
        $before = $this->snapshot();
        $this->run_(['--tenant' => '6601,6602,6603', '--apply' => true])->assertExitCode(0);
        $after = $this->snapshot();

        foreach ($before as $id => $row) {
            if (in_array((int) $row['profile_id'], [12, 13, 31], true)) {
                $this->assertSame($row, $after[$id], 'profile ' . $row['profile_id'] . ' (admin, employee, "HR Interns") must not change');
            }
        }
        $this->assertSame('none', $this->letters(14, reset($this->menus)), 'the HR Executive had no rows and gets none');
    }

    public function test_it_never_inserts_a_row_and_never_turns_on_view(): void
    {
        $firstMenu = reset($this->menus);
        $lastMenu = end($this->menus);
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 11)->where('menu_id', $firstMenu)->delete();                              // HR cannot even see this screen: no row
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 11)->where('menu_id', $lastMenu)->update(['can_view' => 0]);               // a row with view switched off
        $rows = DB::table('tblgroupwise_rights_g2g')->count();

        $this->run_(['--tenant' => '6601', '--apply' => true])->expectsOutputToContain('4 row(s) changed')->assertExitCode(0);

        $this->assertSame($rows, DB::table('tblgroupwise_rights_g2g')->count(), 'no row was inserted');
        $this->assertSame('none', $this->letters(11, $firstMenu));
        $this->assertSame('----', $this->letters(11, $lastMenu), 'view stays off and nothing is granted on it');
    }

    public function test_an_individual_deny_is_left_exactly_as_it_is(): void
    {
        $menu = reset($this->menus);
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 11)->where('menu_id', $menu)->update(['right_edit' => 'deny']);

        $this->run_(['--tenant' => '6601', '--apply' => true])->assertExitCode(0);

        $row = DB::table('tblgroupwise_rights_g2g')->where('profile_id', 11)->where('menu_id', $menu)->first();
        $this->assertSame('deny', $row->right_edit, 'the individual override is never touched (deny still wins at the gate)');
        $this->assertSame([1, 1, 1], [(int) $row->can_add, (int) $row->can_edit, (int) $row->can_delete]);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->run_(['--tenant' => '6601,6602', '--apply' => true])->assertExitCode(0);
        $after = $this->snapshot();

        $this->run_(['--tenant' => '6601,6602', '--apply' => true])->expectsOutputToContain('Nothing to do')->assertExitCode(0);

        $this->assertSame($after, $this->snapshot());
    }

    public function test_a_tenant_nobody_named_is_not_touched(): void
    {
        $this->run_(['--tenant' => '6601', '--apply' => true])->assertExitCode(0);

        foreach ($this->menus as $menu) {
            $this->assertSame('vaed', $this->letters(11, $menu));
            $this->assertSame('v---', $this->letters(21, $menu), 'tenant 7 was not named');
        }
    }

    public function test_every_duplicate_row_of_a_profile_and_screen_is_changed(): void
    {
        $menu = reset($this->menus);
        $this->row(11, $menu, '1000', null);   // a second, NULL-stamped row for the same profile + screen

        $this->run_(['--tenant' => '6601', '--apply' => true])->assertExitCode(0);

        $letters = DB::table('tblgroupwise_rights_g2g')->where('profile_id', 11)->where('menu_id', $menu)->get()->map(fn ($r) => (int) $r->can_add . (int) $r->can_edit . (int) $r->can_delete)->all();
        $this->assertSame(['111', '111'], $letters, 'whichever row the gate prefers, it now holds the rights');
    }

    public function test_apply_needs_named_organisations_and_all_is_a_dry_run_only(): void
    {
        $before = $this->snapshot();

        $this->run_(['--apply' => true])->assertExitCode(2);
        $this->run_(['--all' => true, '--apply' => true])->assertExitCode(2);
        $this->run_(['--tenant' => 'six', '--apply' => true])->assertExitCode(2);

        $this->assertSame($before, $this->snapshot());
        $this->run_(['--all' => true])->expectsOutputToContain('DRY RUN')->assertExitCode(0);
    }

    public function test_all_cannot_be_applied_even_when_organisations_are_also_named(): void
    {
        $before = $this->snapshot();

        $this->run_(['--all' => true, '--tenant' => '6601', '--apply' => true])->expectsOutputToContain('--all is a dry run only')->assertExitCode(2);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_screen_that_cannot_be_found_stops_everything(): void
    {
        DB::table('tblmenumaster_g2g')->where('access_link', '/module/lms/assessments')->delete();
        $before = $this->snapshot();

        $this->run_(['--tenant' => '6601', '--apply' => true])->expectsOutputToContain('There is no menu row with the address /module/lms/assessments')->assertExitCode(2);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_before_image_is_saved_first_and_rollback_puts_back_exactly_what_was_there(): void
    {
        $original = $this->snapshot();

        $this->run_(['--tenant' => '6601,6602', '--apply' => true])->assertExitCode(0);
        $images = glob($this->imageDir . '/grant-hr-rights-*-before.json') ?: [];
        $this->assertCount(1, $images, 'one before-image');
        $this->assertCount(1, glob($this->imageDir . '/grant-hr-rights-*-summary.json') ?: [], 'and a summary');
        $this->assertNotSame($original, $this->snapshot());

        $this->run_(['--rollback' => $images[0]])->expectsOutputToContain('DRY RUN')->assertExitCode(0);
        $this->assertNotSame($original, $this->snapshot(), 'a rollback dry run changes nothing');

        $this->run_(['--rollback' => $images[0], '--apply' => true])->expectsOutputToContain('DONE: 12 row(s) put back')->assertExitCode(0);
        $this->assertSame($original, $this->snapshot());
    }

    public function test_a_rollback_refuses_a_file_that_is_not_one_of_its_images(): void
    {
        @mkdir($this->imageDir, 0775, true);
        file_put_contents($this->imageDir . '/nonsense.json', json_encode(['format' => 'something-else']));

        $this->run_(['--rollback' => $this->imageDir . '/nonsense.json', '--apply' => true])->expectsOutputToContain('is not a before-image written by this command')->assertExitCode(2);
    }

    public function test_it_refuses_a_connection_that_does_not_exist(): void
    {
        $this->run_(['--tenant' => '6601', '--connection' => 'no_such_connection'])->expectsOutputToContain("There is no database connection named 'no_such_connection'")->assertExitCode(2);
    }
}
