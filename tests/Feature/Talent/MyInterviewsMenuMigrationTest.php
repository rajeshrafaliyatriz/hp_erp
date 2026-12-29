<?php

namespace Tests\Feature\Talent;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE MENU ROW AND THE RIGHTS OF "MY INTERVIEWS" (`2027_02_04_080000_add_my_interviews_menu_and_rights`, Talent interviewer programme wave 1, 26 Dec 2026): a DATA migration, run on sqlite
 * (the PHPUnit database) with the three tables it touches, exactly as the lead will run it on a host. It is never applied by the builder; this is the only place it runs.
 *
 * EXPECTED, written before the assertions:
 *   the row      one leaf "My Interviews" at /module/talent-management/my-interviews, level 2, visible (status 1), under the Talent Management module row (found by its link), at the END of that
 *                module's children; the id is the one the table gives it; no other row of the table changes
 *   the rights   VIEW and nothing else for every profile that can open Talent Management (a view right on the module row), matched on the right and not on `role_key` (a NULL role key is
 *                let in); never for a profile that cannot open the module, never for a deleted profile, never over a row that exists; the module row itself is never granted
 *   twice        a second run changes nothing; a profile that can open the module since is picked up; a right somebody set is left exactly as it is
 *   the parent   found by link, else by the id it has on both hosts; with neither, nothing is written (the whole run is one transaction) and the run says why
 *   down()       removes exactly what up() wrote: the view-only rights and the row; a right an administrator has changed since stays, and so does the row it belongs to; the siblings are not moved
 *   no host      a host without the menu tables is left alone (no error)
 */
class MyInterviewsMenuMigrationTest extends TestCase
{
    private const MIGRATION = '2027_02_04_080000_add_my_interviews_menu_and_rights';

    private const LINK = '/module/talent-management/my-interviews';

    private const MODULE = '/module/talent-management';

    /** @var array<string, int> profile name => id */
    private array $profile = [];

