<?php

namespace App\Http\Middleware;

use App\Support\MenuRightsEnforcement;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * D1: the menu rights (Add / Edit / Delete) on the write routes of the modules named in config/menu_rights_enforcement.php, in SHADOW (count, refuse nothing) or ENFORCE (refuse with 403).
 * The whole story, and what is never judged, is in App\Support\MenuRightsEnforcement.
 *
 * GLOBAL, NOT PER ROUTE. 167 routes carry no `api.token` and no group, so no group covers the product; this runs for every request and decides from the PATH, which is known before routing.
 * A request that no rule names costs one method test and a handful of pattern tests.
 *
 * IT CANNOT HURT A REQUEST IN SHADOW. The decision is made before the controller runs (so it sees the rights as they were when the request arrived, not as the write left them), inside a
 * try/catch; the count is written in terminate(), after the response has gone out, also inside one. In ENFORCE an internal error lets the request through (reported once): only a definite
 * "this role holds no such right" refuses.
 */
class EnforceMenuRights
{
    private const PENDING = 'menu_rights_pending';

    public function handle(Request $request, Closure $next): Response
    {
        try {
            if (MenuRightsEnforcement::globalMode() === MenuRightsEnforcement::OFF) {
                return $next($request);
            }

            $match = MenuRightsEnforcement::match($request);

            if ($match === null) {
                return $next($request);
            }

            [$name, $rule] = $match;
            $mode = MenuRightsEnforcement::modeOf($name, $rule);

            if ($mode === MenuRightsEnforcement::OFF) {
                return $next($request);
            }

            $identity = MenuRightsEnforcement::identity($request);

            if ($identity === null) {
                return $next($request);   // no usable token: the route's own gate answers, as before
            }

            $refusal = MenuRightsEnforcement::refusal($name, $rule, $request, $identity);

            if ($refusal !== null && $mode === MenuRightsEnforcement::ENFORCE) {
                MenuRightsEnforcement::record($name, $identity['tenant'], $refusal, MenuRightsEnforcement::ENFORCED, 403);

                return MenuRightsEnforcement::refusalResponse($refusal);
            }

            $request->attributes->set(self::PENDING, ['rule' => $name, 'tenant' => $identity['tenant'], 'refusal' => $refusal, 'mode' => $mode]);
        } catch (Throwable $e) {
            report($e);   // never a refusal, never a failure: the request goes on
        }

        return $next($request);
    }

    /** After the response: count the request, and the refusal that would have been (a request that did not succeed is not counted: enforcing would not have changed what the person saw). */
    public function terminate(Request $request, Response $response): void
    {
        try {
            $pending = $request->attributes->get(self::PENDING);

            if (! is_array($pending)) {
                return;
            }

            $request->attributes->remove(self::PENDING);

            $succeeded = $response->isSuccessful() || $response->isRedirection();

            MenuRightsEnforcement::record(
                $pending['rule'],
                $pending['tenant'],
                $succeeded ? $pending['refusal'] : null,
                MenuRightsEnforcement::SHADOW,
                $response->getStatusCode(),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
