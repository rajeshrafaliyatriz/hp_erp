<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\Crm\Sales\QuoteBuilder;
use App\Domain\Crm\Sales\QuoteSweep;
use App\Domain\Crm\Sales\SalesDocuments;
use App\Domain\Gtm\Workflows\WorkflowActions;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Crm\CrmInvoiceController;
use App\Http\Controllers\Api\Crm\CrmQuoteController;
use App\Services\Crm\SalesTerms;
use Carbon\CarbonImmutable;

/**
 * CRM > Quote and invoice terms: how many days a quote stays valid, and how many days after its date an invoice is due.
 *
 * The owner's answer of 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D28): the organisation writes the two numbers; a quote past its date becomes Expired by itself (the daily check, `QuoteSweep`); and
 * until an organisation saves a version NOTHING changes: no validity date, no automatic Expired, and the due date is only what a person types or what an automation recipe says. Not an area with an
 * on / off (`liveState` stays null) and not per department: a saved version applies from its effective day to the whole organisation. It offers no example (`presets` is empty): there is nothing
 * to start from but two numbers. The terms of payment as text, the reminders for an unpaid invoice, the overdue rule and a prefill of the date boxes on the quote and invoice forms are not part of it.
 *
 * Two settings, each with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one is read through `SalesTerms`, which the preview below also uses,
 * so what the screen shows is what the creation routes do:
 *   - `quote_valid_days`: a quote saved without a valid-till date gets today (the organisation's) plus this many days (`CrmQuoteController::store` and `::import`, and the draft an automation
 *     prepares from an opportunity, `QuoteBuilder::fromOpportunity`), and `QuoteSweep::run` marks an open quote whose date has passed Expired for an organisation that has saved a number (never a
 *     quote that a sales order was made from; the preview says how many quotes the first pass would mark, `quotes_to_expire`, so saving the number is never a silent mass change);
 *   - `payment_days`: an invoice saved without a due date gets its invoice date plus this many days (`CrmInvoiceController::store` and `::import`, the invoice made from a sales order by the button,
 *     `CrmInvoiceController::fromSalesOrder` through `SalesDocuments::invoiceFromSalesOrder`, and the automation action that makes one, `WorkflowActions::createInvoice`, which keeps its own
 *     `due_in_days` when its workflow has one).
 * A date a person typed always wins.
 */
final class SalesTermsArea extends Area
{
    public const KEY = SalesTerms::AREA;

