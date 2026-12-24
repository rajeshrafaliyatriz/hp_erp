<?php

namespace App\Services\Documents;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Exception;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Keeping time of documents (`documents.retention`): how many days a document of the library is kept before it is MARKED for a person to look at.
 *
 * The owner's answer of 24 Dec 2026 (`02-DECISIONS-GUJARATI.md` D23): the organisation writes the days, nothing is deleted and nobody is told. The mark is only a note on the screen. The
 * safe-side details this class holds to (all of them reversible, all of them put to the owner again in the report):
 *   1. ONE number for the whole organisation, every kind of document. No number saved (or a saved version with the box empty) = no keeping time = every answer is today's, byte for byte:
 *      no key on any row, no extra work beyond the one small question "is anything saved?".
 *   2. Counted from the day the document was ADDED to the library (`document_library.created_at`, shown on the organisation's own calendar through `TenantClock`), never from
 *      `document_date` and never from a new version of the file.
 *   3. Only a document a person put in the library themselves (`source_system` empty) can be marked. A row another feature indexed (onboarding, learning certificates, task documents,
 *      offboarding, competency ...) lives in its own feature and is never marked, and a document in the trash is on its way out already.
 *   4. Nothing is deleted, sent or told: `documents:purge-trash` and its 30 days are another thing and are not read or changed here.
 *
 * The day arithmetic is PURE (`dueOn`, `isOver`, `addedDay`, `overBefore`: dates in, dates out, no clock and no database) so a screen's example and a list's mark can never disagree. The
 * answer for an organisation (`keepDaysFor`) goes through the Resolver at the organisation level; a host without the policy table gives "no keeping time" (a missing table is recognised,
 * any other database error is not hidden), so a document list is never refused because Master Setup is not there.
 *
 * ONE QUESTION PER ORGANISATION PER OBJECT. A list of 200 rows asks `keepDaysFor` 200 times and the policy once; an organisation that never saved a number costs ONE small query
 * (`PolicyStore::latest`) and no timezone lookup at all. Every endpoint takes one object (`app(DocumentRetention::class)`) for the whole answer. `forget` empties the memo.
 *
 * The mark's two words on a row: `retention_due_on` is the LAST day of the keeping time (the day added plus the days, `Y-m-d`), and `retention_over` is true only AFTER that day: on the
 * due day itself the document is not yet over.
 */
final class DocumentRetention
{
    public const AREA = 'documents.retention';

    /** The fewest days a keeping time may be: a month. */
    public const MIN_DAYS = 30;

    /** The most days a keeping time may be: a hundred years. */
    public const MAX_DAYS = 36500;

    /** The key a row carries: the last day of its keeping time, or null when the row gets no mark. */
    public const KEY_DUE_ON = 'retention_due_on';

    /** The key a row carries: true when the keeping time is over, false when it is not or the row gets no mark. */
    public const KEY_OVER = 'retention_over';

    /** The one value of the search's `retention` filter: only documents whose keeping time is over. Any other value is ignored. */
    public const FILTER_OVER = 'over';

    /** @var array<int, bool> whether an organisation has saved ANY version, by organisation */
    private array $saved = [];

    /** @var array<int, int|null> the answers already given, by organisation */
    private array $memo = [];

    /** @var array<int, string> the organisation's own timezone, by organisation */
    private array $zones = [];

    /** @var array<int, string> today on the organisation's own calendar, by organisation */
    private array $days = [];

    public function __construct(private readonly ?Resolver $resolver = null, private readonly ?PolicyStore $store = null)
    {
    }

    // ── the pure core: no clock, no database ───────────────────────────────────────────────────────────────────────────────────────

    /**
     * A keeping time as typed or stored: a whole number of days from 30 to 36500 (typed-in text is read, " 365 "), or null. A bool, an empty box, a word and a number with a fraction
     * are null.
     */
    public static function days(mixed $v): ?int
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v) || (float) $v != (int) (float) $v) {
            return null;
        }
        $n = (int) (float) $v;

        return $n >= self::MIN_DAYS && $n <= self::MAX_DAYS ? $n : null;
    }

    /**
     * The last day of a keeping time: the day a document was added plus its days, as `Y-m-d`. `$addedAt` is a day (`2027-01-01`) or a stored date and time (`2027-01-01 20:30:00`): only
     * its first ten characters are read, so convert a stored time to the organisation's calendar with `addedDay` FIRST. A day is a whole calendar day (no hours, so a leap day, a month end
     * and a change of clocks need no care).
     *
     * @throws InvalidArgumentException when `$addedAt` does not start with a real day or `$days` is negative
     */
    public static function dueOn(string $addedAt, int $days): string
    {
        if ($days < 0) {
            throw new InvalidArgumentException('A keeping time cannot be a negative number of days.');
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', self::dayOf($addedAt), 'UTC')->addDays($days)->toDateString();
    }

    /**
     * Whether a keeping time is over on `$today`: true only AFTER the due day (the day before and the due day itself are not over, the day after is).
     *
     * @throws InvalidArgumentException when a day is not a real day
     */
    public static function isOver(string $addedAt, int $days, string $today): bool
    {
        return self::dayOf($today) > self::dueOn($addedAt, $days);
    }

    /**
     * The day a document was added, on the organisation's own calendar: a stored date and time (the application stores its times in `$storedIn`, UTC) read on `$timezone`. A document
     * added at 22:30 on 31 December in London is on 1 January in Kolkata.
     *
     * @throws InvalidArgumentException when `$createdAt` is not a date and time
     */
    public static function addedDay(string $createdAt, string $timezone, string $storedIn = 'UTC'): string
    {
        return CarbonImmutable::parse($createdAt, $storedIn)->setTimezone($timezone)->toDateString();
    }

    /**
     * The stored date and time BEFORE which a document was added if its keeping time is over on `$today` (the organisation's own day): the first moment of the day `$days` before today on
     * `$timezone`, written in the way the application stores its times (`$storedIn`, UTC). `created_at < overBefore(...)` is exactly `isOver(addedDay(created_at), ...)`, so a list can
     * be filtered in the database and still agree with every mark.
     *
     * @throws InvalidArgumentException when `$today` is not a real day or `$days` is negative
     */
    public static function overBefore(string $today, int $days, string $timezone, string $storedIn = 'UTC'): string
    {
        if ($days < 0) {
            throw new InvalidArgumentException('A keeping time cannot be a negative number of days.');
        }
        $lastKept = CarbonImmutable::createFromFormat('!Y-m-d', self::dayOf($today), 'UTC')->subDays($days)->toDateString();

        return CarbonImmutable::createFromFormat('!Y-m-d', $lastKept, $timezone)->setTimezone($storedIn)->format('Y-m-d H:i:s');
    }

    // ── what an organisation says ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * How many days this organisation keeps a document before it is marked, or null for no keeping time (nothing saved, a saved version with the box empty, or a stored number that is
     * not a keeping time a person could have saved: a hand-edited row never marks anything).
     */
    public function keepDaysFor(int $tenant): ?int
    {
        if ($tenant <= 0) {
            return null;
        }
        if (array_key_exists($tenant, $this->memo)) {
            return $this->memo[$tenant];
        }
        // most organisations never open this screen: one small question, no clock, no timezone
        if (! $this->hasSaved($tenant)) {
            return $this->memo[$tenant] = null;
        }

        try {
            $version = ($this->resolver ?? app(Resolver::class))->organisationDefault($tenant, self::AREA, $this->today($tenant));
            $answer = $version === null ? null : self::days(($version->payload ?? [])['keep_days'] ?? null);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $answer = null;
        }

        return $this->memo[$tenant] = $answer;
    }

    // ── a row of the library ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The two words of one row: `retention_due_on` (the last day of its keeping time, `Y-m-d`) and `retention_over` (true after that day), or null when this organisation has no keeping
     * time (then NO key is added to any row: the answer is today's).
     *
     * A row gets no mark (`retention_due_on` null, `retention_over` false) when it came from another feature (`source_system` filled in), when it does not say where it came from (no
     * `source_system` at all: not known, so not marked), when it is in the trash (`deleted_at`), or when it has no usable day of being added.
     *
     * @param  object|array<string, mixed>  $row  a row of `document_library`, as a query gives it or as an endpoint has already turned it into an array
     * @return array{retention_due_on: ?string, retention_over: bool}|null
     */
    public function marksFor(int $tenant, object|array $row): ?array
    {
        $days = $this->keepDaysFor($tenant);
        if ($days === null) {
            return null;
        }

        $none = [self::KEY_DUE_ON => null, self::KEY_OVER => false];

        if (! self::has($row, 'source_system')) {
            return $none;
        }
        $source = self::get($row, 'source_system');
        if ($source !== null && $source !== '') {
            return $none;
        }
        if (self::get($row, 'deleted_at') !== null) {
            return $none;
        }

        $createdAt = self::get($row, 'created_at');
        if ($createdAt instanceof DateTimeInterface) {
            $createdAt = CarbonImmutable::instance($createdAt)->setTimezone($this->storedIn())->format('Y-m-d H:i:s');
        }
        if (! is_string($createdAt) || trim($createdAt) === '') {
            return $none;
        }

        try {
            $due = self::dueOn(self::addedDay($createdAt, $this->zone($tenant), $this->storedIn()), $days);
        } catch (Exception) {
            return $none;
        }

        return [self::KEY_DUE_ON => $due, self::KEY_OVER => $this->today($tenant) > $due];
    }

    /**
     * The row with its two words added (a copy: the row given is not changed), or the row itself, untouched, when this organisation has no keeping time. An object stays an object and
     * an array stays an array.
     *
     * @param  object|array<string, mixed>  $row
     * @return object|array<string, mixed>
     */
    public function marked(int $tenant, object|array $row): object|array
    {
        $marks = $this->marksFor($tenant, $row);
        if ($marks === null) {
            return $row;
        }
        if (is_array($row)) {
            return array_merge($row, $marks);
        }

        $copy = clone $row;
        foreach ($marks as $key => $value) {
            $copy->{$key} = $value;
        }

        return $copy;
    }

    /**
     * For the search's `retention=over`: the stored date and time before which a document was added if its keeping time is over today, or null when this organisation has no keeping
     * time (nothing is marked, so nothing is "over"). A filter `created_at < ` this, with the document put in the library by a person (`source_system` empty), is exactly the rows whose
     * `retention_over` is true.
     */
    public function overBeforeFor(int $tenant): ?string
    {
        $days = $this->keepDaysFor($tenant);

        return $days === null ? null : self::overBefore($this->today($tenant), $days, $this->zone($tenant), $this->storedIn());
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->saved = [];
        $this->memo = [];
        $this->zones = [];
        $this->days = [];
    }

    // ── inside ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Whether the organisation has saved ANY version of this area, in one small question that needs no clock. A host that has not made the policy table yet has nothing saved.
     */
    private function hasSaved(int $tenant): bool
    {
        if (array_key_exists($tenant, $this->saved)) {
            return $this->saved[$tenant];
        }

        try {
            $latest = ($this->store ?? app(PolicyStore::class))->latest($tenant, self::AREA, Scope::ORGANISATION, '');
        } catch (QueryException $e) {
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $latest = null;
        }

        return $this->saved[$tenant] = $latest !== null;
    }

    /** The organisation's own timezone, asked once. */
    private function zone(int $tenant): string
    {
        return $this->zones[$tenant] ??= TenantClock::timezone($tenant);
    }

    /** Today on the organisation's own calendar, asked once (the same day `TenantClock::today` gives). */
    private function today(int $tenant): string
    {
        return $this->days[$tenant] ??= CarbonImmutable::now($this->zone($tenant))->toDateString();
    }

    /** The timezone the application stores its times in. */
    private function storedIn(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    /** @throws InvalidArgumentException when it does not start with a real day written year-month-day */
    private static function dayOf(string $value): string
    {
        $day = substr(trim($value), 0, 10);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('"' . $value . '" is not a date written as year-month-day.');
        }

        return $day;
    }

    /** @param object|array<string, mixed> $row */
    private static function has(object|array $row, string $key): bool
    {
        return is_array($row) ? array_key_exists($key, $row) : property_exists($row, $key);
    }

    /** @param object|array<string, mixed> $row */
    private static function get(object|array $row, string $key): mixed
    {
        return is_array($row) ? ($row[$key] ?? null) : ($row->{$key} ?? null);
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
