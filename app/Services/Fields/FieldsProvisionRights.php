<?php

namespace App\Services\Fields;

use Illuminate\Support\Facades\DB;

/**
 * The right to use Field settings for the Administrator of a NEW organisation.
 *
 * `TenantProvisioner::seedMenuRights` gives a new organisation only the rights in `SchoolSetupController::DEFAULT_MENU_RIGHTS`, and only for menu rows that are active (`status = 1`).
 * Field settings' row is hidden (`status = 0`, like every Platform Services row) and `MenuRight` has no role default, so without this the Administrator of any organisation created after
 * migration `2027_01_16_094000` (which granted only the administrators that existed on the day it ran) would get a 403 on the whole screen. Found by the row's access link, never by id
 * (ids differ per host). Nothing is granted to any other role: HR is given the right by an administrator, in Roles and Permissions. Same pattern as MasterSetup\Access\ProvisionRights.
 */
final class FieldsProvisionRights
{
    /**
     * @return list<array<string, mixed>> rights rows ready to insert (empty when the row does not exist on this host or there is no administrator profile)
     */
    public static function rows(int $tenantId, ?int $administratorProfileId): array
    {
        if ($tenantId <= 0 || $administratorProfileId === null || $administratorProfileId <= 0) {
            return [];
        }

        $menuId = DB::table('tblmenumaster_g2g')->where('access_link', (string) config('fields.rights.link', '/platform-services/fields-configuration'))->value('id');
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
