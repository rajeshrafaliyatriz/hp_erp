<?php

namespace App\Services\Crm;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Domain\Numbering\NumberSequence;
use App\Services\Leave\Policy\LeaveCycle;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * THE READER of Master Setup > Document numbers (`crm.document_numbers`): how invoices, quotes and sales orders are numbered.
 *
 * The owner's answers of 22 and 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D20 and D25): each organisation may have its OWN unbroken series per financial year, for example `INV/2026-27/00042`, with a
 * prefix it chooses, and the three "unique" indexes become "organisation + number" (migration `2027_01_25_100000_make_crm_document_numbers_unique_per_organisation`). Slice 1 covers invoices, quotes
 * and sales orders; opportunity, campaign, organisation, contact, ticket, asset and FAQ numbers keep their random codes.
 *
 * Until an organisation saves a version, EVERY type keeps the random `INV-` / `QT-` / `SO-` and eight capitals it always had: `claim` then does nothing but call the closure the creation site hands it,
 * which is the old expression untouched. The numbered series is something an organisation turns on per type (`mode`: `random` | `series`). A series is `PREFIX{sep}2026-27{sep}00042` (with the year; the
 * financial year the document's DATE falls in, from the month the organisation's year starts in) or `PREFIX{sep}00042` (without it, the counter never starts again).
 *
 * THE FINANCIAL YEAR is asked of `LeaveCycle::startMonthFor`, the one reader the platform has for "the month the organisation's year starts in" (April, unless the organisation's leave engine is on and its
 * leave policy says another month). It is the leave year, which the platform defines as the organisation's financial year; `org.financial_year_start_month` in Organisation settings is read by nothing, and
 * this class does not read it a second way. With start month 4, 14 Feb 2027 is `2026-27` and 1 Apr 2027 is `2027-28`; with start month 1 the label is the calendar year, `2027`.
 *
 * THE COUNTER is `NumberSequence` (key `doc:<type>:<organisation>[:<year the financial year starts in>]`, so a new financial year starts again at 1 and an organisation never touches another's row). The first
 * claim of a key is seeded from the highest sequence number already used in that EXACT series in the organisation's own rows (the same prefix, separator and year; soft-deleted rows count, their numbers are
 * still taken; never below 1), and a claim is checked against the table, so a number somebody made without asking the counter (a script, a hand edit, an older server during a rollout) is stepped over
 * instead of failing the insert. A host that has not made the counter's table gives the random code, as `LeadNumber` falls back on that host.
 *
 * UNBROKEN. `claim` must run INSIDE the transaction that inserts the document: the counter's row stays locked until that transaction ends, so a second request waits instead of racing, a save that fails
 * gives its number back (the next claim is the same number), and a number that was saved is never handed out again. Every creation site wraps the claim and the insert in one `DB::transaction`
 * (`SalesDocuments` and `QuoteBuilder` already were). Called on its own, a failed save would leave a gap, never a duplicate.
 *
 * ORGANISATION BY ORGANISATION. Every lookup of a document by its number here (`taken`, `highest`) is scoped to the organisation: a number is no longer unique across organisations. While the old
 * single-column unique index is still on a table (the migration has not run on this host) two organisations could not both hold `INV/2026-27/00001`, so a series is not honoured: `perOrganisationIndexes`
 * says so, the area refuses to save a series, and `claim` gives the random code instead of failing an insert.
 *
 * Until an organisation saves a version the answer is the DEFAULTS, exactly what the code did before this area existed. A host that has not made the policy table yet gives the same answer (a missing table
 * is recognised, any other database error is not hidden), so a document is never refused because Master Setup is not there.
 *
 * ONE LOOKUP PER ORGANISATION PER OBJECT: the answer is kept for the life of this object (`app()` gives a new one each time, so nothing is ever stale across requests or queued jobs; an import loop holds one
 * object for its rows). `forget` empties it (a test that saves a new version and asks again).
 */
final class DocumentNumbers
{
    public const AREA = 'crm.document_numbers';

    public const INVOICE = 'invoice';

