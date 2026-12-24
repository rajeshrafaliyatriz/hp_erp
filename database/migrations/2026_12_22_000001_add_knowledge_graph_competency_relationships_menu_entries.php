<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Self-Evolving KG phase 2's write-tier right:
 * `/ai/knowledge-graph-competency-relationships`, gating
 * `approve`/`reject`/`rollback` in `routes/ai.php`
 * (`platformright:/ai/knowledge-graph-competency-relationships,edit`) —
 * deliberately NOT the same `/ai/knowledge-graph` link the read-only
 * `/competency-relationships/candidates` routes share at `,view`. Approving
 * a candidate that will be written back to the live graph is a materially
 * bigger permission than being allowed to browse it — the exact same
 * reasoning, and the EXACT same mechanism, as
 * `2026_12_21_000004_add_knowledge_graph_health_menu_entries.php` (Epic 6's
 * own write-tier right for graph corrections).
 *
 * One `tblmenumaster_g2g` row under the same AI & Intelligence parent,
 * seeded administrator-only with `can_add`/`can_edit` granted (not
 * `can_view` — the candidate-listing read rides the EXISTING
 * `/ai/knowledge-graph` link instead, so this row only needs to carry the
 * write tiers).
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME:
 *   php artisan migrate --path=database/migrations/2026_12_22_000001_add_knowledge_graph_competency_relationships_menu_entries.php
 *   php artisan migrate --database=live --path=database/migrations/2026_12_22_000001_add_knowledge_graph_competency_relationships_menu_entries.php
 *
 * Write this file, do not run it — same constraint
 * 2026_12_21_000004_add_knowledge_graph_health_menu_entries.php states for
 * the identical reason: it mutates tblgroupwise_rights_g2g for every
 * administrator profile, across potentially two live databases, not a
 * single additive column change.
 */
return new class extends Migration
{
    private const PARENT_ID = 1;

    private const LABEL = 'Knowledge Graph — Competency Relationships';

    private const LINK = '/ai/knowledge-graph-competency-relationships';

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
     * reasoning as the sibling health-menu migration's own down(): deleting
     * the `tblmenumaster_g2g` row alone is sufficient (an orphaned menu_id
     * resolves to null, which denies every caller), without risking an
     * admin's later, unrelated grants to profiles this migration never
     * touched.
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
