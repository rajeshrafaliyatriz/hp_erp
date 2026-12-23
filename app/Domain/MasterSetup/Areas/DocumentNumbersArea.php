<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\Crm\Sales\QuoteBuilder;
use App\Domain\Crm\Sales\SalesDocuments;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Crm\CrmInvoiceController;
use App\Http\Controllers\Api\Crm\CrmQuoteController;
use App\Http\Controllers\Api\Crm\CrmSalesOrderController;
use App\Services\Crm\DocumentNumbers;
use Carbon\CarbonImmutable;

/**
 * CRM > Document numbers: how invoices, quotes and sales orders are numbered.
 *
 * The owner's answers of 22 and 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D20 and D25): each organisation may have its own unbroken series per financial year, like `INV/2026-27/00042`, with a prefix
 * it chooses. Until an organisation turns a series on for a kind of document, that kind keeps the random `INV-` / `QT-` / `SO-` code it has today (every kind starts as `random`, byte for byte what the
 * code did before). Opportunity, campaign, organisation, contact, ticket, asset and FAQ numbers are not in this area. Not an area with an on / off (`liveState` stays null) and not per department: a saved
 * version applies from its effective day to the whole organisation.
 *
 * Thirteen settings, each with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one is read through `DocumentNumbers`, which the preview below also uses,
 * so what the screen shows is what the creation routes do:
 *   - per kind (`invoice`, `quote`, `order`): `mode` (`random` | `series`), `prefix`, `digits` (the number is padded with zeros to this many) and `with_year` (the financial year is in the number and the
 *     count starts again at 1 each year); the code that makes the number is `DocumentNumbers::claim`, which each creation route calls inside the transaction that saves the document: invoices
 *     (`CrmInvoiceController::store`, `::import`, `::fromSalesOrder` through `SalesDocuments::invoiceFromSalesOrder`), quotes (`CrmQuoteController::store`, `::import`, and the quote an automation
 *     prepares from an opportunity, `QuoteBuilder::fromOpportunity`) and sales orders (`CrmSalesOrderController::store`, `::import`, `::fromQuote` through `SalesDocuments::salesOrderFromQuote`);
 *   - `separator`: `/` or `-` between the parts, the same for the three kinds.
 *
 * A series is only honoured on a host whose three document tables hold their numbers per organisation (migration `2027_01_25_100000_make_crm_document_numbers_unique_per_organisation`): until then
 * `beforeSave` refuses to save one, in words, and a series that is somehow saved still makes the random code (`DocumentNumbers::perOrganisationIndexes`).
 */
final class DocumentNumbersArea extends Area
{
    public const KEY = DocumentNumbers::AREA;