    public const QUOTE = 'quote';

    public const ORDER = 'order';

    /**
     * The three kinds of document of this slice: the words to say them with, the table and column that hold the number, and the letters their random code and their series start with until an
     * organisation chooses others. Order is the order the screen shows them in.
     */
    public const TYPES = [
        self::INVOICE => ['label' => 'Invoices', 'noun' => 'invoice', 'table' => 'crm_invoices', 'column' => 'invoice_no', 'prefix' => 'INV'],
        self::QUOTE => ['label' => 'Quotes', 'noun' => 'quote', 'table' => 'crm_quotes', 'column' => 'quote_no', 'prefix' => 'QT'],
        self::ORDER => ['label' => 'Sales orders', 'noun' => 'sales order', 'table' => 'crm_sales_orders', 'column' => 'so_no', 'prefix' => 'SO'],
    ];

    public const MODE_RANDOM = 'random';

    public const MODE_SERIES = 'series';

    /** The two characters that may stand between the parts of a number. */
    public const SEPARATORS = ['/', '-'];

    public const DEFAULT_SEPARATOR = '/';

    /** The fewest and the most digits a sequence number is padded to (a number that outgrows them simply gets longer). */
    public const MIN_DIGITS = 3;

    public const MAX_DIGITS = 8;

    public const DEFAULT_DIGITS = 5;

    /** The most characters a prefix may have. */
    public const MAX_PREFIX = 12;

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** As `LeadNumber`: a claim is made again (after the counter is moved past what exists) this many times before giving up. */
    private const ATTEMPTS = 3;

    /** @var array<int, array<string, mixed>> the answers already given, by organisation */
    private array $memo = [];

    /** @var array<int, int> the month the financial year starts in, by organisation */
    private array $months = [];

    private ?bool $perOrganisation = null;

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /**
     * What applies when nothing has been saved: every type keeps its random code. The prefix, digits and year of a random type are only what a screen shows if the organisation later chooses a series.
     *
     * @return array{separator: string, invoice: array{mode: string, prefix: string, digits: int, with_year: bool}, quote: array{mode: string, prefix: string, digits: int, with_year: bool}, order: array{mode: string, prefix: string, digits: int, with_year: bool}, source: string}
     */
    public static function defaults(): array
    {
        $out = ['separator' => self::DEFAULT_SEPARATOR];
        foreach (self::TYPES as $type => $meta) {
            $out[$type] = self::randomOf($meta['prefix']);
        }
        $out['source'] = self::SOURCE_DEFAULT;

        return $out;
    }

    // ── the pure parts: words, numbers and years ───────────────────────────────────────────────────────────────────────────────────

    /**
     * The text every number of a series starts with, up to and including the last separator: `INV/2026-27/` with the year, `INV/` without it.
     */
    public static function head(string $prefix, string $separator, ?string $yearLabel = null): string
    {
        return $prefix . $separator . ($yearLabel === null ? '' : $yearLabel . $separator);
    }

    /**
     * One number: the head and the sequence number padded with zeros to `$digits` (a number that is wider than that is simply wider). `format('INV', '/', 5, 42, '2026-27')` is `INV/2026-27/00042`,
     * `format('INV', '-', 5, 42)` is `INV-00042`.
     */
    public static function format(string $prefix, string $separator, int $digits, int $sequence, ?string $yearLabel = null): string
    {
        return self::head($prefix, $separator, $yearLabel) . str_pad((string) $sequence, $digits, '0', STR_PAD_LEFT);
    }

    /**
     * The year a financial year starts in, for a date and the month the year starts in (1 to 12): the year of the date from that month on, the year before it in the months before. With start month 4,
     * 31 Mar 2027 is in the year that started in 2026 and 1 Apr 2027 in the one that starts in 2027.
     */
    public static function fiscalYearStart(CarbonInterface|string $date, int $startMonth): int
    {
        if ($startMonth < 1 || $startMonth > 12) {
            throw new InvalidArgumentException("The financial year start month must be 1 to 12, got {$startMonth}.");
        }
        $day = is_string($date) ? CarbonImmutable::parse($date) : $date;

        return $day->month >= $startMonth ? $day->year : $day->year - 1;
    }

