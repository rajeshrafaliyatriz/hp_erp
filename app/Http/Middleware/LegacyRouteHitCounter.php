<?php

namespace App\Http\Middleware;

use App\Support\PersonalAccessTokenResolver;
use App\Support\UserOrganization;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * THE 30-DAY HIT COUNTER on the legacy routes (L1, track L1-B; 7 Dec 2026): `/gemini/save-jd`, `/table_data`, `/get-kaba` and `/skill-matrix/store-bulk`.
 *
 * WHY. Before one of these four is ever retired the owner has to know whether anything OUTSIDE this repository calls it (an n8n or Zapier flow, a JD tool, a partner). Nothing records that today: no
 * request-log table exists (`personal_access_tokens.last_used_at` is per token, not per route) and the web server's own log is not reachable from the code. The audit found no caller in this repository.
 *
 * WHAT IT WRITES: ONE line per request to its own log channel, three facts and nothing else:
 *
 *     legacy_route_hit route=<short name> org=<organisation id | anonymous> status=<HTTP status>
 *
 * No query string, no body, no header, no token, no person, no address, no table name. The organisation is the TOKEN's (or the signed-in web session's), never a value the caller typed: a forged
 * `sub_institute_id` is never believed, and an anonymous call says "anonymous". It sits BEFORE the route's own gate (list it first), so a refused call is counted too.
 *
 * IT CAN NEVER CHANGE A RESPONSE. The response is made first; everything after it is inside a try/catch, so a log that cannot be written (a full disk, a bad path) costs a line, not a request.
 *
 * THE CHANNEL. `logging.channels.legacy_route_hits` when it is configured; otherwise a daily file `storage/logs/legacy-route-hits.log` kept for 45 days (the window is 30), built on demand so no
 * configuration change is needed to start counting.
 *
 *     ->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':save-jd', 'api.token'])
 */
class LegacyRouteHitCounter
{
    public const CHANNEL = 'legacy_route_hits';

    public function handle(Request $request, Closure $next, string $route = 'unknown'): Response
    {
        $response = $next($request);

        try {
            $line = 'legacy_route_hit route=' . preg_replace('/[^A-Za-z0-9_.\-]/', '', $route) . ' org=' . $this->organisation($request) . ' status=' . (int) $response->getStatusCode();
            $this->logger()->info($line);
        } catch (\Throwable) {
            // a counter must never cost a request
        }

        return $response;
    }

    /** The organisation id of the signed-in caller, or "anonymous". Read from the token / the session, never from the request's own fields. */
    private function organisation(Request $request): string
    {
        try {
            $bearer = trim((string) ($request->bearerToken() ?: $request->input('token')));
            if ($bearer !== '') {
                $owner = PersonalAccessTokenResolver::findToken($bearer)?->tokenable;
                $id = $owner ? UserOrganization::idOf($owner) : null;
                if ($id !== null) {
                    return (string) $id;
                }
            }
            if ($request->hasSession() && $request->session()->get('user_id')) {
                $id = (int) $request->session()->get('sub_institute_id');
                if ($id > 0) {
                    return (string) $id;
                }
            }
        } catch (\Throwable) {
            // an unreadable token is an anonymous call
        }

        return 'anonymous';
    }

    private function logger(): \Psr\Log\LoggerInterface
    {
        if (config('logging.channels.' . self::CHANNEL) !== null) {
            return Log::channel(self::CHANNEL);
        }

        return Log::build(['driver' => 'daily', 'path' => storage_path('logs/legacy-route-hits.log'), 'days' => 45, 'level' => 'info']);
    }
}
