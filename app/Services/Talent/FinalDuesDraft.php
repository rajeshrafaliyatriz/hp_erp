<?php

namespace App\Services\Talent;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\TenantClock;
use App\Models\talent\OffboardingCase;
use App\Services\Attendance\ShiftSchema;
use App\Services\Attendance\WorkingDays;
use App\Services\Leave\Policy\LeaveBalance;
use App\Services\Leave\Policy\LeaveEncashment;
use App\Services\Leave\Policy\LeaveEncashmentEngine;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use App\Services\Organization\TenantSettings;
use App\Services\Payroll\LeaveEncashmentPayroll;
use App\Services\People\DayOfPay;
use App\Services\People\LeavingPolicy;
use App\Services\People\ProbationNoticePolicy;
use App\Support\CurrentEmployee;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * THE DRAFT FINAL DUES OF AN EXIT: what a leaver owes and is owed that can be worked out FROM DATA THE ORGANISATION HAS ENTERED (S2 / D, 30 Dec 2026). READ-ONLY, and a DRAFT: it carries the words
 * "Draft, to be checked by HR", it is never saved, sent or posted, and nothing in this class writes to the database (`FinalDuesDraftTest` listens to every statement to prove it).
 *
 *   NOTICE NOT SERVED   required notice (the notice policy as it stood on the RESIGNATION date) less the days served (calendar days from the resignation to the last working day). A shortfall is
 *                       charged only for a person who RESIGNED and only if the organisation decided so (Master Setup > Leaving the company): at their BASIC per day. A person whose job the
 *                       organisation ended is never charged. Not decided = "Needs HR input".
 *   LEAVE CASH-IN       the days each leave type lets a person cash in (`LeaveEncashment::room`, the SAME rule as the cash-in screen) at the last working day, times the value of a day. The value
 *                       of a day is BASIC of the last working day's calendar year divided by `DayOfPay::divisor` (the SAME divisor the cash-in uses), rounded half up to a whole rupee by
 *                       `LeaveEncashment::amount` (the same function, so the draft and the pay line cannot disagree).
 *
 * MONEY IS NEVER GUESSED. A line that cannot be worked out says "Needs HR input" and the sentence of what is missing (leave policy not turned on, no joining date, no salary set up, an organisation
 * that has not decided about notice), and the TOTAL stays open (`total.open`, no amount): a partial sum is shown only as "so far". Every line carries its working in one sentence. What the draft
 * does not include is said on the card: salary for the days worked, bonus, gratuity, PF and ESI, tax, advances and loans.
 *
 * The signs: a line the organisation OWES the person is positive; a line the person owes is negative.
 */
class FinalDuesDraft
{
    /** Said on the card, always: the milestone is not a final settlement. */
    public const NOT_INCLUDED = ['Salary for the days worked in the last month', 'Bonus', 'Gratuity', 'PF and ESI', 'Tax', 'Advances and loans'];

    public const LABEL = 'Draft, to be checked by HR';

    private LeaveBalance $balance;

    private Resolver $resolver;

    private LeaveEncashmentPayroll $payroll;

    public function __construct(?LeaveBalance $balance = null, ?Resolver $resolver = null, ?LeaveEncashmentPayroll $payroll = null)
    {
        $this->balance = $balance ?? new LeaveBalance();
        $this->resolver = $resolver ?? app(Resolver::class);
        $this->payroll = $payroll ?? new LeaveEncashmentPayroll();
    }

