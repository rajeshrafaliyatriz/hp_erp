<?php

namespace App\Http\Controllers\Api\Leave\Concerns;

use App\Domain\MasterSetup\TenantClock;
use App\Services\Leave\Policy\LeaveCycle;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\SubjectAuthority;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;

/**
 * Shared request context resolution for the Leave Management API.
 *
 * Every endpoint under /api/leave is token authenticated (Sanctum personal
 * access token passed as `token`), and every query is scoped by
 * sub_institute_id + the April-March leave year.
 */
trait ResolvesLeaveContext
{
    use ResolvesApiIdentity;

    /**
     * @return array{sub_institute_id:int, user_id:int|null, year:int, from:string, to:string}|\Illuminate\Http\JsonResponse
     */
    /**
     * Roles that may act on somebody else's leave. Keyed on role_key (D-010).
     *
     * department_head and reporting_manager are absent for the same reason as in
     * ResolvesCompetencyContext: their scope is "my department" / "my team", and
     * neither is enforceable today. MEASURED 2026-09-30, and the older wording
     * here ("NULL for every user") was reading a different host:
     * tbluser.reporting_manager_id is populated on 8 of 2345 rows on the
     * application database - all in tenant 3 - and 0 of 299 on live, while
     * department_id is populated on 2331 of 2345. So team scope resolves to
     * almost nobody and department scope is meaningful. See
     * ResolvesLeaveAuthority:28-38, which reconciles this properly, and
     * App\Support\SubjectAuthority for the tier that grants managers tenant-wide
     * reach deliberately. The original sentence follows, for the record:
     *
     * neither is evaluable while tbluser.reporting_manager_id is NULL for every
     * user (G-ORG-02). They return with reporting-line coverage.
     */
    // One entry in App\Support\SubjectAuthority now, not a private copy. It was
    // byte-identical to the inline array in ProfileVisibility, so merging the
    // two is provable rather than a judgement. Membership unchanged.
    private const LEAVE_ELEVATED = SubjectAuthority::RECORD_OWNERS;

    /**
     * The employee a leave request or balance is FOR.
     *
     * G-LEAVE-SEC-01. The pattern replaced here was
     *
     *     $userId = (int) ($request->input('employee_id') ?: $context['user_id']);
     *
     * REQUEST-FIRST WITH A SAFE-LOOKING FALLBACK. It survives review because the
     * caller appears in the expression - a reviewer scanning for "where does the
     * subject come from" sees $context['user_id'] and moves on. The fallback only
     * ever fires for the honest caller; anyone supplying employee_id bypasses it.
     *
     * REACH CHAIN, established before reporting (the boundary rule):
     *   route      routes/api.php:521 `Route::prefix('leave')->group(...)`
     *   middleware NONE on the group - the controller's own context guard is the
     *              entire control
     *   callers    LeaveRequestApiController::store():146 and
     *              LeaveOptionsController::balances():96
     *
     * So nothing upstream supplied the missing check.
     *
     * @return int|\Illuminate\Http\JsonResponse
     */
    protected function leaveSubject(Request $request, array $context)
    {
        $callerId  = (int) ($context['user_id'] ?? 0);
        $requested = $request->input('employee_id');

        if ($requested === null || $requested === '' || (int) $requested === $callerId) {
            return $callerId;
        }

        $subjectId = (int) $requested;

        $inTenant = DB::table('tbluser')
            ->where('id', $subjectId)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->exists();

        if (!$inTenant) {
            return response()->json(['status' => 0, 'message' => 'Employee not found.'], 404);
        }

        $roleKey = DB::table('tbluser as u')
            ->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
            ->where('u.id', $callerId)
            ->value('p.role_key');

        if (in_array((string) $roleKey, self::LEAVE_ELEVATED, true)) {
            return $subjectId;
        }

        return response()->json([
            'status'  => 0,
            'message' => 'You may only act on your own leave.',
        ], 403);
    }

    protected function leaveContext(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            return $identity;
        }

        $tenant = (int) $identity['sub_institute_id'];
        $year   = $this->normaliseLeaveYear($request->input('syear') ?? $request->input('year'), $tenant);

        // Master Setup, Track 1c. The leave year is April-March for everybody, unless the organisation's leave engine is on: then it starts in the month the leave policy says.
        $startMonth = LeaveCycle::startMonthFor($tenant);
        if ($startMonth !== LeaveCycle::DEFAULT_START_MONTH) {
            $window = LeaveCycle::bounds($startMonth, sprintf('%04d-%02d-01', $year, $startMonth));
            $from   = $window['start'];
            $to     = $window['end'];
        } else {
            $from = $year . '-04-01';
            $to   = ($year + 1) . '-03-31';
        }

        return [
            'sub_institute_id' => $identity['sub_institute_id'],
            'user_id'          => $identity['user_id'],
            'year'             => $year,
            'from'             => $from,
            'to'               => $to,
        ];
    }

    /**
     * The frontend stores syear in several shapes ("2024", "2024-25", "2024-2025").
     * Everything downstream builds date strings from it, so collapse to the
     * 4 digit opening year of the leave-year window (April-March, or the month the
     * leave policy of an organisation with the leave engine on says).
     */
    protected function normaliseLeaveYear($value, ?int $tenant = null): int
    {
        if (is_numeric($value) && (int) $value > 1900 && (int) $value < 2200) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/(\d{4})/', $value, $matches)) {
            return (int) $matches[1];
        }

        // An organisation with the leave engine on: the leave year that contains today (the organisation's own day), whatever month it starts in.
        if ($tenant !== null && LeaveEngineSwitch::isOn($tenant)) {
            $current = LeaveCycle::bounds(LeaveCycle::startMonthFor($tenant), TenantClock::today($tenant));

            return (int) substr($current['start'], 0, 4);
        }

        // Before April the current leave year is still the previous calendar year.
        return (int) date('n') >= 4 ? (int) date('Y') : (int) date('Y') - 1;
    }

    /** Treat 'all', '0' and empty string as "no filter". */
    protected function activeFilter($value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $value = array_values(array_filter($value, fn ($item) => $item !== null && $item !== '' && $item !== '0' && $item !== 'all'));
            return empty($value) ? null : implode(',', $value);
        }

        $value = trim((string) $value);

        return ($value === '' || $value === '0' || strtolower($value) === 'all') ? null : $value;
    }

    /** Normalise a repeatable filter into a clean list. */
    protected function filterList($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (!is_array($value)) {
            $value = explode(',', (string) $value);
        }

        return array_values(array_filter(array_map('trim', $value), function ($item) {
            return $item !== '' && $item !== '0' && strtolower($item) !== 'all';
        }));
    }
}
