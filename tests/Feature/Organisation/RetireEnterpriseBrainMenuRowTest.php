<?php

namespace Tests\Feature\Organisation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2027_01_23_110100_retire_enterprise_brain_menu_row: the "Knowledge Graph - Enterprise Brain" row (a permission, not a screen) is removed from the menu on dev and live.
 *
 * What must NOT go: the general Knowledge Graph row (a different address, the one the whole explorer stands on), every other row and right, and a row with children.
 */
final class RetireEnterpriseBrainMenuRowTest extends TestCase
{
    private const BRAIN   = '/ai/knowledge-graph/enterprise-brain';
    private const GRAPH   = '/ai/knowledge-graph';
    private const SETUP   = '/organization/setup';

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

        foreach ([[1, 'Organizational Management', null, null], [503, 'Knowledge Graph — Enterprise Brain', 1, self::BRAIN], [600, 'Knowledge Graph', 1, self::GRAPH], [306, 'Guided Setup', 1, self::SETUP]] as [$id, $name, $parent, $link]) {
            DB::table('tblmenumaster_g2g')->insert(['id' => $id, 'menu_name' => $name, 'parent_id' => $parent, 'access_link' => $link]);
        }
        foreach ([503, 600, 306] as $menuId) {
            foreach ([16, 17, 18] as $profile) {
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
        (require dirname(__DIR__, 3) . '/database/migrations/2027_01_23_110100_retire_enterprise_brain_menu_row.php')->up();
    }

    private function ids(): array
    {
        return DB::table('tblmenumaster_g2g')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public function test_the_enterprise_brain_row_and_every_right_on_it_are_deleted(): void
    {
        $this->run_();

        $this->assertSame([1, 306, 600], $this->ids());
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('menu_id', 503)->count());
    }

    public function test_the_general_knowledge_graph_row_and_everything_else_keep_their_rights(): void
    {
        $this->run_();

        $this->assertSame(3, DB::table('tblgroupwise_rights_g2g')->where('menu_id', 600)->count(), 'the explorer itself stands on /ai/knowledge-graph: untouched');
        $this->assertSame(3, DB::table('tblgroupwise_rights_g2g')->where('menu_id', 306)->count(), 'and so is a row of the other set');
        $this->assertSame(6, DB::table('tblgroupwise_rights_g2g')->count());
    }

    public function test_a_row_with_children_is_left_alone(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => 900, 'menu_name' => 'Something under it', 'parent_id' => 503, 'access_link' => '/x']);

        $this->run_();

        $this->assertContains(503, $this->ids());
        $this->assertSame(3, DB::table('tblgroupwise_rights_g2g')->where('menu_id', 503)->count());
    }

    public function test_it_finds_the_row_by_address_whatever_its_id_is_on_another_host(): void
    {
        DB::table('tblgroupwise_rights_g2g')->delete();
        DB::table('tblmenumaster_g2g')->delete();
        foreach ([[516, 'Whatever it is called there', self::BRAIN], [517, 'Knowledge Graph — Enterprise Brain', '/somewhere/else']] as [$id, $name, $link]) {
            DB::table('tblmenumaster_g2g')->insert(['id' => $id, 'menu_name' => $name, 'parent_id' => 1, 'access_link' => $link]);
            DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $id, 'profile_id' => 16]);
        }

        $this->run_();

        $this->assertSame([517], $this->ids(), 'the same NAME at another address stays');
    }

    public function test_it_can_run_twice_and_works_without_the_rights_table(): void
    {
        $this->run_();
        $this->run_();
        $this->assertSame([1, 306, 600], $this->ids());

        Schema::drop('tblgroupwise_rights_g2g');
        DB::table('tblmenumaster_g2g')->insert(['id' => 504, 'menu_name' => 'again', 'parent_id' => 1, 'access_link' => self::BRAIN]);
        $this->run_();
        $this->assertNotContains(504, $this->ids());
    }

    public function test_it_forgets_the_remembered_id_of_that_address_only(): void
    {
        Cache::put('menu_id_for_link:' . self::BRAIN, 503, 300);
        Cache::put('menu_id_for_link:' . self::GRAPH, 600, 300);

        $this->run_();

        $this->assertFalse(Cache::has('menu_id_for_link:' . self::BRAIN));
        $this->assertTrue(Cache::has('menu_id_for_link:' . self::GRAPH));
    }
}
