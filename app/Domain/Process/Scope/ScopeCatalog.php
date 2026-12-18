<?php

namespace App\Domain\Process\Scope;

use App\Models\tblmenumaster_g2gModel;
use Illuminate\Support\Facades\DB;

/**
 * The places a process can belong to, read from the menu as it is NOW (Docs/platform-services/process-builder/CONTRACT.md section 5.1).
 *
 * Until now the module list was eight constants in six files (PB-02, PB-21): Agentic AI and Support were missing, `events` was offered, there were no sub-modules, and a new module
 * needed six edits. The menu table already says which modules exist, so this reads it.
 *
 *   MODULE       a level-1 row (`parent_id = 0`, `status = 1`, not deleted) that is visible to this organisation, that the organisation has switched on: its Administrator
 *                profile holds View on the row. That is exactly how Organization > Modules decides it (ModuleEnablementController), so this list and that screen cannot
 *                disagree. The dashboard has no children and is not a place; rows under `/platform-services` are the product's own plumbing, never a place a process
 *                belongs. A module whose children are ALL excluded is not offered either: there is nothing in it to choose.
 *   SUB-MODULE   its level-2 rows with `status = 1`, minus `/platform-services` rows. Level-3 rows are screens, not places.
 *
 * "VISIBLE TO THIS ORGANISATION" IS THE SIDEBAR'S OWN RULE, for the module row AND for each of its children: `tblmenumaster_g2gModel::visibleToTenant()`. The tenant column is a
 * TEXT list, not a tenant id: NULL or '' means everybody's, otherwise a comma list that must hold the organisation's id as a whole item (`5,99401,7` holds 99401; it does not
 * hold 9940 or 401). Measured on live tenant 6: Support (its own row, column '6') has nine children whose column is '', and CRM has five like that; reading the children with
 * "NULL or my id" lost them all, which dropped Support and cut CRM from nine to four. One rule, in one place, so the catalogue and the sidebar cannot disagree.
 *
 * The KEYS are the menu's own addresses (ModuleKeys), and the LABELS are stored with the process, so a menu row renamed tomorrow never orphans a process created today.
 */
final class ScopeCatalog
{
    /**
     * @return array{modules: list<array<string, mixed>>, departments: list<array<string, mixed>>}
     */
    public static function for(int $tenant): array
    {
        return ['modules' => self::modules($tenant), 'departments' => self::departments($tenant)];
    }

