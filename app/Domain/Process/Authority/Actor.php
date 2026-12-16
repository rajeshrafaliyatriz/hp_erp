<?php

namespace App\Domain\Process\Authority;

use App\Support\RoleKey;
use Illuminate\Http\Request;

/**
 * The person asking, as the Process builder needs to know them: who, in which organisation, with which profile and role.
 *
 * THE ORGANISATION IS THE TOKEN OWNER'S OWN, never the one a request names. `AiScopeResolver` lets a platform owner act in an organisation they name (an AI-console feature);
 * the Process builder does not: platform owner accounts get no bypass of the tenant filter (CONTRACT.md section 6), so this reads `tbluser.sub_institute_id` of the token's owner as
 * `AiAuth` resolved it, and an account with no organisation of its own is refused rather than given one.
 *
 * The role is compared through RoleKey and never through a raw `role_key` column (30 of 42 profiles on live have a NULL one). `tbluser.is_admin` is NOT used: three people on dev
 * carry the flag with a profile that says otherwise.
 */
final class Actor
{
    public function __construct(
        public readonly int $userId,
        public readonly int $tenantId,
        public readonly ?int $profileId,
        public readonly ?string $role,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        $auth = (array) $request->attributes->get('ai_auth', []);
        $user = (int) ($auth['user_id'] ?? 0);
        $tenant = (int) ($auth['sub_institute_id'] ?? 0);

        if ($user <= 0 || $tenant <= 0) {
            throw new ProcessForbidden('Your account is not part of an organisation, so it has no processes.');
        }

        $profile = $auth['user_profile_id'] ?? null;

        return new self($user, $tenant, $profile === null ? null : (int) $profile, RoleKey::forUserId($user));
    }

    public function isAdministrator(): bool
    {
        return $this->role === 'administrator';
    }
}
