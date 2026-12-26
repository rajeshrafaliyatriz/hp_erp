<?php

namespace App\Services\IndustryPack;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The right to see the "Capability Model" folder, for the administrator and HR of an organisation.
 *
 * ── THE GAP THIS CLOSES ────────────────────────────────────────────────────
 *
 * `SchoolSetupController::DEFAULT_MENU_RIGHTS` grants a new organisation's administrator and HR the three library screens (Roles, Tasks & Skills; Competencies; Frameworks & Requirements)
 * and their top container, but NOT the folder between them: since the 14 Dec 2026 sidebar grouping those screens sit under "Capability Model", and the sidebar shows a screen only when
 * EVERY ancestor row is viewable (`tblmenumasterG2gController::buildMenuTree`). Measured on live on 26 Dec: tenant 28, made through the create form that day, held 16 rights rows against
 * 186 on tenant 6 and no row for the folder, so its administrator could open the library by URL but not find it. The starter content of an industry pack would have been there and invisible.
 *
 * The folder is found by its access link, never by id (ids differ per host). View only: a folder is not something anybody adds to or edits.
 *
 * Existing organisations: {@see candidates()} lists the profiles that hold a library screen and not its folder, and says which of them it must NOT grant (a profile that would see
 * more than the library screens, the "dormant rows" trap of memory g2g-leaf-only-grant). The artisan command `capability:grant-folder-rights` applies it, dry run by default.
 */
final class CapabilityFolderRights
{
    /** The folder, by access link. */
    public const FOLDER_LINK = '/module/capability-intelligence/capability-model';

    /** The library screens the administrator and HR of a new organisation are given (DEFAULT_MENU_RIGHTS), by access link: all three live under the folder. */
    public const LIBRARY_LINKS = [
        '/module/capability-intelligence/capability-library',
        '/module/capability-intelligence/competency-library',
        '/module/capability-intelligence/competency-framework',
    ];

    /** The role keys that hold the library screens by default. */
    private const ROLES = ['administrator', 'hr_manager'];

    /**
     * @param  array<array-key, int|string|null>  $profiles  the organisation's profile ids, keyed by role_key
     * @return list<array<string, mixed>>  rights rows ready to insert; empty when the folder does not exist on this host
     */
    public static function rows(int $tenantId, array $profiles): array
    {
        if ($tenantId <= 0) {
            return [];
        }

        $folder = DB::table('tblmenumaster_g2g')->where('access_link', self::FOLDER_LINK)->where('status', 1)->value('id');

        if ($folder === null) {
            return [];
        }

        $rows = [];

        foreach (self::ROLES as $role) {
            $profileId = (int) ($profiles[$role] ?? 0);

            if ($profileId <= 0) {
                continue;
            }

            $rows[] = [
                'menu_id' => (int) $folder, 'profile_id' => $profileId,
                // ALWAYS stamped with the new organisation, like every other row seeded here
                'sub_institute_id' => $tenantId,
                'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'created_at' => now(),
            ];
        }

        return $rows;
    }

    /**
     * Profiles that hold at least one library screen with view and no view of the folder.
     *
     * @return list<array{profile_id:int, tenant:int, role_key:?string, name:string, screens:list<int>, would_also_reveal:list<string>, grant:bool}>
     *         `grant` is false when the folder would also reveal something that is not one of the three library screens: that row is reported, not granted.
     */
    public static function candidates(?ConnectionInterface $db = null): array
    {
        $db ??= DB::connection();
        $folder = $db->table('tblmenumaster_g2g')->where('access_link', self::FOLDER_LINK)->where('status', 1)->first(['id']);

        if (! $folder) {
            return [];
        }

        $screens = $db->table('tblmenumaster_g2g')->whereIn('access_link', self::LIBRARY_LINKS)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $children = $db->table('tblmenumaster_g2g')->where('parent_id', $folder->id)->where('status', 1)->pluck('menu_name', 'id')->all();
        $out = [];

        $holders = $db->table('tblgroupwise_rights_g2g as g')
            ->join('tbluserprofilemaster as p', 'p.id', '=', 'g.profile_id')
            ->whereIn('g.menu_id', $screens)->where('g.can_view', 1)
            ->whereNotExists(function ($q) use ($folder) {
                $q->select(DB::raw(1))->from('tblgroupwise_rights_g2g as f')->whereColumn('f.profile_id', 'g.profile_id')->where('f.menu_id', $folder->id)->where('f.can_view', 1);
            })
            ->get(['p.id as profile_id', 'p.sub_institute_id as tenant', 'p.role_key', 'p.name', 'g.menu_id']);

        foreach ($holders->groupBy('profile_id') as $profileId => $rows) {
            $first = $rows->first();
            $held = $db->table('tblgroupwise_rights_g2g')->where('profile_id', $profileId)->where('can_view', 1)->whereIn('menu_id', array_keys($children))->pluck('menu_id')->map(fn ($v) => (int) $v)->all();
            $extra = array_values(array_diff($held, $screens));

            $out[] = [
                'profile_id' => (int) $profileId, 'tenant' => (int) $first->tenant, 'role_key' => $first->role_key, 'name' => (string) $first->name,
                'screens' => array_values(array_unique($rows->pluck('menu_id')->map(fn ($v) => (int) $v)->all())),
                'would_also_reveal' => array_map(fn (int $id) => $children[$id], $extra),
                'grant' => $extra === [],
            ];
        }

        usort($out, fn (array $a, array $b) => [$a['tenant'], $a['profile_id']] <=> [$b['tenant'], $b['profile_id']]);

        return $out;
    }
}
