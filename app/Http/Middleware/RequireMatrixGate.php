<?php

namespace App\Http\Middleware;

use App\Support\MenuRight;
use App\Support\PersonalAccessTokenResolver;
use App\Support\RoleKey;
use App\Support\UserOrganization;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * THE MATRIX LOCK ON A CAPABILITY WRITE (QF20, 5 Dec 2026; decisions DEC22 "matrix decides, admin always in" and DEC22b "on everywhere at deploy").
 *
 *     ->middleware('capgate:/module/capability-intelligence/competency-framework@edit')
 *
 * The caller passes when
 *
 *   - they are an ADMINISTRATOR (the role, always - so nobody can lock the admin out: on live tenant 7 even the Admin profile holds view-only rows), or
 *   - their profile holds the named right (`view|add|edit|delete`) on the named screen in `tblgroupwise_rights_g2g`, decided by App\Support\MenuRight - the one rule every other
 *     matrix gate uses, so an individual DENY still beats a group grant.
 *
 * More than one `<link>@<action>` may be listed for a write that two screens perform; any one is enough.
 *
 * WHY NOT `anyaccess:admin,<link>@<action>`, WHICH ALREADY DOES THIS: two reasons. (1) The refusal there is a bare "You do not have permission"; here it names the screen and the right,
 * because that is a row an administrator can change - the rule is "the matrix decides", never "admins only". (2) The emergency lever below, which `anyaccess` (used by the LMS and
 * Platform Services) must not grow.
 *
 * THE EMERGENCY LEVER (config/competency.php, NOT set by default): `matrix_gates_off`, or a list of exempt organisations. The owner chose "on everywhere at deploy"; measured before this
 * shipped, the HR Manager holds view-only on every Capability screen (18 profiles), so a deploy before those rows are granted stops HR editing. The lever lets that be undone without a code
 * change. It is read from configuration, never from the request.
 *
 * IDENTITY COMES FROM THE TOKEN, never from the request. A malformed rule fails closed (500), never open - and the action must be spelled out: a write lock that silently defaulted to
 * `view` would be no lock.
 */
class RequireMatrixGate
{
    private const ACTIONS = ['view', 'add', 'edit', 'delete'];

    public function handle(Request $request, Closure $next, string ...$tokens): Response
    {
        $rules = [];

        foreach ($tokens as $token) {
            $token = trim($token);

            if ($token === '') {
                continue;
            }

            if (!str_starts_with($token, '/') || !str_contains($token, '@')) {
                return $this->deny('Access rule must be <screen link>@<action>: ' . $token, 500);
            }

            [$link, $action] = explode('@', $token, 2);

            if (!in_array($action, self::ACTIONS, true)) {
                return $this->deny('Unknown action in access rule: ' . $action, 500);
            }

            $rules[] = [$link, $action];
        }

        if ($rules === []) {
            return $this->deny('Access rule is empty.', 500);
        }

        $bearer = trim((string) ($request->bearerToken() ?: $request->input('token')));
        if ($bearer === '') {
            return $this->deny('Token not provided', 401);
        }

        $user = PersonalAccessTokenResolver::findToken($bearer)?->tokenable;
        if (!$user) {
            return $this->deny('Invalid token', 401);
        }

        $tenant = UserOrganization::idOf($user);
        if ($tenant === null) {
            return UserOrganization::refusal();
        }

        // The emergency lever. Configuration, never the request.
        if ((bool) config('competency.matrix_gates_off', false)
            || in_array($tenant, array_map('intval', (array) config('competency.matrix_gates_exempt_tenants', [])), true)) {
            return $next($request);
        }

        // Admin always in.
        if (RoleKey::satisfies(RoleKey::forUser($user), ['admin'])) {
            return $next($request);
        }

        $profileId = (int) ($user->user_profile_id ?? 0);

        if ($profileId > 0) {
            foreach ($rules as [$link, $action]) {
                $menuId = MenuRight::idForAccessLink($link);

                if ($menuId !== null && MenuRight::can($profileId, (int) $menuId, $tenant, $action)) {
                    return $next($request);
                }
            }
        }

        return $this->deny($this->refusal($rules), 403);
    }

    /** The refusal names the screen(s) and the right, because that is a row an administrator can change. */
    private function refusal(array $rules): string
    {
        $parts = [];

        foreach ($rules as [$link, $action]) {
            $name = DB::table('tblmenumaster_g2g')->where('access_link', $link)->whereNull('deleted_at')->value('menu_name');
            $parts[] = $action . ' rights on ' . ($name ?: 'this screen');
        }

        return 'Your role does not have ' . implode(' or ', array_unique($parts)) . '. An administrator can grant them in Role & Permissions.';
    }

    private function deny(string $message, int $status): Response
    {
        return response()->json(['status' => $status === 500 ? 0 : false, 'message' => $message], $status);
    }
}
