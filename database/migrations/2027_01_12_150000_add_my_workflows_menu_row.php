<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The right to make workflows of one's own (Docs/platform-services/workflows-schedules/CONTRACT.md section 8): `/platform-services/my-workflows`.
 *
 * Personal workflows (a reminder for me, a task I repeat) are for ordinary employees, who hold none of the module-scoped "Platform Services" rows, so the
 * module rows cannot express "this person may make workflows about themselves only". A separate row can, and it is what the API accepts as the ALTERNATIVE
 * to a module row (`platformright:/platform-services/workflow?module={module}|/platform-services/my-workflows,<verb>`); what a person may then do to WHICH
 * workflow is decided by the service from the workflow's scope, never from this row.
 *
 * It is shaped exactly like its siblings (the seven `?module=` rows, Event Bus, Platform Administration): a hidden leaf (`status = 0`) under the central root,
 * granted to Administrators only. Nobody else holds it until an administrator gives it to a role. The migration changes no existing row.
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME (DB-RULES.md):
 *   php artisan migrate --path=database/migrations/2027_01_12_150000_add_my_workflows_menu_row.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_12_150000_add_my_workflows_menu_row.php
 */
return new class extends Migration
{
    private const ROOT_ID = 1;                       // "Organizational Management", the parent of Event Bus and Platform Administration
    private const ACCESS_LINK = '/platform-services/my-workflows';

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
            'menu_name' => 'My workflows',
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
