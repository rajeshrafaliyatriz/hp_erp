<?php

namespace App\Domain\MasterSetup\Access;

use Illuminate\Support\Facades\DB;

/**
 * The right to use Master Setup for the Administrator of a NEW organisation.
 *
 * `TenantProvisioner::seedMenuRights` gives a new organisation only the rights in `SchoolSetupController::DEFAULT_MENU_RIGHTS`, and only for menu rows that are active (`status = 1`).
 * Master Setup's row is hidden (`status = 0`, like every Platform Services row), and `MenuRight` has no role default (no row means no right), so without this the Administrator of any
 * organisation created after the migration would be refused the page they are meant to own. The migration that made the row (`2027_01_22_100100`) granted only the administrators that
 * existed on the day it ran.
 *
 * Found by the row's access link, never by id (ids differ per host). Nothing is granted to any other role: HR is given the right by an administrator, in Roles and Permissions.
 */
final class ProvisionRights
{
    /**
     * @return list<array<string, mixed>> rights rows ready to insert (empty when the row does not exist on this host or there is no administrator profile)
     */
    public static function rows(int $tenantId, ?int $administratorProfileId): array
    {
        if ($tenantId <= 0 || $administratorProfileId === null || $administratorProfileId <= 0) {
            return [];
        }

        $menuId = DB::table('tblmenumaster_g2g')->where('access_link', (string) config('master_setup.rights.link', '/platform-services/master-setup'))->value('id');
        if ($menuId === null) {
            return [];
        }

        return [[
            'menu_id' => (int) $menuId,
            'profile_id' => $administratorProfileId,
            'sub_institute_id' => $tenantId,
            'can_view' => 1,
            'can_add' => 1,
            'can_edit' => 1,
            'can_delete' => 1,
            'dashboard_right' => 0,
            'is_mobile' => 0,
            'created_at' => now(),
        ]];
    }
}
