<?php

namespace App\Services\People;

use App\Domain\MasterSetup\Resolver;
use Illuminate\Database\QueryException;

/**
 * THE READER of Master Setup > Leaving the company (`people.leaving_rules`): what happens to a person's access and to the money when they leave.
 *
 * Everything that obeys the area asks HERE, so the Master Setup preview and the modules can never disagree:
 *   - `graceDays`           how many days after the last working day a leaver can still open their payslips and documents before the login is switched off
 *                           (`CurrentEmployee::doorOf`, which the access gate and the exit case ask; `ExitAccessService`, which the daily command and the buttons use);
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

    /** @return array{access_grace_days: int, day_of_pay_basis: string, recover_unserved_notice: ?string, source: string} what applies when nothing has been saved */
    public static function defaults(): array
    {
        return ['access_grace_days' => self::DEFAULT_GRACE_DAYS, 'day_of_pay_basis' => self::BASIS_CALENDAR, 'recover_unserved_notice' => null, 'source' => self::SOURCE_DEFAULT];
    }

    /** The grace days that applied on a day (the shortcut the access gate and the exit case use). */
    public static function graceDays(int $tenant, string $onDate): int
    {
        return app(self::class)->forOrganisation($tenant, $onDate)['access_grace_days'];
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
     * The three settings of an organisation on a day.
     *
     * The numbers are re-checked on the way out: a stored payload that was hand-edited into something impossible falls back to the default for that setting, so a bad row can never lock
     * somebody out sooner than intended or break a final-dues draft.
     *
     * @return array{access_grace_days: int, day_of_pay_basis: string, recover_unserved_notice: ?string, source: string}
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
     * @return array{access_grace_days: int, day_of_pay_basis: string, recover_unserved_notice: ?string, source: string}
     */
    public static function from(array $payload): array
    {
        $basis = $payload['day_of_pay_basis'] ?? null;
        $recover = $payload['recover_unserved_notice'] ?? null;

        return [
            'access_grace_days'       => self::whole($payload['access_grace_days'] ?? null, 0, self::MAX_GRACE_DAYS) ?? self::DEFAULT_GRACE_DAYS,
            'day_of_pay_basis'        => is_string($basis) && in_array($basis, self::BASES, true) ? $basis : self::BASIS_CALENDAR,
            'recover_unserved_notice' => is_string($recover) && in_array($recover, self::RECOVERIES, true) ? $recover : null,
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
