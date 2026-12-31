<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Middleware\EnsureCurrentEmployee;
use App\Services\Payroll\LeaveEncashmentPayroll;
use App\Services\People\DayOfPay;
use App\Services\People\LeavingPolicy;
use App\Services\Talent\ExitAccessService;
use App\Services\Talent\FinalDuesDraft;
use App\Support\CurrentEmployee;

/**
 * Talent > Leaving the company: what happens to a person's access, and to the money, when they leave (S2 / E and D, 30 Dec 2026).
 *
 * When somebody leaves, the first door closes on the day after their last working day: they can open only their own payslips and documents. The second door, the login itself, closes when the
 * grace window after that day is over. The draft final dues on the exit case need to value one day of pay and to know whether unserved notice is charged. Not per department and with no on / off
 * (`liveState` stays null): a saved version applies from its effective day to the whole organisation, and before any version the built-in answers apply exactly as the code always assumed
 * (`LeavingPolicy`: 30 days, calendar days, "not decided"). A host that has not made the policy table yet gives the same answer.
 *
 * Four settings, each with the code that obeys it (named in `settings()`; an area with a setting nobody reads is not shown):
 *   - `access_grace_days`: days after the last working day a person can still open their payslips and documents before the login is switched off. Read through `LeavingPolicy::graceDays`, which
 *     the access gate (`EnsureCurrentEmployee::handle`), the card on the exit case (`ExitAccessService::card`) and the daily job (`ExitAccessService::applyDue`) all ask, so the screen's preview,
 *     the card and the gate can never disagree. The window that applies to a person is the one in force on the day they LEFT, not today's.
 *   - `payroll_ready_day` (30 Dec 2026, the owner: payroll is generated monthly, HR decides when): the day of the month AFTER the last working day by which payroll for the leaver's last month is
 *     generated. The login is not switched off before that day, because payroll and the attendance grid list only people whose login is on; the days above are a minimum, this day can only make
 *     the window longer. 0 looks at the days above only. Read through `LeavingPolicy::graceDays` by the same three readers, so the screen, the card, the gate and the daily job agree.
 *   - `day_of_pay_basis`: what one month's pay is divided by to value ONE day: every calendar day of the month (what payroll does, so the default changes nothing), a fixed 30, or the working days of
 *     the person's own shift. Read through `DayOfPay::divisor` by the draft final dues (`FinalDuesDraft::forCase`) and by the leave cash-in (`LeaveEncashmentPayroll::estimate` and `::plan`),
 *     so the two always agree. Payroll's own pro-rating stays on calendar days (its paid days include the weekly offs).
 *   - `recover_unserved_notice`: whether a person who RESIGNS and leaves before the end of their notice is charged for the days missing, at their BASIC per day, or not at all, or it is not decided
 *     yet (the draft then says "Needs HR input" and the total stays open). Read by `FinalDuesDraft::forCase`. A person who is let go is never charged, whatever this says.
 */
final class LeavingRulesArea extends Area
{
    public const KEY = LeavingPolicy::AREA;

    /** The fields of a saved version, in the order a person fills them in. */
    public const FIELDS = ['access_grace_days', 'day_of_pay_basis', 'recover_unserved_notice', 'payroll_ready_day'];

    /** The word of the third setting that means "HR has not chosen" (stored as is; the reader treats it as not decided). */
    public const NOT_DECIDED = 'not_decided';

    /** The plain labels of the choices of `day_of_pay_basis`, in the order they are offered. */
    private const BASIS_LABELS = [
        LeavingPolicy::BASIS_CALENDAR => 'Every calendar day of the month (what payroll does today)',
        LeavingPolicy::BASIS_FIXED_30 => 'A fixed 30 days',
        LeavingPolicy::BASIS_SHIFT => 'The working days of the person\'s own shift',
    ];

