<?php

namespace App\Domain\Onboarding\Visibility;

use App\Domain\Onboarding\Viewer;
use App\Support\MenuRight;

/**
 * May this person see everyone's progress (the People view)?
 *
 * Decided exactly the way the route's `platformright:/platform-services/onboarding,view` middleware decides it (`MenuRight::idForAccessLink` then `MenuRight::can`), so the
 * screen's "People" tab is offered when, and only when, the endpoint behind it would answer. The row is a hidden one (`status = 0`) on purpose: it is a right to be
 * granted, not a screen in a sidebar, so this does not ask for `status = 1`.
 */
final class ManageRight
{
    public const LINK = '/platform-services/onboarding';

    public static function held(Viewer $viewer): bool
    {
        if (! $viewer->hasRole()) {
            return false;
        }

        $menuId = MenuRight::idForAccessLink(self::LINK);

        return $menuId !== null && MenuRight::can((int) $viewer->profileId, $menuId, $viewer->tenant, 'view');
    }
}