    /** The fields of one kind of document, in the order a person fills them in. */
    private const FIELDS = ['mode', 'prefix', 'digits', 'with_year'];

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'crm';
    }

    public function title(): string
    {
        return 'Document numbers';
    }

    public function purpose(): string
    {
        return 'How invoices, quotes and sales orders are numbered.';
    }

    /** The numbering is not per department: the organisation has one set. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        $numbers = DocumentNumbers::class;
        $everywhere = [$numbers . '::policy', $numbers . '::claim', $numbers . '::peek'];
        $sites = [
            DocumentNumbers::INVOICE => [
                CrmInvoiceController::class . '::store', CrmInvoiceController::class . '::import', CrmInvoiceController::class . '::fromSalesOrder', SalesDocuments::class . '::invoiceFromSalesOrder',
            ],
            DocumentNumbers::QUOTE => [
                CrmQuoteController::class . '::store', CrmQuoteController::class . '::import', QuoteBuilder::class . '::fromOpportunity',
            ],
            DocumentNumbers::ORDER => [
                CrmSalesOrderController::class . '::store', CrmSalesOrderController::class . '::import', CrmSalesOrderController::class . '::fromQuote', SalesDocuments::class . '::salesOrderFromQuote',
            ],
        ];

        $settings = [];
        foreach (DocumentNumbers::TYPES as $type => $meta) {
            $readers = array_merge($everywhere, $sites[$type]);
            $noun = $meta['noun'];
            $settings[] = new SettingDef(
                $type . '.mode', 'How ' . strtolower($meta['label']) . ' are numbered', 'choice', $readers,
                null, null, null, DocumentNumbers::MODE_RANDOM, [
                    ['value' => DocumentNumbers::MODE_RANDOM, 'label' => 'Random code'],
                    ['value' => DocumentNumbers::MODE_SERIES, 'label' => 'Numbered series'],
                ],
                'A numbered series counts 1, 2, 3 ... for your organisation alone. A random code is what the system makes today.',
            );
            $settings[] = new SettingDef(
                $type . '.prefix', ucfirst($meta['label']) . ' start with', 'text', $readers,
                'characters', 1, DocumentNumbers::MAX_PREFIX, $meta['prefix'], [],
                'Letters, digits and dashes, up to ' . DocumentNumbers::MAX_PREFIX . ', written in capitals. Each kind of document needs its own.',
            );
            $settings[] = new SettingDef(
                $type . '.digits', 'Digits in a' . (str_starts_with($noun, 'i') ? 'n ' : ' ') . $noun . ' number', 'whole', $readers,
                'digits', DocumentNumbers::MIN_DIGITS, DocumentNumbers::MAX_DIGITS, DocumentNumbers::DEFAULT_DIGITS, [],
                'The number is filled with zeros up to this many digits: 5 digits gives 00042.',
            );
            $settings[] = new SettingDef(
                $type . '.with_year', 'Start ' . $noun . ' numbers again each financial year', 'flag', $readers,
                null, null, null, true, [],
                'The financial year is part of the number, like 2026-27, and the count starts at 1 again each year.',
            );
        }

        $settings[] = new SettingDef(
            'separator', 'Separator', 'choice', array_merge($everywhere, ...array_values($sites)),
            null, null, null, DocumentNumbers::DEFAULT_SEPARATOR, [
                ['value' => '/', 'label' => 'Slash (/)'],
                ['value' => '-', 'label' => 'Dash (-)'],
            ],
            'Goes between the parts of a number: INV/2026-27/00042 or INV-2026-27-00042. It is the same for invoices, quotes and sales orders.',
        );

        return $settings;
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{separator: "/" | "-", invoice: T, quote: T, order: T}` and nothing else, where `T = {mode: "random" | "series", prefix, digits: 3..8, with_year: bool}` and nothing else. A kind that is left out,
     * and a field that is left out or null, takes its standard value (random, the letters INV / QT / SO, 5 digits, with the year, a slash), and every key is stored; the prefix is written in
     * capitals. An empty box is the standard value, except the letters and the digits of a series, which must be filled in (a box that is left out altogether is the standard value). The letters
     * a series starts with must differ from those of the other kinds (a kind that is still a random code counts as INV / QT / SO). Every mistake is named next to its own box.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), array_merge(['separator'], array_keys(DocumentNumbers::TYPES))) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the document numbers.';
        }

        $separator = DocumentNumbers::DEFAULT_SEPARATOR;
        if (! DocumentNumbers::blank($payload['separator'] ?? null)) {
            $separator = DocumentNumbers::separator($payload['separator']);
            if ($separator === null) {
                $errors['separator'] = 'Choose a slash (/) or a dash (-).';
                $separator = DocumentNumbers::DEFAULT_SEPARATOR;
            }
        }

        $clean = ['separator' => $separator];
        $effective = [];
        foreach (DocumentNumbers::TYPES as $type => $meta) {
            $clean[$type] = $this->cleanKind($type, $payload[$type] ?? null, $errors);
            // what the number starts with: the series' own letters, or the letters of the random code
            $effective[$type] = $clean[$type]['mode'] === DocumentNumbers::MODE_SERIES ? $clean[$type]['prefix'] : $meta['prefix'];
        }

        $types = array_keys(DocumentNumbers::TYPES);
        foreach ($types as $i => $type) {
            foreach (array_slice($types, 0, $i) as $other) {
                if ($effective[$type] !== $effective[$other]) {
                    continue;
                }
                // the message goes next to the series' own box; when both are series, next to the later one
                [$wrong, $against] = $clean[$type]['mode'] === DocumentNumbers::MODE_SERIES ? [$type, $other] : [$other, $type];
                if ($clean[$wrong]['mode'] === DocumentNumbers::MODE_SERIES && ! isset($errors[$wrong . '.prefix'])) {
                    $errors[$wrong . '.prefix'] = DocumentNumbers::TYPES[$against]['label'] . ' already start with ' . $effective[$against] . '. Choose different letters for each kind of document.';
                }
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return $clean;
    }

    /**
     * One kind of document, cleaned; every mistake is added to `$errors` under `<kind>.<field>`.
     *
     * @param  array<string, string>  $errors
     * @return array{mode: string, prefix: string, digits: int, with_year: bool}
     */
    private function cleanKind(string $type, mixed $given, array &$errors): array
    {
        $meta = DocumentNumbers::TYPES[$type];
        $out = ['mode' => DocumentNumbers::MODE_RANDOM, 'prefix' => $meta['prefix'], 'digits' => DocumentNumbers::DEFAULT_DIGITS, 'with_year' => true];

        if ($given === null) {
            return $out;
        }
        if (! is_array($given)) {
            $errors[$type] = 'Send the numbering of ' . strtolower($meta['label']) . ' as one group of settings.';

            return $out;
        }
        foreach (array_diff(array_map('strval', array_keys($given)), self::FIELDS) as $extra) {
            $errors[$type . '.' . $extra] = 'This is not a setting of ' . $meta['noun'] . ' numbers.';
        }

        if (! DocumentNumbers::blank($given['mode'] ?? null)) {
            $mode = DocumentNumbers::mode($given['mode']);
            if ($mode === null) {
                $errors[$type . '.mode'] = 'Choose a random code or a numbered series.';
            } else {
                $out['mode'] = $mode;
            }
        }
        $series = $out['mode'] === DocumentNumbers::MODE_SERIES;

        // A box that is left out of the payload is the standard value. So is a box that is there but empty, on a kind that is not a series; in a series the letters and the digits must be typed,
        // so there an empty box is a mistake. (The server turns an empty text into null before this class sees it, which is why "there but empty" is told by the key, not by the value.)
        $boxes = [
            'prefix' => [fn (mixed $v) => DocumentNumbers::prefix($v), 'Use 1 to ' . DocumentNumbers::MAX_PREFIX . ' letters, digits or dashes, with no spaces, like ' . $meta['prefix'] . '.'],
            'digits' => [fn (mixed $v) => DocumentNumbers::digits($v), 'Enter a whole number from ' . DocumentNumbers::MIN_DIGITS . ' to ' . DocumentNumbers::MAX_DIGITS . '.'],
        ];
        foreach ($boxes as $field => [$cleaner, $message]) {
            if (! array_key_exists($field, $given) || (DocumentNumbers::blank($given[$field]) && ! $series)) {
                continue;
            }
            $clean = $cleaner($given[$field]);
            if ($clean === null) {
                $errors[$type . '.' . $field] = $message;
            } else {
                $out[$field] = $clean;
            }
        }

        $year = $given['with_year'] ?? null;
        if (! DocumentNumbers::blank($year)) {
            $clean = DocumentNumbers::flag($year);
            if ($clean === null) {
                $errors[$type . '.with_year'] = 'Choose yes or no.';
            } else {
                $out['with_year'] = $clean;
            }
        }

        return $out;
    }

    /**
     * Called by the API after a payload is cleaned and before it is stored: a numbered series needs the database to hold the numbers per organisation. Until the migration has run on this
     * host, saving one is refused with the reason, next to the choice that asked for it.
     */
    public function beforeSave(int $tenant, string $scopeType, string $scopeId, array $payload, string $today): void
    {
        $asked = [];
        foreach (array_keys(DocumentNumbers::TYPES) as $type) {
            if (($payload[$type]['mode'] ?? null) === DocumentNumbers::MODE_SERIES) {
                $asked[$type . '.mode'] = 'This needs a one-time update of the database first, and it has not been made on this system yet. Ask the person who looks after the system.';
            }
        }

        if ($asked !== [] && ! app(DocumentNumbers::class)->perOrganisationIndexes()) {
            throw PolicyException::invalid('A numbered series cannot be switched on yet.', $asked);
        }
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One sentence for each kind of document, in the financial year of today (the organisation's clock and its financial-year month), for example "Invoices are numbered INV/2026-27/00001,
     * INV/2026-27/00002 ... and start again each financial year." and "Quotes get a random code.".
     */
    public function sentences(int $tenant, array $payload): array
    {
        $policy = DocumentNumbers::from($payload);
        $label = DocumentNumbers::fiscalYearLabel(DocumentNumbers::dayOf(null, $tenant), app(DocumentNumbers::class)->startMonth($tenant));

        $out = [];
        foreach (DocumentNumbers::TYPES as $type => $meta) {
            $own = $policy[$type];
            if ($own['mode'] === DocumentNumbers::MODE_SERIES) {
                $year = $own['with_year'] ? $label : null;
                $sentence = $meta['label'] . ' are numbered '
                    . DocumentNumbers::format($own['prefix'], $policy['separator'], $own['digits'], 1, $year) . ', '
                    . DocumentNumbers::format($own['prefix'], $policy['separator'], $own['digits'], 2, $year)
                    . ($own['with_year'] ? ' ... and start again each financial year.' : ' ... and keep counting without starting again.');
            } else {
                $sentence = $meta['label'] . ' get a random code.';
            }
            $out[] = ['key' => $type, 'label' => $meta['label'], 'sentence' => $sentence, 'short' => $sentence];
        }

        return $out;
    }

    /**
     * What this does, worked out by the SAME reader the creation routes use (`DocumentNumbers::peek`, which READS the counters and never claims a number, so previewing changes nothing). The numbering is
     * the organisation's, not a person's: nobody is named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `fy` is the label of the financial year of `as_of` (`2026-27`, or `2027` when the year starts in January). `next` is the number a new document of each kind would get on `as_of`
     * under THESE settings: for a series the next number of its counter, `null` for a kind that is a random code.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $numbers = app(DocumentNumbers::class);
        $policy = DocumentNumbers::from($payload);
        $day = CarbonImmutable::parse($asOf, 'UTC');

        $next = [];
        foreach (array_keys(DocumentNumbers::TYPES) as $type) {
            $next[$type] = $numbers->peek($tenant, $type, $day, $policy);
        }

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'fy' => DocumentNumbers::fiscalYearLabel($day, $numbers->startMonth($tenant)),
            'next' => $next,
        ];
    }

    /** One example: the three kinds as numbered series with the year, five digits and a slash (`INV/2026-27/00001`). An example to start from, not a rule. */
    public function presets(): array
    {
        $series = static fn (string $type): array => ['mode' => DocumentNumbers::MODE_SERIES, 'prefix' => DocumentNumbers::TYPES[$type]['prefix'], 'digits' => DocumentNumbers::DEFAULT_DIGITS, 'with_year' => true];

        return [
            ['key' => 'numbered_series', 'label' => 'Numbered series', 'hint' => 'Example: invoices start with INV, quotes with QT and sales orders with SO, then the financial year and a number of 5 digits, with a slash between them. Each kind counts 1, 2, 3 ... and starts again each financial year.', 'rules' => [
                'separator' => DocumentNumbers::DEFAULT_SEPARATOR,
                DocumentNumbers::INVOICE => $series(DocumentNumbers::INVOICE),
                DocumentNumbers::QUOTE => $series(DocumentNumbers::QUOTE),
                DocumentNumbers::ORDER => $series(DocumentNumbers::ORDER),
            ]],
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the numbering is the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