    /** The plain labels of the choices of `recover_unserved_notice`, in the order they are offered. */
    private const RECOVERY_LABELS = [
        self::NOT_DECIDED => 'Not decided yet: the draft final dues asks HR',
        LeavingPolicy::RECOVER_NONE => 'They are not charged for the days missing',
        LeavingPolicy::RECOVER_BASIC => 'They are charged the days missing, at their basic pay per day',
    ];

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'talent';
    }

    public function title(): string
    {
        return 'Leaving the company';
    }

    public function purpose(): string
    {
        return 'How long a person who has left can still open their payslips and documents, when payroll for their last month is generated, how one day of pay is worked out, and whether unserved notice is charged.';
    }

    /** The rule is not per department: the organisation has one window. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function requiredClasses(): array
    {
        return [CurrentEmployee::class, DayOfPay::class];
    }

    public function settings(): array
    {
        return [
            new SettingDef(
                'access_grace_days', 'Days a person can still open their payslips and documents after their last working day', 'whole',
                [LeavingPolicy::class . '::graceDays', EnsureCurrentEmployee::class . '::handle', ExitAccessService::class . '::card', ExitAccessService::class . '::applyDue'],
                'days', 0, LeavingPolicy::MAX_GRACE_DAYS, LeavingPolicy::DEFAULT_GRACE_DAYS, [],
                'On their last working day they work as usual. The day after, they can open only their own payslips and documents. When these days are over their login is switched off, and payroll and the attendance grid stop listing them (they list only people whose login is on), so keep the days long enough to run the payroll of the last month. Use 0 to switch the login off the day after the last working day.',
            ),
            new SettingDef(
                'day_of_pay_basis', 'One day of pay is a month\'s pay divided by', 'choice',
                [LeavingPolicy::class . '::dayOfPayBasis', DayOfPay::class . '::divisor', FinalDuesDraft::class . '::forCase', LeaveEncashmentPayroll::class . '::estimate'],
                null, null, null, LeavingPolicy::BASIS_CALENDAR,
                array_map(static fn (string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys(self::BASIS_LABELS), array_values(self::BASIS_LABELS)),
                'The first choice is what payroll does today. This values one day in the draft final dues and in leave cash-in. Payroll itself is not changed: it pays by the days of the month.',
            ),
            new SettingDef(
                'recover_unserved_notice', 'A person who resigns and does not serve all their notice', 'choice',
                [LeavingPolicy::class . '::recoverUnservedNotice', FinalDuesDraft::class . '::forCase'],
                null, null, null, self::NOT_DECIDED,
                array_map(static fn (string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys(self::RECOVERY_LABELS), array_values(self::RECOVERY_LABELS)),
                'While this is not decided, the draft final dues says it needs HR\'s input and the total stays open. A person whose job is ended by the organisation is never charged.',
            ),
            new SettingDef(
                'payroll_ready_day', 'Payroll for a month is generated by day', 'whole',
                [LeavingPolicy::class . '::graceDays', EnsureCurrentEmployee::class . '::handle', ExitAccessService::class . '::card', ExitAccessService::class . '::applyDue'],
                'of the next month', 0, LeavingPolicy::MAX_PAYROLL_DAY, LeavingPolicy::DEFAULT_PAYROLL_DAY, [],
                'Payroll is generated once a month, for the month before. A person\'s login is not switched off before this day of the month after their last working day, so payroll can still list and pay them, even when the days above are over sooner. Use 0 to look only at the days above.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Exactly FIELDS, filled in and nothing else (the answer is what is stored): `access_grace_days` a whole number from 0 to 365, `day_of_pay_basis` one of the three ways,
     * `recover_unserved_notice` one of `not_decided`, `none`, `basic`, and `payroll_ready_day` a whole number from 0 to 28 (missing: the built-in 10). An empty or missing box is a mistake,
     * not a default (except that last one); a mistake is named next to its own box.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), self::FIELDS) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the leaving rules.';
        }

        $days = LeavingPolicy::whole($payload['access_grace_days'] ?? null, 0, LeavingPolicy::MAX_GRACE_DAYS);
        if ($days === null) {
            $errors['access_grace_days'] = 'Enter the number of days, a whole number from 0 to ' . LeavingPolicy::MAX_GRACE_DAYS . '.';
        }

        $basis = $payload['day_of_pay_basis'] ?? null;
        if (! is_string($basis) || ! in_array($basis, LeavingPolicy::BASES, true)) {
            $errors['day_of_pay_basis'] = 'Choose how one day of pay is worked out: every calendar day of the month, a fixed 30, or the working days of the person\'s own shift.';
        }

        // a screen that does not know this setting yet does not send it: the built-in day applies, so an older screen keeps working
        $payrollDay = array_key_exists('payroll_ready_day', $payload) ? LeavingPolicy::whole($payload['payroll_ready_day'], 0, LeavingPolicy::MAX_PAYROLL_DAY) : LeavingPolicy::DEFAULT_PAYROLL_DAY;
        if ($payrollDay === null) {
            $errors['payroll_ready_day'] = 'Enter a day of the month, a whole number from 1 to ' . LeavingPolicy::MAX_PAYROLL_DAY . ', or 0 to look only at the days above.';
        }

        $recover = $payload['recover_unserved_notice'] ?? null;
        if (! is_string($recover) || ! array_key_exists($recover, self::RECOVERY_LABELS)) {
            $errors['recover_unserved_notice'] = 'Choose what happens when a person resigns and does not serve all their notice: not decided yet, not charged, or charged at their basic pay.';
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['access_grace_days' => $days, 'day_of_pay_basis' => $basis, 'recover_unserved_notice' => $recover, 'payroll_ready_day' => $payrollDay];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $rules = LeavingPolicy::from($payload);
        $days = $rules['access_grace_days'];

        $window = $days === 0
            ? 'A person\'s login is switched off the day after their last working day. They do not get a window for their payslips and documents.'
            : 'For ' . self::days($days) . ' after their last working day a person can still open their own payslips and documents, and nothing else. After that their login is switched off.';

        $day = match ($rules['day_of_pay_basis']) {
            LeavingPolicy::BASIS_FIXED_30 => 'One day of pay is a month\'s pay divided by 30, whatever the month.',
            LeavingPolicy::BASIS_SHIFT => 'One day of pay is a month\'s pay divided by the working days of the person\'s own shift, so a five-day week and a six-day week are valued differently. Holidays count as working days.',
            default => 'One day of pay is a month\'s pay divided by every calendar day of that month, the way payroll divides it.',
        };

        $notice = match ($rules['recover_unserved_notice']) {
            LeavingPolicy::RECOVER_NONE => 'A person who resigns and does not serve all their notice is not charged for the days missing.',
            LeavingPolicy::RECOVER_BASIC => 'A person who resigns and does not serve all their notice is charged the days missing, at their basic pay per day. A person whose job is ended by the organisation is never charged.',
            default => 'It is not decided yet whether a person who resigns and does not serve all their notice is charged. The draft final dues will say it needs HR\'s input.',
        };

        $payrollDay = $rules['payroll_ready_day'];
        $payroll = $payrollDay === 0
            ? 'Payroll is not waited for: the login is switched off when the days above are over, even when payroll for the last month has not been generated yet.'
            : 'Payroll for a month is generated by day ' . $payrollDay . ' of the next month, so the login is not switched off before that day, even when the days above are over sooner. Payroll and the attendance grid list only people whose login is on.';

        return [
            ['key' => 'window', 'label' => 'After the last working day', 'sentence' => $window, 'short' => $window],
            ['key' => 'payroll', 'label' => 'Payroll of the last month', 'sentence' => $payroll, 'short' => $payroll],
            ['key' => 'day_of_pay', 'label' => 'One day of pay', 'sentence' => $day, 'short' => $day],
            ['key' => 'notice', 'label' => 'Notice not served', 'sentence' => $notice, 'short' => $notice],
        ];
    }

    /**
     * What these rules do, worked out by the SAME functions the gate uses (`CurrentEmployee`): for a person whose last working day is `as_of` (today when the screen sends nothing), the day
     * their work access closes, the last day they can still open their payslips and documents, and the day their login is switched off. The rules are the organisation's, not a person's:
     * nobody is named, `typical` is always true and `person` null.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $rules = LeavingPolicy::from($payload);
        $days = $rules['access_grace_days'];
        // the days the login really stays on for somebody who leaves on `as_of`: HR's days, or the days until payroll for that month is generated, whichever is more
        $effective = LeavingPolicy::effectiveGraceDays($rules, $asOf);

        $closes = CurrentEmployee::addDays($asOf, 1);
        $lastDay = CurrentEmployee::loginUntil($asOf, $effective);
        $off = CurrentEmployee::addDays($lastDay, 1);

        $examples = [
            ['key' => 'work', 'at' => $closes, 'sentence' => 'If somebody\'s last working day is ' . CurrentEmployee::say($asOf) . ', their work access closes on ' . CurrentEmployee::say($closes) . '. From then they can open only their own payslips and documents.'],
        ];
        $examples[] = $effective === 0
            ? ['key' => 'login', 'at' => $off, 'sentence' => 'Their login is switched off on ' . CurrentEmployee::say($off) . ', the same day.']
            : ['key' => 'login', 'at' => $off, 'sentence' => 'They can open their payslips and documents until ' . CurrentEmployee::say($lastDay) . '. Their login is switched off on ' . CurrentEmployee::say($off) . '.'];
        // The payroll rule is easiest to see for somebody who leaves EARLY in a month (the 2nd of the month `as_of` is in): that is when payroll, not the days, decides. Shown whenever HR has a payroll day.
        if ($rules['payroll_ready_day'] > 0) {
            $early = substr($asOf, 0, 8) . '02';
            $earlyDays = LeavingPolicy::effectiveGraceDays($rules, $early);
            $ready = (string) LeavingPolicy::payrollReadyDate($rules, $early);
            $month = gmdate('F Y', strtotime($early . ' 00:00:00 UTC'));
            $examples[] = ['key' => 'payroll', 'at' => $ready, 'sentence' => $earlyDays > $days
                ? 'If somebody\'s last working day is ' . CurrentEmployee::say($early) . ', payroll for ' . $month . ' is generated by ' . CurrentEmployee::say($ready) . ', which is later than the ' . self::days($days) . ' above, so their login stays on until ' . CurrentEmployee::say(CurrentEmployee::loginUntil($early, $earlyDays)) . '.'
                : 'If somebody\'s last working day is ' . CurrentEmployee::say($early) . ', payroll for ' . $month . ' is generated by ' . CurrentEmployee::say($ready) . ', which the ' . self::days($days) . ' above already cover, so payroll changes nothing for them.'];
        }

        // one day of pay in the month of `as_of` for the chosen way, and what a five-day and a six-day week would each get (pure calendar arithmetic, no person)
        $year = (int) substr($asOf, 0, 4);
        $month = (int) substr($asOf, 5, 2);
        $monthDays = DayOfPay::monthDays($year, $month);
        $fiveDay = $monthDays - self::weekdaysIn($year, $month, [6, 7]);
        $sixDay = $monthDays - self::weekdaysIn($year, $month, [7]);
        $named = gmdate('F Y', strtotime(sprintf('%04d-%02d-01 00:00:00 UTC', $year, $month)));
        $examples[] = [
            'key' => 'day_of_pay',
            'at' => null,
            'sentence' => match ($rules['day_of_pay_basis']) {
                LeavingPolicy::BASIS_FIXED_30 => 'In ' . $named . ' (' . $monthDays . ' days) one day of pay is 1/30 of the month\'s pay, a fixed 30.',
                LeavingPolicy::BASIS_SHIFT => 'In ' . $named . ' (' . $monthDays . ' days) one day of pay is 1/' . $fiveDay . ' of the month\'s pay for a five-day week and 1/' . $sixDay . ' for a six-day week.',
                default => 'In ' . $named . ' (' . $monthDays . ' days) one day of pay is 1/' . $monthDays . ' of the month\'s pay, every calendar day.',
            },
        ];

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'rules' => ['access_grace_days' => $days, 'day_of_pay_basis' => $rules['day_of_pay_basis'], 'recover_unserved_notice' => $rules['recover_unserved_notice'] ?? self::NOT_DECIDED, 'payroll_ready_day' => $rules['payroll_ready_day']],
            'examples' => $examples,
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the window is the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** How many days of one month fall on the given ISO weekdays (6 = Saturday, 7 = Sunday): plain calendar arithmetic. @param list<int> $isoDays */
    private static function weekdaysIn(int $year, int $month, array $isoDays): int
    {
        $count = 0;
        $last = DayOfPay::monthDays($year, $month);
        for ($d = 1; $d <= $last; $d++) {
            if (in_array((int) gmdate('N', strtotime(sprintf('%04d-%02d-%02d 00:00:00 UTC', $year, $month, $d))), $isoDays, true)) {
                $count++;
            }
        }

        return $count;
    }

    private static function days(int $n): string
    {
        return $n . ($n === 1 ? ' day' : ' days');
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
