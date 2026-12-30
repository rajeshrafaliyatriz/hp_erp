<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Support\PersonalAccessTokenResolver;

class authMiddleware
{
    /**
     * Allow the request only if the caller is actually authenticated.
     *
     * The previous check was `if (!session()->all())`. Under the `web` group a
     * session always contains at least `_token`, so that array is never empty
     * and the guard never fired - every route in routes/lms.php, user.php,
     * settings.php, hrms.php and the school_setup group was reachable with no
     * credentials at all.
     *
     * Authentication is now satisfied by either:
     *   1. a real Laravel session (authController@login sets `user_id`), which
     *      is how the Blade admin UI authenticates; or
     *   2. a valid Sanctum personal access token, which is how the Next.js
     *      frontends authenticate - they send it as the `token` query/body
     *      parameter, or as a normal Bearer header.
     */
    public function handle(Request $request, Closure $next)
    {
        if ($this->hasSession()) {
            // a Blade session is not a token, so the global access gate (EnsureCurrentEmployee) does not see it: the same two doors are asked here (S2 / E, 30 Dec 2026)
            return $this->exitDoorRefusal($request) ?? $next($request);
        }

        if ($this->hasValidToken($request)) {
            return $next($request);
        }

        // API-style callers get JSON; browsers get sent to the login page.
        if (
            $request->expectsJson()
            || $request->header('Accept') === 'application/json'
            || $request->input('type') === 'API'
        ) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        /*
         * F-122. This was route('login'), and there is no route NAMED 'login' -
         * the login page is named 'login.index' (its URI is /login, which is
         * what made the mistake look right). Every unauthenticated browser hit
         * on any of the ~1800 routes behind this middleware therefore threw
         *
         *   Symfony\Component\Routing\Exception\RouteNotFoundException
         *
         * and rendered a 500 instead of a login page. A session timeout looked
         * like a broken product.
         */
        return redirect()->route('login.index');
    }

    /** A session is only authenticated once login has stored the user id. */
    private function hasSession(): bool
    {
        return session()->has('user_id') && session()->get('user_id');
    }

    /**
     * THE TWO DOORS OF AN EXIT FOR A BROWSER SESSION (S2 / E, 30 Dec 2026). The person's own row is asked at most once in five minutes (the answer is kept in the session), so the cost is one
     * small read per five minutes of use, not one per page.
     *
     *   Door 2 (the grace window is over, the account is switched off or deleted): the session is ended and the person goes to the login page, or gets a 401 if the caller wants JSON;
     *   Door 1 (the last working day has passed): only the payslips and documents (ExitAccessRules) open, anything else is a 403 with the sentence.
     *
     * It never throws: a failure here is reported and the page is served as before (the layers behind still apply).
     */
    private function exitDoorRefusal(Request $request)
    {
        try {
            $userId = (int) session()->get('user_id');
            $seen = session()->get('_exit_door');

            if (! is_array($seen) || (int) ($seen['at'] ?? 0) < time() - 300 || (int) ($seen['user'] ?? 0) !== $userId) {
                $columns = ['id', 'sub_institute_id', 'status', 'deleted_at'];
                foreach (['terminated_date', 'group_home_user_id'] as $optional) {
                    if (\App\Services\Attendance\ShiftSchema::hasColumn('tbluser', $optional)) {
                        $columns[] = $optional;
                    }
                }
                $row = \Illuminate\Support\Facades\DB::table('tbluser')->where('id', $userId)->first($columns);
                if ($row === null) {
                    return null;
                }

                $tenant = (int) ($row->sub_institute_id ?? 0);
                $left = \App\Support\CurrentEmployee::leavingDate($row->terminated_date ?? null);
                $grace = $left !== null && $tenant > 0 ? \App\Services\People\LeavingPolicy::graceDays($tenant, $left) : 0;
                $door = \App\Support\CurrentEmployee::doorOf($row, $tenant > 0 ? \App\Domain\MasterSetup\TenantClock::today($tenant) : gmdate('Y-m-d'), $grace);
                $seen = ['at' => time(), 'user' => $userId, 'door' => $door, 'left' => $left, 'until' => $left !== null ? \App\Support\CurrentEmployee::loginUntil($left, $grace) : null];
                session()->put('_exit_door', $seen);
            }

            if ($seen['door'] === \App\Support\CurrentEmployee::OPEN) {
                return null;
            }

            $wantsJson = $request->expectsJson() || $request->header('Accept') === 'application/json' || $request->input('type') === 'API';

            if ($seen['door'] === \App\Support\CurrentEmployee::LOGIN_CLOSED) {
                $request->session()->flush();

                return $wantsJson
                    ? response()->json(['status' => 0, 'message' => 'Your login has been switched off. Please contact HR if you need something from your time here.', 'code' => 'login_switched_off'], 401)
                    : redirect()->route('login.index');
            }

            if (\App\Support\ExitAccessRules::allows($request->method(), $request->path())) {
                return null;
            }

            $message = 'Your last working day was ' . \App\Support\CurrentEmployee::say((string) $seen['left']) . '. You can still open your payslips and documents until ' . \App\Support\CurrentEmployee::say((string) $seen['until']) . '.';

            return $wantsJson ? response()->json(['status' => 0, 'message' => $message, 'code' => 'former_employee'], 403) : response($message, 403);
        } catch (\Throwable $caught) {
            report($caught);

            return null;
        }
    }

    private function hasValidToken(Request $request): bool
    {
        $token = $request->input('token') ?: $request->bearerToken();

        if (!$token) {
            return false;
        }

        return PersonalAccessTokenResolver::findToken($token) !== null;
    }
}
