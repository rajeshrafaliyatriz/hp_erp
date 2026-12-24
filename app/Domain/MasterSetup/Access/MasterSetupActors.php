<?php

namespace App\Domain\MasterSetup\Access;

use App\Support\PersonalAccessTokenResolver;
use App\Support\RoleKey;
use App\Support\UserOrganization;
use Illuminate\Http\Request;

/** Builds the actor from the bearer token. Remembered on the request so the middleware and the controller ask the database once. */
final class MasterSetupActors
{
    private const ATTRIBUTE = 'master_setup_actor';

    public function fromRequest(Request $request): ?MasterSetupActor
    {
        if ($request->attributes->has(self::ATTRIBUTE)) {
            $cached = $request->attributes->get(self::ATTRIBUTE);

            return $cached instanceof MasterSetupActor ? $cached : null;
        }

        $actor = $this->fromToken(trim((string) $request->bearerToken()));
        $request->attributes->set(self::ATTRIBUTE, $actor ?? false);

        return $actor;
    }

    public function fromToken(string $raw): ?MasterSetupActor
    {
        if ($raw === '') {
            return null;
        }

        $token = PersonalAccessTokenResolver::findToken($raw);
        $user = $token?->tokenable;

        // findToken() resolves by hash and does not look at expiry.
        if (! $user || ($token->expires_at !== null && $token->expires_at->isPast())) {
            return null;
        }

        $org = UserOrganization::idOf($user);
        if ($org === null || $org <= 0) {
            return null;
        }

        $profile = (int) ($user->user_profile_id ?? 0);

        return new MasterSetupActor((int) $user->id, $org, $profile > 0 ? $profile : null, RoleKey::forUser($user));
    }
}
