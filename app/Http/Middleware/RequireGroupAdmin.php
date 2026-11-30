<?php

namespace App\Http\Middleware;

use App\Services\Group\GroupAccess;
use App\Support\PersonalAccessTokenResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts a route to a group admin: a user holding an active `group_admins` grant for the parent institute they live in — or that user's delegate while they
 * are inside one of that parent's branches.
 *
 *     Route::post(...)->middleware(['api.token', 'group.admin']);
 *
 * On success the request carries `group_actor` (App\Services\Group\GroupActor) and `group_token_id` (the id of the token that made the call), so a controller
 * never re-derives either. The rule itself lives in GroupAccess::resolve(); nothing here trusts a request value for identity.
 *
 * 404, NOT 403, for every refusal — no token, bad token, expired token, not a group admin, grant revoked. The house rule for cross-tenant refusals
 * (RequirePlatformOwner): a 403 would confirm that the group endpoints exist and that the caller found the wrong door.
 *
 * It authenticates for itself rather than trusting `api.token` to be listed beside it: a gate whose safety depends on a neighbour is one route edit from
 * being a no-op, and this is the gate on impersonation.
 */
class RequireGroupAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = trim((string) ($request->bearerToken() ?: $request->input('token')));

        if ($token === '') {
            return $this->deny();
        }

        $accessToken = PersonalAccessTokenResolver::findToken($token);
        $user = $accessToken?->tokenable;

        if (! $user) {
            return $this->deny();
        }

        // findToken() resolves by hash and does not consider expiry.
        if ($accessToken->expires_at !== null && $accessToken->expires_at->isPast()) {
            return $this->deny();
        }

        $actor = GroupAccess::resolve($user);

        if ($actor === null) {
            return $this->deny();
        }

        $request->attributes->set('group_actor', $actor);
        $request->attributes->set('group_token_id', (int) $accessToken->id);

        return $next($request);
    }

    private function deny(): Response
    {
        return response()->json(['status' => 0, 'message' => 'Not found.'], 404);
    }
}
