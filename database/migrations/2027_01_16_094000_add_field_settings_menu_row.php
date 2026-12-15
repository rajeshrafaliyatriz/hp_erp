<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The right to use Platform Services > Field settings (docs/platform-services/field-settings/CONTRACT.md section 6): `/platform-services/fields-configuration`.
 *
 * Why a row of its own: every field route today shares the VIEW gate of the hidden "Platform Services" module rows (`routes/platform.php:161`), so anyone who may open the page may also
 * create and delete fields, and the module rows seed `can_add`, `can_edit` and `can_delete` as 0, so asking for those verbs there would lock real administrators out (measured 15 Dec
 * 2026: on db3 the add / edit / delete flags of the non-CRM module rows are held by 0 of 14 administrator profiles; on dev by 4 of 18). The 29 Sep per-module "Fields Configuration" rows were
 * deleted by `2026_09_29_170000`. This row is the ALTERNATIVE the new routes accept next to a module row
 * (`platformright:/platform-services/workflow?module={module}|/platform-services/fields-configuration,<verb>`), exactly as `/platform-services/communication` is for the Communication API.
 *
 * Shaped like its siblings: a hidden leaf (`status = 0`) under the central root, granted to Administrators only, with the four rights. Nobody else holds it until an administrator gives it to
 * a role in Roles and Permissions. It changes no existing row and never overwrites a grant somebody already set.
 *
 * DATA, in its own file (DB-RULES.md). Menu ids differ per host, so the row is found by `access_link`.
 *
 *   php artisan migrate --path=database/migrations/2027_01_16_094000_add_field_settings_menu_row.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_094000_add_field_settings_menu_row.php
 */
return new class extends Migration
{
    private const ROOT_ID = 1;                       // "Organizational Management", the parent of Event Bus, Platform Administration, My workflows and Communication

    private const ACCESS_LINK = '/platform-services/fields-configuration';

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
            'menu_name' => 'Field settings',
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
