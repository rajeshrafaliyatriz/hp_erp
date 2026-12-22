<?php

namespace App\Services\Competency;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Support\Competency\CertificationCompliance;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Credential reminders (`capability.credential_reminders`): how many days before a credential lapses it reads as "Expiring Soon", and on which days
 * people are reminded.
 *
 * The owner's answer of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D22): the reminder days stay 90, 60 and 30 (his decision DEC7 of 5 Dec 2026) and an organisation may change them; the
 * "Expiring Soon" window stays 90 days and becomes the same organisation's number. Two numbers, each asked HERE so the screen's preview and the modules can never disagree:
 *   - `expiring_days`  the window the compliance ladder (`CertificationCompliance::state`), the credential register's filters and tiles, the dashboards and the learning certificate
 *     list call "expiring soon" (`CertificationCompliance::expiringDays` is the one door every screen goes through);
 *   - `reminder_days`  the days on which `certifications:scan-expiry` tells the holder (`reminderFor` is the function it uses, so the preview names the same window the sweep will).
 * A requirement's own `renewal_reminder_days` still beats the reminder days, and an explicit `--windows` on the command still beats everything: those are not here.
 *
 * Until an organisation saves a version the answer is the DEFAULTS, which are exactly what the code did before this area existed: 90 days and 90 / 60 / 30. A host that has not made the
 * policy table yet gives the same answer (a missing table is recognised, any other database error is not hidden), so a credential is never refused because Master Setup is not there.
 * Not per department: the organisation has one set of windows.
 *
 * ONE LOOKUP PER ORGANISATION PER REQUEST. A register page worded a row at a time would otherwise ask 200 times; the answer is kept for the life of this object, which the container
 * makes one per request (`MasterSetupServiceProvider`, scoped). `forget` empties it (a test that saves a new version and asks again).
 */
final class CredentialWindows
{
    public const AREA = 'capability.credential_reminders';

    /** "Expiring Soon" starts this many days before a credential lapses until an organisation says otherwise (QF14, owner decision of 5 Dec 2026). */
    public const DEFAULT_EXPIRING_DAYS = CertificationCompliance::EXPIRING_WINDOW_DAYS;

    /** The days on which a holder is reminded until an organisation says otherwise (PL4b, owner decision DEC7 of 5 Dec 2026): what `certifications:scan-expiry --windows` defaults to. */
    public const DEFAULT_REMINDER_DAYS = [90, 60, 30];

    /** The shortest "expiring soon" window: a week is the least anyone could act in. */
    public const MIN_EXPIRING_DAYS = 7;

    /** The longest window or reminder: a year. */
    public const MAX_DAYS = 365;

    /** The most reminders a credential gets. */
    public const MAX_REMINDERS = 4;

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** @var array<int, array{expiring_days: int, reminder_days: list<int>, source: string}> the answers already given, by organisation */
    private array $memo = [];

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /** @return array{expiring_days: int, reminder_days: list<int>, source: string} what applies when nothing has been saved */
    public static function defaults(): array
    {
        return ['expiring_days' => self::DEFAULT_EXPIRING_DAYS, 'reminder_days' => self::DEFAULT_REMINDER_DAYS, 'source' => self::SOURCE_DEFAULT];
    }

    /**
     * The reminder a credential is in: the TIGHTEST day it has already crossed, or null when it has crossed none. 45 days left on 90 / 60 / 30 is the 60-day reminder (never also a
     * back-dated 90); exactly 60 days left is the 60-day reminder, 61 is still the 90-day one; 100 days left has crossed none. A credential that has already lapsed (a negative number
     * of days) has crossed them all, so it is the tightest one (the sweep never asks about those: it reads credentials that have not lapsed). The list need not be sorted.
     *
     * @param  array<int, int|string>  $reminderDays
     */
    public static function reminderFor(int $daysLeft, array $reminderDays): ?int
    {
        $crossed = array_filter($reminderDays, static fn ($day): bool => $daysLeft <= (int) $day);

        return $crossed === [] ? null : (int) min($crossed);
    }

    /**
     * A whole number of days from `$min` to `$max` (typed-in text is read, " 45 "), or null. A bool, an empty box, a word and a number with a fraction are null.
     */
    public static function days(mixed $v, int $min = 1, int $max = self::MAX_DAYS): ?int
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

