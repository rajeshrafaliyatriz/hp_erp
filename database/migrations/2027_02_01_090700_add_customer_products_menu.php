<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Portal, 8 of 8 (docs/customer-portal/CONTRACT.md): the sidebar row for Support -> Customer Products.
 *
 * NOT APPLIED BY THE BUILD. It changes what people see in the sidebar, so the owner runs it with the deploy:
 *   php artisan migrate --database=live --path=database/migrations/2027_02_01_090700_add_customer_products_menu.php
 *
 * One leaf under the Support root (`/module/crm/support`), found by access_link because ids differ between hosts. View, add, edit and
 * delete for the Administrator profile only, and only where the Support root is visible; an existing rights row is never overwritten.
 * The screen's API asks for the Organizations or Tickets rights (CONTRACT section 4), so this row decides who sees the menu entry.
 * Shaped like 2027_01_20_090200. Guarded and repeatable; down() keeps the row if somebody else was given a right on it.
 */
return new class extends Migration
{
    private const ROOT_LINK = '/module/crm/support';

    private const LEAF_LINK = '/module/crm/support/customer-products';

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
            'menu_name' => 'Customer Products',
            'parent_id' => $root->id,
            'level' => ((int) $root->level ?: 2) + 1,
            'page_type' => 'page',
            'access_link' => self::LEAF_LINK,
            'icon' => 'mdi mdi-package-variant-closed',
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

    /** @return list<int>|null null = every organisation */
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
