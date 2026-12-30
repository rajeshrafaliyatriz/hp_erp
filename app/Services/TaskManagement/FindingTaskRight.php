<?php

namespace App\Services\TaskManagement;

use App\Support\MenuRight;
use App\Support\MenuRightsEnforcement;
use App\Support\RolePolicy;

/**
 * May this person create a task from a finding on the "Needs your attention" card? Role and Permissions decides (the owner's call, 30 Dec 2026: until then the product had no right
 * to create a task, so the button was offered to everybody who saw the card).
 *
 * THE RIGHT is "Add" on the Task Management Dashboard row of Role and Permissions (access_link ACCESS_LINK): the screen whose "Assign Task" button opens the very form the card opens.
 * A role that holds Add there may create a task from a finding; an administrator always may, as for every other right of the product (config menu_rights_enforcement.administrator_bypass:
 * the matrix gives them every right, and an organisation's own administrator must never be locked out by a missing row).
 *
 * IT IS THE PRODUCT'S OWN DECISION, NOT A COPY OF IT. The rows are found the way the write-route rules find theirs (MenuRightsEnforcement::menuIdsFor: by address, never by a numeric
 * id, because the two databases number their rows differently, and the right on ANY row that carries the address is enough), and the person's right on a row is MenuRight::can, which is
 * the one precedence the rest of the product uses (individual deny, then group, with the organisation's own rights row preferred over a legacy one).
 *
 * WHAT THIS DOES NOT DO. It decides whether the card OFFERS the button. `POST /task` (the create itself) is shared by every screen that makes a task, the person's own quick add
 * included, and has no menu-right rule of its own, so a person without this right can still make a task from the Task Management Dashboard. Making that stricter is a separate decision
 * for the whole product (a `menu_rights_enforcement` rule, shadow first); it is not taken here.
 *
 * Nothing is written, and the answer is not cached beyond MenuRightsEnforcement::menuIdsFor's own five minutes for the row ids: a tick in Role and Permissions shows on the next dashboard load.
 */
final class FindingTaskRight
{
    /** The Role and Permissions row whose Add right is the right to create a task from a finding. The same address as the dashboard's entry in hooks/content-map-m6.ts on the front end. */
    public const ACCESS_LINK = '/module/task-management/task-management-dashboard';

    /**
     * @param  object|null  $user    the owner of the bearer token
     * @param  int|null     $tenant  that person's organisation (the token's owner's own, never a request field)
     */
    public function holds(?object $user, ?int $tenant): bool
    {
        if ($user === null || $tenant === null) {
            return false;
        }

        if ((bool) config('menu_rights_enforcement.administrator_bypass', true) && RolePolicy::isAdministratorUser($user)) {
            return true;
        }

        $profileId = (int) ($user->user_profile_id ?? 0);

        if ($profileId <= 0) {
            return false;
        }

        // A catalogue without the row has nobody to ask: the right is not held (an offer, unlike a refusal, does not fail open).
        foreach (MenuRightsEnforcement::menuIdsFor(self::ACCESS_LINK) as $menuId) {
            if (MenuRight::can($profileId, $menuId, $tenant, 'add')) {
                return true;
            }
        }

        return false;
    }
}
