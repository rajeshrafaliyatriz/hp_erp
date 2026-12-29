<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsSocialWorld;
use Tests\TestCase;

/** The Social Posts row moves under Sales & Marketing > Marketing as "Social Media Publishing" without anyone who sees it today losing it. */
class SocialMenuMoveTest extends TestCase
{
    use BuildsSocialWorld;

    private const LINK = '/module/crm/marketing/social-posts';

    private function migration(): object
    {
        return require base_path('database/migrations/2027_02_07_090100_move_social_posts_under_marketing.php');
    }

    private function row(): object
    {
        return DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->first();
    }

    private function id(string $link): int
    {
        return (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id');
    }

    private function grant(int $profile, int $menu, int $view = 1): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $menu, 'profile_id' => $profile, 'can_view' => $view, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
    }

    public function test_the_row_moves_under_marketing_keeps_its_id_and_rights_and_comes_back_on_rollback(): void
    {
        $this->buildSocialWorld(moveMenu: true);
        $root = $this->id('/module/crm');
        $group = $this->id('/module/crm/marketing');
        $this->grant(1, $root);
        $this->grant(1, $group);
        $before = $this->row();
        $this->assertSame($root, (int) $before->parent_id);
        $this->assertSame('Social Posts', $before->menu_name);
        $rightsBefore = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $before->id)->orderBy('id')->get()->all();
        $this->assertNotEmpty($rightsBefore, 'the administrator and the writer already have rights on it');

        $this->migration()->up();

        $after = $this->row();
        $this->assertSame((int) $before->id, (int) $after->id, 'the same row, so every right and every route check carries over');
        $this->assertSame($group, (int) $after->parent_id);
        $this->assertSame(3, (int) $after->level);
        $this->assertSame('Social Media Publishing', $after->menu_name);
        $this->assertSame(self::LINK, $after->access_link);
        $this->assertEquals($rightsBefore, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $before->id)->orderBy('id')->get()->all());
        $rows = DB::table('tblmenumaster_g2g')->count();

        $this->migration()->up();   // repeatable
        $this->assertEquals($after, $this->row());
        $this->assertSame($rows, DB::table('tblmenumaster_g2g')->count());

        $this->migration()->down();
        $back = $this->row();
        $this->assertSame($root, (int) $back->parent_id);
        $this->assertSame(2, (int) $back->level);
        $this->assertSame('Social Posts', $back->menu_name);
        $this->assertSame(72, (int) $back->sort_order);
    }

    public function test_the_row_stays_where_it_is_when_moving_it_would_hide_it_from_someone_who_sees_it_now(): void
    {
        $this->buildSocialWorld(moveMenu: true);
        $root = $this->id('/module/crm');
        $group = $this->id('/module/crm/marketing');
        $social = $this->id(self::LINK);
        // Profile 5 sees Sales & Marketing and the Social Posts screen, but not Marketing: under Marketing it would vanish for them.
        DB::table('tbluserprofilemaster')->insert(['id' => 5, 'name' => 'Marketing lead', 'role_key' => 'employee']);
        $this->grant(5, $root);
        $this->grant(5, $social);

        $this->migration()->up();

        $row = $this->row();
        $this->assertSame($root, (int) $row->parent_id);
        $this->assertSame('Social Posts', $row->menu_name);

        // Once that profile can see Marketing too, the move goes ahead.
        $this->grant(5, $group);
        $this->migration()->up();
        $this->assertSame($group, (int) $this->row()->parent_id);
    }

    public function test_a_profile_that_cannot_see_the_whole_module_does_not_hold_the_move_back(): void
    {
        $this->buildSocialWorld(moveMenu: true);
        $group = $this->id('/module/crm/marketing');
        // Profile 6 has a right on the screen but none on Sales & Marketing itself: the screen never showed for them.
        DB::table('tbluserprofilemaster')->insert(['id' => 6, 'name' => 'Other', 'role_key' => 'employee']);
        $this->grant(6, $this->id(self::LINK));

        $this->migration()->up();

        $this->assertSame($group, (int) $this->row()->parent_id);
    }

    public function test_a_host_without_a_marketing_group_only_gets_the_new_label(): void
    {
        $this->buildSocialWorld(moveMenu: false);
        $root = $this->id('/module/crm');

        $this->migration()->up();

        $row = $this->row();
        $this->assertSame($root, (int) $row->parent_id, 'with nowhere better to go it stays under Sales & Marketing');
        $this->assertSame('Social Media Publishing', $row->menu_name);
    }

    public function test_a_row_that_is_not_there_is_not_invented(): void
    {
        $this->buildSocialWorld(moveMenu: true);
        DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->delete();
        $count = DB::table('tblmenumaster_g2g')->count();

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($count, DB::table('tblmenumaster_g2g')->count());
    }
}
