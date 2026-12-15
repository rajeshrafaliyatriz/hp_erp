<?php

namespace App\Domain\Automation\Policy;

use App\Services\Ai\AiRequestScope;
use App\Support\RoleKey;

/**
 * The person asking, as the engine needs to know them: who, in which organisation, with which role.
 *
 * Built from the request's AiRequestScope (the middleware resolved it from the token; nothing here reads request input). The role is compared through RoleKey,
 * never through a raw role_key column. An administrator is the role `administrator`; `tbluser.is_admin` is NOT used because three people on dev have the flag
 * and a profile that says otherwise.
 */
final class Caller
{
    public function __construct(
        public readonly int $userId,
        public readonly int $tenantId,
        public readonly ?int $profileId,
        public readonly ?string $role,
    ) {
    }

    public static function fromScope(AiRequestScope $scope): self
    {
        return new self($scope->userId, $scope->selectedInstituteId, $scope->userProfileId, RoleKey::forUserId($scope->userId));
    }

    public function isAdministrator(): bool
    {
        return $this->role === 'administrator';
    }
}
