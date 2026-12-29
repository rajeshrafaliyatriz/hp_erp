<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * "Social Posts" under Sales & Marketing. Only administrators get rights by default; they give others access in Role & Permissions.
 */
return new class extends Migration
{
    private const LINK = '/module/crm/marketing/social-posts';

    public function up(): void
    {
        if (! Schema::hasTable('tblmenumaster_g2g')) {
            return;
        }
        $rootId = (int) DB::table('tblmenumaster_g2g')->where('access_link', '/module/crm')->value('id');
        if ($rootId === 0) {
            throw new \RuntimeException('Sales & Marketing menu row (/module/crm) not found: run the CRM menu migrations first.');
        }

        $menuId = (int) DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->value('id');
        if ($menuId === 0) {
            $menuId = (int) DB::table('tblmenumaster_g2g')->insertGetId([
                'menu_name' => 'Social Posts', 'parent_id' => $rootId, 'level' => 2, 'access_link' => self::LINK, 'icon' => null,
                'page_type' => 'page', 'status' => 1, 'sort_order' => 72, 'sub_institute_id' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if (! Schema::hasTable('tblgroupwise_rights_g2g') || ! Schema::hasTable('tbluserprofilemaster')) {
            return;
        }
        foreach (DB::table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name']) as $profile) {
            if (RoleKey::fromProfile($profile) !== 'administrator'
                || DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', $profile->id)->exists()) {
                continue;
            }
            DB::table('tblgroupwise_rights_g2g')->insert([
                'sub_institute_id' => $profile->sub_institute_id, 'menu_id' => $menuId, 'profile_id' => $profile->id,
                'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1, 'dashboard_right' => 0, 'is_mobile' => 0, 'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('tblmenumaster_g2g')) {
            return;
        }
        $ids = DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->pluck('id');
        if (Schema::hasTable('tblgroupwise_rights_g2g')) {
            DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->delete();
        }
        DB::table('tblmenumaster_g2g')->whereIn('id', $ids)->delete();
    }
};
