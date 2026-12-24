<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The right to use Platform Services > Master Setup (docs/platform-services/master-setup/PLAN-APPROVED-2026-12-21.md, Part 4.6): `/platform-services/master-setup`.
 *
 * Why a row of its own: the module rows of Platform Services seed `can_add`, `can_edit` and `can_delete` as 0, so asking for those verbs there would lock real administrators out, and a
 * Master Setup screen changes how leave, pay and approvals behave for a whole organisation, so it must not be reachable by whoever happens to hold a view right on a module row. This row is the
 * ALTERNATIVE the new routes accept next to a module row
 * (`platformright:/platform-services/workflow?module={module}|/platform-services/master-setup,<verb>`), exactly as `/platform-services/fields-configuration` is for Field settings.
 *
 * Shaped like its siblings: a hidden leaf (`status = 0`) under the central root, granted to Administrators only, with the four rights. Nobody else holds it until an administrator gives it to
 * a role in Roles and Permissions. It changes no existing row and never overwrites a grant somebody already set.
 *
 * DATA, in its own file (DB-RULES.md "Menu and rights"). Menu ids differ per host, so the row is found by `access_link`.
 *
 *   php artisan migrate --path=database/migrations/2027_01_22_100100_add_master_setup_menu_row.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_22_100100_add_master_setup_menu_row.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const ROOT_ID = 1;                       // "Organizational Management", the parent of the other hidden Platform Services rows

    private const ACCESS_LINK = '/platform-services/master-setup';

    public function up(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $menuId = $this->createRow();
        $this->grantAdministrators($menuId);
    }

    /**
     * Removes what up() made: the Administrators' grants and the row. A grant somebody added later (to a role that is not Administrator) is theirs: if one exists the row stays, and so
     * does that grant.
     */
    public function down(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $menuId = DB::table('tblmenumaster_g2g')->where('access_link', self::ACCESS_LINK)->value('id');
        if ($menuId === null) {
            return;
        }

        if ($this->tableExists('tblgroupwise_rights_g2g') && $this->tableExists('tbluserprofilemaster')) {
            $administrators = DB::table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name'])
                ->filter(fn ($profile) => RoleKey::fromProfile($profile) === 'administrator')->pluck('id')->all();
            if ($administrators !== []) {
                DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->whereIn('profile_id', $administrators)->delete();
            }
            if (DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->exists()) {
                return;
            }
        }

        DB::table('tblmenumaster_g2g')->where('id', $menuId)->delete();
    }

    private function createRow(): int
    {
        $existing = DB::table('tblmenumaster_g2g')->where('access_link', self::ACCESS_LINK)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        $nextSort = (int) DB::table('tblmenumaster_g2g')->where('parent_id', self::ROOT_ID)->max('sort_order');

        return (int) DB::table('tblmenumaster_g2g')->insertGetId([
            'menu_name' => 'Master setup',
            'parent_id' => self::ROOT_ID,
            'level' => 2,
            'page_type' => null,
            'access_link' => self::ACCESS_LINK,
            'icon' => '',
            'status' => 0,
            'sort_order' => $nextSort + 1,
            'sub_institute_id' => null,
            'menu_type' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Administrators of every organisation, the way every sibling row was granted. Anyone else is granted by an administrator, in Roles and Permissions. */
    private function grantAdministrators(int $menuId): void
    {
        if (! $this->tableExists('tblgroupwise_rights_g2g') || ! $this->tableExists('tbluserprofilemaster')) {
            return;
        }

        foreach (DB::table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name']) as $profile) {
            if (RoleKey::fromProfile($profile) !== 'administrator') {
                continue;
            }

            $exists = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', $profile->id)->exists();
            if ($exists) {
                continue;   // never overwrite what somebody already set
            }

            DB::table('tblgroupwise_rights_g2g')->insert([
                'sub_institute_id' => $profile->sub_institute_id,
                'menu_id' => $menuId,
                'profile_id' => $profile->id,
                'can_view' => 1,
                'can_add' => 1,
                'can_edit' => 1,
                'can_delete' => 1,
                'dashboard_right' => 0,
                'is_mobile' => 0,
                'created_at' => now(),
            ]);
        }
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite (the PHPUnit database) has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