    /** The fields of a saved version, in the order a person fills them in. */
    private const FIELDS = ['quote_valid_days', 'payment_days'];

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
        return 'Quote and invoice terms';
    }

    public function purpose(): string
    {
        return 'How long a quote stays valid and when an invoice is due.';
    }

    /** The terms are not per department: the organisation has one set. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        $terms = SalesTerms::class;

        return [
            new SettingDef(
                'quote_valid_days', 'Days a quote stays valid', 'whole',
                [
                    $terms . '::for', $terms . '::quoteValidTill', $terms . '::fillValidTill', $terms . '::expiresQuotes',
                    CrmQuoteController::class . '::store', CrmQuoteController::class . '::import', QuoteBuilder::class . '::fromOpportunity', QuoteSweep::class . '::run',
                ],
                'days', SalesTerms::MIN_QUOTE_DAYS, SalesTerms::MAX_QUOTE_DAYS, null, [],
                'Leave it empty for no validity date. A quote made without a date of its own gets its day plus this many days. A quote past its date is marked Expired by the daily check.',
            ),
            new SettingDef(
                'payment_days', 'Days after the invoice date an invoice is due', 'whole',
                [
                    $terms . '::for', $terms . '::invoiceDueDate', $terms . '::fillDueDate',
                    CrmInvoiceController::class . '::store', CrmInvoiceController::class . '::import', CrmInvoiceController::class . '::fromSalesOrder',
                    SalesDocuments::class . '::invoiceFromSalesOrder', WorkflowActions::class . '::createInvoice',
                ],
                'days', SalesTerms::MIN_PAYMENT_DAYS, SalesTerms::MAX_PAYMENT_DAYS, null, [],
                'Leave it empty for no due date unless one is typed. 0 means due on the invoice date. An invoice made without a due date gets its date plus this many days.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{quote_valid_days: 1..3650|null, payment_days: 0..365|null}` and nothing else. An empty box is a choice here, not a mistake: no number of days for quotes means a quote has no validity date and
     * nothing is marked Expired, no number for invoices means an invoice has no due date unless one is typed (a missing key is the same as an empty box, and every key is stored). Typed-in text is
     * read (" 15 "); a word, a fraction and a number outside its range are refused next to their own box.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_map('strval', array_keys($payload)), self::FIELDS) as $extra) {
            $errors[$extra] = 'This is not a setting of the quote and invoice terms.';
        }

        $quote = null;
        if (! SalesTerms::blank($payload['quote_valid_days'] ?? null)) {
            $quote = SalesTerms::quoteDays($payload['quote_valid_days']);
            if ($quote === null) {
                $errors['quote_valid_days'] = 'Enter how many days a quote stays valid, a whole number from ' . SalesTerms::MIN_QUOTE_DAYS . ' to ' . SalesTerms::MAX_QUOTE_DAYS . ', or leave the box empty for no validity date.';
            }
        }

        $payment = null;
        if (! SalesTerms::blank($payload['payment_days'] ?? null)) {
            $payment = SalesTerms::paymentDays($payload['payment_days']);
            if ($payment === null) {
                $errors['payment_days'] = 'Enter how many days after the invoice date an invoice is due, a whole number from ' . SalesTerms::MIN_PAYMENT_DAYS . ' to ' . SalesTerms::MAX_PAYMENT_DAYS . ', or leave the box empty for no due date.';
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['quote_valid_days' => $quote, 'payment_days' => $payment];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $own = SalesTerms::fromPayload($payload);

        $quote = $own['quote_valid_days'] === null
            ? 'Quotes have no validity date.'
            : 'Quotes stay valid for ' . self::days($own['quote_valid_days']) . '; after that they are marked Expired.';

        $invoice = match (true) {
            $own['payment_days'] === null => 'Invoices have no due date unless one is typed.',
            $own['payment_days'] === 0 => 'Invoices are due on the day they are dated.',
            default => 'Invoices are due ' . self::days($own['payment_days']) . ' after their date.',
        };

        return [
            ['key' => 'quote', 'label' => 'Quotes', 'sentence' => $quote, 'short' => $quote],
            ['key' => 'invoice', 'label' => 'Invoices', 'sentence' => $invoice, 'short' => $invoice],
        ];
    }

    /**
     * What these terms do, worked out by the SAME functions the creation routes use (`SalesTerms::validTill` and `::dueDate`, which `quoteValidTill` and `invoiceDueDate` ask). The terms are the
     * organisation's, not a person's: nobody is named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `quote_valid_till` is the valid-till date a quote made on `as_of` would get under THESE settings (null when no number is set: it would have none) and `invoice_due` the due date an invoice dated
     * `as_of` would get (null when no number is set).
     *
     * `quotes_to_expire` is how many of THIS organisation's open quotes the next pass of the daily check would mark Expired the moment these terms are saved: the open quotes (Draft, Sent, Revised) that
     * are already past their date on the organisation's OWN day (today, whatever `as_of` says) and that no sales order was made from, counted by `QuoteSweep::waiting`, which reads them with the very
     * conditions the pass uses, so the screen cannot promise a number the pass will not move. It is counted only when the terms being looked at have a number of days for quotes (null when they have none:
     * nothing would be marked Expired). Writes nothing.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $own = SalesTerms::fromPayload($payload);
        $day = CarbonImmutable::parse($asOf, 'UTC');

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'quote_valid_till' => SalesTerms::validTill($day, $own['quote_valid_days']),
            'invoice_due' => SalesTerms::dueDate($day, $own['payment_days']),
            'quotes_to_expire' => $own['quote_valid_days'] === null ? null : QuoteSweep::waiting($tenant),
        ];
    }

    /** No example: there is nothing to start from but two numbers, and a number the owner has not chosen is not offered as one. */
    public function presets(): array
    {
        return [];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the terms are the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** "1 day" or "15 days". */
    private static function days(int $n): string
    {
        return $n . ($n === 1 ? ' day' : ' days');
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
