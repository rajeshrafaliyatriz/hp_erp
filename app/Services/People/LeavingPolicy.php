<?php

namespace App\Services\People;

use App\Domain\MasterSetup\Resolver;
use Illuminate\Database\QueryException;

/**
 * THE READER of Master Setup > Leaving the company (`people.leaving_rules`): what happens to a person's access and to the money when they leave.
 *
 * Everything that obeys the area asks HERE, so the Master Setup preview and the modules can never disagree:
 *   - `graceDays`           how many days after the last working day a leaver can still open their payslips and documents before the login is switched off
 *                           (`CurrentEmployee::doorOf`, which the access gate and the exit case ask; `ExitAccessService`, which the daily command and the buttons use). It is the days HR chose
 *                           (`access_grace_days`) OR the days until payroll for the leaver's last month is generated (`payroll_ready_day`), whichever is MORE: payroll and the attendance grid list only people
 *                           whose login is on, so the login must not be switched off before the last payroll has been run. Every caller passes the LEAVING day, so the larger number reaches all of
 *                           them without a change at any call site;
 *   - `dayOfPayBasis`       what "one day of pay" is divided by when a day is worked out outside payroll: every calendar day of the month (what payroll does), a fixed 30,
 *                           or the working days of the person's own shift (`DayOfPay::divisor`, which final dues and leave cash-in use);
 *   - `recoverUnservedNotice`  whether, and on which pay, a voluntary leaver is charged for notice they did not serve (`FinalDuesDraft`): not at all, or at their BASIC per day. Not decided until HR chooses.
 *
 * Until an organisation saves a version the DEFAULTS apply: 30 days of grace, calendar days, and "not decided" for the recovery. A host that has not made the policy table yet gives the same
 * answer (a missing table is recognised, any other database error is not hidden), so a module never fails because Master Setup is not there. Like the notice policy, a version applies from
 * its effective day and the answer is asked "as of" a day: the grace window of somebody who left on 3 March is the one that applied on 3 March.
 */
final class LeavingPolicy
{
    public const AREA = 'people.leaving_rules';

    public const DEFAULT_GRACE_DAYS = 30;

    public const MAX_GRACE_DAYS = 365;

    /** Payroll is generated once a month, for the month before: by default by the 10th. 0 means "do not wait for payroll": only the days above count. */
    public const DEFAULT_PAYROLL_DAY = 10;

    /** Not the 29th to the 31st: those days do not exist in every month. */
    public const MAX_PAYROLL_DAY = 28;

    public const BASIS_CALENDAR = 'calendar_days';

    public const BASIS_FIXED_30 = 'fixed_30';

    public const BASIS_SHIFT = 'shift_working_days';

    public const BASES = [self::BASIS_CALENDAR, self::BASIS_FIXED_30, self::BASIS_SHIFT];

    public const RECOVER_NONE = 'none';

    public const RECOVER_BASIC = 'basic';

    /** Not offered: gross pay depends on how payroll treats every earning head (percentage heads, day-count heads), and money is never guessed. Added when HR names the rule. */
    public const RECOVERIES = [self::RECOVER_NONE, self::RECOVER_BASIC];

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /** @return array{access_grace_days: int, day_of_pay_basis: string, recover_unserved_notice: ?string, payroll_ready_day: int, source: string} what applies when nothing has been saved */
    public static function defaults(): array
    {
        return ['access_grace_days' => self::DEFAULT_GRACE_DAYS, 'day_of_pay_basis' => self::BASIS_CALENDAR, 'recover_unserved_notice' => null, 'payroll_ready_day' => self::DEFAULT_PAYROLL_DAY, 'source' => self::SOURCE_DEFAULT];
    }

    /**
     * The days after the LEAVING day (`$onDate`) the login stays on: what the access gate, the exit case and the daily job use. The larger of the days HR chose and the days until payroll for the
     * leaver's last month is generated (`effectiveGraceDays`).
     */
    public static function graceDays(int $tenant, string $onDate): int
    {
        return self::effectiveGraceDays(app(self::class)->forOrganisation($tenant, $onDate), $onDate);
    }

