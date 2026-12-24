<?php

namespace App\Services\Help;

use Illuminate\Support\Facades\DB;

/**
 * The right to use Help Guide for the roles of a NEW organisation (sibling of App\Domain\MasterSetup\Access\ProvisionRights).
 *
 * The migration 2027_01_21_090200 granted view to the profiles that existed on the day it ran. An organisation created after it starts from `SchoolSetupController::DEFAULT_MENU_RIGHTS`,
 * limited to ACTIVE menu rows (`status = 1`), and the Help row is hidden (`status = 0`, like every Platform Services row), and `MenuRight` has no role default (no row means no right).
 * So without this a new organisation's people see no Help guide at all, not even the platform guides every organisation reads.
 *
 *   VIEW                    every profile of the organisation: help is for everybody who is signed in
 *   ADD, EDIT and DELETE    the administrator profile only; any other role is given them by an administrator, in Roles and Permissions
 *
 * Found by the row's access link, never by id (ids differ per host). Nothing is written here: the caller inserts the rows, in its own transaction, with the rest of the organisation's
 * first rights.
 */
final class HelpGuideProvisionRights
{
    /**
     * @param  array<array-key, int|string|null>  $profiles  the organisation's profile ids, keyed by role_key (`administrator`, `employee`, ...)
     * @return list<array<string, mixed>> rights rows ready to insert (empty when the row does not exist on this host, there is no organisation, or there is no profile)
     */
    public static function rows(int $tenantId, array $profiles): array
    {
        if ($tenantId <= 0) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $profiles), fn (int $id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $menuId = DB::table('tblmenumaster_g2g')->where('access_link', HelpGuides::menuLink())->value('id');
        if ($menuId === null) {
            return [];
        }

        $administrator = (int) ($profiles['administrator'] ?? 0);
        $rows = [];

        foreach ($ids as $profileId) {
            $manages = $administrator > 0 && $profileId === $administrator ? 1 : 0;

            $rows[] = [
                'menu_id' => (int) $menuId,
                'profile_id' => $profileId,
                // ALWAYS stamped with the new organisation, like every other row seeded here
                'sub_institute_id' => $tenantId,
                'can_view' => 1,
                'can_add' => $manages,
                'can_edit' => $manages,
                'can_delete' => $manages,
                'dashboard_right' => 0,
                'is_mobile' => 0,
                'created_at' => now(),
            ];
        }

        return $rows;
    }
}
