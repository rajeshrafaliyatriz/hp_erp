<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SUPPORT PROJECTS, migration 3 of 3 (Docs/support-projects/CONTRACT.md D12): the right to use Support -> Support Projects.
 *
 * ONE leaf row, `/module/crm/support/projects`, under the Support root (`/module/crm/support`), found by access_link and never by id (the ids differ between the two hosts). The leaf
 * is what Role and Permissions lists, per profile and per verb (View, Add, Edit, Delete); the Support Projects routes ask for it with `platformright:/module/crm/support/projects,<verb>`.
 *
 * Shaped like its siblings (2026_11_24_083800 created the Support leaves, 2027_01_16_100300 the Process Builder row): the leaf carries an empty tenant list, as every Support leaf does, so
 * WHO SEES IT is decided by the root (tblmenumaster_g2gModel::visibleToTenant reads the root's own list, and the root decides the sidebar).
 *
 * Rights: the Administrator profile ONLY (DB-RULES, "Menu and rights"), and only in the organisations for which the Support root is VISIBLE: its status is 1 and its tenant list is empty (every
 * organisation) or names the organisation. On the two real hosts the root is open for organisation 6 only, so only organisation 6's Administrator is granted. Never an ancestor row, never another
 * profile (an administrator ticks the rest in Role and Permissions once the audience is counted), and an existing rights row is never overwritten. The administrator is found through
 * RoleKey (the route vocabulary 'admin'), so a legacy profile that predates role_key is found too.
 *
 * Guarded and repeatable: a host without the Support branch is left alone; a second run finds the row and the grants and changes nothing. `down()` takes back the Administrators' grants and
 * the row, and KEEPS the row (and the grant) when a profile that is not an Administrator was given a right on it in the meantime.
 *
 * RUN ON ONE HOST AT A TIME, one file (the owner's "go" for live, after the zz_probe_ rehearsal of both tables):
 *   php artisan migrate --path=database/migrations/2027_01_20_090200_add_support_projects_menu_row.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_20_090200_add_support_projects_menu_row.php
 */
return new class extends Migration
{
    private const ROOT_LINK = '/module/crm/support';

    private const LEAF_LINK = '/module/crm/support/projects';

    public function up(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $root = DB::table('tblmenumaster_g2g')->where('access_link', self::ROOT_LINK)->whereNull('deleted_at')->orderBy('id')->first(['id', 'level', 'status', 'sub_institute_id']);
        if ($root === null) {
            return;
        }

        $leafId = $this->createLeaf($root);
        $this->grantAdministrators($leafId, $root);
    }

    public function down(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $leafId = DB::table('tblmenumaster_g2g')->where('access_link', self::LEAF_LINK)->whereNull('deleted_at')->value('id');
        if ($leafId === null) {
            return;
        }

        if ($this->tableExists('tblgroupwise_rights_g2g')) {
            $administrators = $this->administratorProfiles()->pluck('id')->all();
            if ($administrators !== []) {
                DB::table('tblgroupwise_rights_g2g')->where('menu_id', $leafId)->whereIn('profile_id', $administrators)->delete();
            }
            // A grant somebody else added is theirs: the row stays so it still means something.
            if (DB::table('tblgroupwise_rights_g2g')->where('menu_id', $leafId)->exists()) {
                return;
            }
        }

        DB::table('tblmenumaster_g2g')->where('id', $leafId)->delete();
    }

    private function createLeaf(object $root): int
    {
        $existing = DB::table('tblmenumaster_g2g')->where('access_link', self::LEAF_LINK)->whereNull('deleted_at')->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        $nextSort = (int) DB::table('tblmenumaster_g2g')->where('parent_id', $root->id)->max('sort_order');

        return (int) DB::table('tblmenumaster_g2g')->insertGetId([
            'menu_name' => 'Support Projects',
            'parent_id' => $root->id,
            'level' => ((int) $root->level ?: 2) + 1,
            'page_type' => 'page',
            'access_link' => self::LEAF_LINK,
            'icon' => 'mdi mdi-chart-gantt',
            'status' => 1,
            'sort_order' => $nextSort + 1,
            'sub_institute_id' => '',
            'menu_type' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function grantAdministrators(int $leafId, object $root): void
    {
        if (! $this->tableExists('tblgroupwise_rights_g2g')) {
            return;
        }

        $tenants = $this->tenantsWhereRootIsVisible($root);

        foreach ($this->administratorProfiles() as $profile) {
            if ($tenants !== null && ! in_array((int) $profile->sub_institute_id, $tenants, true)) {
                continue;
            }

            // Never overwrite what somebody already set.
            if (DB::table('tblgroupwise_rights_g2g')->where('menu_id', $leafId)->where('profile_id', $profile->id)->exists()) {
                continue;
            }

            DB::table('tblgroupwise_rights_g2g')->insert([
                'sub_institute_id' => $profile->sub_institute_id,
                'menu_id' => $leafId,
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

    /**
     * The organisations that see the Support root, the way the sidebar decides it: a hidden root (status 0) is seen by nobody; an empty list is everybody (null here); otherwise the
     * organisation's id must be in the comma list.
     *
     * @return list<int>|null null = every organisation
     */
    private function tenantsWhereRootIsVisible(object $root): ?array
    {
        if ((int) $root->status !== 1) {
            return [];
        }

        $list = trim((string) $root->sub_institute_id);
        if ($list === '') {
            return null;
        }

        return array_values(array_filter(array_map('intval', explode(',', $list)), fn (int $id) => $id > 0));
    }

    /** @return \Illuminate\Support\Collection<int,object> */
    private function administratorProfiles()
    {
        if (! $this->tableExists('tbluserprofilemaster')) {
            return collect();
        }

        return DB::table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name'])
            ->filter(fn ($profile) => RoleKey::satisfies(RoleKey::fromProfile($profile), ['admin']))
            ->values();
    }

    private function tableExists(string $table): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
        }

        return Schema::hasTable($table);
    }
};
