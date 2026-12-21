<?php

namespace App\Domain\Onboarding;

use App\Services\Ai\AiRequestScope;
use App\Support\RoleKey;

/**
 * The person asking: organisation, user, profile and role (CONTRACT.md section 1). Always built from the token's own user (the scope `AiContextHydrator` resolved),
 * never from a request field. The role is `RoleKey::forUserId()` (the stable role key, with the exact legacy names), never a raw `role_key` column and never a display
 * name.
 *
 * A viewer whose organisation, profile or role cannot be resolved has no journeys: guessing a role would be the substring-matching mistake in a friendlier place, and
 * the screen shows one plain sentence asking them to contact their administrator.
 */
final readonly class Viewer
{
    /** The words a person reads for each role (sentence case; the role key is for code). */
    private const LABELS = [
        'employee' => 'Employee',
        'reporting_manager' => 'Reporting manager',
        'department_head' => 'Department head',
        'hr_executive' => 'HR executive',
        'hr_manager' => 'HR manager',
        'administrator' => 'Administrator',
        'executive' => 'Executive',
        'auditor' => 'Auditor',
        'recruiter' => 'Recruiter',
    ];

    public function __construct(
        public int $tenant,
        public int $userId,
        public ?int $profileId,
        public ?string $roleKey,
    ) {
    }

    public static function fromScope(AiRequestScope $scope): self
    {
        $profileId = $scope->userProfileId !== null && $scope->userProfileId > 0 ? $scope->userProfileId : null;

        return new self(
            $scope->selectedInstituteId,
            $scope->userId,
            $profileId,
            $profileId === null ? null : RoleKey::forUserId($scope->userId),
        );
    }

    /** Can anything be shown to this person? */
    public function hasRole(): bool
    {
        return $this->tenant > 0 && $this->userId > 0 && $this->profileId !== null && $this->roleKey !== null;
    }

    public function roleLabel(): ?string
    {
        return self::labelFor($this->roleKey);
    }

    public static function labelFor(?string $roleKey): ?string
    {
        return $roleKey === null ? null : (self::LABELS[$roleKey] ?? ucfirst(str_replace('_', ' ', $roleKey)));
    }
}
