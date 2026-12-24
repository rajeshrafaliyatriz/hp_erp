<?php

namespace App\Services\Leave\Policy;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\TenantClock;
use App\Services\Leave\LeaveAnalyticsService;
use App\Services\Leave\LeaveDayCounter;
use Illuminate\Support\Facades\DB;

/**
 * WHAT THE REAL APPLY AND APPROVE CODE ASKS WHEN THE LEAVE ENGINE IS ON (Master Setup, Track 1c).
 *
 * The controllers call this class ONLY for an organisation whose engine is on (`LeaveEngineSwitch::isOn`); it never decides that for them. Everything here is about one person, one leave
 * type and one request:
 *
 *  - `checkApplication`   may this person apply? The rules of the application (shortest / longest, notice, half day, back-dating) and the balance, as `LeaveRules` defines them. A
 *                         leave type the person's policy has no rule for is NOT covered: the answer is `null` and the old code keeps judging it.
 *  - `planApproval`       how will this request be paid when an approver says yes? Worked out at the moment of approval, from the balance WITHOUT the request's own reservation.
 *  - `settle`             writes the result: the paid part stays on the request (its last day shortened to the last paid day), the unpaid part becomes a NEW request of status
 *                         `approved_lwp` from the next chargeable day to the original last day, and every row is stamped (`LeaveStamps`).
 *  - `cut`                the pure arithmetic of where the paid days end.
 *
 * "WITHOUT ITS OWN RESERVATION". A pending request is already taken off the balance (`LeaveBalance` counts `pending`). To judge the request fairly its own reservation must not count against it,
 * so the balance is read with that one row parked in a status the engine does not count (`approved_lwp`) and put back straight after. This ONLY happens inside the caller's transaction (which
 * holds the person's row lock), so nobody else can ever see the parked status; the `finally` puts it back even when the read throws.
 *
 * Amounts are whole HUNDREDTHS of a day throughout (21 days = 2100). Dates are `Y-m-d` strings.
 */
final class LeaveRequestEngine
{
    /** The status a request is parked in while its own balance is read: a status the engine does not count and the column accepts. */
    private const PARKED = 'approved_lwp';

    /** What is added to the comment of the unpaid part. */
    public const UNPAID_SUFFIX = ' (unpaid part)';

    /** The sentence the old leave-day writers answer with (HTTP 409) while the engine is on: the days are set in Master Setup now. */
    public const MANAGED_MESSAGE = 'Leave days are set in Master Setup > Leave policy while it is on.';

    private Resolver $resolver;

    private LeaveBalance $balance;

    private LeaveStamps $stamps;

    private LeaveDayCounter $dayCounter;

    public function __construct(?Resolver $resolver = null, ?LeaveBalance $balance = null, ?LeaveStamps $stamps = null, ?LeaveDayCounter $dayCounter = null)
    {
        $this->resolver = $resolver ?? new Resolver(new PolicyStore(), new DbSubjectFacts());
        $this->balance = $balance ?? new LeaveBalance();
        $this->stamps = $stamps ?? new LeaveStamps();
        $this->dayCounter = $dayCounter ?? new LeaveDayCounter();
    }

    /**
     * The additive `engine` key of the leave-type list and the allocation read: is the engine on for this organisation, and from when. The Leave Configuration tabs show "Managed in Leave
     * policy" and go read-only when `on` is true.
     *
     * @return array{on: bool, from: ?string}
     */
    public static function engineInfo(int $tenant): array
    {
        $on = LeaveEngineSwitch::isOn($tenant);

        return ['on' => $on, 'from' => $on ? LeaveEngineSwitch::engineFrom($tenant) : null];
    }

    // ── the person's rules ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The rules the person's policy in force on `$asOf` has for the leave type, or null when they have no policy or the policy has no rule for that type.
     *
     * @return array{rules: array<string, mixed>, policy: AccrualPolicy, version_id: int}|null
     */
    public function ruleFor(int $tenant, int $userId, int $typeId, string $asOf): ?array
    {
        $resolution = $this->resolver->resolve($tenant, LeavePolicyArea::KEY, $userId, $asOf);
        if (! $resolution->hasPolicy()) {
            return null;
        }

        $rules = $resolution->version->payload['leave_types'][$typeId] ?? null;
        if (! is_array($rules)) {
            return null;
        }

        return ['rules' => $rules, 'policy' => AccrualPolicy::fromRules($rules), 'version_id' => $resolution->version->id];
    }

