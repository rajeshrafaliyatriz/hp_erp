<?php

namespace App\Services\Crm;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Quote and invoice terms (`crm.sales_terms`): how many days a quote stays valid, and how many days after its date an invoice is due.
 *
 * The owner's answer of 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D28): the organisation writes the two numbers itself, a quote that is past its date becomes Expired by itself, and until an
 * organisation saves a version NOTHING changes (no validity date, no automatic Expired, a due date is only what a person types or what an automation recipe says). Two numbers, each asked HERE
 * so that the screen's preview and the places that make a document can never disagree:
 *   - `quote_valid_days`  a whole number from 1 to 3650, or none. A quote made without a valid-till date of its own gets `valid_till = the day it was made + this many days`, and the quote sweep
 *                         (`QuoteSweep`) moves an open quote whose date has passed to Expired, for an organisation that has saved a number;
 *   - `payment_days`      a whole number from 0 to 365, or none (0 is "due on the invoice date"). An invoice made without a due date of its own gets `due_date = its invoice date + this many days`.
 *
 * FILL, NEVER OVERWRITE. A date a person typed always wins: `fillValidTill` and `fillDueDate` give back what was typed when it is anything but empty (an empty box, only spaces and no value at all
 * count as nothing typed), and give back exactly what they were given when the organisation has saved no number, so a site that asks them behaves byte for byte as it did before this area existed.
 *
 * EVERY "TODAY" IS THE ORGANISATION'S: a quote counts as made on the day it is on the organisation's own clock (`TenantClock`, not the server's, which is UTC), and an invoice on the date it
 * carries, else that same day (the one rule `DocumentNumbers::dayOf` already gives the document number). The two pure functions `validTill` and `dueDate` are the whole arithmetic: whole calendar
 * days added to a date, month ends and the 29th of February included.
 *
 * A host that has not made the policy table yet gives the DEFAULTS (both numbers none), as `OutreachLimits` and `DocumentNumbers` do: a missing table is recognised, any other database error is not
 * hidden, so a quote or an invoice is never refused because Master Setup is not there. Not per department: the organisation has one set of terms.
 *
 * ONE LOOKUP PER ORGANISATION PER DAY ASKED, per object: the answer is kept for the life of this object (`app()` gives a new one each time, so nothing is ever stale across requests; an import loop
 * and the quote sweep hold one object for all their rows). `forget` empties it (a test that saves a new version and asks again).
 */
final class SalesTerms
{
    public const AREA = 'crm.sales_terms';

    /** The fewest and the most days a quote may stay valid (none is an empty box, not a number). */
    public const MIN_QUOTE_DAYS = 1;

    public const MAX_QUOTE_DAYS = 3650;

    /** The fewest and the most days after its date an invoice may be due (0 is the invoice's own date). */
    public const MIN_PAYMENT_DAYS = 0;

    public const MAX_PAYMENT_DAYS = 365;

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** @var array<string, array{quote_valid_days: ?int, payment_days: ?int, source: string}> the answers already given, by organisation and day */
    private array $memo = [];

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /** @return array{quote_valid_days: ?int, payment_days: ?int, source: string} what applies when nothing has been saved: nothing set, which is what the code did before this area existed */
    public static function defaults(): array
    {
        return ['quote_valid_days' => null, 'payment_days' => null, 'source' => self::SOURCE_DEFAULT];
    }

    // ── the small checkers (pure) ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** A box that was left empty: nothing, or only spaces. An empty box is a choice here (no validity date, no due date), not a mistake. */
    public static function blank(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }

    /** A whole number from `$min` to `$max` (typed-in text is read, " 15 "), or null. A bool, an empty box, a word and a number with a fraction are null. */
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

    /** The days a quote stays valid: a whole number from 1 to 3650, or null. */
    public static function quoteDays(mixed $v): ?int
    {
        return self::whole($v, self::MIN_QUOTE_DAYS, self::MAX_QUOTE_DAYS);
    }

    /** The days after its date an invoice is due: a whole number from 0 to 365, or null. */
    public static function paymentDays(mixed $v): ?int
    {
        return self::whole($v, self::MIN_PAYMENT_DAYS, self::MAX_PAYMENT_DAYS);
    }

    // ── the arithmetic (pure) ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The last day a quote made on `$madeOn` is valid: that day plus `$days` whole days, as `Y-m-d` (a quote made on 1 Jan for 15 days is valid till 16 Jan). The calendar day `$madeOn` shows
     * is what counts, whatever its time or zone. No number, or one outside 1 to 3650, is no date: null.
     */
    public static function validTill(CarbonInterface $madeOn, ?int $days): ?string
    {
        return $days === null || $days < self::MIN_QUOTE_DAYS || $days > self::MAX_QUOTE_DAYS ? null : self::plus($madeOn, $days);
    }

    /**
     * The day an invoice dated `$invoiceDate` is due: that date plus `$days` whole days, as `Y-m-d` (0 days is the invoice's own date; an invoice dated 31 Jan with 30 days is due on 2 Mar, in a
     * year that is not a leap year). No number, or one outside 0 to 365, is no date: null.
     */
    public static function dueDate(CarbonInterface $invoiceDate, ?int $days): ?string
    {
        return $days === null || $days < self::MIN_PAYMENT_DAYS || $days > self::MAX_PAYMENT_DAYS ? null : self::plus($invoiceDate, $days);
    }

    /** `Y-m-d` of the calendar day `$day` shows, plus whole days. Taken as a plain date, so a zone or a clock change cannot move it. */
    private static function plus(CarbonInterface $day, int $days): string
    {
        return CarbonImmutable::create($day->year, $day->month, $day->day, 0, 0, 0, 'UTC')->addDays($days)->toDateString();
    }

    // ── the organisation's terms ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The terms that apply to an organisation on a day (today, in the organisation's own timezone, unless a day is given).
     *
     * The numbers are re-checked on the way out: a stored version that was hand-edited into something impossible (0 days of validity, 4000, text) is not a number anybody chose, so THAT number
     * is none, and the other one, which is its own setting, still applies. A bad row can never refuse a quote or an invoice.
     *
     * @return array{quote_valid_days: ?int, payment_days: ?int, source: string}  `source` is `organisation`, or `default` when no version applies
     */
    public function for(int $tenant, ?string $onDate = null): array
    {
        if ($onDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate) !== 1) {
            throw new InvalidArgumentException('"' . $onDate . '" is not a date written as year-month-day.');
        }
        if ($tenant <= 0) {
            return self::defaults();
        }

        $day = $onDate ?? TenantClock::today($tenant);
        $key = $tenant . '|' . $day;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        try {
            $resolver = $this->resolver ?? app(Resolver::class);
            $version = $resolver->organisationDefault($tenant, self::AREA, $day);
            $answer = $version === null ? self::defaults() : self::fromPayload($version->payload ?? []);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $answer = self::defaults();
        }

        return $this->memo[$key] = $answer;
    }

    /**
     * The two numbers of a clean (or stored) payload, each checked once more: a number that is not one anybody could have saved is none. The area uses it for its sentences and its preview, the
     * lookup to decide what stored text can be trusted.
     *
     * @param  array<string, mixed>  $payload
     * @return array{quote_valid_days: ?int, payment_days: ?int, source: string}
     */
    public static function fromPayload(array $payload): array
    {
        return [
            'quote_valid_days' => self::quoteDays($payload['quote_valid_days'] ?? null),
            'payment_days' => self::paymentDays($payload['payment_days'] ?? null),
            'source' => Scope::ORGANISATION,
        ];
    }

    /** Whether this organisation has saved a number of days for its quotes, which is what makes `QuoteSweep` mark its quotes Expired. Nothing saved: no. */
    public function expiresQuotes(int $tenant): bool
    {
        return $this->for($tenant)['quote_valid_days'] !== null;
    }

    /**
     * The valid-till date of a quote made on `$madeOn` (a `CarbonInterface`, or a `Y-m-d` text; anything else is today on the organisation's own clock), under the organisation's number of days.
     * Null when the organisation has saved no number: such a quote has no validity date.
     */
    public function quoteValidTill(int $tenant, mixed $madeOn = null): ?string
    {
        $days = $this->for($tenant)['quote_valid_days'];

        return $days === null ? null : self::validTill(DocumentNumbers::dayOf($madeOn, $tenant), $days);
    }

    /**
     * The due date of an invoice dated `$invoiceDate` (a `CarbonInterface`, or a `Y-m-d` text; no date, or a text that is not one, is today on the organisation's own clock, the day
     * `DocumentNumbers::dayOf` gives the invoice's number), under the organisation's number of days. Null when the organisation has saved no number: such an invoice has no due date.
     */
    public function invoiceDueDate(int $tenant, mixed $invoiceDate): ?string
    {
        $days = $this->for($tenant)['payment_days'];

        return $days === null ? null : self::dueDate(DocumentNumbers::dayOf($invoiceDate, $tenant), $days);
    }

    /**
     * What a quote is saved with as its valid-till date: what a person typed when that is anything but empty (it always wins), else the organisation's date for a quote made on `$madeOn`, else
     * (nothing saved) exactly what the site was given, so the old behaviour is untouched.
     */
    public function fillValidTill(int $tenant, mixed $typed, mixed $madeOn = null): mixed
    {
        return self::blank($typed) ? ($this->quoteValidTill($tenant, $madeOn) ?? $typed) : $typed;
    }

    /** What an invoice is saved with as its due date: what a person typed when that is anything but empty, else the organisation's date for an invoice dated `$invoiceDate`, else what the site was given. */
    public function fillDueDate(int $tenant, mixed $typed, mixed $invoiceDate): mixed
    {
        return self::blank($typed) ? ($this->invoiceDueDate($tenant, $invoiceDate) ?? $typed) : $typed;
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->memo = [];
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
