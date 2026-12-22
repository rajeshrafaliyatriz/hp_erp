<?php

namespace App\Support\Competency;

use App\Support\RoleKey;
use App\Support\SubjectAuthority;
use Illuminate\Http\JsonResponse;

/**
 * WHO MAY CHANGE THE ENGINE'S SWITCHES (P1, owner decision of 7 Dec 2026): an HR Manager or an administrator - never an HR Executive.
 *
 * Covers the three engine switches (EngineSettingsController), the plan-closing switch (PlanSettingsController), and the role-fit switch and the group weights (GroupWeightsController).
 * The route lock for all of them is the Role and Permissions matrix (`capgate:...competency-framework@edit`); an HR Executive can hold that right, so the controllers ALSO refuse the role by
 * name. Only the HR Executive is refused here: every other role keeps exactly what the matrix gives it (an administrator always passes the lock; an HR Manager passes when the matrix says so;
 * a role nobody granted the right is stopped by the lock before the controller runs).
 *
 * The role is resolved through RoleKey (stable `role_key`, then the exact legacy names) and never read raw: role_key is NULL on the application host.
 */
final class SwitchOwnership
{
    public const REFUSAL = 'Only an HR Manager or an administrator can change this setting. HR Executives can see it but not change it.';

    /** Is this person an HR Executive (the one role that may look but not change)? */
    public static function refuses(?int $userId): bool
    {
        return RoleKey::forUserId($userId) === 'hr_executive';
    }

    /** May this person change the switches - the answer a screen shows as "can edit". The route lock and the matrix still apply on top of it. */
    public static function mayChange(?int $userId): bool
    {
        return !self::refuses($userId) && SubjectAuthority::userSatisfies($userId, SubjectAuthority::RECORD_OWNERS);
    }

    /** 403 with the plain sentence, in the module's usual envelope. */
    public static function refusal(): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => self::REFUSAL], 403);
    }
}
