<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Takes three rows out of the Organisation sidebar, for good (owner, 22 Dec 2026): Guided Setup, Shift Master and Readiness Gates.
 *
 * SHIFT MASTER: shifts are managed from HRIT only now (Manage Employee Attendance > Shifts). The code that still asked the Shift Master row for a right
 * (the `shift-master` menu-rights rule and the "Define your shifts" onboarding step) points at that HRIT row in the same change.
 * READINESS GATES: the screen and its two routes stay in the code, but the routes are guarded by `menuright:304,view`, so they answer 403 once the row is gone.
 * GUIDED SETUP: the page and its routes are not guarded by this row.
 *
 * WHAT IT DELETES: every row of tblmenumaster_g2g whose access_link is one of the three addresses below, and every right granted on those rows in
 * tblgroupwise_rights_g2g. Matched by ADDRESS, never by id (the ids differ between hosts: dev and live disagree on rows added after the first setup).
 * A row that still has children is left alone, because deleting it would orphan them. Nothing else is touched: no other menu row, no other right,
 * no table or column. There is no foreign key on either table, and no trigger.
 *
 * NOT IN THIS FILE, ON PURPOSE: "Knowledge Graph - Enterprise Brain" (/ai/knowledge-graph/enterprise-brain). That row is not only a sidebar entry: it is the separate
 * permission that `RequirePlatformRight::checkFixedLink()` asks for on the Enterprise Brain routes of the Knowledge Graph screen, and a missing row means DENIED for everybody.
 *
 * UNDO: `down()` cannot put the rows back (it does not know their ids or their rights). Run this ONE FILE AT A TIME, per host, after saving a before-image with
 * Docs/platform-services/shift-schedule/_evidence/db3/ss_menu_retire.php (`before`), which also has `restore`.
 *
 *   php artisan migrate --force --path=database/migrations/2027_01_23_110000_retire_organisation_sidebar_rows.php
 *   php artisan migrate --force --database=live --path=database/migrations/2027_01_23_110000_retire_organisation_sidebar_rows.php
 */
return new class extends Migration
{
    /** The menu rows to retire, by access_link. */
    public const LINKS = [
        '/organization/setup',                                                          // Guided Setup
        '/module/organizational-management/organization-setup/shift-master',            // Shift Master
        '/module/organizational-management/readiness-gates',                            // Readiness Gates
    ];

    public function up(): void
    {
        if (!$this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $rightsTable = $this->tableExists('tblgroupwise_rights_g2g');

        foreach (self::LINKS as $link) {
            $ids = DB::table('tblmenumaster_g2g')->where('access_link', $link)->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($ids === []) {
                continue;
            }

            $parents = DB::table('tblmenumaster_g2g')->whereIn('parent_id', $ids)->pluck('parent_id')->map(fn ($id) => (int) $id)->unique()->all();
            $ids     = array_values(array_diff($ids, $parents));
            if ($ids === []) {
                continue;
            }

            DB::transaction(function () use ($ids, $link, $rightsTable) {
                if ($rightsTable) {
                    DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->delete();
                }
                DB::table('tblmenumaster_g2g')->whereIn('id', $ids)->where('access_link', $link)->delete();
            });
        }

        // MenuRight::idForAccessLink() remembers a row's id for five minutes; forget it where this runs.
        foreach (self::LINKS as $link) {
            Cache::forget('menu_id_for_link:' . $link);
        }
    }

    public function down(): void
    {
        // A deleted row and its rights cannot be rebuilt from here: restore them from the before-image (ss_menu_retire.php restore).
    }

    /** information_schema directly: live is MariaDB 10.1, where Schema::hasTable() throws. (sqlite, which the tests use, has no information_schema.) */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