    /**
     * The label of the financial year a date falls in: `2026-27` for a year that starts in April 2026 (or any month but January), and the calendar year, `2027`, when the year starts in January.
     * The 29th of February belongs to the year it falls in like any other day (29 Feb 2028 is `2027-28` with start month 4).
     */
    public static function fiscalYearLabel(CarbonInterface|string $date, int $startMonth): string
    {
        $start = self::fiscalYearStart($date, $startMonth);

        return $startMonth === 1 ? (string) $start : $start . '-' . substr((string) ($start + 1), -2);
    }

    /**
     * The key of the counter of one series: `doc:<type>:<organisation>` and, for a series with the year in it, `:<the year the financial year starts in>` (a new year is a new key, so it starts at 1).
     * The prefix is not in the key: an organisation that changes its prefix keeps counting.
     */
    public static function counterKey(string $type, int $tenant, ?int $fiscalYearStart = null): string
    {
        return 'doc:' . $type . ':' . $tenant . ($fiscalYearStart === null ? '' : ':' . $fiscalYearStart);
    }

    /**
     * A number as it may be printed into a file name or a download header: anything that is not a letter, a digit, a dot, an underscore or a dash becomes a dash (the `/` of `INV/2026-27/00042`
     * would otherwise be a folder). A random code like `INV-AB12CD34` comes out exactly as it went in. File names ONLY: the number itself is stored and shown as it is.
     */
    public static function fileSafe(string $number): string
    {
        return (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $number);
    }

    /**
     * The day a document counts as made on: the date it carries when that is a real `Y-m-d` (an invoice's own date, even a back-dated one), otherwise today on the ORGANISATION's own clock
     * (a quote and a sales order carry no date of their own; the server's clock is not the organisation's, see `TenantClock`).
     */
    public static function dayOf(mixed $date, int $tenant): CarbonImmutable
    {
        if ($date instanceof CarbonInterface) {
            return CarbonImmutable::create($date->year, $date->month, $date->day, 0, 0, 0, 'UTC');
        }
        if (is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($date), $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0, 'UTC');
        }

