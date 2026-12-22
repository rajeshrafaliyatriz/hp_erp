<?php

namespace Tests\Unit\MasterSetup;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE MENU ROW of the page "Leave encashment" (migration `2027_01_22_100500_add_leave_encashment_menu_row`), on the in-memory database.
 *
 * What it must do: make ONE visible leaf under "Leave management" (found by link, never by id), give it the same rights as "Leave Requests" (every profile that row has, with its organisation
 * stamp and verbs), never overwrite a right that is already there, do nothing twice, make nothing when there is nothing to hang it under, and undo only what it made.
 *
 *   40 Leave management (level 3)      41 Leave Requests (level 4, sort 2)      42 Leave Dashboard (level 4, sort 1)
 *   rights of Leave Requests: profile 1 of organisation 1 (view, add, mobile), profile 2 of organisation 1 (view only), profile 5 of organisation 2 (all of them)
 *   a right of Leave Dashboard: profile 9 (never copied)
 */
class LeaveEncashmentMenuRowTest extends TestCase
{
    private const LINK = '/module/hrit-solutions/leave-management/leave-encashment';

    private object $migration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migration = require base_path('database/migrations/2027_01_22_100500_add_leave_encashment_menu_row.php');

        Schema::create('tblmenumaster_g2g', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('menu_name')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->integer('level')->nullable();
            $t->string('page_type')->nullable();
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('menu_type')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->integer('can_view')->default(0);
            $t->integer('can_add')->default(0);
            $t->integer('can_edit')->default(0);
            $t->integer('can_delete')->default(0);
            $t->integer('dashboard_right')->default(0);
            $t->integer('is_mobile')->default(0);
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });

        foreach ([
            ['id' => 40, 'menu_name' => 'Leave management', 'parent_id' => 7, 'level' => 3, 'access_link' => '/module/hrit-solutions/leave-management', 'status' => 1, 'sort_order' => 4, 'menu_type' => 'module'],
            ['id' => 41, 'menu_name' => 'Leave Requests', 'parent_id' => 40, 'level' => 4, 'page_type' => 'page', 'access_link' => '/module/hrit-solutions/leave-management/leave-requests', 'icon' => 'x', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null, 'menu_type' => 'page'],
            ['id' => 42, 'menu_name' => 'Leave Dashboard', 'parent_id' => 40, 'level' => 4, 'access_link' => '/module/hrit-solutions/leave-management/leave-dashboard', 'status' => 1, 'sort_order' => 1],
        ] as $menu) {
            DB::table('tblmenumaster_g2g')->insert($menu);
        }
        foreach ([
            ['sub_institute_id' => 1, 'menu_id' => 41, 'profile_id' => 1, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 1, 'created_at' => '2026-01-01 00:00:00'],
            ['sub_institute_id' => 1, 'menu_id' => 41, 'profile_id' => 2, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'created_at' => '2026-01-01 00:00:00'],
            ['sub_institute_id' => 2, 'menu_id' => 41, 'profile_id' => 5, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1, 'dashboard_right' => 1, 'is_mobile' => 1, 'created_at' => '2026-01-01 00:00:00'],
            ['sub_institute_id' => 1, 'menu_id' => 42, 'profile_id' => 9, 'can_view' => 1, 'created_at' => '2026-01-01 00:00:00'],
        ] as $right) {
            DB::table('tblgroupwise_rights_g2g')->insert($right);
        }
    }

    private function newRow(): ?object
    {
        return DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->first();
    }

    /** @return list<array<string, mixed>> */
    private function rightsOf(int $menu): array
    {
        return DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->orderBy('profile_id')->get(['sub_institute_id', 'profile_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile'])
            ->map(fn ($r) => array_map('intval', (array) $r))->all();
    }

    public function test_it_makes_one_visible_leaf_under_leave_management_shaped_like_its_sibling(): void
    {
        $this->migration->up();

        $row = $this->newRow();
        $this->assertNotNull($row);
        $this->assertSame(['Leave encashment', 40, 4, 1, 3, 'page', 'page', ''], [$row->menu_name, (int) $row->parent_id, (int) $row->level, (int) $row->status, (int) $row->sort_order, $row->page_type, $row->menu_type, $row->icon], 'visible, one level under its parent, last of its siblings (sort 2 + 1)');
        $this->assertSame(4, DB::table('tblmenumaster_g2g')->count(), 'one row was added to the three');
    }

    public function test_it_copies_the_rights_of_leave_requests_and_nothing_else(): void
    {
        $this->migration->up();
        $menu = (int) $this->newRow()->id;

        $this->assertSame($this->rightsOf(41), $this->rightsOf($menu), 'every profile of Leave Requests, with its organisation stamp and verbs');
        $this->assertSame(3, count($this->rightsOf($menu)));
        $this->assertSame([1, 2, 5], array_column($this->rightsOf($menu), 'profile_id'));
        $this->assertSame(1, count($this->rightsOf(42)), 'the rights of other rows are not touched');
        $this->assertSame(3, count($this->rightsOf(41)), 'and neither are the rights of the row they were copied from');
    }

    public function test_a_second_run_changes_nothing_and_a_right_somebody_set_is_never_overwritten(): void
    {
        $this->migration->up();
        $menu = (int) $this->newRow()->id;
        // an administrator changed one copied right, and took one away
        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->where('profile_id', 2)->update(['can_add' => 1, 'can_edit' => 1]);
        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->where('profile_id', 5)->delete();
        $before = $this->rightsOf($menu);

        $this->migration->up();

        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->count());
        $this->assertSame(array_merge($before, [$this->rightsOf(41)[2]]), $this->rightsOf($menu), 'a right that is there stays exactly as it is (even changed); a profile that has none gets the copy');
    }

    public function test_an_existing_row_is_found_by_its_link_not_made_again(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => 77, 'menu_name' => 'Already here', 'parent_id' => 40, 'level' => 4, 'access_link' => self::LINK, 'status' => 1, 'sort_order' => 9]);

        $this->migration->up();

        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->count());
        $this->assertSame('Already here', $this->newRow()->menu_name);
        $this->assertSame($this->rightsOf(41), $this->rightsOf(77));
    }

    public function test_without_leave_management_nothing_is_made(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', 40)->update(['access_link' => '/somewhere/else']);

        $this->migration->up();

        $this->assertNull($this->newRow());
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('menu_id', '>', 42)->count());
    }

    public function test_without_leave_requests_the_row_is_made_with_no_rights(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', 41)->update(['access_link' => '/somewhere/else']);

        $this->migration->up();

        $row = $this->newRow();
        $this->assertNotNull($row);
        $this->assertSame([1, 4, 3], [(int) $row->status, (int) $row->level, (int) $row->sort_order], 'visible, under the parent, after its other children (the last of them has sort 2)');
        $this->assertSame([], $this->rightsOf((int) $row->id), 'an administrator grants it in Roles and Permissions');
    }

    public function test_down_removes_what_up_made_and_nothing_else(): void
    {
        $this->migration->up();
        $this->migration->down();

        $this->assertNull($this->newRow());
        $this->assertSame(3, DB::table('tblmenumaster_g2g')->count());
        $this->assertSame(4, DB::table('tblgroupwise_rights_g2g')->count(), 'the rights of Leave Requests and of Leave Dashboard are all still there');
        $this->migration->down();   // a second down finds nothing and does nothing
        $this->migration->up();
        $this->assertNotNull($this->newRow(), 'and up can be run again after a down');
    }

    public function test_down_keeps_the_row_and_a_right_that_somebody_added_later(): void
    {
        $this->migration->up();
        $menu = (int) $this->newRow()->id;
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => 3, 'menu_id' => $menu, 'profile_id' => 77, 'can_view' => 1]);

        $this->migration->down();

        $this->assertNotNull($this->newRow(), 'a right of a profile Leave Requests does not have is theirs: the row stays with it');
        $this->assertSame([77], array_column($this->rightsOf($menu), 'profile_id'));
    }

    public function test_it_is_a_no_op_on_a_host_without_the_menu_tables(): void
    {
        Schema::drop('tblgroupwise_rights_g2g');
        Schema::drop('tblmenumaster_g2g');

        $this->migration->up();
        $this->migration->down();

        $this->assertFalse(Schema::hasTable('tblmenumaster_g2g'));
    }
}
