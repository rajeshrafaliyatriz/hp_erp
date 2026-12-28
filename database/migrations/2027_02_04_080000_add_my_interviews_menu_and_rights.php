<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "My Interviews" gets a way in (Talent interviewer programme, wave 1, slice S2, 26 Dec 2026): `/module/talent-management/my-interviews`.
 *
 * DATA, in a file of its own (DB-RULES.md "Menu and rights": a data change is never inside a schema migration). It adds ONE menu row under Talent Management and a read-only right on it for every
 * profile that can already open Talent Management. It changes no existing row, creates no table or column, and writes nothing a person typed.
 *
 * WHY A ROW AND NOT A TAB. The screen shows an employee the interviews THEY are on and the brief of each. An employee who sits on a panel is a department head, a reporting manager or an
 * ordinary employee, not necessarily somebody who may open the HR Recruitment screen, so the screen is a separate row over a separate endpoint (`GET api/me/talent/interviews*`, `api.token`
 * only, every interview decided per caller), the way My Certifications and My Capability were made (`2026_09_30_110000`, `2026_09_30_110400`). A module right cannot tell "mine" from "everyone's";
 * only a separate row over a separate endpoint can.
 *
 * WHO GETS IT: the rule of `2026_09_30_110500_grant_self_service_to_every_talent_profile`. A profile that can already open Talent Management (a view right on the module row) gets VIEW on this
 * leaf; nothing else (no add, edit, delete), and never the module row itself, which only widens what a profile can open. It is matched on the right and not on `role_key` (30 of 42 live profiles
 * have a NULL role key, so a role-key rule under-grants), and it cannot over-grant: the endpoints take no subject, so whoever the profile belongs to, the answer holds that caller's own
 * interviews and nobody else's. A profile that already has a row on this menu is left exactly as it is, and a profile made later is not given one here (an administrator gives it in Roles and
 * Permissions, as for the two rows above).
 *
 * MENU IDS DIFFER BETWEEN HOSTS (DB-RULES.md), so nothing here names a numeric id: the row is found by its `access_link`, the parent is found by the module's own `access_link`
 * (`/module/talent-management`, level 1; id 3 on both hosts is only the fallback if that link is not found), and the new row takes the id the table gives it. The front end binds the screen by
 * `access_link`, so it needs no id either. The row is added at the END of the module's children (`sort_order` = highest + 1): no other row is moved.
 *
 * REPEATABLE: the row is found before it is made and a right is added only where the profile has none on this menu, so a second run changes nothing. One transaction: either the row and every
 * right, or neither.
 *
 * `down()` removes EXACTLY what `up()` wrote: the rights rows that still have the shape `up()` gave them (view only, and no individual allow / deny in `right_view` ... `right_dashboard`), and the
 * menu row when nothing else grants on it. A right an administrator has changed since (an added flag, an individual allow or deny) is theirs; if one is left, the row stays with it.
 *
 * NOT APPLIED by the builder of this file. The lead applies it, one file at a time, with the owner's "go" for live (DB-RULES.md "Order for every change"); read-only probe first:
 *   SELECT id, menu_name, parent_id, level FROM tblmenumaster_g2g WHERE access_link IN ('/module/talent-management', '/module/talent-management/my-interviews');
 *   SELECT COUNT(DISTINCT profile_id) FROM tblgroupwise_rights_g2g WHERE can_view = 1 AND menu_id = (SELECT id FROM tblmenumaster_g2g WHERE access_link = '/module/talent-management' LIMIT 1);
 *   php artisan migrate --path=database/migrations/2027_02_04_080000_add_my_interviews_menu_and_rights.php
 *   php artisan migrate --database=live --path=database/migrations/2027_02_04_080000_add_my_interviews_menu_and_rights.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const ACCESS_LINK = '/module/talent-management/my-interviews';

    /** The module row (level 1) this screen hangs under, found by its link. */
    private const MODULE_LINK = '/module/talent-management';

    /** The module row's id on both hosts (checked in `2026_09_30_110500`): used only when the link above is not found. */
    private const MODULE_ID_FALLBACK = 3;

    public function up(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        DB::transaction(function () {
            $moduleId = $this->moduleId();
            $menuId = $this->createRow($moduleId);

            $this->grant($menuId, $moduleId);
        });
    }

    public function down(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $menuId = DB::table('tblmenumaster_g2g')->where('access_link', self::ACCESS_LINK)->value('id');

        if ($menuId === null) {
            return;
        }

        DB::transaction(function () use ($menuId) {
            if ($this->tableExists('tblgroupwise_rights_g2g')) {
                // only the rows that still look as up() wrote them: view and nothing else, and no individual allow / deny on them (live's rights table has right_view ... right_dashboard)
                $delete = DB::table('tblgroupwise_rights_g2g')
                    ->where('menu_id', $menuId)
                    ->where('can_view', 1)->where('can_add', 0)->where('can_edit', 0)->where('can_delete', 0)
                    ->where('dashboard_right', 0)->where('is_mobile', 0);

                foreach (['right_view', 'right_add', 'right_edit', 'right_delete', 'right_dashboard'] as $override) {
                    if ($this->columnExists('tblgroupwise_rights_g2g', $override)) {
                        $delete->whereNull($override);   // an individual allow or deny is somebody's own decision: it stays, and so does the row it belongs to
                    }
                }

                $delete->delete();

                if (DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->exists()) {
                    return;   // somebody grants on it now: the row stays, and so do their rights
                }
            }

            DB::table('tblmenumaster_g2g')->where('id', $menuId)->delete();
        });
    }

    /** The Talent Management module row: by its link and level 1, else the id it has on both hosts. */
    private function moduleId(): ?int
    {
        $byLink = DB::table('tblmenumaster_g2g')->where('access_link', self::MODULE_LINK)->where('level', 1)->orderBy('id')->value('id');

        if ($byLink !== null) {
            return (int) $byLink;
        }

        $byId = DB::table('tblmenumaster_g2g')->where('id', self::MODULE_ID_FALLBACK)->value('id');

        return $byId !== null ? (int) $byId : null;
    }

    /** The row of this screen: found by its link, else made at the end of the module's children. */
    private function createRow(?int $moduleId): int
    {
        $existing = DB::table('tblmenumaster_g2g')->where('access_link', self::ACCESS_LINK)->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        // A module row that cannot be found means this host is not the one this row is for: nothing is made under a parent that is not there.
        if ($moduleId === null) {
            throw new RuntimeException('The Talent Management module row was not found in tblmenumaster_g2g, so "My Interviews" was not added.');
        }

        $nextSort = (int) DB::table('tblmenumaster_g2g')->where('parent_id', $moduleId)->max('sort_order');

        return (int) DB::table('tblmenumaster_g2g')->insertGetId([
            'menu_name' => 'My Interviews',
            'parent_id' => $moduleId,
            'level' => 2,
            'page_type' => null,
            'access_link' => self::ACCESS_LINK,
            'icon' => '',
            'status' => 1,
            'sort_order' => $nextSort + 1,
            'sub_institute_id' => null,
            'menu_type' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * VIEW for every profile that can open Talent Management, never over a row that exists.
     *
     * Read unscoped on tenant, like the menu itself: the sidebar reads rights by profile with no tenant predicate, and `tblgroupwise_rights_g2g.sub_institute_id` is TEXT that also holds CSV
     * values, so it is never compared with a number here. A profile made inactive (soft-deleted) cannot sign in and is skipped.
     */
    private function grant(int $menuId, ?int $moduleId): void
    {
        if ($moduleId === null || ! $this->tableExists('tblgroupwise_rights_g2g') || ! $this->tableExists('tbluserprofilemaster')) {
            return;
        }

        $profileIds = DB::table('tblgroupwise_rights_g2g')
            ->where('menu_id', $moduleId)
            ->where('can_view', 1)
            ->distinct()
            ->pluck('profile_id');

        if ($profileIds->isEmpty()) {
            return;
        }

        $profiles = DB::table('tbluserprofilemaster')
            ->whereIn('id', $profileIds->all())
            ->whereNull('deleted_at')
            ->get(['id', 'sub_institute_id']);

        foreach ($profiles as $profile) {
            $exists = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', $profile->id)->exists();

            if ($exists) {
                continue;   // never overwrite what somebody already set
            }

            DB::table('tblgroupwise_rights_g2g')->insert([
                'sub_institute_id' => $profile->sub_institute_id,
                'menu_id' => $menuId,
                'profile_id' => $profile->id,
                'can_view' => 1,
                'can_add' => 0,
                'can_edit' => 0,
                'can_delete' => 0,
                'dashboard_right' => 0,
                'is_mobile' => 0,
                'created_at' => now(),
            ]);
        }
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite (the PHPUnit database) has none, so the test database asks the schema builder. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }

    /** The same question for a column (Schema::hasColumn throws on live's MariaDB 10.1 too). */
    private function columnExists(string $table, string $column): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasColumn($table, $column);
        }

        return DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]) !== [];
    }
};
