<?php

namespace App\Services\Leave\Policy;

use App\Domain\Audit\Audit;
use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\TenantClock;
use App\Services\Payroll\LeaveEncashmentPayroll;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * CASHING IN LEAVE DAYS: the request and the decision (Master Setup, Track 5B, 22 Dec 2026).
 *
 * The pure rules are `LeaveEncashment` (keep, most at a time, whole or half days, what a day is worth). This class puts them to work on the real data, for one person at a time, inside the
 * transaction that first locks that person's row (so two requests, or a request and a decision, of the same person can never pass the balance check together):
 *
 *   `options`   what the calling person may cash in today, from their own policy, balance and the pay line (read only).
 *   `request`   a new request. It reserves its days (the balance counts a waiting request as used days) and changes nothing else.
 *   `decide`    approve or reject. APPROVAL, in ONE transaction: the request is still waiting; the policy is read again and the balance WITHOUT this request's own reservation must still allow it;
 *               the payroll refusals are checked before anything is written; the request becomes `approved` (guarded by `status = pending` and the affected-rows count); the days leave the balance
 *               as one `encash` row of the ledger (written once, `enc-<id>`); the pay line is posted (`LeaveEncashmentPayroll`); the audit row is written. Any refusal rolls all of it back.
 *   `cancel`    the person withdraws their own waiting request.
 *
 * Every method takes the organisation first and puts it in every query. A refusal is returned as `['refusal' => ['message', 'field', 'errors', 'status']]`, a request that is not there (or not
 * the caller's to touch) as `['missing' => true]`, success as `['ok' => true, ...]`. A `QueryException` is never caught here: the controller answers it without showing the SQL.
 *
 * Time is the organisation's own clock (`TenantClock`): the day an approval is dated, the day a waiting request reserves its days from, and the payroll month all use it.
 */
final class LeaveEncashmentEngine
{
    public const TABLE = 'hrms_leave_encashment';

    public const NOT_ON = 'Leave policy is not turned on for your organisation.';

    public const NOTHING = 'No leave can be cashed in yet.';

    public const CANNOT = 'Days of this leave cannot be cashed in.';

    /** The status a request is parked in while its own balance is read: a status the balance does not count. Only ever inside the transaction that holds the person's row lock. */
    private const PARKED = 'cancelled';

    private Resolver $resolver;

    private LeaveRequestEngine $rules;

    private LeaveBalance $balance;

    private LeaveLedger $ledger;

    private LeaveEncashmentPayroll $payroll;

    public function __construct(?LeaveRequestEngine $rules = null, ?LeaveBalance $balance = null, ?LeaveLedger $ledger = null, ?LeaveEncashmentPayroll $payroll = null, ?Resolver $resolver = null)
    {
        $this->resolver = $resolver ?? new Resolver(new PolicyStore(), new DbSubjectFacts());
        $this->rules = $rules ?? new LeaveRequestEngine($this->resolver);
        $this->balance = $balance ?? new LeaveBalance();
        $this->ledger = $ledger ?? new LeaveLedger();
        $this->payroll = $payroll ?? new LeaveEncashmentPayroll();
    }

    // ── what a person may cash in today ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array{engine_on: bool, leave_types: list<array<string, mixed>>, payroll: array{month: string, year: int, locked: bool}, reason: ?string}
     */
    public function options(int $tenant, int $userId): array
    {
        $today = TenantClock::today($tenant);
        $month = $this->payroll->monthFor($tenant, $today);
        $out = [
            'engine_on' => false,
            'leave_types' => [],
            'payroll' => ['month' => $month['month'], 'year' => $month['year'], 'locked' => $month['locked']],
            'reason' => null,
        ];

        if (! LeaveEngineSwitch::isOn($tenant)) {
            $out['reason'] = self::NOT_ON;

            return $out;
        }
        $out['engine_on'] = true;

        $resolution = $this->resolver->resolve($tenant, LeavePolicyArea::KEY, $userId, $today);
        $policy = $resolution->hasPolicy() ? (array) ($resolution->version->payload['leave_types'] ?? []) : [];
        ksort($policy, SORT_NUMERIC);

        $balances = [];
        foreach ($this->balance->forUser($tenant, $userId, $today)['leave_types'] as $row) {
            $balances[(int) $row['leave_type_id']] = $row;
        }
        $waiting = $this->waitingByType($tenant, $userId);

        $estimate = null;
        $estimated = false;
        foreach ($policy as $typeId => $rules) {
            $typeId = (int) $typeId;
            if (! is_array($rules) || ! LeaveEncashment::allowed($rules) || ! isset($balances[$typeId])) {
                continue;
            }

            if (! $estimated) {
                $estimate = $this->payroll->estimate($tenant, $userId, $month);
                $estimated = true;
            }

            $balance = (int) round($balances[$typeId]['balance'] * 100);
            $most = self::hundredths($rules['encash_max_days'] ?? null);
            $can = $this->room($rules, $balance, $waiting[$typeId] ?? 0);

            $out['leave_types'][] = [
                'leave_type_id' => $typeId,
                'leave_type' => (string) $balances[$typeId]['leave_type'],
                'balance' => round($balance / 100, 2),
                'keep_days' => round((self::hundredths($rules['encash_keep_days'] ?? 0) ?? 0) / 100, 2),
                'max_days' => $most === null ? null : round($most / 100, 2),
                'can_cash_in_now' => round($can / 100, 2),
                'per_day' => $estimate['per_day'] ?? null,
                'payroll_month' => $month['month'],
                'payroll_year' => $month['year'],
                'estimate_for_max' => $estimate === null ? null : LeaveEncashment::amount($estimate['basic'], $estimate['month_days'], $can),
            ];
        }

        if ($out['leave_types'] === []) {
            $out['reason'] = self::NOTHING;
        }

        return $out;
    }

    // ── a new request ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array{ok: true, id: int}|array{refusal: array{message: string, field: ?string, errors: list<string>, status: int}}
     */
    public function request(int $tenant, int $userId, int $actorId, int $typeId, int $hundredths, ?string $reason): array
    {
        return DB::transaction(function () use ($tenant, $userId, $actorId, $typeId, $hundredths, $reason): array {
            $this->lockPerson($tenant, $userId);

            if (! LeaveEngineSwitch::isOn($tenant)) {
                return $this->refuse(self::NOT_ON, 'leave_type_id');
            }
            $today = TenantClock::today($tenant);

            $typeName = DB::table('hrms_leave_types')->where('id', $typeId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('status', 1)->value('leave_type');
            if ($typeName === null) {
                return $this->refuse('That leave type is not available to your organisation.', 'leave_type_id');
            }

            $rule = $this->rules->ruleFor($tenant, $userId, $typeId, $today);
            if ($rule === null || ! LeaveEncashment::allowed($rule['rules'])) {
                return $this->refuse(self::CANNOT, 'leave_type_id');
            }

            // the balance as of today: the person's other waiting requests are already off it (a waiting request reserves its days)
            $balance = $this->balanceOf($tenant, $userId, $typeId, $today);
            if ($balance === null) {
                return $this->refuse(self::CANNOT, 'leave_type_id');
            }

            $problems = LeaveEncashment::check($rule['rules'], $balance, $hundredths);
            $together = $this->waitingProblem($rule['rules'], $hundredths, $this->waitingByType($tenant, $userId)[$typeId] ?? 0);
            if ($together !== null) {
                $problems[] = $together;
            }
            if ($problems !== []) {
                return $this->refuse($problems[0], 'days', $problems);
            }

            $now = $this->now($tenant);
            $id = (int) DB::table(self::TABLE)->insertGetId([
                'sub_institute_id' => $tenant,
                'user_id' => $userId,
                'leave_type_id' => $typeId,
                'hundredths' => $hundredths,
                'status' => 'pending',
                'reason' => $reason,
                'requested_by' => $actorId,
                'policy_version_id' => $rule['version_id'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            Audit::event('master_setup.encashment_requested')->tenant($tenant)->actor($actorId)->subject('employee', $userId)->subjectUser($userId)
                ->with(['request_id' => $id, 'leave_type' => (string) $typeName, 'days' => LeaveEncashment::days($hundredths)])
                ->idempotency('master_setup.encashment_requested:' . $id)->write();

            return ['ok' => true, 'id' => $id];
        });
    }

    // ── the decision ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  'approved'|'rejected'  $decision
     * @return array{ok: true, id: int, note: ?string}|array{missing: true}|array{refusal: array{message: string, field: ?string, errors: list<string>, status: int}}
     */
    public function decide(int $tenant, int $id, int $actorId, string $decision, ?string $comment): array
    {
        // Outside the transaction, only to know WHOSE row to lock first: InnoDB (REPEATABLE READ) opens its read view at the first plain read of a transaction, so a plain read before the lock would
        // make every later read after a wait for the lock see the world as it was BEFORE the other approval committed (two approvals for one person once gave a pay row without one of them).
        $whose = DB::table(self::TABLE)->where('id', $id)->where('sub_institute_id', $tenant)->value('user_id');
        if ($whose === null) {
            return ['missing' => true];
        }

        try {
            return DB::transaction(function () use ($tenant, $id, $actorId, $decision, $comment, $whose): array {
                $this->lockPerson($tenant, (int) $whose);   // the FIRST statement: a locking read does not open the read view
                $row = DB::table(self::TABLE)->where('id', $id)->where('sub_institute_id', $tenant)->first();   // as it is once the person is locked
                if ($row === null || (int) $row->user_id !== (int) $whose) {
                    return ['missing' => true];
                }
                if ($row->status !== 'pending') {
                    return $this->refuse('This request is already ' . $row->status . '. It cannot be decided again.', null, [], 422);
                }

                return $decision === 'approved' ? $this->approve($tenant, $row, $actorId, $comment) : $this->reject($tenant, $row, $actorId, $comment);
            });
        } catch (DomainException $refusal) {
            // thrown inside the transaction, so everything written before it was rolled back
            return $this->refuse($refusal->getMessage(), null, [], 422);
        }
    }

    /** @return array<string, mixed> */
    private function approve(int $tenant, object $row, int $actorId, ?string $comment): array
    {
        if (! LeaveEngineSwitch::isOn($tenant)) {
            return $this->refuse('Leave policy is not turned on for your organisation, so this request cannot be approved.', null, [], 422);
        }
        $today = TenantClock::today($tenant);
        $userId = (int) $row->user_id;
        $typeId = (int) $row->leave_type_id;
        $hundredths = (int) $row->hundredths;

        $rule = $this->rules->ruleFor($tenant, $userId, $typeId, $today);
        if ($rule === null) {
            return $this->refuse('This request cannot be approved now: this leave is no longer in the leave policy of this person. Reject it, or ask the person to apply again.', null, [], 422);
        }

        // the policy as it is today, and the balance as if this request were not waiting (its own reservation is not held against it)
        $balance = $this->balanceWithoutOwn($tenant, $row, $today);
        $problems = $balance === null ? [self::CANNOT] : LeaveEncashment::check($rule['rules'], $balance, $hundredths);
        if ($problems !== []) {
            return $this->refuse('This request cannot be approved now. ' . implode(' ', $problems) . ' Reject it, or ask the person to apply again.', null, $problems, 422);
        }

        // every payroll refusal comes BEFORE the first write
        $plan = $this->payroll->plan($tenant, $userId, $today);
        $amount = LeaveEncashment::amount($plan['basic'], $plan['days'], $hundredths);
        if ($amount <= 0) {
            throw new DomainException('This would add nothing to the pay of ' . $plan['person'] . ', so it cannot be approved.');
        }

        $now = $this->now($tenant);
        $changed = DB::table(self::TABLE)->where('id', $row->id)->where('sub_institute_id', $tenant)->where('status', 'pending')->update([
            'status' => 'approved',
            'decided_by' => $actorId,
            'decided_at' => $now,
            'decision_note' => self::note($comment),
            'policy_version_id' => $rule['version_id'],
            'payroll_month' => $plan['month'],
            'payroll_year' => $plan['year'],
            'basic_monthly' => $plan['basic'],
            'month_days' => $plan['days'],
            'amount' => $amount,
            'updated_at' => $now,
        ]);
        if ($changed !== 1) {
            return $this->refuse('This request was decided a moment ago. Reload to see where it is now.', null, [], 409);
        }

        // the days leave the balance: one ledger row, written once, dated the approval day
        $this->ledger->append($tenant, $userId, $typeId, LeaveLedger::ENCASH, $today, -$hundredths, 'enc-' . $row->id, $rule['version_id'], null, $actorId);

        $this->payroll->post($tenant, $userId, $actorId, $plan);

        $typeName = (string) DB::table('hrms_leave_types')->where('id', $typeId)->where('sub_institute_id', $tenant)->value('leave_type');
        Audit::event('master_setup.encashment_decided')->tenant($tenant)->actor($actorId)->subject('employee', $userId)->subjectUser($userId)
            ->change(['status' => 'pending'], ['status' => 'approved'])
            ->with([
                'request_id' => (int) $row->id,
                'leave_type' => $typeName,
                'days' => LeaveEncashment::days($hundredths),
                'outcome' => 'approved: ' . $amount . ' will be added to the pay for ' . $plan['name'],
            ])
            ->idempotency('master_setup.encashment_decided:' . $row->id)->write();

        $notes = [];
        if ($plan['moved']) {
            $notes[] = 'Payroll for ' . CarbonImmutable::parse($today)->format('F Y') . ' is locked, so the amount will be added to the pay for ' . $plan['name'] . '.';
        }
        if ($this->payroll->payslipSaved($tenant, $userId, $plan['month'], $plan['year'])) {
            $notes[] = 'The ' . $plan['name'] . ' payslip of this person is already saved, so payroll has to save it again before this amount shows.';
        }

        return ['ok' => true, 'id' => (int) $row->id, 'note' => $notes === [] ? null : implode(' ', $notes)];
    }

    /** @return array<string, mixed> */
    private function reject(int $tenant, object $row, int $actorId, ?string $comment): array
    {
        $now = $this->now($tenant);
        $changed = DB::table(self::TABLE)->where('id', $row->id)->where('sub_institute_id', $tenant)->where('status', 'pending')->update([
            'status' => 'rejected',
            'decided_by' => $actorId,
            'decided_at' => $now,
            'decision_note' => self::note($comment),
            'updated_at' => $now,
        ]);
        if ($changed !== 1) {
            return $this->refuse('This request was decided a moment ago. Reload to see where it is now.', null, [], 409);
        }

        $typeName = (string) DB::table('hrms_leave_types')->where('id', $row->leave_type_id)->where('sub_institute_id', $tenant)->value('leave_type');
        Audit::event('master_setup.encashment_decided')->tenant($tenant)->actor($actorId)->subject('employee', (int) $row->user_id)->subjectUser((int) $row->user_id)
            ->change(['status' => 'pending'], ['status' => 'rejected'])
            ->with(['request_id' => (int) $row->id, 'leave_type' => $typeName, 'days' => LeaveEncashment::days((int) $row->hundredths), 'outcome' => 'rejected'])
            ->idempotency('master_setup.encashment_decided:' . $row->id)->write();

        return ['ok' => true, 'id' => (int) $row->id, 'note' => null];
    }

    // ── withdrawing ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The person's own waiting request, withdrawn. Anybody else's (or another organisation's) request is "missing".
     *
     * @return array{ok: true, id: int}|array{missing: true}|array{refusal: array{message: string, field: ?string, errors: list<string>, status: int}}
     */
    public function cancel(int $tenant, int $id, int $userId): array
    {
        return DB::transaction(function () use ($tenant, $id, $userId): array {
            $this->lockPerson($tenant, $userId);   // the FIRST statement (see decide()): the person is known, so lock before any plain read
            $row = DB::table(self::TABLE)->where('id', $id)->where('sub_institute_id', $tenant)->where('user_id', $userId)->first();
            if ($row === null) {
                return ['missing' => true];
            }
            if ($row->status !== 'pending') {
                return $this->refuse('Only a request that is still waiting can be cancelled.', null, [], 422);
            }

            $changed = DB::table(self::TABLE)->where('id', $id)->where('sub_institute_id', $tenant)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => $this->now($tenant)]);
            if ($changed !== 1) {
                return $this->refuse('This request was decided a moment ago. Reload to see where it is now.', null, [], 409);
            }

            $typeName = (string) DB::table('hrms_leave_types')->where('id', $row->leave_type_id)->where('sub_institute_id', $tenant)->value('leave_type');
            Audit::event('master_setup.encashment_cancelled')->tenant($tenant)->actor($userId)->subject('employee', $userId)->subjectUser($userId)
                ->change(['status' => 'pending'], ['status' => 'cancelled'])
                ->with(['request_id' => $id, 'leave_type' => $typeName, 'days' => LeaveEncashment::days((int) $row->hundredths)])
                ->idempotency('master_setup.encashment_cancelled:' . $id)->write();

            return ['ok' => true, 'id' => $id];
        });
    }

    // ── balances ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The balance (hundredths, may be negative) of one leave type as of `$asOf`, waiting requests already off it. Null when the balance has no number for the leave type. */
    private function balanceOf(int $tenant, int $userId, int $typeId, string $asOf): ?int
    {
        foreach ($this->balance->forUser($tenant, $userId, $asOf)['leave_types'] as $row) {
            if ((int) $row['leave_type_id'] === $typeId) {
                return (int) round($row['balance'] * 100);
            }
        }

        return null;
    }

    /** The same, as if the request `$row` were not waiting: its own reservation is parked for the read and put back straight after (the person's row lock is held, nobody can see it). */
    private function balanceWithoutOwn(int $tenant, object $row, string $asOf): ?int
    {
        DB::table(self::TABLE)->where('id', $row->id)->where('sub_institute_id', $tenant)->update(['status' => self::PARKED]);
        try {
            return $this->balanceOf($tenant, (int) $row->user_id, (int) $row->leave_type_id, $asOf);
        } finally {
            DB::table(self::TABLE)->where('id', $row->id)->where('sub_institute_id', $tenant)->update(['status' => 'pending']);
        }
    }

    /** @return array<int, int> leave type id => hundredths of this person's requests that are still waiting */
    private function waitingByType(int $tenant, int $userId): array
    {
        $out = [];
        foreach (DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('status', 'pending')->get(['leave_type_id', 'hundredths']) as $row) {
            $out[(int) $row->leave_type_id] = ($out[(int) $row->leave_type_id] ?? 0) + (int) $row->hundredths;
        }

        return $out;
    }

    /**
     * The most that can be cashed in now (hundredths, half days): what is left above the days to keep, and below the most at a time once the person's waiting requests are counted.
     *
     * @param  array<string, mixed>  $rules
     */
    private function room(array $rules, int $balance, int $waiting): int
    {
        $room = $balance - (self::hundredths($rules['encash_keep_days'] ?? 0) ?? 0);
        $most = self::hundredths($rules['encash_max_days'] ?? null);
        if ($most !== null) {
            $room = min($room, $most - $waiting);
        }

        return max(0, intdiv($room, 50) * 50);
    }

    /**
     * The "most at a time" rule once the person's waiting requests are counted with this one: a sentence, or null when it holds. (The rule for a request on its own, and the days to keep, are
     * `LeaveEncashment::check`; a waiting request is already off the balance, so the days to keep need nothing more.)
     *
     * @param  array<string, mixed>  $rules
     */
    private function waitingProblem(array $rules, int $hundredths, int $waiting): ?string
    {
        $most = self::hundredths($rules['encash_max_days'] ?? null);
        if ($most === null || $waiting <= 0 || $hundredths > $most || $hundredths + $waiting <= $most) {
            return null;
        }

        $left = max(intdiv($most - $waiting, 50) * 50, 0);

        return 'You already have ' . LeaveEncashment::days($waiting) . ' waiting to be decided. At most ' . LeaveEncashment::days($most) . ' can be cashed in at one time, so '
            . ($left >= 50 ? 'you can ask for up to ' . LeaveEncashment::days($left) . ' more.' : 'nothing more can be asked for now.');
    }

    // ── small helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param list<string> $errors @return array{refusal: array{message: string, field: ?string, errors: list<string>, status: int}} */
    private function refuse(string $message, ?string $field, array $errors = [], int $status = 422): array
    {
        return ['refusal' => ['message' => $message, 'field' => $field, 'errors' => $errors === [] ? [$message] : array_values($errors), 'status' => $status]];
    }

    /** The row of the person, locked until the transaction ends (the way every leave write does it). */
    private function lockPerson(int $tenant, int $userId): void
    {
        DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->lockForUpdate()->first(['id']);
    }

    /** The organisation's own wall-clock time: a waiting request reserves its days from the day it was made THERE. */
    private function now(int $tenant): string
    {
        return CarbonImmutable::now(TenantClock::timezone($tenant))->format('Y-m-d H:i:s');
    }

    /** A note typed by a person: no markup, at most 255 characters, null when empty. */
    public static function note(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = mb_substr(trim(strip_tags($text)), 0, 255);

        return $text === '' ? null : $text;
    }

    private static function hundredths(mixed $days): ?int
    {
        return $days === null || $days === '' ? null : (int) round(((float) $days) * 100);
    }
}