    // ── applying ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Is this application allowed? Null when the engine does not cover the leave type (the old code judges it). Otherwise `['refusal' => null]` (fine) or `['refusal' => [...]]` with the
     * `message` (all the sentences in one string), the `errors` in the controller's own envelope and, when it is the balance that refuses, the `balance`.
     *
     * Call it inside the transaction that holds the person's row lock. `$ownLeaveId` is the person's own pending request that this application is about to REPLACE (re-applying for the same
     * start date edits the pending row); it is not counted against itself.
     *
     * @return array{refusal: array{message: string, errors: array<string, list<string>>, balance?: array<string, mixed>}|null}|null
     */
    public function checkApplication(int $tenant, int $userId, int $typeId, string $from, string $to, int $requestHundredths, bool $isHalfDay, ?int $ownLeaveId = null): ?array
    {
        $rule = $this->ruleFor($tenant, $userId, $typeId, $from);
        if ($rule === null) {
            return null;
        }
        $available = $this->balanceWithout($tenant, $userId, $typeId, $from, $ownLeaveId);
        if ($available === null) {
            return null;   // the leave type is switched off or deleted: the old code judges it
        }

        $problems = LeaveRules::checkApplication($rule['rules'], $from, $to, $requestHundredths, $isHalfDay, TenantClock::today($tenant));
        if ($problems !== []) {
            return ['refusal' => ['message' => implode(' ', $problems), 'errors' => ['from_date' => $problems]]];
        }

        $split = LeaveRules::splitForRequest($rule['policy'], $available, $requestHundredths);
        if ($split['blocked']) {
            $left = max($available, 0);
            $sentence = 'You have ' . self::days($left) . ' left. ' . self::limitSentence($rule['policy']);

            return ['refusal' => [
                'message' => $sentence,
                'errors' => ['leave_type_id' => [$sentence]],
                'balance' => ['remaining' => round($left / 100, 2), 'requested' => round($requestHundredths / 100, 2)],
            ]];
        }

        return ['refusal' => null];
    }

    // ── approving ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * How a request will be paid if it is approved now, or null when the engine does not cover its leave type (the old code approves it as it always did).
     *
     * `$decision` is what the approver chose: `approved` (the policy decides how much is paid) or `approved_lwp` (the approver made the whole request unpaid). `status` is the status the request
     * must be written with: `approved`, or `approved_lwp` when nothing of it is paid. `blocked` means the policy does not allow the request to be approved at all any more (a leave type that
     * does not go below zero, and the balance can no longer cover it): nothing must be written.
     *
     * Call it inside the transaction that holds the person's row lock, BEFORE the request is updated.
     *
     * @return array{version_id: int, request: int, paid: int, lop: int, blocked: bool, balance: int, status: string, message: ?string}|null
     */
    public function planApproval(int $tenant, object $leave, string $decision): ?array
    {
        $from = self::date($leave->from_date ?? null);
        if ($from === null) {
            return null;
        }
        $userId = (int) $leave->user_id;
        $typeId = (int) $leave->leave_type_id;

        $rule = $this->ruleFor($tenant, $userId, $typeId, $from);
        if ($rule === null) {
            return null;
        }

        $request = $this->requestHundredths($leave);

        if ($decision === 'approved_lwp') {
            return ['version_id' => $rule['version_id'], 'request' => $request, 'paid' => 0, 'lop' => $request, 'blocked' => false, 'balance' => 0, 'status' => 'approved_lwp', 'message' => null];
        }

        $available = $this->balanceWithout($tenant, $userId, $typeId, $from, (int) $leave->id);
        if ($available === null) {
            return null;
        }

        $split = LeaveRules::splitForRequest($rule['policy'], $available, $request);
        $message = $split['blocked']
            ? 'This request cannot be approved: it is for ' . self::days($request) . ' but the balance is now ' . self::days(max($available, 0)) . '. ' . self::limitSentence($rule['policy']) . ' Reject it, or ask for it to be applied for again.'
            : null;

        return [
            'version_id' => $rule['version_id'],
            'request' => $request,
            'paid' => $split['paid_days'],
            'lop' => $split['lop_days'],
            'blocked' => $split['blocked'],
            'balance' => $available,
            'status' => $split['paid_days'] > 0 || $request === 0 ? 'approved' : 'approved_lwp',
            'message' => $message,
        ];
    }

