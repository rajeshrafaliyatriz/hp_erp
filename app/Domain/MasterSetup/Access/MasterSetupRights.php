<?php

namespace App\Domain\MasterSetup\Access;

use App\Domain\MasterSetup\Registry\Area;
use App\Support\MenuRight;

/**
 * May this person do this to this area? Asked again by every controller, because the route gate (`platformright:`) is only the DOOR: with no `?module=` it admits a holder of the verb on
 * ANY module row, which says nothing about leave policy specifically.
 *
 * Two rows grant it, the same way Field settings and Communication are gated: the hidden Master Setup row (`config('master_setup.rights.link')`, granted to administrators), or the
 * Platform Services row of the area's own module (`/platform-services/workflow?module=hrms`), so an administrator can hand one module's setup to its own manager through Roles and
 * Permissions without handing over the rest. The rows are looked up by access link, never by id (ids differ per host). Individual deny beats group deny beats allow: `MenuRight`.
 */
final class MasterSetupRights
{
    /** @var array<string, ?int> */
    private array $menuIds = [];

    public function allows(MasterSetupActor $actor, Area $area, string $verb): bool
    {
        if ($actor->profileId === null) {
            return false;
        }

        $links = [
            (string) config('master_setup.rights.link', '/platform-services/master-setup'),
            str_replace('{module}', $area->module(), (string) config('master_setup.rights.module_template', '/platform-services/workflow?module={module}')),
        ];

        foreach ($links as $link) {
            $menuId = $this->menuId($link);
            if ($menuId !== null && MenuRight::can($actor->profileId, $menuId, $actor->orgId, $verb)) {
                return true;
            }
        }

        return false;
    }

    /** Whether this person may open Master Setup at all (any visible area), for the central page's list. */
    public function allowsAnyView(MasterSetupActor $actor, array $areas): bool
    {
        foreach ($areas as $area) {
            if ($this->allows($actor, $area, 'view')) {
                return true;
            }
        }

        return false;
    }

    private function menuId(string $link): ?int
    {
        return $this->menuIds[$link] ??= MenuRight::idForAccessLink($link);
    }
}
