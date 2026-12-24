<?php

namespace App\Services\People;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Probation and notice (`people.probation_notice`): how long a new joiner's probation lasts and how much notice someone gives when they leave.
 *
 * Everything that obeys the area asks HERE, so the screen's preview and the modules can never disagree:
 *   - `forPerson`    which numbers apply to this person on this day, and which level of the organisation they came from (one lookup through the Master Setup `Resolver`);
 *   - `probationEnd` the last day of a probation (a pure function);
 *   - `lastWorkingDay` the last working day of someone who gives notice (a pure function).
 * The onboarding journey (`OnboardingJourneyFactory::withProbationDefault`), the exit case's notice default (`NoticeDefaultController`) and the area's own preview all use these three.
 *
 * Until an organisation saves a version, the answer is the DEFAULTS: no probation length (HR types the dates, exactly as before this area existed) and a 30 day notice period.
 * A host that has not made the policy table yet gives the same answer (a missing table is recognised, any other database error is not hidden), so a module never fails because Master Setup is not there.
 */
final class ProbationNoticePolicy
{
    public const AREA = 'people.probation_notice';

    /** The owner's decision of 22 Dec 2026: no probation length until an organisation writes its own, and 30 days of notice. */
    public const DEFAULT_NOTICE_DAYS = 30;

    public const MAX_PROBATION_MONTHS = 24;

    public const MAX_NOTICE_DAYS = 365;

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /** @return array{probation_months: ?int, notice_days: int, source: string} what applies when nothing has been saved */
    public static function defaults(): array
    {
        return ['probation_months' => null, 'notice_days' => self::DEFAULT_NOTICE_DAYS, 'source' => self::SOURCE_DEFAULT];
    }

    /**
     * The probation length and the notice period that apply to a person on a day.
     *
     * `$userId` null (no person yet, e.g. a candidate whose journey has no employee record) asks for the ORGANISATION's version. A person who is not in this organisation is treated the
     * same way: another organisation's policy is never read, and nothing is refused here (the callers that must say "not found" check the person themselves).
     * `source` is the level that supplied the numbers: `employee`, `department`, `grade`, `category`, `organisation`, or `default` when no version applies. A person's grade is read by the Resolver
     * (the `level` of their `org_designation` row, as a code of the organisation's grade list) and only when the organisation has a rule for a grade: nothing here asks for it.
     *
     * The numbers are re-checked on the way out: a stored payload that was hand-edited into something impossible falls back to the default for that number, so a bad row can never
     * stop an onboarding journey or an exit case from being made.
     *
     * @return array{probation_months: ?int, notice_days: int, source: string}
     */
    public function forPerson(int $tenant, ?int $userId, string $onDate): array
    {
        self::day($onDate);
        if ($tenant <= 0) {
            return self::defaults();
        }

        try {
            return $this->lookup($tenant, $userId, $onDate);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (self::isMissingTable($e)) {
                return self::defaults();
            }

            throw $e;
        }
    }

    /** @return array{probation_months: ?int, notice_days: int, source: string} */
    private function lookup(int $tenant, ?int $userId, string $onDate): array
    {
        $resolver = $this->resolver ?? app(Resolver::class);

        if ($userId !== null && $userId > 0) {
            $resolution = $resolver->resolve($tenant, self::AREA, $userId, $onDate);
            if ($resolution->problem === null) {
                return $resolution->hasPolicy() ? self::from($resolution->version->payload ?? [], $resolution->source) : self::defaults();
            }
            // not a person of this organisation: fall through to the organisation's own version
        }

        $version = $resolver->organisationDefault($tenant, self::AREA, $onDate);

        return $version === null ? self::defaults() : self::from($version->payload ?? [], Scope::ORGANISATION);
    }

    /**
     * The last day of a probation that starts on `$joiningDate` and lasts `$months`: the day before the same date `$months` later. 1 Jan + 6 months is 30 Jun, 15 Jan + 6 months is 14 Jul.
     *
     * Where that date does not exist (a short month) the probation ends on the LAST day of that month, so it is never shorter than the months it names: 31 Aug + 6 months is 28 Feb
     * (29 Feb in a leap year), 31 Jan + 1 month is 28 Feb, 29 Feb + 12 months is 28 Feb. No length (null, or less than 1) means no end date.
     */
    public static function probationEnd(string $joiningDate, ?int $months): ?string
    {
        $joining = self::day($joiningDate);
        if ($months === null || $months < 1) {
            return null;
        }

        $target = $joining->addMonthsNoOverflow($months);   // the same day of the month, or the last day when the month is too short
        if ($joining->day === 1) {
            return $target->subDay()->toDateString();   // the last day of the month before
        }

        return $target->setDate($target->year, $target->month, min($joining->day - 1, $target->daysInMonth))->toDateString();
    }

    /** The last working day of someone who gives notice on `$noticeDate`: that day plus the days of notice. 1 Mar + 30 days is 31 Mar; 0 days is the same day. */
    public static function lastWorkingDay(string $noticeDate, int $days): string
    {
        if ($days < 0) {
            throw new InvalidArgumentException('The days of notice cannot be below zero.');
        }

        return self::day($noticeDate)->addDays($days)->toDateString();
    }

    // ── small helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $payload
     * @return array{probation_months: ?int, notice_days: int, source: string}
     */
    private static function from(array $payload, string $source): array
    {
        return [
            'probation_months' => self::whole($payload['probation_months'] ?? null, 1, self::MAX_PROBATION_MONTHS),
            'notice_days' => self::whole($payload['notice_days'] ?? null, 0, self::MAX_NOTICE_DAYS) ?? self::DEFAULT_NOTICE_DAYS,
            'source' => $source,
        ];
    }

    private static function whole(mixed $v, int $min, int $max): ?int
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

    /** A real calendar day written `Y-m-d`, or an exception: a caller that hands over anything else has a bug. */
    private static function day(string $date): CarbonImmutable
    {
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC') : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('"' . $date . '" is not a date written as year-month-day.');
        }

        return $parsed;
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