    /**
     * The day payroll for the month of `$leftDate` is generated: day `payroll_ready_day` of the month AFTER it. Null when HR chose 0 (do not wait for payroll) or the date is not a day.
     *
     * @param  array<string, mixed>  $rules  as `forOrganisation` / `from` give them
     */
    public static function payrollReadyDate(array $rules, string $leftDate): ?string
    {
        $day = (int) ($rules['payroll_ready_day'] ?? 0);
        if ($day <= 0 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $leftDate) !== 1) {
            return null;
        }

        // gmmktime folds month 13 into January of the next year
        $firstOfNext = gmmktime(0, 0, 0, (int) substr($leftDate, 5, 2) + 1, 1, (int) substr($leftDate, 0, 4));

        return gmdate('Y-m-d', $firstOfNext + (min($day, self::MAX_PAYROLL_DAY) - 1) * 86400);
    }

    /**
     * How many days after the leaving day the login stays on: the days HR chose, or the days until `payrollReadyDate`, whichever is more. A person who leaves on 2 December with 30 days and
     * payroll ready by the 10th is kept until 10 January (39 days), not 1 January, so December's payroll can still list them.
     *
     * @param  array<string, mixed>  $rules  as `forOrganisation` / `from` give them
     */
    public static function effectiveGraceDays(array $rules, string $leftDate): int
    {
        $days = (int) ($rules['access_grace_days'] ?? self::DEFAULT_GRACE_DAYS);
        $ready = self::payrollReadyDate($rules, $leftDate);

        if ($ready === null) {
            return $days;
        }

        $needed = (int) round((strtotime($ready . ' 00:00:00 UTC') - strtotime($leftDate . ' 00:00:00 UTC')) / 86400);

        return max($days, $needed);
    }

    /** What "one day of pay" is divided by, on a day. */
    public static function dayOfPayBasis(int $tenant, string $onDate): string
    {
        return app(self::class)->forOrganisation($tenant, $onDate)['day_of_pay_basis'];
    }

    /** `none`, `basic`, or null while HR has not chosen. */
    public static function recoverUnservedNotice(int $tenant, string $onDate): ?string
    {
        return app(self::class)->forOrganisation($tenant, $onDate)['recover_unserved_notice'];
    }

    /**
     * The four settings of an organisation on a day.
     *
     * The numbers are re-checked on the way out: a stored payload that was hand-edited into something impossible falls back to the default for that setting, so a bad row can never lock
     * somebody out sooner than intended or break a final-dues draft.
     *
     * @return array{access_grace_days: int, day_of_pay_basis: string, recover_unserved_notice: ?string, payroll_ready_day: int, source: string}
     */
    public function forOrganisation(int $tenant, string $onDate): array
    {
        if ($tenant <= 0) {
            return self::defaults();
        }

        try {
            $version = ($this->resolver ?? app(Resolver::class))->organisationDefault($tenant, self::AREA, $onDate);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (self::isMissingTable($e)) {
                return self::defaults();
            }

            throw $e;
        }

        return $version === null ? self::defaults() : self::from($version->payload ?? []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{access_grace_days: int, day_of_pay_basis: string, recover_unserved_notice: ?string, payroll_ready_day: int, source: string}
     */
    public static function from(array $payload): array
    {
        $basis = $payload['day_of_pay_basis'] ?? null;
        $recover = $payload['recover_unserved_notice'] ?? null;

        return [
            'access_grace_days'       => self::whole($payload['access_grace_days'] ?? null, 0, self::MAX_GRACE_DAYS) ?? self::DEFAULT_GRACE_DAYS,
            'day_of_pay_basis'        => is_string($basis) && in_array($basis, self::BASES, true) ? $basis : self::BASIS_CALENDAR,
            'recover_unserved_notice' => is_string($recover) && in_array($recover, self::RECOVERIES, true) ? $recover : null,
            'payroll_ready_day'       => self::whole($payload['payroll_ready_day'] ?? null, 0, self::MAX_PAYROLL_DAY) ?? self::DEFAULT_PAYROLL_DAY,
            'source'                  => 'organisation',
        ];
    }

    /** A whole number in range, or null: a decimal, a word, a boolean or an empty box is not a number of days. */
    public static function whole(mixed $v, int $min, int $max): ?int
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v) || (float) $v != (int) (float) $v) {
            return null;
        }
        $n = (int) (float) $v;

        return $n >= $min && $n <= $max ? $n : null;
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
