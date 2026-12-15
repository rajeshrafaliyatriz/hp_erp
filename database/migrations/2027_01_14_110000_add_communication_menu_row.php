<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The right to use Platform Services > Communication (Docs/platform-services/communication/CONTRACT.md, decision D15): `/platform-services/communication`.
 *
 * The Communication API asks for a right per verb (view reads; add creates and sends; edit changes, tests and retries; delete removes). The seven `?module=` rows of Platform
 * Services seed `can_add`, `can_edit` and `can_delete` as 0, and the matrix has no administrator bypass, so a real administrator could read Communication and nothing else:
 * measured on 15 Dec 2026, the write flags on those rows were held by 2 of 18 administrator profiles on dev and 0 of 14 on live. This row is the ALTERNATIVE the API accepts next to a
 * module row (`platformright:/platform-services/workflow?module={module}|/platform-services/communication,<verb>`), exactly as `/platform-services/my-workflows` is for the
 * Workflows API: what a person may then do to WHICH message or account is still decided inside the services, never by this row.
 *
 * It is shaped like its siblings: a hidden leaf (`status = 0`) under the central root, granted to Administrators only, with the four rights. Nobody else holds it until an
 * administrator gives it to a role. It changes no existing row and never overwrites a grant somebody already set.
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME (DB-RULES.md):
 *   php artisan migrate --path=database/migrations/2027_01_14_110000_add_communication_menu_row.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_14_110000_add_communication_menu_row.php
 */
return new class extends Migration
{
    private const ROOT_ID = 1;                       // "Organizational Management", the parent of Event Bus, Platform Administration and My workflows
    private const ACCESS_LINK = '/platform-services/communication';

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
            'menu_name' => 'Communication',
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
        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
