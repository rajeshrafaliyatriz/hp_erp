<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Epic 6's write-tier right: `/ai/knowledge-graph-health`, gating
 * `propose`/`approve`/`reject`/`apply`/`rollback` in `routes/ai.php`
 * (`platformright:/ai/knowledge-graph-health,add` for propose,
 * `,edit` for approve/apply/rollback) — deliberately NOT the same
 * `/ai/knowledge-graph` link every read-only route in that group shares at
 * `,view`. Approving a correction that will be written back to the live
 * graph is a materially bigger permission than being allowed to browse it;
 * a caller who can only view the Knowledge Graph must not be able to apply
 * a correction to it.
 *
 * Follows the EXACT same mechanism as the two existing Knowledge Graph menu
 * migrations:
 *   - `2026_09_30_122000_create_ai_intelligence_menu_rights.php` (the
 *     original `/ai/knowledge-graph,view` row)
 *   - `2026_12_09_000100_add_enterprise_brain_knowledge_graph_menu_entry.php`
 *     (the second, narrower `/ai/knowledge-graph/enterprise-brain` row)
 *
 * One `tblmenumaster_g2g` row under the same AI & Intelligence parent,
 * seeded administrator-only with `can_add`/`can_edit` granted (not
 * `can_view` — the dashboard read rides the EXISTING `/ai/knowledge-graph`
 * link instead, so this row only needs to carry the write tiers).
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME:
 *   php artisan migrate --path=database/migrations/2026_12_21_000004_add_knowledge_graph_health_menu_entries.php
 *   php artisan migrate --database=live --path=database/migrations/2026_12_21_000004_add_knowledge_graph_health_menu_entries.php
 *
 * Write this file, do not run it — see this epic's own constraints.
 */
return new class extends Migration
{
    private const PARENT_ID = 1;

    private const LABEL = 'Knowledge Graph Health — Governance';

    private const LINK = '/ai/knowledge-graph-health';

    public function up(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $menuId = $this->createMenuRow();

        if ($menuId === null || ! $this->tableExists('tblgroupwise_rights_g2g') || ! $this->tableExists('tbluserprofilemaster')) {
            return;
        }

        $profiles = DB::table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name']);

        foreach ($profiles as $profile) {
            if (RoleKey::fromProfile($profile) !== 'administrator') {
                continue;
            }

            $exists = DB::table('tblgroupwise_rights_g2g')
                ->where('menu_id', $menuId)
                ->where('profile_id', $profile->id)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('tblgroupwise_rights_g2g')->insert([
                'sub_institute_id' => $profile->sub_institute_id,
                'menu_id' => $menuId,
                'profile_id' => $profile->id,
                'can_view' => 0,
                'can_add' => 1,
                'can_edit' => 1,
                'can_delete' => 0,
                'dashboard_right' => 0,
                'is_mobile' => 0,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * Deliberately does NOT delete any `tblgroupwise_rights_g2g` row — same
     * reasoning as `2026_12_09_000100_add_enterprise_brain_knowledge_graph_menu_entry.php::down()`:
     * deleting the `tblmenumaster_g2g` row alone is sufficient (a now-orphaned
     * `menu_id` resolves to null via `MenuRight::idForAccessLink()`, which
     * denies every caller), without risking an admin's later, unrelated
     * grants to profiles this migration never touched.
     */
    public function down(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        DB::table('tblmenumaster_g2g')->where('parent_id', self::PARENT_ID)->where('access_link', self::LINK)->delete();
    }

    private function createMenuRow(): ?int
    {
        $existing = DB::table('tblmenumaster_g2g')->where('parent_id', self::PARENT_ID)->where('access_link', self::LINK)->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        $nextSort = (int) DB::table('tblmenumaster_g2g')->where('parent_id', self::PARENT_ID)->max('sort_order');

        return DB::table('tblmenumaster_g2g')->insertGetId([
            'menu_name' => self::LABEL,
            'parent_id' => self::PARENT_ID,
            'level' => 2,
            'page_type' => null,
            'access_link' => self::LINK,
            'icon' => '',
            'status' => 1,
            'sort_order' => $nextSort + 1,
            'sub_institute_id' => null,
            'menu_type' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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