    /**
     * After the request has been written with the plan's `status` (and only then): cut a partly paid request in two, and stamp every row. The caller's transaction covers all of it.
     *
     * - every day paid:    the request is untouched; one stamp (paid = the request, unpaid = 0).
     * - nothing paid:      the request was written `approved_lwp`; one stamp (paid 0, unpaid = the request).
     * - partly paid:       the request keeps its first day, its last day moves back to the last paid day and its `chargeable_days` become the paid part; a NEW request is added, cloned from it, status
     *                      `approved_lwp`, from the next chargeable day to the original last day, `chargeable_days` the unpaid part, comment + " (unpaid part)". Each row is stamped with its own part.
     *
     * Whole days only: the paid days are the first days of the request whose weights add up to no more than the paid amount, so a half day never straddles the cut. If the calendar changed since the
     * request was made so that the days no longer show a place for the unpaid part, the request keeps the paid days it has and no unpaid row is added.
     *
     * @param  array{version_id: int, request: int, paid: int, lop: int, status: string}  $plan
     * @return list<int> the ids of the rows the request ended as (the request itself first)
     */
    public function settle(int $tenant, int $leaveId, array $plan): array
    {
        $versionId = $plan['version_id'];

        if ($plan['lop'] === 0 || $plan['paid'] === 0) {
            $this->stamps->stamp($tenant, $leaveId, $versionId, $plan['paid'], $plan['lop']);

            return [$leaveId];
        }

        $row = DB::table('hrms_emp_leaves')->where('id', $leaveId)->where('sub_institute_id', $tenant)->first();
        if ($row === null) {
            return [$leaveId];
        }

        $weights = [];
        foreach ($this->dayCounter->chargedWeights($tenant, $row->department_id !== null ? (int) $row->department_id : null, (string) $row->from_date, $row->to_date !== null ? (string) $row->to_date : null, (string) $row->day_type) as $date => $weight) {
            $weights[$date] = (int) round($weight * 100);
        }

        $cut = self::cut($weights, $plan['paid']);
        $now = now();

        if ($cut['paid_dates'] === []) {
            // Not one whole day fits in what is paid (a half day against a quarter of a day): all of it is unpaid.
            DB::table('hrms_emp_leaves')->where('id', $leaveId)->where('sub_institute_id', $tenant)->update(['status' => 'approved_lwp', 'updated_at' => $now]);
            $this->stamps->stamp($tenant, $leaveId, $versionId, 0, $plan['request']);

            return [$leaveId];
        }

        if ($cut['lop_dates'] === []) {
            // The calendar changed since the request was made (a holiday was added): every day now left is paid.
            DB::table('hrms_emp_leaves')->where('id', $leaveId)->where('sub_institute_id', $tenant)->update(['chargeable_days' => $cut['paid'] / 100, 'updated_at' => $now]);
            $this->stamps->stamp($tenant, $leaveId, $versionId, $cut['paid'], 0);

            return [$leaveId];
        }

        $lop = $plan['request'] - $cut['paid'];
        $unpaid = (array) $row;
        unset($unpaid['id']);
        $comment = (string) ($row->comment ?? '');
        $unpaid['status'] = 'approved_lwp';
        $unpaid['from_date'] = $cut['lop_dates'][0];
        $unpaid['chargeable_days'] = $lop / 100;
        $unpaid['comment'] = mb_substr($comment, 0, 255 - mb_strlen(self::UNPAID_SUFFIX)) . self::UNPAID_SUFFIX;
        $unpaid['created_at'] = $now;
        $unpaid['updated_at'] = $now;
        $unpaid['deleted_at'] = null;

        DB::table('hrms_emp_leaves')->where('id', $leaveId)->where('sub_institute_id', $tenant)->update([
            'to_date' => $cut['paid_dates'][count($cut['paid_dates']) - 1],
            'chargeable_days' => $cut['paid'] / 100,
            'updated_at' => $now,
        ]);
        $unpaidId = (int) DB::table('hrms_emp_leaves')->insertGetId($unpaid);

        $this->stamps->stamp($tenant, $leaveId, $versionId, $cut['paid'], 0);
        $this->stamps->stamp($tenant, $unpaidId, $versionId, 0, $lop);

        return [$leaveId, $unpaidId];
    }