    protected function setUp(): void
    {
        parent::setUp();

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
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->tinyInteger('dashboard_right')->default(0);
            $t->tinyInteger('is_mobile')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        // Talent Management with the screens it has, and another module with screens of its own (they must not move)
        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 3, 'menu_name' => 'Talent Management', 'parent_id' => 0, 'level' => 1, 'access_link' => self::MODULE, 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => null],
            ['id' => 46, 'menu_name' => 'Talent Dashboard', 'parent_id' => 3, 'level' => 2, 'access_link' => self::MODULE . '/talent-dashboard', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null],
            ['id' => 47, 'menu_name' => 'Recruitment', 'parent_id' => 3, 'level' => 2, 'access_link' => self::MODULE . '/recruitment', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null],
            ['id' => 178, 'menu_name' => 'Administration', 'parent_id' => 3, 'level' => 2, 'access_link' => self::MODULE . '/administration', 'status' => 1, 'sort_order' => 16, 'sub_institute_id' => null],
            ['id' => 10, 'menu_name' => 'Task Management', 'parent_id' => 0, 'level' => 1, 'access_link' => '/module/task-management', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null],
            ['id' => 20, 'menu_name' => 'My Tasks', 'parent_id' => 10, 'level' => 2, 'access_link' => '/module/task-management/my-tasks', 'status' => 1, 'sort_order' => 40, 'sub_institute_id' => null],
        ]);

        foreach ([
            'admin' => ['Admin', 'administrator', 6],
            'hr' => ['HR', null, 6],            // a role key that is NULL is the commonest case on live
            'employee' => ['Employee', null, 7],
            'custom' => ['Panel lead', null, 6],
            'student' => ['Student', 'student', 6],
            'gone' => ['Old role', 'hr_manager', 6],
        ] as $name => [$label, $roleKey, $tenant]) {
            $this->profile[$name] = (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => $label, 'role_key' => $roleKey, 'sub_institute_id' => $tenant, 'deleted_at' => $name === 'gone' ? now() : null]);
        }

        // who can open Talent Management: everybody but the student
        foreach (['admin', 'hr', 'employee', 'custom', 'gone'] as $name) {
            $this->grant(3, $name, ['can_view' => 1, 'can_add' => $name === 'admin' ? 1 : 0, 'can_edit' => $name === 'admin' ? 1 : 0]);
        }
        // a person who has the module's child screens but a view of 0 on the module: cannot open it
        $this->grant(3, 'student', ['can_view' => 0]);
        $this->grant(47, 'student', ['can_view' => 1]);
    }

    private function migration(): Migration
    {
        return require base_path('database/migrations/' . self::MIGRATION . '.php');
    }

    /** @param array<string, int> $flags */
    private function grant(int $menu, string $profile, array $flags = ['can_view' => 1]): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert([
            'menu_id' => $menu, 'profile_id' => $this->profile[$profile], 'sub_institute_id' => (string) DB::table('tbluserprofilemaster')->where('id', $this->profile[$profile])->value('sub_institute_id'),
        ] + $flags);
    }

    private function menuId(): ?int
    {
        $id = DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @return array<string, array<string, int>> profile name => the flags of its right on the new row */
    private function rightsOnTheRow(): array
    {
        $out = [];

        foreach (DB::table('tblgroupwise_rights_g2g')->where('menu_id', $this->menuId())->get() as $right) {
            $name = array_search((int) $right->profile_id, $this->profile, true);
            $out[$name] = [
                'view' => (int) $right->can_view, 'add' => (int) $right->can_add, 'edit' => (int) $right->can_edit, 'delete' => (int) $right->can_delete,
                'dashboard' => (int) $right->dashboard_right, 'mobile' => (int) $right->is_mobile,
            ];
        }

        ksort($out);

        return $out;
    }

    /** every menu row and every right as a comparable text, newest-neutral: what a run must not disturb */
    private function snapshot(): array
    {
        return [
            'menu' => DB::table('tblmenumaster_g2g')->orderBy('id')->get()->map(fn ($row) => json_encode($row))->all(),
            'rights' => DB::table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($row) => json_encode($row))->all(),
        ];
    }

    public function test_up_makes_one_visible_leaf_under_talent_management_at_the_end_of_its_screens_and_moves_nothing(): void
    {
        $before = $this->snapshot();

        $this->migration()->up();

        $row = DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->first();

        $this->assertNotNull($row);
        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->count());
        $this->assertSame(['My Interviews', 3, 2, 1, 17, '', ''], [$row->menu_name, (int) $row->parent_id, (int) $row->level, (int) $row->status, (int) $row->sort_order, $row->icon, $row->menu_type]);
        $this->assertNull($row->sub_institute_id, 'a platform menu, like its siblings');
        $this->assertNull($row->page_type);
        $this->assertGreaterThan(178, (int) $row->id, 'the id is the one the table gave it');
        $this->assertSame(7, DB::table('tblmenumaster_g2g')->count());

        // nothing else of the menu changed: every earlier row is exactly as it was, and no sort_order moved
        $this->assertSame($before['menu'], array_slice($this->snapshot()['menu'], 0, 6));
        $this->assertEquals(
            [46 => 1, 47 => 2, 178 => 16, 10 => 2, 20 => 40],
            DB::table('tblmenumaster_g2g')->whereIn('id', [46, 47, 178, 10, 20])->pluck('sort_order', 'id')->map(fn ($n) => (int) $n)->all()
        );
    }

    public function test_up_grants_view_and_nothing_else_to_every_profile_that_can_open_the_module(): void
    {
        $this->migration()->up();

        $view = ['view' => 1, 'add' => 0, 'edit' => 0, 'delete' => 0, 'dashboard' => 0, 'mobile' => 0];

        // admin (with a role key), hr, employee (another organisation), custom: all matched on the RIGHT, not on `role_key`; the student cannot open the module; the deleted profile cannot sign in
        $this->assertSame(['admin' => $view, 'custom' => $view, 'employee' => $view, 'hr' => $view], $this->rightsOnTheRow());

        foreach (['admin' => 6, 'employee' => 7] as $name => $tenant) {
            $this->assertSame((string) $tenant, (string) DB::table('tblgroupwise_rights_g2g')->where('menu_id', $this->menuId())->where('profile_id', $this->profile[$name])->value('sub_institute_id'), "{$name}: the profile's own organisation");
        }

        // the module row itself was not granted to anybody new (its six rows are the five that can open it and the student's refusal), and the administrator's own right on it is untouched
        $this->assertSame(6, DB::table('tblgroupwise_rights_g2g')->where('menu_id', 3)->count());
        $admin = DB::table('tblgroupwise_rights_g2g')->where('menu_id', 3)->where('profile_id', $this->profile['admin'])->first();
        $this->assertSame([1, 1, 1, 0], [(int) $admin->can_view, (int) $admin->can_add, (int) $admin->can_edit, (int) $admin->can_delete]);
    }

    public function test_a_second_run_changes_nothing_a_right_somebody_set_is_left_alone_and_a_later_profile_is_picked_up(): void
    {
        $this->migration()->up();
        $first = $this->snapshot();
        $id = $this->menuId();

        $this->migration()->up();

        $this->assertSame($first, $this->snapshot(), 'a second run writes nothing');
        $this->assertSame($id, $this->menuId());

        // somebody set the custom role's right to add and edit; a new profile can open the module since
        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $id)->where('profile_id', $this->profile['custom'])->update(['can_add' => 1, 'can_edit' => 1]);
        $this->profile['late'] = (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Late role', 'role_key' => null, 'sub_institute_id' => 6]);
        $this->grant(3, 'late');

        $this->migration()->up();

        $rights = $this->rightsOnTheRow();
        $this->assertSame(['view' => 1, 'add' => 1, 'edit' => 1, 'delete' => 0, 'dashboard' => 0, 'mobile' => 0], $rights['custom'], 'what somebody set is theirs');
        $this->assertSame(['view' => 1, 'add' => 0, 'edit' => 0, 'delete' => 0, 'dashboard' => 0, 'mobile' => 0], $rights['late']);
        $this->assertSame(5, count($rights));
        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->count());
    }

    public function test_a_row_that_exists_already_is_found_by_its_link_and_not_made_again(): void
    {
        $id = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'My interviews (made by hand)', 'parent_id' => 3, 'level' => 2, 'access_link' => self::LINK, 'status' => 1, 'sort_order' => 9]);

        $this->migration()->up();

        $this->assertSame($id, $this->menuId());
        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->count());
        $this->assertSame('My interviews (made by hand)', DB::table('tblmenumaster_g2g')->where('id', $id)->value('menu_name'), 'its own words are not overwritten');
        $this->assertCount(4, $this->rightsOnTheRow(), 'the rights are still granted');
    }

    public function test_the_parent_is_found_by_its_link_else_by_its_id_and_with_neither_nothing_is_written(): void
    {
        // the module row on another host: a different id, found by its link
        DB::table('tblmenumaster_g2g')->where('id', 3)->update(['id' => 33]);
        DB::table('tblmenumaster_g2g')->where('parent_id', 3)->update(['parent_id' => 33]);
        DB::table('tblgroupwise_rights_g2g')->where('menu_id', 3)->update(['menu_id' => 33]);

        $this->migration()->up();

        $this->assertSame(33, (int) DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->value('parent_id'), 'found by link: no id is assumed');
        $this->assertCount(4, $this->rightsOnTheRow());

        $this->migration()->down();

        // the link is not found, the id is: the id it has on both hosts
        DB::table('tblmenumaster_g2g')->where('id', 33)->update(['id' => 3, 'access_link' => '/module/talent']);
        DB::table('tblmenumaster_g2g')->where('parent_id', 33)->update(['parent_id' => 3]);
        DB::table('tblgroupwise_rights_g2g')->where('menu_id', 33)->update(['menu_id' => 3]);

        $this->migration()->up();

        $this->assertSame(3, (int) DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->value('parent_id'));

        $this->migration()->down();

        // neither: nothing is written, and the run says why
        DB::table('tblmenumaster_g2g')->where('id', 3)->delete();
        $before = $this->snapshot();

        try {
            $this->migration()->up();
            $this->fail('a module row that is not there must stop the run');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Talent Management', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot(), 'nothing is written under a parent that is not there');
    }

    public function test_down_removes_exactly_what_up_wrote_and_moves_nothing(): void
    {
        $before = $this->snapshot();

        $this->migration()->up();
        $this->migration()->down();

        $after = $this->snapshot();
        $this->assertNull($this->menuId());
        $this->assertSame($before['menu'], $after['menu'], 'the table is as it was');
        $this->assertSame($before['rights'], $after['rights'], 'the rights are as they were');

        // down() on a host that never had it is nothing
        $this->migration()->down();
        $this->assertSame($after, $this->snapshot());

        // up again, and the siblings are where they were
        $this->migration()->up();
        $this->assertSame(17, (int) DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->value('sort_order'));
    }

    public function test_a_right_an_administrator_changed_since_stays_and_so_does_the_row_it_belongs_to(): void
    {
        $this->migration()->up();
        $id = $this->menuId();

        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $id)->where('profile_id', $this->profile['hr'])->update(['can_edit' => 1]);

        $this->migration()->down();

        $this->assertSame($id, $this->menuId(), 'somebody grants on it now: the row stays');
        $this->assertSame(['hr'], array_keys($this->rightsOnTheRow()), 'only the right that is no longer as it was written is left');
        $this->assertSame(1, (int) DB::table('tblgroupwise_rights_g2g')->where('menu_id', $id)->value('can_edit'));
    }

    public function test_a_right_with_an_individual_allow_or_deny_stays_and_so_does_the_row(): void
    {
        // live's rights table also holds right_view ... right_dashboard ('allow' / 'deny'); the test table gets the first of them
        Schema::table('tblgroupwise_rights_g2g', fn ($t) => $t->string('right_view', 5)->nullable());

        $this->migration()->up();
        $id = $this->menuId();

        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $id)->where('profile_id', $this->profile['employee'])->update(['right_view' => 'deny']);

        $this->migration()->down();

        $this->assertSame($id, $this->menuId(), 'a person has an individual decision on it: the row stays');
        $this->assertSame(['employee'], array_keys($this->rightsOnTheRow()), 'only the right that carries the override is left');
        $this->assertSame('deny', DB::table('tblgroupwise_rights_g2g')->where('menu_id', $id)->value('right_view'));
    }

    public function test_a_host_without_the_menu_tables_is_left_alone(): void
    {
        Schema::drop('tblgroupwise_rights_g2g');
        Schema::drop('tbluserprofilemaster');

        // no rights table: the row is still made, nobody is granted, nothing fails
        $this->migration()->up();
        $this->assertNotNull($this->menuId());
        $this->migration()->down();
        $this->assertNull($this->menuId());

        Schema::drop('tblmenumaster_g2g');
        $this->migration()->up();
        $this->migration()->down();
        $this->assertFalse(Schema::hasTable('tblmenumaster_g2g'), 'no table is made for it');
    }

    public function test_the_file_is_data_only_names_no_menu_id_and_is_safe_on_the_old_server(): void
    {
        $source = (string) file_get_contents(base_path('database/migrations/' . self::MIGRATION . '.php'));

        $this->assertStringNotContainsString('Schema::create', $source);
        $this->assertStringNotContainsString('Schema::table', $source);
        $this->assertStringNotContainsString('ALTER TABLE', $source);
        $this->assertStringNotContainsString('->json(', $source, 'no JSON column on MariaDB 10.1');
        $this->assertStringNotContainsString("'id' =>", $source, 'the id is the one the table gives');
        $this->assertStringContainsString('insertGetId', $source);
        $this->assertStringContainsString('information_schema.TABLES', $source, 'Schema::hasTable throws on MariaDB 10.1');
        $this->assertStringContainsString('DB::transaction', $source);
        $this->assertMatchesRegularExpression("/getDriverName\\(\\) === 'sqlite'\\) \\{\\s*return Schema::hasTable/", $source, 'Schema::hasTable is only for the test database');
    }
}