    /** The "expiring soon" window: a whole number of days from 7 to 365, or null. */
    public static function expiring(mixed $v): ?int
    {
        return self::days($v, self::MIN_EXPIRING_DAYS, self::MAX_DAYS);
    }

    /**
     * The reminder days as stored (or typed): one to four whole numbers from 1 to 365 that go strictly down (no day twice), as a list, or null when they are not that. The area uses it
     * to say whether what it was given can be saved; `for` to decide whether what was stored can be trusted.
     *
     * @return list<int>|null
     */
    public static function reminders(mixed $v): ?array
    {
        if (! is_array($v) || ! array_is_list($v) || $v === [] || count($v) > self::MAX_REMINDERS) {
            return null;
        }

        $clean = [];
        foreach ($v as $day) {
            $n = self::days($day);
            if ($n === null || ($clean !== [] && $n >= end($clean))) {
                return null;
            }
            $clean[] = $n;
        }

        return $clean;
    }

    /**
     * The first reminder cannot come before the credential reads as expiring soon: nobody is reminded about a credential that still reads as fine.
     *
     * @param  array<int, int>  $reminderDays  from the furthest to the nearest
     */
    public static function fits(int $expiringDays, array $reminderDays): bool
    {
        return $reminderDays !== [] && (int) $reminderDays[0] <= $expiringDays;
    }

    /**
     * The windows that apply to an organisation on a day (today, in the organisation's own timezone, unless a day is given).
     *
     * The numbers are re-checked on the way out: a stored version that was hand-edited into something impossible (a window of 3 days, reminders that do not go down, a first reminder
     * before the window) is not a policy anybody chose, so the DEFAULTS apply to both numbers (they are one pair: 45 days with reminders from 90 would never remind anyone), and a bad row
     * can never stop a credential from being read or the sweep from running.
     *
     * @return array{expiring_days: int, reminder_days: list<int>, source: string}  `source` is `organisation`, or `default` when no version applies
     */
    public function for(int $tenant, ?string $onDate = null): array
    {
        if ($onDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate) !== 1) {
            throw new InvalidArgumentException('"' . $onDate . '" is not a date written as year-month-day.');
        }
        if ($tenant <= 0) {
            return self::defaults();
        }
        if ($onDate === null && isset($this->memo[$tenant])) {
            return $this->memo[$tenant];
        }

        try {
            $resolver = $this->resolver ?? app(Resolver::class);
            $version = $resolver->organisationDefault($tenant, self::AREA, $onDate ?? TenantClock::today($tenant));
            $answer = $version === null ? self::defaults() : self::from($version->payload ?? []);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $answer = self::defaults();
        }

        if ($onDate === null) {
            $this->memo[$tenant] = $answer;
        }

        return $answer;
    }

    /** How many days before it lapses a credential of this organisation reads as "Expiring Soon". */
    public function expiringDays(int $tenant): int
    {
        return $this->for($tenant)['expiring_days'];
    }

    /** @return list<int> the days on which this organisation's holders are reminded, from the furthest to the nearest */
    public function reminderDays(int $tenant): array
    {
        return $this->for($tenant)['reminder_days'];
    }

    /**
     * The days before it lapses that a LEARNING certificate reads as expiring: the organisation's own number when it saved one, else the installation's setting
     * (`lms.certificate_warning_days`, an operations override that defaults to 90), exactly as it was before this area existed.
     */
    public function warningDays(int $tenant): int
    {
        $own = $this->for($tenant);

        return $own['source'] === Scope::ORGANISATION
            ? $own['expiring_days']
            : (int) config('lms.certificate_warning_days', env('LMS_CERT_EXPIRY_WARNING_DAYS', CertificationCompliance::EXPIRING_WINDOW_DAYS));
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->memo = [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{expiring_days: int, reminder_days: list<int>, source: string}
     */
    private static function from(array $payload): array
    {
        $expiring = self::expiring($payload['expiring_days'] ?? null);
        $reminders = self::reminders($payload['reminder_days'] ?? null);

        if ($expiring === null || $reminders === null || ! self::fits($expiring, $reminders)) {
            return self::defaults();
        }

        return ['expiring_days' => $expiring, 'reminder_days' => $reminders, 'source' => Scope::ORGANISATION];
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
