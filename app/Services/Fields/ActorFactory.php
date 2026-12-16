<?php

namespace App\Services\Fields;

use App\Domain\Fields\Actor;
use App\Http\Middleware\RequirePlatformOwner;
use App\Services\Group\GroupDelegates;
use App\Support\PersonalAccessTokenResolver;
use App\Support\RoleKey;
use App\Support\UserOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Who is asking, built from the TOKEN'S OWNER and from nothing the caller typed (rule R5).
 *
 * The organisation is the one written on the account (`tbluser.sub_institute_id`). A header (`X-AI-Institute-Id`) or an input (`sub_institute_id`) is never read here: those are what
 * lets a platform owner, or an account that has no organisation, name any organisation on the older routes, and this feature is exactly where that must not happen. A platform owner
 * acts through their own organisation like everybody else; being one only lets them manage platform fields.
 *
 * Used by the new routes and by the guard middleware, which runs before a route's own authentication and so has to read the token itself.
 */
final class ActorFactory
{
    private const ATTRIBUTE = 'fields_actor';

    /** The actor of this request, or null when there is no valid token. Remembered on the request, so the guard and the controller ask the database once. */
    public function fromRequest(Request $request): ?Actor
    {
        if ($request->attributes->has(self::ATTRIBUTE)) {
            $cached = $request->attributes->get(self::ATTRIBUTE);

            return $cached instanceof Actor ? $cached : null;
        }

        $actor = $this->fromToken(trim((string) ($request->bearerToken() ?: $request->input('token'))));
        $request->attributes->set(self::ATTRIBUTE, $actor ?? false);

        return $actor;
    }

    public function fromToken(string $raw): ?Actor
    {
        if ($raw === '') {
            return null;
        }

        $token = PersonalAccessTokenResolver::findToken($raw);
        $user = $token?->tokenable;

        // findToken() resolves by hash and does not look at expiry (AiAuth checks it the same way).
        if (! $user || ($token->expires_at !== null && $token->expires_at->isPast())) {
            return null;
        }

        return $this->forUser($user);
    }

    public function forUser(object $user): Actor
    {
        $userId = (int) ($user->id ?? 0);
        $profileId = (int) ($user->user_profile_id ?? 0);

        return new Actor(
            userId: $userId,
            orgId: UserOrganization::idOf($user),
            roleKey: RoleKey::forUser($user),
            profileId: $profileId > 0 ? $profileId : null,
            isPlatformOwner: FieldSchema::hasTable('platform_owners') && RequirePlatformOwner::isOwner($userId),
            isDelegate: GroupDelegates::isDelegate($user),
        );
    }

    /** The parent organisation of a branch, or null (not a branch, no organisation, or the parent has been deleted). */
    public function parentOf(?int $orgId): ?int
    {
        if ($orgId === null || $orgId <= 0 || ! FieldSchema::hasColumn('school_setup', 'parent_sub_institute_id')) {
            return null;
        }

        $parent = DB::table('school_setup')->where('id', $orgId)->value('parent_sub_institute_id');

        if ($parent === null || (int) $parent <= 0 || (int) $parent === $orgId) {
            return null;
        }

        $live = DB::table('school_setup')->where('id', (int) $parent);

        if (FieldSchema::hasColumn('school_setup', 'deleted_at')) {
            $live->whereNull('deleted_at');
        }

        return $live->exists() ? (int) $parent : null;
    }
}