    /**
     * The module, and the sub-module if one is named, as a process stores them: keys and the labels as they are today. Null when this organisation has no such place
     * (a module that is switched off, a key from another organisation's menu, a typo). A sub-module must belong to the module named with it.
     *
     * @return array{module_key: string, module_label: string, submodule_key: ?string, submodule_label: ?string}|null
     */
    public static function place(int $tenant, ?string $moduleKey, ?string $subModuleKey = null): ?array
    {
        $moduleKey = ModuleKeys::normalise($moduleKey);
        if ($moduleKey === null) {
            return null;
        }

        foreach (self::modules($tenant) as $module) {
            if ($module['key'] !== $moduleKey) {
                continue;
            }
            if ($subModuleKey === null || trim($subModuleKey) === '') {
                return ['module_key' => $module['key'], 'module_label' => $module['label'], 'submodule_key' => null, 'submodule_label' => null];
            }
            foreach ($module['submodules'] as $sub) {
                if ($sub['key'] === strtolower(trim($subModuleKey))) {
                    return ['module_key' => $module['key'], 'module_label' => $module['label'], 'submodule_key' => $sub['key'], 'submodule_label' => $sub['label']];
                }
            }

            return null;
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private static function modules(int $tenant): array
    {
        // BOTH levels use the sidebar's own visibility rule (`visibleToTenant`: the tenant column is NULL, '' or a comma list that holds the organisation's id) and the model's
        // soft delete. A module of one organisation (Support: its own id) can have children that say '' (everybody's): reading the children with "NULL or my id" lost all nine.
        $rows = tblmenumaster_g2gModel::visibleToTenant($tenant)
            ->where('parent_id', 0)->where('status', 1)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'menu_name', 'access_link']);

        $rows = $rows->filter(fn ($row) => ! self::isPlatformPlumbing($row->access_link))->values();
        if ($rows->isEmpty()) {
            return [];
        }

        $enabled = self::enabledMenuIds($tenant, $rows->pluck('id')->map(fn ($id) => (int) $id)->all());
        $children = tblmenumaster_g2gModel::visibleToTenant($tenant)
            ->whereIn('parent_id', $rows->pluck('id')->all())->where('status', 1)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'parent_id', 'menu_name', 'access_link'])
            ->filter(fn ($row) => ! self::isPlatformPlumbing($row->access_link))
            ->groupBy('parent_id');

        $modules = [];
        $taken = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $subs = $children->get($row->id, collect());
            // The dashboard is a level-1 row with nothing under it: a landing page, not a place.
            if (! isset($enabled[$id]) || $subs->isEmpty()) {
                continue;
            }

            $key = ModuleKeys::moduleKeyFromMenu($row->access_link, (string) $row->menu_name, $id);
            if (isset($taken[$key])) {
                continue;   // two rows claiming one address: the first (lowest sort order) wins, the key must identify one place
            }
            $taken[$key] = true;

            $submodules = [];
            $subTaken = [];
            foreach ($subs as $sub) {
                $subKey = ModuleKeys::subModuleKeyFromMenu($key, $sub->access_link, (string) $sub->menu_name, (int) $sub->id);
                if (isset($subTaken[$subKey])) {
                    continue;
                }
                $subTaken[$subKey] = true;
                $submodules[] = ['key' => $subKey, 'label' => (string) $sub->menu_name, 'menu_id' => (int) $sub->id, 'access_link' => (string) $sub->access_link];
            }

            $modules[] = [
                'key' => $key,
                'label' => (string) $row->menu_name,
                'menu_id' => $id,
                'access_link' => (string) $row->access_link,
                // The Platform Services key whose row of rights covers this module, or null: Agentic AI and Reports have none, so only an administrator or the
                // Process builder's own row reaches them.
                'platform_key' => ModuleKeys::platformKeyFor($key),
                'submodules' => $submodules,
            ];
        }

        return $modules;
    }

    /** @return list<array<string, mixed>> */
    private static function departments(int $tenant): array
    {
        return DB::table('hrms_departments')
            ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->orderBy('department')->orderBy('id')
            ->get(['id', 'department', 'head_user_id'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->department, 'head_user_id' => $row->head_user_id === null ? null : (int) $row->head_user_id])
            ->all();
    }

    /**
     * Of these menu ids, the ones the organisation has switched on: its Administrator profile holds View. The same two reads as ModuleEnablementController (the profile
     * is the organisation's own `Admin`/`administrator` one; View is the plain `can_view` flag the settings screen writes), so the two never disagree. No such profile,
     * no module: the organisation has not been set up.
     *
     * @param  list<int>  $menuIds
     * @return array<int, true>
     */
    private static function enabledMenuIds(int $tenant, array $menuIds): array
    {
        $profile = DB::table('tbluserprofilemaster')
            ->where('sub_institute_id', $tenant)
            ->where(fn ($q) => $q->where('role_key', 'administrator')->orWhere('name', 'Admin'))
            ->orderBy('id')
            ->value('id');
        if ($profile === null) {
            return [];
        }

        return DB::table('tblgroupwise_rights_g2g')
            ->where('profile_id', $profile)->where('can_view', 1)->whereIn('menu_id', $menuIds)
            ->pluck('menu_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    private static function isPlatformPlumbing(?string $accessLink): bool
    {
        return str_starts_with(trim((string) $accessLink), '/platform-services');
    }
}