    /**
     * The draft of one exit case (a row of `talent_offboarding_cases` of this organisation).
     *
     * @return array<string, mixed> the card of `Docs/week-2026-12-28/evidence-s2/e-contract.md`, section 5
     */
    public function forCase(int $tenant, object $case): array
    {
        $userId = (int) $case->employee_id;
        $person = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first(['id', 'first_name', 'last_name', 'joined_date']);
        $name = $person !== null ? trim(trim((string) $person->first_name) . ' ' . trim((string) $person->last_name)) : '';

        $lastDay = CurrentEmployee::leavingDate($case->last_working_day ?? null);
        $noticeDate = CurrentEmployee::leavingDate($case->notice_date ?? null);
        $type = OffboardingCase::hrExitType($case->exit_type ?? null);
        $voluntary = $type === 'voluntary';
        $asOf = $lastDay ?? TenantClock::today($tenant);
        $rules = app(LeavingPolicy::class)->forOrganisation($tenant, $asOf);

        $dayOfPay = null;
        if ($lastDay !== null) {
            $year = (int) substr($lastDay, 0, 4);
            $month = (int) substr($lastDay, 5, 2);
            $dayOfPay = [
                'basis'          => $rules['day_of_pay_basis'],
                'label'          => DayOfPay::LABELS[$rules['day_of_pay_basis']] ?? $rules['day_of_pay_basis'],
                'month'          => sprintf('%04d-%02d', $year, $month),
                'divisor'        => DayOfPay::divisor($tenant, $userId, $year, $month, $rules['day_of_pay_basis']),
                'payroll_divisor' => DayOfPay::monthDays($year, $month),
            ];
        }

        $basic = $this->basicOnce($tenant, $userId, $lastDay);

        $lines = [
            $this->noticeLine($tenant, $userId, $noticeDate, $lastDay, $voluntary, $rules['recover_unserved_notice'], $dayOfPay, $basic),
            $this->leaveLine($tenant, $userId, $person, $lastDay, $dayOfPay, $basic),
        ];

        $info = array_values(array_filter([$this->attendanceInfo($tenant, $userId, $noticeDate, $lastDay)]));

        return [
            'draft'            => true,
            'label'            => self::LABEL,
            'currency'         => $this->currency($tenant),
            'person'           => ['id' => $userId, 'name' => $name !== '' ? $name : 'This person'],
            'exit_type'        => $type,
            'notice_date'      => $noticeDate,
            'last_working_day' => $lastDay,
            'day_of_pay'       => $dayOfPay,
            'lines'            => $lines,
            'info'             => $info,
            'not_included'     => self::NOT_INCLUDED,
            'total'            => $this->total($lines),
        ];
    }

    // ── the lines ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>|null  $dayOfPay
     * @param  array{ok: bool, amount?: int, need?: string}  $basic
     * @return array<string, mixed>
     */
    private function noticeLine(int $tenant, int $userId, ?string $noticeDate, ?string $lastDay, bool $voluntary, ?string $recover, ?array $dayOfPay, array $basic): array
    {
        $missing = [];
        if ($noticeDate === null) {
            $missing[] = 'The notice date (the day the person resigned) is not filled in on this exit.';
        }
        if ($lastDay === null) {
            $missing[] = 'The last working day is not filled in on this exit.';
        }
        if ($missing !== []) {
            return $this->needs('notice', 'Notice not served', $missing);
        }
        if ($lastDay < $noticeDate) {
            return $this->needs('notice', 'Notice not served', ['The last working day is before the notice date on this exit. Check both dates.']);
        }

        $required = (int) app(ProbationNoticePolicy::class)->forPerson($tenant, $userId, $noticeDate)['notice_days'];   // the policy as it stood on the day the person resigned
        $served = max(0, (int) round((strtotime($lastDay . ' 00:00:00 UTC') - strtotime($noticeDate . ' 00:00:00 UTC')) / 86400));
        $short = max(0, $required - $served);
        $sentence = self::days($required) . ' of notice are required and ' . self::days($served) . ' were served';

        if ($short === 0) {
            return $this->ok('notice', 'Notice not served', 0, $sentence . ', so nothing is short.');
        }
        if (! $voluntary) {
            return $this->ok('notice', 'Notice not served', 0, $sentence . ': ' . self::days($short) . ' short. The organisation ended this job, so notice is not charged.');
        }
        if ($recover === null) {
            return $this->needs('notice', 'Notice not served', ['The person resigned and is ' . self::days($short) . ' short on notice. Decide in Master Setup > Leaving the company whether that is charged.']);
        }
        if ($recover === LeavingPolicy::RECOVER_NONE) {
            return $this->ok('notice', 'Notice not served', 0, $sentence . ': ' . self::days($short) . ' short. Your organisation does not charge for it.');
        }

        // RECOVER_BASIC
        if (! $basic['ok'] || $dayOfPay === null) {
            return $this->needs('notice', 'Notice not served', [$basic['need'] ?? 'The last working day is not filled in on this exit.']);
        }

        $amount = LeaveEncashment::amount($basic['amount'], (int) $dayOfPay['divisor'], $short * 100);

        return $this->ok(
            'notice',
            'Notice not served',
            -$amount,
            $sentence . ': ' . self::days($short) . ' short. ' . self::days($short) . ' x ' . self::money($basic['amount'] / max(1, (int) $dayOfPay['divisor'])) . ' (basic ' . self::money($basic['amount']) . ' / ' . $dayOfPay['divisor'] . ') = ' . self::money($amount) . ', taken off.'
        );
    }