        return CarbonImmutable::parse(TenantClock::today($tenant), 'UTC');
    }

    // ── the small checkers (pure, shared with the area that cleans a payload) ─────────────────────────────────────────────────────

    /** A box that was left empty: nothing, or only spaces. */
    public static function blank(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }

    /** `random` or `series` (capitals and outer spaces forgiven), or null. */
    public static function mode(mixed $v): ?string
    {
        $v = is_string($v) ? strtolower(trim($v)) : null;

        return in_array($v, [self::MODE_RANDOM, self::MODE_SERIES], true) ? $v : null;
    }

    /**
     * A prefix: 1 to 12 letters (A to Z), digits and dashes, starting and ending with a letter or a digit, written in capitals (typed-in small letters are read). Anything else, an empty box and a word with
     * a space in it are null.
     */
    public static function prefix(mixed $v): ?string
    {
        if (is_int($v)) {
            $v = (string) $v;
        }
        if (! is_string($v)) {
            return null;
        }
        $v = strtoupper(trim($v));

        return preg_match('/^[A-Z0-9](?:[A-Z0-9-]{0,10}[A-Z0-9])?$/D', $v) === 1 ? $v : null;
    }

    /** The digits a number is padded to: a whole number from 3 to 8 (typed-in text is read, " 5 "), or null. A bool, an empty box, a word and a number with a fraction are null. */
    public static function digits(mixed $v): ?int
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v) || (float) $v != (int) (float) $v) {
            return null;
        }
        $n = (int) (float) $v;

        return $n >= self::MIN_DIGITS && $n <= self::MAX_DIGITS ? $n : null;
    }

    /** Yes or no: a real boolean, 1 or 0, or the words "true" and "false"; anything else is null. */
    public static function flag(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if ($v === 1 || $v === 0 || $v === '1' || $v === '0') {
            return (bool) (int) $v;
        }
        if (is_string($v)) {
            $t = strtolower(trim($v));

            return $t === 'true' ? true : ($t === 'false' ? false : null);
        }

        return null;
    }

    /** The separator: `/` or `-`, or null. */
    public static function separator(mixed $v): ?string
    {
        $v = is_string($v) ? trim($v) : null;

        return in_array($v, self::SEPARATORS, true) ? $v : null;
    }

    // ── the organisation's policy ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * How an organisation numbers its documents today: `separator` and, for each type, `{mode, prefix, digits, with_year}`, and `source` (`organisation`, or `default` when nothing is saved).
     *
     * The numbers are re-checked on the way out: a stored version that was hand-edited into something impossible (a prefix with a space, 2 digits, a separator that is neither `/` nor `-`) is not a
     * policy anybody chose, so the DEFAULTS apply to the whole thing when the separator is wrong and to ONE type (its random code) when that type's own numbers are wrong. A bad row can never stop a
     * document from being made.
     *
     * @return array{separator: string, invoice: array{mode: string, prefix: string, digits: int, with_year: bool}, quote: array{mode: string, prefix: string, digits: int, with_year: bool}, order: array{mode: string, prefix: string, digits: int, with_year: bool}, source: string}
     */
    public function policy(int $tenant): array
    {
        if ($tenant <= 0) {
            return self::defaults();
        }
        if (isset($this->memo[$tenant])) {
            return $this->memo[$tenant];
        }

        try {
            $resolver = $this->resolver ?? app(Resolver::class);
            $version = $resolver->organisationDefault($tenant, self::AREA, TenantClock::today($tenant));
            $answer = $version === null ? self::defaults() : self::from($version->payload ?? []);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $answer = self::defaults();
        }

        return $this->memo[$tenant] = $answer;
    }

    /**
     * A clean policy out of a stored (or just cleaned) payload: what `policy` answers for a version, and what the area's preview works out its examples from.
     *
     * @param  array<string, mixed>  $payload
     * @return array{separator: string, invoice: array{mode: string, prefix: string, digits: int, with_year: bool}, quote: array{mode: string, prefix: string, digits: int, with_year: bool}, order: array{mode: string, prefix: string, digits: int, with_year: bool}, source: string}
     */
    public static function from(array $payload): array
    {
        $separator = self::separator($payload['separator'] ?? null);
        if ($separator === null) {
            return self::defaults();
        }

        $out = ['separator' => $separator];
        foreach (self::TYPES as $type => $meta) {
            $own = is_array($payload[$type] ?? null) ? $payload[$type] : [];
            $mode = self::mode($own['mode'] ?? null);
            $prefix = self::prefix($own['prefix'] ?? null);
            $digits = self::digits($own['digits'] ?? null);
            $year = self::flag($own['with_year'] ?? null);

            $out[$type] = $mode === self::MODE_SERIES && $prefix !== null && $digits !== null && $year !== null
                ? ['mode' => self::MODE_SERIES, 'prefix' => $prefix, 'digits' => $digits, 'with_year' => $year]
                : self::randomOf($meta['prefix']);
        }
        $out['source'] = Scope::ORGANISATION;

        return $out;
    }

    /** The month (1 to 12) this organisation's financial year starts in: the platform's one reader of it (`LeaveCycle::startMonthFor`), asked once. */
    public function startMonth(int $tenant): int
    {
        return $this->months[$tenant] ??= LeaveCycle::startMonthFor($tenant);
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->memo = [];
        $this->months = [];
        $this->perOrganisation = null;
    }

    // ── making a number ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The number of the next document of a type, for an organisation, on a date.
     *
     * A type that is `random` (every type, until an organisation chooses otherwise), an organisation or type that is not known, and a host that cannot honour a series (no counter table, or the old global
     * unique index still on the document's table) give `$randomFallback()`: the creation site's own old expression, so that path is untouched. A series claims the next number of its counter; see
     * the class comment for what makes it unbroken (call this INSIDE the transaction that inserts the document).
     *
     * @param  Closure(): string  $randomFallback  what the site made before this class existed, for example `fn () => 'INV-' . Str::upper(Str::random(8))`
     */
    public function claim(int $tenant, string $type, CarbonInterface $date, Closure $randomFallback): string
    {
        $policy = $this->policy($tenant);
        $own = self::seriesIn($policy, $type);
        if ($own === null || ! $this->perOrganisationIndexes()) {
            return $randomFallback();
        }

        [$key, $head, $label] = $this->series($tenant, $type, $own, $policy['separator'], $date);

        try {
            for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
                $number = self::format($own['prefix'], $policy['separator'], $own['digits'], NumberSequence::claim($key, fn () => self::highest($tenant, $type, $head) + 1), $label);
                if (! self::taken($tenant, $type, $number)) {
                    return $number;
                }
                // somebody made this number without asking the counter: move the counter past everything that exists and claim again
                NumberSequence::raiseTo($key, self::highest($tenant, $type, $head) + 1);
            }
        } catch (QueryException $e) {
            // The counter's table is tried, not asked about (a check for it would cost a query on every document made): only "the table is not there" falls back; any other database error is real.
            if (! self::isMissingCounterTable($e)) {
                throw $e;
            }

            return $randomFallback();
        }

        throw new RuntimeException('A free ' . self::TYPES[$type]['noun'] . ' number could not be found.');
    }

    /**
     * The number the next document of a type would get, WITHOUT claiming it (the preview): null for a type that is not a series. It reads the counter and the organisation's own numbers and writes
     * nothing, so asking twice gives the same answer. `$policy` is a clean policy to ask about (the area's preview passes the version being looked at); without it the organisation's saved one.
     *
     * @param  array<string, mixed>|null  $policy
     */
    public function peek(int $tenant, string $type, CarbonInterface $date, ?array $policy = null): ?string
    {
        $policy ??= $this->policy($tenant);
        $own = self::seriesIn($policy, $type);
        if ($own === null || $tenant <= 0) {
            return null;
        }

        [$key, $head, $label] = $this->series($tenant, $type, $own, $policy['separator'], $date);

        try {
            $row = DB::table(NumberSequence::TABLE)->where('seq_key', $key)->value('next_value');
        } catch (QueryException $e) {
            if (! self::isMissingCounterTable($e)) {
                throw $e;
            }

            return null;
        }

        $highest = self::highest($tenant, $type, $head);
        $next = max(1, $row !== null ? (int) $row : $highest + 1);
        for ($attempt = 0; $attempt < self::ATTEMPTS && self::taken($tenant, $type, self::format($own['prefix'], $policy['separator'], $own['digits'], $next, $label)); $attempt++) {
            $next = max($next + 1, $highest + 1);
        }

        return self::format($own['prefix'], $policy['separator'], $own['digits'], $next, $label);
    }

    /**
     * The highest sequence number in use in ONE series of ONE organisation: the digits after `$head` (`INV/2026-27/`) of every number that is exactly the head and digits, soft-deleted rows included
     * (their numbers are still taken), compared numerically (`INV/2026-27/100000` is higher than `INV/2026-27/99999`), capitals or not (the column is case-insensitive). A number of another series
     * (`INV/00042` when the head is `INV/2026-27/`, which it does not start with, or `INV/2026-27/00042-A`) is not counted. 0 when there is none.
     *
     * The head holds only letters, digits, dashes and `/` (it is made from a cleaned prefix and separator), so it needs no escaping in the LIKE.
     */
    public static function highest(int $tenant, string $type, string $head): int
    {
        $meta = self::TYPES[$type];
        $pattern = '/^' . preg_quote($head, '/') . '(\d{1,15})$/i';

        $max = 0;
        foreach (DB::table($meta['table'])->where('sub_institute_id', $tenant)->where($meta['column'], 'like', $head . '%')->pluck($meta['column']) as $number) {
            if (preg_match($pattern, (string) $number, $m) === 1) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $max;
    }

    /**
     * Whether this host can hold a numbered series: none of the three document tables still has a unique index on its number ALONE. While one has, a second organisation's first
     * `INV/2026-27/00001` would be refused by the database. A table that does not exist holds nothing in the way.
     */
    public function perOrganisationIndexes(): bool
    {
        return $this->perOrganisation ??= self::noGlobalNumberIndex();
    }

    // ── internals ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $policy  a clean policy
     * @return array{mode: string, prefix: string, digits: int, with_year: bool}|null  the type's numbers when it is a known type and a series, otherwise null
     */
    private static function seriesIn(array $policy, string $type): ?array
    {
        $own = isset(self::TYPES[$type]) && is_array($policy[$type] ?? null) ? $policy[$type] : null;

        return $own !== null && ($own['mode'] ?? null) === self::MODE_SERIES ? $own : null;
    }

    /**
     * @param  array{mode: string, prefix: string, digits: int, with_year: bool}  $own
     * @return array{0: string, 1: string, 2: ?string}  the counter's key, the head every number of the series starts with, and the year label (null without the year)
     */
    private function series(int $tenant, string $type, array $own, string $separator, CarbonInterface $date): array
    {
        $label = null;
        $start = null;
        if ($own['with_year']) {
            $month = $this->startMonth($tenant);
            $label = self::fiscalYearLabel($date, $month);
            $start = self::fiscalYearStart($date, $month);
        }

        return [self::counterKey($type, $tenant, $start), self::head($own['prefix'], $separator, $label), $label];
    }

    /** Whether this organisation already has a document of this type with this number (deleted ones too: the index covers them). Never looks at another organisation's rows. */
    private static function taken(int $tenant, string $type, string $number): bool
    {
        $meta = self::TYPES[$type];

        return DB::table($meta['table'])->where('sub_institute_id', $tenant)->where($meta['column'], $number)->exists();
    }

    /** @return array{mode: string, prefix: string, digits: int, with_year: bool} */
    private static function randomOf(string $prefix): array
    {
        return ['mode' => self::MODE_RANDOM, 'prefix' => $prefix, 'digits' => self::DEFAULT_DIGITS, 'with_year' => true];
    }

    /** True when no document table has a unique index on its number column alone (information_schema on MariaDB, `PRAGMA` on sqlite, the PHPUnit database). */
    private static function noGlobalNumberIndex(): bool
    {
        $columns = [];
        foreach (self::TYPES as $meta) {
            $columns[$meta['table']] = $meta['column'];
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            foreach ($columns as $table => $column) {
                foreach (DB::select('PRAGMA index_list(' . $table . ')') as $index) {
                    $held = DB::select("PRAGMA index_info('" . str_replace("'", "''", (string) $index->name) . "')");
                    if ((int) $index->unique === 1 && count($held) === 1 && $held[0]->name === $column) {
                        return false;
                    }
                }
            }

            return true;
        }

        $rows = DB::select(
            'SELECT TABLE_NAME AS t, INDEX_NAME AS i, COUNT(*) AS n, MIN(COLUMN_NAME) AS c FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(', ', array_fill(0, count($columns), '?')) . ') AND NON_UNIQUE = 0
              GROUP BY TABLE_NAME, INDEX_NAME',
            array_keys($columns),
        );
        foreach ($rows as $row) {
            if ((int) $row->n === 1 && $row->i !== 'PRIMARY' && ($columns[$row->t] ?? null) === $row->c) {
                return false;
            }
        }

        return true;
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }

    /** "The COUNTER's table is not there" (the migration for `g2g_number_sequences` has not run on this host), as `LeadNumber` tells it apart from any other missing table. */
    private static function isMissingCounterTable(QueryException $e): bool
    {
        return str_contains($e->getMessage(), NumberSequence::TABLE) && ((string) $e->getCode() === '42S02' || str_contains($e->getMessage(), 'no such table') || str_contains($e->getMessage(), "doesn't exist"));
    }
}
