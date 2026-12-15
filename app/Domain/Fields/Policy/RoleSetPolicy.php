<?php

namespace App\Domain\Fields\Policy;

use App\Domain\Fields\Actor;

/**
 * The simplest record policy: a set of role keys may view, a set may edit, and (optionally) a person may view their own record.
 *
 * The employee entity uses it as view = administrator, hr_manager, hr_executive or the person themself; edit = administrator, hr_manager, hr_executive, mirroring the
 * `profile:admin,hr` middleware of the host routes. For an employee the record id IS the user id, which is what "themself" compares.
 *
 * Both questions need the actor to belong to the record's organisation. `isPlatformOwner` and `isDelegate` change nothing here.
 */
final readonly class RoleSetPolicy implements RecordPolicy
{
    /**
     * @param  list<string>  $viewRoles
     * @param  list<string>  $editRoles
     */
    public function __construct(
        private array $viewRoles,
        private array $editRoles,
        private bool $selfCanView = true,
    ) {
    }

    public function canView(Actor $actor, int $orgId, int $recordId): bool
    {
        if (! self::sameOrg($actor, $orgId)) {
            return false;
        }

        if ($actor->hasAnyRole($this->viewRoles)) {
            return true;
        }

        return $this->selfCanView && $actor->userId > 0 && $recordId === $actor->userId;
    }

    public function canEdit(Actor $actor, int $orgId, int $recordId): bool
    {
        return self::sameOrg($actor, $orgId) && $actor->hasAnyRole($this->editRoles);
    }

    private static function sameOrg(Actor $actor, int $orgId): bool
    {
        return $actor->orgId !== null && $actor->orgId === $orgId;
    }
}
