<?php

namespace Tests\Feature\Organisation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2027_01_23_110000_retire_organisation_sidebar_rows: Guided Setup, Shift Master and Readiness Gates leave the menu for good (owner, 22 Dec 2026).
 *
 * Proved on the two menu tables as the sidebar reads them. The point of each case is what must NOT go: every other row, every other right, the Enterprise Brain row (it is a
 * permission, not just a sidebar entry), and a row that still has children.
 */
final class RetireOrganisationSidebarRowsTest extends TestCase
{
    private const GUIDED    = '/organization/setup';
    private const SHIFT     = '/module/organizational-management/organization-setup/shift-master';
    private const READINESS = '/module/organizational-management/readiness-gates';
    private const BRAIN     = '/ai/knowledge-graph/enterprise-brain';
    private const DIRECTORY = '/module/organizational-management/user-management/employee-directory';
    private const HRIT      = '/module/hrit-solutions/attendance-management/manage-employee-attendance';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('access_link')->nullable();
            $t->tinyInteger('status')->default(1);
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(1);
        });

        // Ids are the dev ids on purpose; the "other host" case below uses different ones.
        $rows = [
            [1,   'Organizational Management', null, null],
            [7,   'Organization Setup',        1,    null],
            [306, 'Guided Setup',              1,    self::GUIDED],
            [489, 'Shift Master',              7,    self::SHIFT],
            [304, 'Readiness Gates',           1,    self::READINESS],
            [503, 'Knowledge Graph — Enterprise Brain', 1, self::BRAIN],
            [22,  'Employee Directory',        8,    self::DIRECTORY],
            [433, 'Manage Employee Attendance', 93,  self::HRIT],
        ];
        foreach ($rows as [$id, $name, $parent, $link]) {
            DB::table('tblmenumaster_g2g')->insert(['id' => $id, 'menu_name' => $name, 'parent_id' => $parent, 'access_link' => $link]);
        }
        // two profiles hold a right on every non-container row
        foreach ([306, 489, 304, 503, 22, 433] as $menuId) {
            foreach ([16, 17] as $profile) {
                DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $menuId, 'profile_id' => $profile]);
            }
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('tblgroupwise_rights_g2g');
        Schema::dropIfExists('tblmenumaster_g2g');
        Cache::flush();
        parent::tearDown();
    }

    private function run_(): void
    {
        (require dirname(__DIR__, 3) . '/database/migrations/2027_01_23_110000_retire_organisation_sidebar_rows.php')->up();
    }

    private function ids(): array
    {
        return DB::table('tblmenumaster_g2g')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public function test_the_three_rows_and_every_right_on_them_are_deleted(): void
    {
        $this->run_();

        $this->assertSame([1, 7, 22, 433, 503], $this->ids(), 'only Guided Setup (306), Shift Master (489) and Readiness Gates (304) are gone');
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', [306, 489, 304])->count(), 'and no right is left hanging on them');
    }

    public function test_nothing_else_is_touched_the_enterprise_brain_row_and_the_neighbours_keep_their_rights(): void
    {
        $this->run_();

        foreach ([503 => 'the Enterprise Brain row: it is a permission, not just a sidebar entry', 22 => 'Employee Directory', 433 => 'Manage Employee Attendance'] as $menuId => $why) {
            $this->assertSame(2, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->count(), "{$why} keeps both profiles' rights");
        }
        $this->assertSame(6, DB::table('tblgroupwise_rights_g2g')->count(), 'three rows x two profiles of rights are gone, six remain');
    }

    public function test_a_row_that_still_has_children_is_left_alone(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => 900, 'menu_name' => 'Something under Guided Setup', 'parent_id' => 306, 'access_link' => '/x']);

        $this->run_();

        $this->assertContains(306, $this->ids(), 'Guided Setup has a child, so deleting it would orphan the child: it stays');
        $this->assertSame(2, DB::table('tblgroupwise_rights_g2g')->where('menu_id', 306)->count(), 'and so do its rights');
        $this->assertNotContains(489, $this->ids(), 'the other two, which are leaves, still go');
        $this->assertNotContains(304, $this->ids());
    }

    public function test_rows_are_found_by_their_address_so_other_hosts_ids_do_not_matter(): void
    {
        DB::table('tblgroupwise_rights_g2g')->delete();
        DB::table('tblmenumaster_g2g')->delete();
        foreach ([[2100, 'Guided Setup', self::GUIDED], [2101, 'Working Shifts', self::SHIFT], [2102, 'Readiness Gates', self::READINESS], [2103, 'Guided Setup', '/somewhere/else']] as [$id, $name, $link]) {
            DB::table('tblmenumaster_g2g')->insert(['id' => $id, 'menu_name' => $name, 'parent_id' => 1, 'access_link' => $link]);
            DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $id, 'profile_id' => 16]);
        }

        $this->run_();

        $this->assertSame([2103], $this->ids(), 'a renamed row goes (same address); a row with the same NAME but another address stays');
        $this->assertSame([2103], DB::table('tblgroupwise_rights_g2g')->pluck('menu_id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_it_can_run_twice_and_does_nothing_the_second_time(): void
    {
        $this->run_();
        $before = [$this->ids(), DB::table('tblgroupwise_rights_g2g')->count()];

        $this->run_();

        $this->assertSame($before, [$this->ids(), DB::table('tblgroupwise_rights_g2g')->count()]);
    }

    public function test_it_still_removes_the_rows_when_the_rights_table_is_not_there(): void
    {
        Schema::drop('tblgroupwise_rights_g2g');

        $this->run_();

        $this->assertSame([1, 7, 22, 433, 503], $this->ids());
    }

    public function test_it_forgets_the_remembered_row_ids_so_a_running_server_stops_resolving_them(): void
    {
        foreach ([self::GUIDED, self::SHIFT, self::READINESS, self::BRAIN] as $link) {
            Cache::put('menu_id_for_link:' . $link, 1, 300);
        }

        $this->run_();

        foreach ([self::GUIDED, self::SHIFT, self::READINESS] as $link) {
            $this->assertFalse(Cache::has('menu_id_for_link:' . $link), $link);
        }
        $this->assertTrue(Cache::has('menu_id_for_link:' . self::BRAIN), 'the Enterprise Brain id is not this migration\'s business');
    }
}
