<?php

namespace App\Http\Middleware;

use App\Domain\MasterSetup\TenantClock;
use App\Services\Attendance\ShiftSchema;
use App\Services\People\LeavingPolicy;
use App\Support\CurrentEmployee;
use App\Support\ExitAccessRules;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * THE TWO DOORS OF AN EXIT, decided where every request passes (S2 / E, 30 Dec 2026).
 *
 * A person is hired, works, resigns. On their last working day the first door closes: they keep only their own payslips and documents. When the grace window ends (30 days unless the
 * organisation chose another number) the login itself is dead. Nothing about the person is deleted.
 *
 * ── WHY ONE GLOBAL GATE ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 * Authentication is scattered: eight middlewares and about 150 controller methods turn a token into a person themselves, 167 routes carry no auth group, and two route files do not join
 * the `api` group at all. The status check that exists lives in one resolver class and the others do not call it. A rule that has to hold for EVERY request cannot be added to each of
 * them. This is appended once, to the whole stack, and looks the token up itself (one query, the way Sanctum verifies it), so a person behind a closed door is seen however the route
 * would have authenticated them.
 *
 * ── IT DECIDES BY DATE, AT THE MOMENT OF THE REQUEST ─────────────────────────────────────────────────────────────────────────────────────────────────────────────
 * The door follows the person's own row: `tbluser.terminated_date` (their last working day), `status` and `deleted_at`, and the organisation's grace days as they were on the day they
 * left. The daily command only PERSISTS and tidies (it writes the date, switches the account off, deletes the tokens), so a clock that did not run cannot leave a door open that the
 * calendar has closed. A person with no leaving date and an active account costs nothing here: no second query, no clock, no policy lookup.
 *
 *   status other than 1, or deleted, or the grace window is over   401  "Your login has been switched off", code `login_switched_off`
 *   inside the grace window, on a route outside ExitAccessRules    403  "Your last working day was 31 Dec 2026. You can still open your payslips and documents until 30 Jan 2027.",
 *                                                                        code `former_employee` (the front end shows the sentence)
 *
 * It never decides who a token belongs to from anything but the token's own row, never throws (a failure is reported and the request goes on: the layers behind still apply and this
 * gate must not turn a database hiccup into a lock-out), and ignores a group delegate.
 *
 * COST. An active person costs the one query. The optional columns (`terminated_date`, `group_home_user_id`) are asked for in that same query, optimistically: no schema probe per request. A
 * host that has not got one of them (an older database, a test world) answers "unknown column" once, and the gate then asks again for the columns that always exist, so a switched-off or
 * deleted person is still refused there and nobody is judged by a date the host cannot hold.
 */
