<?php

namespace Tests\Feature\TaskManagement;

use App\Services\TaskManagement\TaskCreateRight;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `task-management:grant-create-right` on a world shaped like the real tables (31 Dec 2026): the owner said "tick Add for the administrators, HR and the managers".
 *
 *   org 6   97401 Admin (administrator)             row, Add off              -> Add turned on (the matrix tells the truth)
 *           97402 HR (hr_manager)                    row, view on, Add off     -> Add turned on; view, edit, delete untouched
 *           97403 Employee (employee)                row, view on, Add off     -> never touched
 *           97404 Reporting Manager                  NO row on this screen     -> a new ADD-ONLY row, stamped like its other rows ('6,7')
 *           97405 Department Head                    no rows at all            -> a new ADD-ONLY row, stamped with the organisation
 *           97406 Executive                          row, Add off, individual DENY -> never touched, listed
 *           97407 Auditor                            no row                    -> never touched
 *           97408 "HR", role_key NULL (legacy name)  no row                    -> a new ADD-ONLY row (RoleKey resolves the legacy name)
 *           97409 "Reporting Manager", role_key NULL no row                    -> never touched (RoleKey cannot resolve it)
 *           97410 HR, deleted                        row, Add off              -> never touched
 *   org 7   97411 Admin                              no row                    -> NO row added (an administrator always holds it)
 *           97412 HR Executive                       row, Add already on       -> already right
 *           97413 Department Head                    TWO rows (legacy NULL stamp, the organisation's own '7'), both Add off -> the organisation's own row is ticked (the one MenuRight::can reads)
 *
 * Profile ids 97401 and up are used by no other test: RoleKey caches a profile's role for the life of the process.
 */
class TaskManagementGrantCreateRightCommandTest extends TestCase
{
    use BuildsRightsTables;

    private int $menu;

    private int $otherMenu;

    private string $images;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRightsTables();

        foreach (['tbluserprofilemaster', 'tbluser'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('tbluserprofilemaster', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });

        $this->menu = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Task Management Dashboard', 'access_link' => TaskCreateRight::ACCESS_LINK]);
        $this->otherMenu = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'My Tasks', 'access_link' => '/module/task-management/my-tasks']);
        $this->forgetRowIds();

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 97401, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 6, 'deleted_at' => null],
            ['id' => 97402, 'name' => 'HR', 'role_key' => 'hr_manager', 'sub_institute_id' => 6, 'deleted_at' => null],
            ['id' => 97403, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 6, 'deleted_at' => null],
            ['id' => 97404, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager', 'sub_institute_id' => 6, 'deleted_at' => null],
            ['id' => 97405, 'name' => 'Department Head', 'role_key' => 'department_head', 'sub_institute_id' => 6, 'deleted_at' => null],
            ['id' => 97406, 'name' => 'Executive', 'role_key' => 'executive', 'sub_institute_id' => 6, 'deleted_at' => null],
            ['id' => 97407, 'name' => 'Auditor', 'role_key' => 'auditor', 'sub_institute_id' => 6, 'deleted_at' => null],
            ['id' => 97408, 'name' => 'HR', 'role_key' => null, 'sub_institute_id' => 6, 'deleted_at' => null],
            ['id' => 97409, 'name' => 'Reporting Manager', 'role_key' => null, 'sub_institute_id' => 6, 'deleted_at' => null],
            ['id' => 97410, 'name' => 'HR', 'role_key' => 'hr_manager', 'sub_institute_id' => 6, 'deleted_at' => '2026-01-01 00:00:00'],
            ['id' => 97411, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 7, 'deleted_at' => null],
            ['id' => 97412, 'name' => 'HR Executive', 'role_key' => 'hr_executive', 'sub_institute_id' => 7, 'deleted_at' => null],
            ['id' => 97413, 'name' => 'Department Head', 'role_key' => 'department_head', 'sub_institute_id' => 7, 'deleted_at' => null],
        ]);
        // two active people in HR, one who has left, one manager
        DB::table('tbluser')->insert([
            ['user_profile_id' => 97402, 'status' => 1], ['user_profile_id' => 97402, 'status' => 1], ['user_profile_id' => 97402, 'status' => 0],
            ['user_profile_id' => 97404, 'status' => 1],
        ]);

        $this->row(97401, $this->menu, '6', view: 1);
        $this->row(97402, $this->menu, '6', view: 1);
        $this->row(97402, $this->otherMenu, '6', view: 1);
        $this->row(97403, $this->menu, '6', view: 1);
        $this->row(97404, $this->otherMenu, '6,7', view: 1);   // another screen's row: tells the stamp, and must stay as it is
        $this->row(97406, $this->menu, '6', view: 1, rightAdd: 'deny');
        $this->row(97410, $this->menu, '6', view: 1);
        $this->row(97412, $this->menu, '7', view: 1, add: 1);
        $this->row(97413, $this->menu, null, view: 1);         // legacy row, no organisation stamp
        $this->row(97413, $this->menu, '7', view: 1);          // the organisation's own row

        $this->images = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tcr_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->images . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->images);
        $this->dropRightsTables();
        foreach (['tbluserprofilemaster', 'tbluser'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function row(int $profile, int $menu, ?string $stamp, int $view = 0, int $add = 0, ?string $rightAdd = null): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => $profile, 'menu_id' => $menu, 'sub_institute_id' => $stamp, 'can_view' => $view, 'can_add' => $add, 'right_add' => $rightAdd]);
    }

    /** @return array<int, array<string,mixed>> every rights row, by id, as it is now */
    private function rights(): array
    {
        return DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->keyBy('id')->all();
    }

    /** @return array<string,mixed>|null the one row of this profile on the screen, or null */
    private function rowOf(int $profile, ?string $stamp = '*'): ?array
    {
        $rows = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $this->menu)->where('profile_id', $profile)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        if ($stamp !== '*') {
            $rows = array_values(array_filter($rows, fn ($r) => $r['sub_institute_id'] === $stamp));
        }

        return $rows[0] ?? null;
    }

    private function tick(array $arguments = []): string
    {
        $status = Artisan::call('task-management:grant-create-right', $arguments + ['--image-dir' => $this->images]);
        $output = Artisan::output();
        $this->assertContains($status, [0, 1], 'the command ended with an unexpected status: ' . $output);

        return $output;
    }

    private function holds(int $profile, int $tenant): bool
    {
        return (new TaskCreateRight())->holds((object) ['id' => 1, 'user_profile_id' => $profile, 'sub_institute_id' => $tenant], $tenant);
    }

    private function images(): array
    {
        return glob($this->images . DIRECTORY_SEPARATOR . '*-before.json') ?: [];
    }

    public function test_a_dry_run_writes_nothing_and_says_what_it_would_do(): void
    {
        $before = $this->rights();

        $out = $this->tick(['--all' => true]);

        $this->assertSame($before, $this->rights(), 'a dry run must not write a single rights row');
        $this->assertSame([], $this->images(), 'a dry run saves no before-image');
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertStringContainsString('profile 97402 "HR" (hr_manager, 2 active user(s)): Add turned on', $out);
        $this->assertStringContainsString('profile 97404 "Reporting Manager" (reporting_manager, 1 active user(s)): new ADD-ONLY row', $out);
        $this->assertStringContainsString('profile 97406 "Executive" (executive, 0 active user(s)): NOT changed: an individual deny', $out);
        $this->assertStringContainsString('profile 97411 "Admin" (administrator, 0 active user(s)): no row, none added', $out);
        $this->assertStringContainsString('profile 97412 "HR Executive" (hr_executive, 0 active user(s)): already right', $out);
        $this->assertStringNotContainsString('97403', $out, 'an employee is not even listed');
        $this->assertStringNotContainsString('97407', $out, 'an auditor is not even listed');
        $this->assertStringNotContainsString('97409', $out, 'a profile no role can be read from is not even listed');
        $this->assertStringNotContainsString('97410', $out, 'a deleted profile is not even listed');
    }

    public function test_apply_ticks_add_only_for_the_named_roles_and_changes_nothing_else(): void
    {
        $before = $this->rights();
        $this->assertFalse($this->holds(97402, 6));
        $this->assertFalse($this->holds(97404, 6));

        $this->tick(['--tenant' => '6,7', '--apply' => true]);

        $now = $this->rights();
        // rows that existed: only can_add (and only where it was off) changed
        foreach ($before as $id => $was) {
            $is = $now[$id];
            $changed = array_keys(array_diff_assoc($is, $was));
            $this->assertSame([], array_diff($changed, ['can_add']), "row {$id} changed more than can_add: " . implode(',', $changed));
        }
        $this->assertSame(1, (int) $this->rowOf(97401)['can_add'], 'an administrator row is ticked so the matrix tells the truth');
        $hr = $this->rowOf(97402);
        $this->assertSame([1, 1, 0, 0], [(int) $hr['can_add'], (int) $hr['can_view'], (int) $hr['can_edit'], (int) $hr['can_delete']], 'HR: Add on, view kept, edit and delete untouched');
        $this->assertSame(0, (int) $this->rowOf(97403)['can_add'], 'an employee is never ticked');
        $this->assertSame(0, (int) $this->rowOf(97406)['can_add'], 'an individual deny is never overridden');
        $this->assertSame('deny', $this->rowOf(97406)['right_add']);
        $this->assertSame(0, (int) $this->rowOf(97410)['can_add'], 'a deleted profile is never ticked');
        $this->assertSame(1, (int) $this->rowOf(97412)['can_add']);
        // two rows: the organisation's own stamped row is the one ticked, the legacy one is left
        $this->assertSame(1, (int) $this->rowOf(97413, '7')['can_add']);
        $this->assertSame(0, (int) $this->rowOf(97413, null)['can_add'], 'the legacy NULL-stamp row is not the one MenuRight::can reads, so it is left alone');

        // new rows: ADD ONLY, stamped like the profile's other rows (else the organisation), and nothing for the roles that must not get one
        foreach ([97404 => '6,7', 97405 => '6', 97408 => '6'] as $profile => $stamp) {
            $row = $this->rowOf($profile);
            $this->assertNotNull($row, "profile {$profile} should have a new row");
            $this->assertSame([0, 1, 0, 0, 0, 0], [(int) $row['can_view'], (int) $row['can_add'], (int) $row['can_edit'], (int) $row['can_delete'], (int) $row['dashboard_right'], (int) $row['is_mobile']], "profile {$profile}: add only");
            $this->assertSame($stamp, $row['sub_institute_id'], "profile {$profile}: stamp");
            $this->assertNull($row['right_add']);
        }
        foreach ([97407, 97409, 97411] as $profile) {
            $this->assertNull($this->rowOf($profile), "profile {$profile} must get no row");
        }
        $this->assertSame(count($before) + 3, count($now), 'exactly three rows were added');

        // and it is the product's own decision that says so
        foreach ([[97401, 6], [97402, 6], [97404, 6], [97405, 6], [97408, 6], [97412, 7], [97413, 7]] as [$profile, $tenant]) {
            $this->assertTrue($this->holds($profile, $tenant), "profile {$profile} should hold the right now");
        }
        foreach ([[97403, 6], [97406, 6], [97407, 6], [97409, 6], [97410, 6]] as [$profile, $tenant]) {
            $this->assertFalse($this->holds($profile, $tenant), "profile {$profile} must not hold the right");
        }
        $this->assertTrue($this->holds(97411, 7), 'an administrator without any row still holds it: the product says so, not the row');
    }

    public function test_the_apply_run_reads_its_own_work_back_and_a_second_run_changes_nothing(): void
    {
        $out = $this->tick(['--tenant' => '6,7', '--apply' => true]);

        $this->assertStringContainsString('DONE: 3 row(s) updated, 3 row(s) inserted, 0 skipped', $out);
        $this->assertStringContainsString('0 left to do, 1 waiting for a person', $out);
        $this->assertCount(1, $this->images());
        $again = $this->rights();

        $second = $this->tick(['--tenant' => '6,7', '--apply' => true]);

        $this->assertStringContainsString('Nothing to do', $second);
        $this->assertSame($again, $this->rights(), 'a second run changes nothing');
        $this->assertCount(1, $this->images(), 'a second run saves no second before-image');
    }

    public function test_apply_needs_named_organisations_and_never_runs_on_all(): void
    {
        $before = $this->rights();

        $this->assertSame(2, Artisan::call('task-management:grant-create-right', ['--apply' => true, '--image-dir' => $this->images]), 'no organisation named');
        $this->assertSame(2, Artisan::call('task-management:grant-create-right', ['--apply' => true, '--all' => true, '--image-dir' => $this->images]), '--all is a dry run only');
        $this->assertSame($before, $this->rights());
    }

    public function test_it_does_nothing_when_the_screen_has_no_single_row(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'A second copy', 'access_link' => TaskCreateRight::ACCESS_LINK]);
        $this->forgetRowIds();
        $before = $this->rights();

        $status = Artisan::call('task-management:grant-create-right', ['--tenant' => '6', '--apply' => true, '--image-dir' => $this->images]);

        $this->assertSame(2, $status);
        $this->assertStringContainsString('exactly one is needed', Artisan::output());
        $this->assertSame($before, $this->rights());
    }

    public function test_rollback_puts_the_rights_back_exactly_and_leaves_a_row_somebody_edited_since(): void
    {
        $original = $this->rights();
        $this->tick(['--tenant' => '6,7', '--apply' => true]);
        $image = $this->images()[0];

        $dry = $this->tick(['--rollback' => $image]);
        $this->assertStringContainsString('DRY RUN', $dry);
        $this->assertNotSame($original, $this->rights(), 'a dry rollback writes nothing');
        $this->assertTrue($this->holds(97402, 6));

        // somebody opened the new row of the Reporting Manager in Role and Permissions and gave it view too: it is theirs now
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 97404)->where('menu_id', $this->menu)->update(['can_view' => 1]);
        // and ticked Edit on a row this command had ticked
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 97402)->where('menu_id', $this->menu)->update(['can_edit' => 1]);

        $out = $this->tick(['--rollback' => $image, '--apply' => true]);

        $this->assertStringContainsString('DONE: 3 row(s) put back', $out);
        $this->assertStringContainsString('2 inserted row(s) removed', $out);
        $now = $this->rights();
        $this->assertSame(1, (int) $this->rowOf(97404)['can_view'], 'an edited inserted row stays');
        $this->assertNull($this->rowOf(97405), 'an untouched inserted row is removed');
        $this->assertNull($this->rowOf(97408));
        $this->assertSame(0, (int) $this->rowOf(97402)['can_add'], 'the ticked row goes back to off');
        $this->assertSame(1, (int) $this->rowOf(97402)['can_edit'], 'what somebody ticked since is theirs');
        $this->assertSame(0, (int) $this->rowOf(97401)['can_add']);
        $this->assertSame(0, (int) $this->rowOf(97413, '7')['can_add']);
        $this->assertSame(1, (int) $this->rowOf(97412)['can_add'], 'a row that was already right was never in the image');
        $this->assertCount(count($original) + 1, $now, 'only the edited new row is left');
    }

    public function test_rollback_refuses_an_image_from_another_database_and_a_file_that_is_not_an_image(): void
    {
        $this->tick(['--tenant' => '6,7', '--apply' => true]);
        $image = $this->images()[0];
        $json = json_decode((string) file_get_contents($image), true);
        $json['where'] = ['host' => 'somewhere.else', 'database' => 'other'];
        $foreign = $this->images . DIRECTORY_SEPARATOR . 'foreign-before.json';
        file_put_contents($foreign, json_encode($json));
        $after = $this->rights();

        $this->assertSame(2, Artisan::call('task-management:grant-create-right', ['--rollback' => $foreign, '--apply' => true]));
        $this->assertStringContainsString('belong to that database only', Artisan::output());
        file_put_contents($foreign, '{"format":"something-else"}');
        $this->assertSame(2, Artisan::call('task-management:grant-create-right', ['--rollback' => $foreign, '--apply' => true]));
        $this->assertStringContainsString('is not a before-image', Artisan::output());
        $this->assertSame($after, $this->rights());
    }

    public function test_it_records_nothing_and_touches_no_menu_row(): void
    {
        $menus = DB::table('tblmenumaster_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->tick(['--tenant' => '6,7', '--apply' => true]);

        $this->assertSame($menus, DB::table('tblmenumaster_g2g')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'a menu row is never changed (status 0 on a menu wipes its rights on the next save)');
        $this->assertSame(4, (int) DB::table('tbluser')->count(), 'nothing else was written');
    }
}