    /**
     * @param  array<string, mixed>|null  $dayOfPay
     * @param  array{ok: bool, amount?: int, need?: string}  $basic
     * @return array<string, mixed>
     */
    private function leaveLine(int $tenant, int $userId, ?object $person, ?string $lastDay, ?array $dayOfPay, array $basic): array
    {
        $needs = [];
        if ($lastDay === null) {
            $needs[] = 'The last working day is not filled in on this exit.';
        }
        if (! LeaveEngineSwitch::isOn($tenant, $lastDay)) {
            $needs[] = 'Leave policy is not turned on for your organisation.';
        }
        if ($person === null || CurrentEmployee::leavingDate($person->joined_date ?? null) === null) {
            $needs[] = 'The joining date is not filled in.';
        }
        if ($needs !== []) {
            return $this->needs('leave_cash_in', 'Leave cash-in', $needs);
        }

        $resolution = $this->resolver->resolve($tenant, LeavePolicyArea::KEY, $userId, $lastDay);
        $policy = $resolution->hasPolicy() ? (array) ($resolution->version->payload['leave_types'] ?? []) : [];
        ksort($policy, SORT_NUMERIC);

        $balances = [];
        foreach ($this->balance->forUser($tenant, $userId, $lastDay)['leave_types'] as $row) {
            $balances[(int) $row['leave_type_id']] = $row;
        }
        $waiting = $this->waiting($tenant, $userId);

        $cashable = [];
        foreach ($policy as $typeId => $typeRules) {
            $typeId = (int) $typeId;
            if (! is_array($typeRules) || ! LeaveEncashment::allowed($typeRules) || ! isset($balances[$typeId])) {
                continue;
            }

            $hundredths = LeaveEncashment::room($typeRules, (int) round($balances[$typeId]['balance'] * 100), $waiting[$typeId] ?? 0);
            if ($hundredths > 0) {
                $cashable[] = [(string) $balances[$typeId]['leave_type'], $hundredths];
            }
        }

        if ($cashable === []) {
            return $this->ok('leave_cash_in', 'Leave cash-in', 0, 'No leave type of your organisation has days that can be cashed in at the last working day.');
        }
        if (! $basic['ok'] || $dayOfPay === null) {
            return $this->needs('leave_cash_in', 'Leave cash-in', [$basic['need'] ?? 'The last working day is not filled in on this exit.']);
        }

        $perDay = $basic['amount'] / max(1, (int) $dayOfPay['divisor']);
        $parts = [];
        $sum = 0;
        foreach ($cashable as [$label, $hundredths]) {
            $amount = LeaveEncashment::amount($basic['amount'], (int) $dayOfPay['divisor'], $hundredths);
            $parts[] = $label . ': ' . LeaveEncashment::days($hundredths) . ' x ' . self::money($perDay) . ' = ' . self::money($amount);
            $sum += $amount;
        }

        return $this->ok('leave_cash_in', 'Leave cash-in', $sum, implode('; ', $parts) . ' (basic ' . self::money($basic['amount']) . ' / ' . $dayOfPay['divisor'] . ', rounded to a whole rupee).');
    }

