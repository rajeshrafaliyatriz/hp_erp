<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Centers" - where an institute's admin adds, edits and deletes the institute's centers (Adajan, Pal, ...).
 *
 * Sits straight after Shift Master (or, where that row is missing, after Department Management) in Organization Setup, with the sibling shift-then-insert done in
 * one transaction, exactly as 2026_11_18_100100_add_shift_master_menu does. Idempotent on `access_link`; down() removes only the row carrying this link.
 *
 * The page's write endpoints are gated `profile:admin,hr` in routes/api.php (/api/org-locations). Rights are granted here to administrator, hr_manager and
 * hr_executive, by role_key with the exact legacy-name fallback (RoleKey::fromProfile) - never by reading role_key raw (it is NULL for most live profiles).
 * Keep `status` at 1: a status-0 menu row loses its rights on the next Role & Permissions save.
 *
 * Numeric menu ids differ between hosts, so the frontend finds this screen by `access_link`
 * (CENTERS_ACCESS_LINK in g2gv0 lib/gtg-navigation.ts) and nothing here may assume an id.
 *
 * RUN ON BOTH DATABASES (live only at plan step 14, with the owner's go):
 *   php artisan migrate --path=database/migrations/2027_01_10_090400_add_centers_menu_row.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090400_add_centers_menu_row.php
 */
return new class extends Migration
{
    private const LINK = '/module/organizational-management/organization-setup/centers';

    /** The row to sit after, in order of preference. */
    private const AFTER_LINKS = [
        '/module/organizational-management/organization-setup/shift-master',
        '/module/organizational-management/organization-setup/department-management',
    ];

    public function up(): void
    {
        if (!$this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $existing = DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->first();

        if ($existing) {
            // The row is there; make sure the rights are too (see grantRights()).
            $this->grantRights((int) $existing->id);

            return;
        }

        $sibling = null;
        foreach (self::AFTER_LINKS as $link) {
            $sibling = DB::table('tblmenumaster_g2g')->where('access_link', $link)->first();
            if ($sibling) {
                break;
            }
        }

        if (!$sibling) {
            return;   // Organization Setup is missing here: do not guess a parent.
        }

        $parentId = $sibling->parent_id;
        $level = $sibling->level;
        $position = (int) $sibling->sort_order + 1;

        DB::transaction(function () use ($parentId, $level, $position) {
            DB::table('tblmenumaster_g2g')
                ->where('parent_id', $parentId)
                ->where('sort_order', '>=', $position)
                ->increment('sort_order');

            $menuId = DB::table('tblmenumaster_g2g')->insertGetId([
                'menu_name' => 'Centers',
                'parent_id' => $parentId,
                'level' => $level,
                'page_type' => 'page',
                'access_link' => self::LINK,
                'icon' => 'mdi mdi-map-marker-outline',
                'status' => 1,
                'sort_order' => $position,
                'sub_institute_id' => null,
                'menu_type' => '',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->grantRights((int) $menuId);
        });
    }

    /**
     * A menu row with no rights row is invisible to everybody, so the rights are part of this migration.
     * Full rights to administrator / hr_manager / hr_executive, by RoleKey; anyone else gets no row, so cannot see it. Profiles created later get nothing until
     * granted in Role & Permissions. Skips any (menu, profile) pair that already has a row.
     */
    private function grantRights(int $menuId): void
    {
        if (!$this->tableExists('tblgroupwise_rights_g2g')) {
            return;
        }

        $already = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->pluck('profile_id')->flip();
        $rows = [];

        foreach (DB::table('tbluserprofilemaster')->get() as $profile) {
            $role = \App\Support\RoleKey::fromProfile($profile);

            if (!in_array($role, ['administrator', 'hr_manager', 'hr_executive'], true) || $already->has($profile->id)) {
                continue;
            }

            $rows[] = [
                'menu_id' => $menuId,
                'profile_id' => $profile->id,
                'can_view' => 1,
                'can_add' => 1,
                'can_edit' => 1,
                'can_delete' => 1,
                'dashboard_right' => 0,
                'is_mobile' => 0,
                'sub_institute_id' => $profile->sub_institute_id,
                'created_at' => now(),
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('tblgroupwise_rights_g2g')->insert($chunk);
        }
    }

    public function down(): void
    {
        if (!$this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $row = DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->first();

        if (!$row) {
            return;
        }

        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->delete();
        DB::table('tblmenumaster_g2g')->where('id', $row->id)->delete();

        DB::table('tblmenumaster_g2g')
            ->where('parent_id', $row->parent_id)
            ->where('sort_order', '>', $row->sort_order)
            ->decrement('sort_order');
    }

    /** information_schema directly - live is MariaDB 10.1, where Schema::hasTable() throws. */
    private function tableExists(string $table): bool
    {
        return DB::select(
            'SELECT 1 FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        ) !== [];
    }
};
