<?php

namespace App\Services\TaskManagement;

use App\Support\MenuRight;
use App\Support\MenuRightsEnforcement;
use App\Support\RolePolicy;

/**
 * May this person create a task with the product's Assign Task form? Role and Permissions decides (the owner's call, 30 Dec 2026: until then the product had no right to create a task, so the
 * button was offered to everybody who could reach it).
 *
 * THE RIGHT is "Add" on the Task Management Dashboard row (access_link ACCESS_LINK): the screen whose "Assign Task" button opens the form. A role that holds Add there may create a task; an
 * administrator always may, as for every other right of the product (config menu_rights_enforcement.administrator_bypass: the matrix gives them every right, and an organisation's own
 * administrator must never be locked out by a missing row).
 *
 * WHERE IT IS ASKED. The "Needs your attention" card (its task lookup answers `can_create`) and every screen that opens the Assign Task form to CREATE a task: the Task Management Dashboard, the
 * Task Calendar and a project's backlog, through GET /api/task-management/create-right (TaskCreateRightController). Their "Assign Task" buttons are hidden for a person without the right.
 *
 * IT IS THE PRODUCT'S OWN DECISION, NOT A COPY OF IT. The rows are found the way the write-route rules find theirs (MenuRightsEnforcement::menuIdsFor: by address, never by a numeric id, because
 * the two databases number their rows differently, and the right on ANY row that carries the address is enough), and the person's right on a row is MenuRight::can, which is the one precedence the
 * rest of the product uses (individual deny, then group, with the organisation's own rights row preferred over a legacy one).
 *
 * WHAT THIS DOES NOT DO. It decides whether a button is OFFERED. `POST /task` (the create itself) is shared by every screen that makes a task, the person's own quick add included, and has no
 * menu-right rule of its own, so a person without this right who calls it directly can still make a task. Making that stricter is a separate decision for the whole product (a
 * `menu_rights_enforcement` rule, shadow first); it is not taken here.
 *
 * Nothing is written, and the answer is not cached beyond MenuRightsEnforcement::menuIdsFor's own five minutes for the row ids: a tick in Role and Permissions shows on the next page load.
 */
final class TaskCreateRight
{
    /** The Role and Permissions row whose Add right is the right to create a task. The same address as the dashboard's entry in hooks/content-map-m6.ts on the front end. */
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