    /** What the notice period looked like in attendance: shown for HR, never taken off. @return array{key: string, text: string}|null */
    private function attendanceInfo(int $tenant, int $userId, ?string $noticeDate, ?string $lastDay): ?array
    {
        if ($noticeDate === null || $lastDay === null || $lastDay < $noticeDate || ! ShiftSchema::hasTable('hrms_attendances')) {
            return null;
        }

        $calendar = WorkingDays::forUsers($tenant, [$userId], $noticeDate, $lastDay, ['fallback' => true])[$userId] ?? null;
        if ($calendar === null) {
            return null;
        }

        $working = $calendar->workingDates();
        $punched = DB::table('hrms_attendances')->where('sub_institute_id', $tenant)->where('user_id', $userId)->whereBetween('day', [$noticeDate, $lastDay])->whereNotNull('punchin_time')
            ->pluck('day')->map(fn ($day) => substr((string) $day, 0, 10))->all();

        if ($punched === []) {
            return ['key' => 'attendance', 'text' => 'No attendance is recorded for the notice period (' . self::days(count($working)) . ' working). Shown for HR, not taken off.'];
        }

        $missing = count(array_diff($working, $punched));

        return ['key' => 'attendance', 'text' => 'No punch-in on ' . $missing . ' of the ' . self::days(count($working)) . ' working in the notice period. Shown for HR, not taken off.'];
    }

    // ── the total ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function total(array $lines): array
    {
        $open = 0;
        $sum = 0;
        foreach ($lines as $line) {
            if ($line['status'] === 'needs_input') {
                $open++;
            } else {
                $sum += (int) ($line['amount'] ?? 0);
            }
        }

        if ($open > 0) {
            return [
                'open'        => true,
                'amount'      => null,
                'amount_text' => null,
                'so_far'      => $sum,
                'so_far_text' => self::money($sum),
                'reason'      => $open === 1 ? '1 line still needs HR input.' : $open . ' lines still need HR input.',
            ];
        }

        return ['open' => false, 'amount' => $sum, 'amount_text' => self::money($sum), 'so_far' => $sum, 'so_far_text' => self::money($sum), 'reason' => 'The lines above added up. What is not included is listed below.'];
    }

    // ── small helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** BASIC of the calendar year of the last working day, read once: `ok` with the amount, or the sentence of what is missing. @return array{ok: bool, amount?: int, need?: string} */
    private function basicOnce(int $tenant, int $userId, ?string $lastDay): array
    {
        if ($lastDay === null) {
            return ['ok' => false, 'need' => 'The last working day is not filled in on this exit.'];
        }

        try {
            return ['ok' => true, 'amount' => $this->payroll->basicFor($tenant, $userId, (int) substr($lastDay, 0, 4))['amount']];
        } catch (DomainException $e) {
            return ['ok' => false, 'need' => $e->getMessage()];
        } catch (QueryException) {
            return ['ok' => false, 'need' => 'Payroll is not set up on this server, so the value of a day cannot be worked out.'];
        }
    }

    /** Hundredths of days of leave the person already has waiting to be decided, by leave type (they are off the balance and count against "the most at one time"). @return array<int, int> */
    private function waiting(int $tenant, int $userId): array
    {
        if (! ShiftSchema::hasTable(LeaveEncashmentEngine::TABLE)) {
            return [];
        }

        $out = [];
        foreach (DB::table(LeaveEncashmentEngine::TABLE)->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('status', 'pending')->get(['leave_type_id', 'hundredths']) as $row) {
            $out[(int) $row->leave_type_id] = ($out[(int) $row->leave_type_id] ?? 0) + (int) $row->hundredths;
        }

        return $out;
    }

    private function currency(int $tenant): string
    {
        try {
            $code = (new TenantSettings())->get($tenant, 'org.currency');
        } catch (\Throwable) {
            $code = null;
        }

        return $code !== null && $code !== '' ? (string) $code : 'INR';
    }

    /** @return array<string, mixed> */
    private function ok(string $key, string $title, int $amount, string $working): array
    {
        return ['key' => $key, 'title' => $title, 'status' => 'ok', 'amount' => $amount, 'amount_text' => self::money($amount), 'working' => $working, 'needs' => []];
    }

    /** @param list<string> $needs @return array<string, mixed> */
    private function needs(string $key, string $title, array $needs): array
    {
        return ['key' => $key, 'title' => $title, 'status' => 'needs_input', 'amount' => null, 'amount_text' => null, 'working' => null, 'needs' => array_values($needs)];
    }

    /** "1,840.00", "-22,080.00". */
    public static function money(int|float $amount): string
    {
        return number_format($amount, 2, '.', ',');
    }

    private static function days(int $n): string
    {
        return $n . ($n === 1 ? ' day' : ' days');
    }
}
