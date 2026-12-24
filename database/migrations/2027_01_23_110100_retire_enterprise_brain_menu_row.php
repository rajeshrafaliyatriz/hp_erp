<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the "Knowledge Graph - Enterprise Brain" menu row for good (owner, 22 Dec 2026), on dev and on live.
 *
 * WHAT THE ROW WAS: not a screen. `/ai/knowledge-graph/enterprise-brain` has no page. It was added (Sonika, 8 Dec 2026, 2026_12_09_000100) to hold ONE permission: the right to see
 * four extra kinds of node in the Knowledge Graph explorer (EbSignal, EbEvidence, EbReasoningStep, EbEntityMapping), taken from the separate Enterprise Brain product's `hpbrain_*`
 * tables. GraphBrowserController asks for it through RequirePlatformRight::checkFixedLink().
 *
 * WHAT DELETING IT DOES: checkFixedLink() answers "no" when the row is missing, so for EVERYBODY an explicit request for one of those four labels is refused (403) and a blanket
 * search silently leaves them out (tests/Feature/EnterpriseBrainGraphAuthorizationTest.php: "general KG only user ..."). Nothing else in the Knowledge Graph changes. On live
 * (db3) `hpbrain_signals` and `hpbrain_evidence` do not even exist and the other two hold 32 and 603 rows, so there was nothing worth seeing; on dev the data exists
 * (25,953 evidence rows) and the owner chose to remove it there too.
 *
 * WHAT IT DELETES: the tblmenumaster_g2g row whose access_link is that address, and every right granted on it in tblgroupwise_rights_g2g. By ADDRESS, never by id (the ids
 * differ between hosts: 503 on dev, 516 on live). A row that still has children is left alone. Nothing else is touched. No foreign key, no trigger.
 *
 * TO BRING IT BACK: restore from the before-image (Docs/platform-services/shift-schedule/_evidence/db3/ss_menu_retire.php --set=enterprise-brain restore), or roll back this file's
 * record and re-run 2026_12_09_000100_add_enterprise_brain_knowledge_graph_menu_entry. `down()` cannot rebuild the rights.
 *
 *   php artisan migrate --force --path=database/migrations/2027_01_23_110100_retire_enterprise_brain_menu_row.php
 *   php artisan migrate --force --database=live --path=database/migrations/2027_01_23_110100_retire_enterprise_brain_menu_row.php
 */
return new class extends Migration
{
    public const LINK = '/ai/knowledge-graph/enterprise-brain';

    public function up(): void
    {
        if (!$this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $ids = DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids !== []) {
            $parents = DB::table('tblmenumaster_g2g')->whereIn('parent_id', $ids)->pluck('parent_id')->map(fn ($id) => (int) $id)->unique()->all();
            $ids     = array_values(array_diff($ids, $parents));
        }

        if ($ids !== []) {
            $rightsTable = $this->tableExists('tblgroupwise_rights_g2g');

            DB::transaction(function () use ($ids, $rightsTable) {
                if ($rightsTable) {
                    DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->delete();
                }
                DB::table('tblmenumaster_g2g')->whereIn('id', $ids)->where('access_link', self::LINK)->delete();
            });
        }

        // MenuRight::idForAccessLink() remembers a row's id for five minutes; forget it where this runs.
        Cache::forget('menu_id_for_link:' . self::LINK);
    }

    public function down(): void
    {
        // A deleted row and its rights cannot be rebuilt from here: restore them from the before-image (ss_menu_retire.php --set=enterprise-brain restore).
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
