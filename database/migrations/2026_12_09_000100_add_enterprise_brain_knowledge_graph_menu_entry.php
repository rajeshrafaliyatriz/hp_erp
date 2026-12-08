<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A second, narrower `access_link` for the Enterprise Brain cross-reference
 * family under the Knowledge Graph screen — separate from
 * `/ai/knowledge-graph` itself, per the decision that EB-sourced data
 * (signal/evidence text, provenance, confidence) should be independently
 * grantable/revocable rather than inherit the general graph-view right
 * silently. `routes/ai.php` stacks a second `platformright:` middleware on
 * just the EB-family routes using this link.
 *
 * Seeded administrator-only, same as every other brand-new AI row in
 * `2026_09_30_122000_create_ai_intelligence_menu_rights.php` — an admin
 * decides from here who else sees it, matching `RequirePlatformRight`'s own
 * "an admin screen that lets admins decide who can use these consoles"
 * rule (see that middleware's class docblock).
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME:
 *   php artisan migrate --path=database/migrations/2026_12_09_000100_add_enterprise_brain_knowledge_graph_menu_entry.php
 *   php artisan migrate --database=live --path=database/migrations/2026_12_09_000100_add_enterprise_brain_knowledge_graph_menu_entry.php
 */
return new class extends Migration
{
    private const PARENT_ID = 1;

    private const LABEL = 'Knowledge Graph — Enterprise Brain';

    private const LINK = '/ai/knowledge-graph/enterprise-brain';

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

    /**
     * Deliberately does NOT delete any `tblgroupwise_rights_g2g` row.
     *
     * An earlier version did (`->where('menu_id', $id)->delete()`), which
     * would have destroyed every grant for this right at rollback time —
     * including ones an admin granted to profiles THIS migration never
     * touched, any time after migrating. That is real, legitimate data this
     * migration does not own and must not be able to erase on a rollback.
     *
     * Deleting only the `tblmenumaster_g2g` row is sufficient to fully
     * disable the right: `MenuRight::idForAccessLink()` then resolves to
     * null for this `access_link`, so `RequirePlatformRight::checkFixedLink()`
     * denies every caller regardless of what rows still reference the now
     * orphaned `menu_id` — the same effect as deleting the grants, with none
     * of the risk. Re-running `up()` later creates a fresh row with a new
     * id; the orphaned rights rows stay irrelevant and are never read again.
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