    /**
     * Where the paid days end. `$weights` are the charged days of the request in date order (`date => hundredths`); the first days whose weights add up to no more than `$paidHundredths` are
     * paid, every day after the first one that does not fit is unpaid (a half day is never split, and an unpaid day is never followed by a paid one).
     *
     * @param  array<string, int>  $weights
     * @return array{paid_dates: list<string>, lop_dates: list<string>, paid: int}  `paid` = what the paid days add up to
     */
    public static function cut(array $weights, int $paidHundredths): array
    {
        $paidDates = [];
        $lopDates = [];
        $paid = 0;
        $closed = false;

        foreach ($weights as $date => $weight) {
            if (! $closed && $paid + $weight <= $paidHundredths) {
                $paidDates[] = (string) $date;
                $paid += $weight;

                continue;
            }
            $closed = true;
            $lopDates[] = (string) $date;
        }

        return ['paid_dates' => $paidDates, 'lop_dates' => $lopDates, 'paid' => $paid];
    }

    // ── the balance without the request's own reservation ───────────────────────────────────────────────────────────────────────

    /**
     * The balance (hundredths, may be negative) of one leave type as of `$asOf`, as if the request `$leaveId` were not there. Null when the engine has no number for the leave type.
     * Only inside a transaction: see the class comment.
     */
    public function balanceWithout(int $tenant, int $userId, int $typeId, string $asOf, ?int $leaveId): ?int
    {
        $restore = null;
        if ($leaveId !== null && $leaveId > 0) {
            $status = DB::table('hrms_emp_leaves')->where('id', $leaveId)->where('sub_institute_id', $tenant)->value('status');
            if ($status === 'pending' || $status === 'approved') {
                DB::table('hrms_emp_leaves')->where('id', $leaveId)->where('sub_institute_id', $tenant)->update(['status' => self::PARKED]);
                $restore = (string) $status;
            }
        }

        try {
            $types = $this->balance->forUser($tenant, $userId, $asOf)['leave_types'];
        } finally {
            if ($restore !== null) {
                DB::table('hrms_emp_leaves')->where('id', $leaveId)->where('sub_institute_id', $tenant)->update(['status' => $restore]);
            }
        }

        foreach ($types as $row) {
            if ((int) $row['leave_type_id'] === $typeId) {
                return (int) round($row['balance'] * 100);
            }
        }

        return null;
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The days a request costs, in hundredths: its stored `chargeable_days`, else the old calendar rule (as `LeaveBalance` reads it). */
    public function requestHundredths(object $leave): int
    {
        $days = isset($leave->chargeable_days) && $leave->chargeable_days !== ''
            ? (float) $leave->chargeable_days
            : (new LeaveAnalyticsService())->requestDays((string) $leave->from_date, $leave->to_date !== null ? (string) $leave->to_date : null, $leave->day_type ?? null);

        return (int) round($days * 100);
    }

    /** What the policy says about going below zero, in one sentence. */
    private static function limitSentence(AccrualPolicy $policy): string
    {
        return $policy->runsOut === 'allow_negative'
            ? 'This leave can go at most ' . self::days($policy->negativeLimitHundredths) . ' below zero.'
            : 'This leave cannot go below zero.';
    }

    /** "1 day", "3 days", "2.5 days" */
    public static function days(int $hundredths): string
    {
        $text = rtrim(rtrim(number_format($hundredths / 100, 2, '.', ''), '0'), '.');

        return $text . ($hundredths === 100 ? ' day' : ' days');
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = substr(trim((string) $value), 0, 10);

        return LeaveCycle::isDate($text) ? $text : null;
    }
}