class EnsureCurrentEmployee
{
    /** Asked for in the one query, optimistically; a host that lacks one answers "unknown column" and is asked again for the ones it has. */
    private const OPTIONAL_COLUMNS = ['u.terminated_date', 'u.group_home_user_id'];

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $refusal = $this->refusal($request);
        } catch (Throwable $caught) {
            report($caught);

            $refusal = null;
        }

        return $refusal ?? $next($request);
    }

    /**
     * EVERY token the request carries is judged, not only the first: the code behind reads `bearerToken() ?: input('token')` in most places and `input('token') ?: bearerToken()` in six, so a
     * request that carries a junk header and a real `?token=` (or the other way round) would be authenticated by the one this gate did not look at. The common request carries one token, or the
     * same token twice (the screens still send both), and costs one query.
     */
    private function refusal(Request $request): ?Response
    {
        $candidates = array_values(array_unique(array_filter(
            [trim((string) $request->bearerToken()), trim((string) $request->input('token'))],
            static fn (string $raw): bool => $raw !== ''
        )));

        foreach ($candidates as $raw) {
            $refusal = $this->judge($request, $raw);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    private function judge(Request $request, string $raw): ?Response
    {
        $person = $this->personOf($raw);
        if ($person === null) {
            return null;
        }

        $tenant = (int) ($person->sub_institute_id ?? 0);
        $left = CurrentEmployee::leavingDate($person->terminated_date ?? null);

        // the common case, settled with what the one query already returned: an active account and no leaving date
        if ($left === null && ((int) ($person->status ?? 1) === 1) && empty($person->deleted_at)) {
            return null;
        }

        $today = $tenant > 0 ? TenantClock::today($tenant) : gmdate('Y-m-d');
        $grace = $left !== null && $tenant > 0 ? LeavingPolicy::graceDays($tenant, $left) : 0;
        $door = CurrentEmployee::doorOf($person, $today, $grace);

        if ($door === CurrentEmployee::OPEN) {
            return null;
        }

        if ($door === CurrentEmployee::LOGIN_CLOSED) {
            return response()->json([
                'status'  => 0,
                'message' => 'Your login has been switched off. Please contact HR if you need something from your time here.',
                'code'    => 'login_switched_off',
            ], 401);
        }

        if (ExitAccessRules::allows($request->method(), $request->path())) {
            return null;
        }

        return response()->json([
            'status'           => 0,
            'message'          => 'Your last working day was ' . CurrentEmployee::say((string) $left) . '. You can still open your payslips and documents until ' . CurrentEmployee::say(CurrentEmployee::loginUntil((string) $left, $grace)) . '.',
            'code'             => 'former_employee',
            'last_working_day' => $left,
            'login_until'      => CurrentEmployee::loginUntil((string) $left, $grace),
        ], 403);
    }

    /**
     * The owner of a bearer token, from ONE query the way Sanctum verifies it (an `id|secret` token is looked up by its id and its hash compared; a bare one by its hash), or null for
     * an unknown, wrong-secret or expired token or one that does not belong to a person. Returns the columns the doors need and nothing else.
     */
    private function personOf(string $raw): ?object
    {
        try {
            return $this->lookup($raw, self::OPTIONAL_COLUMNS);
        } catch (QueryException $e) {
            if (! $this->isUnknownColumn($e)) {
                throw $e;
            }

            // This host lacks one of the optional columns: ask for the ones it HAS. A host with the delegate marker but no leaving date (an older schema, a test world) must still read the marker,
            // or a group admin's delegate (a technical identity whose own row is not an employee's) would be judged as an ordinary switched-off account. The probes are memoised per process and
            // only a host that is missing a column ever reaches them.
            $have = array_values(array_filter(self::OPTIONAL_COLUMNS, static fn (string $column): bool => ShiftSchema::hasColumn('tbluser', substr($column, 2))));

            return $this->lookup($raw, $have);
        }
    }

    /** "Unknown column": MySQL / MariaDB error 1054 (SQLSTATE 42S22), sqlite "no such column". */
    private function isUnknownColumn(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S22' || (int) ($e->errorInfo[1] ?? 0) === 1054 || str_contains($e->getMessage(), 'no such column');
    }

    /** @param list<string> $optional the optional columns of `tbluser` to read as well (the leaving date and the delegate marker, when the host has them) */
    private function lookup(string $raw, array $optional): ?object
    {
        $query = DB::table('personal_access_tokens as t')
            ->join('tbluser as u', 'u.id', '=', 't.tokenable_id')
            ->where('t.tokenable_type', 'like', '%tbluser%')
            ->select('t.token as token_hash', 't.expires_at', 'u.sub_institute_id', 'u.status', 'u.deleted_at');

        if ($optional !== []) {
            $query->addSelect($optional);
        }

        if (str_contains($raw, '|')) {
            [$id, $secret] = explode('|', $raw, 2);
            if (! ctype_digit($id) || $secret === '') {
                return null;
            }
            $row = $query->where('t.id', (int) $id)->first();
        } else {
            $secret = $raw;
            $row = $query->where('t.token', hash('sha256', $raw))->first();
        }

        if ($row === null || ! hash_equals((string) $row->token_hash, hash('sha256', $secret))) {
            return null;
        }
        if ($row->expires_at !== null && strtotime((string) $row->expires_at . ' UTC') < time()) {
            return null;   // an expired token is the other layers' to refuse; nothing here may revive or judge it
        }

        return $row;
    }
}
