<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The right to use the Process Builder (Docs/platform-services/process-builder/CONTRACT.md sections 5 and 6): `/platform-services/add-process`.
 *
 * Until now the Process Builder had no menu row of its own: its routes rode the module-scoped "Platform Services" rows and checked only `view`, so a person who
 * could view a module's row could also create, publish and delete processes. A row of its own lets an administrator give the Process Builder to a role in
 * Roles and Permissions, one verb at a time (View, Add, Edit, Delete). The API accepts it as one of three alternatives:
 * `platformright:/platform-services/add-process|/platform-services/workflow?module={module}|<Department Management row>,<verb>`.
 *
 * Shaped exactly like its siblings (the seven `?module=` rows, Event Bus, My workflows): a hidden leaf (`status = 0`) under the central root, granted to
 * Administrators only. The Roles and Permissions matrix already admits every hidden `/platform-services/%` row (RoleRightsService::editableMenus), so it shows
 * there and survives a save. Nobody else holds it until an administrator gives it. The migration changes no existing row. Matched by `access_link`, never by id
 * (ids differ between hosts).
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME, ONLY AFTER THE OWNER'S GO FOR LIVE (rehearse on a `zz_probe_` copy of the two tables first, DB-RULES):
 *   php artisan migrate --path=database/migrations/2027_01_16_100300_add_process_builder_menu_row.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_100300_add_process_builder_menu_row.php
 */
return new class extends Migration
{
    private const ROOT_ID = 1;                       // "Organizational Management", the parent of Event Bus, Platform Administration and My workflows
    private const ACCESS_LINK = '/platform-services/add-process';

    public function up(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $menuId = $this->createRow();
        $this->grantAdministrators($menuId);
    }

    /**
     * Removes what up() made: the Administrators' grants and the row. A grant somebody added later (to a role that is not Administrator) is theirs: if one
     * exists the row stays, and so does that grant.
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
            'menu_name' => 'Process builder',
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

    private function tableExists(string $table): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
        }

        return \Illuminate\Support\Facades\Schema::hasTable($table);
    }
};
