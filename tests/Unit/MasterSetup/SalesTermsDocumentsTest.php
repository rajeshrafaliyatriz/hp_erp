<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Sales\QuoteBuilder;
use App\Domain\Crm\Sales\SalesDocuments;
use App\Domain\Gtm\Workflows\WorkflowActions;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\SalesTerms;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsDocumentNumbersWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsSalesTermsWorld;
use Tests\TestCase;

/**
 * The fill rules of Master Setup > Quote and invoice terms, through the REAL routes and the real conversions (in-memory sqlite, the real migration files).
 *
 * FILL, NEVER OVERWRITE: a quote saved without a valid-till date gets its day plus the organisation's number of days, an invoice saved without a due date gets its invoice date plus the
 * organisation's number of days, a date a person typed always wins, and an empty string counts as none. With nothing saved every route leaves exactly what the request made (the older tests of
 * the quote and invoice routes, which save no number, stay as they were). The organisation's own clock decides "today", a month end and the 29th of February are worked by hand, one organisation's
 * terms never reach another, and the automation action that makes an invoice keeps the number of days of its own workflow when it has one.
 *
 * "Today" is 14 Feb 2027 at 10:00 UTC (15:30 on the organisation's clock) unless a test moves it. The organisations: T (1), whose seller makes the documents, and T2 (2).
 */
class SalesTermsDocumentsTest extends TestCase
{
    use BuildsDocumentNumbersWorld;
    use BuildsFactsWorld;
    use BuildsLeadsWorld;
    use BuildsSalesTermsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSalesTermsWorld();
    }

    protected function tearDown(): void
    {
        $this->finishSalesTermsWorld();
        parent::tearDown();
    }

    /** One quote through the form's route, as a seller of the organisation; the answer's valid-till date (null when it has none). @param array<string, mixed> $body */
    private function quoteMade(array $body = [], ?array $as = null): ?string
    {
        $as ??= $this->seller;

        return $this->postJson('/api/crm/quotes', ['subject' => 'Quote', 'assignedTo' => $as['id']] + $body, $as['h'])->assertCreated()->json('data.validTill');
    }

    /** One invoice through the form's route; the answer's due date (null when it has none). @param array<string, mixed> $body */
    private function invoiceMade(array $body = [], ?array $as = null): ?string
    {
        $as ??= $this->seller;

        return $this->postJson('/api/crm/invoices', ['subject' => 'Invoice', 'assignedTo' => $as['id']] + $body, $as['h'])->assertCreated()->json('data.dueDate');
    }

    /** The rows of a CSV import, in the order given; each row's valid-till date as the table holds it. @param list<array<string, mixed>> $rows @return list<?string> */
    private function quotesImported(array $rows): array
    {
        $rows = array_map(fn (array $row) => $row + ['subject' => 'Quote', 'assignedTo' => $this->seller['id'], 'shippingHandlingAmount' => 0, 'adjustment' => 0], $rows);
        $before = (int) DB::table('crm_quotes')->max('id');
        $this->postJson('/api/crm/quotes/import', ['rows' => $rows], $this->seller['h'])->assertOk()->assertJsonPath('data.created', count($rows));

        return DB::table('crm_quotes')->where('id', '>', $before)->orderBy('id')->pluck('valid_till')->map(fn ($v) => $v === null ? null : (string) $v)->all();
    }

    /** @param list<array<string, mixed>> $rows @return list<?string> each row's due date as the table holds it */
    private function invoicesImported(array $rows): array
    {
        $rows = array_map(fn (array $row) => $row + ['subject' => 'Invoice', 'assignedTo' => $this->seller['id'], 'shippingHandlingAmount' => 0, 'adjustment' => 0], $rows);
        $before = (int) DB::table('crm_invoices')->max('id');
        $this->postJson('/api/crm/invoices/import', ['rows' => $rows], $this->seller['h'])->assertOk()->assertJsonPath('data.created', count($rows));

        return DB::table('crm_invoices')->where('id', '>', $before)->orderBy('id')->pluck('due_date')->map(fn ($v) => $v === null ? null : (string) $v)->all();
    }

    // ── quotes ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_quote_without_a_date_gets_today_plus_the_days_in_every_place_that_makes_one_and_a_typed_date_wins(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);

        // the form: nothing typed, an empty box (the server turns it into nothing), and a typed date, which wins even when it is later or earlier than the organisation's
        $this->assertSame('2027-03-01', $this->quoteMade());
        $this->assertSame('2027-03-01', $this->quoteMade(['validTill' => '']));
        $this->assertSame('2027-03-01', $this->quoteMade(['validTill' => null]));
        $this->assertSame('2027-12-31', $this->quoteMade(['validTill' => '2027-12-31']));
        $this->assertSame('2027-02-15', $this->quoteMade(['validTill' => '2027-02-15']));

        // the CSV: a row with an empty date, a date of only spaces or none at all counts as no date, and a date in the file wins
        $this->assertSame(['2027-03-01', '2027-03-01', '2027-03-01', '2027-03-01', '2028-01-01'], $this->quotesImported([
            [], ['validTill' => ''], ['validTill' => '   '], ['validTill' => null], ['validTill' => '2028-01-01'],
        ]));

        // the draft the automation prepares from an opportunity
        $made = QuoteBuilder::fromOpportunity(DB::table('crm_opportunities')->find($this->opportunity), self::T, $this->seller['id'], $this->seller['id']);
        $this->assertTrue($made['ok'], json_encode($made));
        $this->assertSame('2027-03-01', DB::table('crm_quotes')->where('id', $made['quote_id'])->value('valid_till'));
        $this->assertSame('Draft', DB::table('crm_quotes')->where('id', $made['quote_id'])->value('quote_stage'), 'it is still a draft a person reviews');
    }

    public function test_with_nothing_saved_every_quote_route_leaves_exactly_what_the_request_made(): void
    {
        $this->forgetTerms(self::T);

        $this->assertNull($this->quoteMade());
        $this->assertNull($this->quoteMade(['validTill' => '']));
        $this->assertSame('2027-12-31', $this->quoteMade(['validTill' => '2027-12-31']));
        $this->assertSame([null, null, null, '2028-01-01'], $this->quotesImported([[], ['validTill' => ''], ['validTill' => '   '], ['validTill' => '2028-01-01']]), 'an import row is stored as the request made it: no date stays no date');

        $made = QuoteBuilder::fromOpportunity(DB::table('crm_opportunities')->find($this->opportunity), self::T, $this->seller['id'], $this->seller['id']);
        $this->assertTrue($made['ok']);
        $this->assertNull(DB::table('crm_quotes')->where('id', $made['quote_id'])->value('valid_till'));

        // and a saved version with both boxes empty is the same as nothing saved
        $this->saveTerms(self::T, ['quote_valid_days' => null, 'payment_days' => null]);
        $this->assertNull($this->quoteMade());
    }

    public function test_a_quote_edited_later_is_not_given_a_date_and_a_number_saved_later_does_not_reach_back(): void
    {
        $this->forgetTerms(self::T);
        $before = (int) $this->postJson('/api/crm/quotes', ['subject' => 'Old quote', 'assignedTo' => $this->seller['id']], $this->seller['h'])->assertCreated()->json('data.id');

        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => 45]);
        $this->putJson("/api/crm/quotes/{$before}", ['subject' => 'Old quote, edited'], $this->seller['h'])->assertOk()->assertJsonPath('data.validTill', null);
        $this->assertNull(DB::table('crm_quotes')->where('id', $before)->value('valid_till'), 'saving a number fills what is made from now on, never an older quote');

        $first = $this->quoteMade();
        $this->saveTerms(self::T, ['quote_valid_days' => 30, 'payment_days' => 45]);
        $this->assertSame('2027-03-01', $first, 'a quote made under 15 days');
        $this->assertSame('2027-03-16', $this->quoteMade(), 'a quote made under 30 days');
        $this->assertSame('2027-03-01', DB::table('crm_quotes')->where('valid_till', '2027-03-01')->value('valid_till'), 'the first one still holds its own date');
    }

    // ── invoices ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_invoice_without_a_due_date_gets_its_invoice_date_plus_the_days_in_every_place_that_makes_one_and_a_typed_date_wins(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => null, 'payment_days' => 45]);

        // the form: an invoice dated 1 Feb is due 45 days after THAT date, not after today; an invoice with no date at all is dated today
        $this->assertSame('2027-03-18', $this->invoiceMade(['invoiceDate' => '2027-02-01']));
        $this->assertSame('2027-03-18', $this->invoiceMade(['invoiceDate' => '2027-02-01', 'dueDate' => '']));
        $this->assertSame('2027-03-31', $this->invoiceMade(['invoiceDate' => '2027-02-14']));
        $this->assertSame('2027-03-31', $this->invoiceMade(), 'no invoice date: today on the organisation\'s clock, the 14th');
        $this->assertSame('2027-02-20', $this->invoiceMade(['invoiceDate' => '2027-02-14', 'dueDate' => '2027-02-20']), 'a typed due date wins');
        $this->assertSame('2030-01-01', $this->invoiceMade(['invoiceDate' => '2027-02-14', 'dueDate' => '2030-01-01']), 'even a very late one');
        $this->assertSame('2027-02-14', $this->invoiceMade(['invoiceDate' => '2027-02-14', 'dueDate' => '2027-02-14']), 'even the invoice date itself');

        // the CSV
        $this->assertSame(['2027-03-18', '2027-03-18', '2027-03-18', '2027-03-18', '2027-02-02'], $this->invoicesImported([
            ['invoiceDate' => '2027-02-01'], ['invoiceDate' => '2027-02-01', 'dueDate' => ''], ['invoiceDate' => '2027-02-01', 'dueDate' => '  '], ['invoiceDate' => '2027-02-01', 'dueDate' => null], ['invoiceDate' => '2027-02-01', 'dueDate' => '2027-02-02'],
        ]));

        // the button that turns a sales order into an invoice, and the call the automation makes: an invoice dated today
        $res = $this->postJson('/api/crm/invoices/from-sales-order/' . $this->aSalesOrderWithLines(), [], $this->seller['h'])->assertCreated();
        $this->assertSame('2027-02-14', $res->json('data.invoiceDate'));
        $this->assertSame('2027-03-31', $res->json('data.dueDate'), 'the invoice date + 45 days; before this area it had no due date at all');
        $id = SalesDocuments::invoiceFromSalesOrder(DB::table('crm_sales_orders')->find($this->aSalesOrderWithLines()), self::T, $this->seller['id']);
        $this->assertSame('2027-03-31', DB::table('crm_invoices')->where('id', $id)->value('due_date'));
    }

    public function test_zero_days_makes_an_invoice_due_on_its_own_date(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => null, 'payment_days' => 0]);

        $this->assertSame('2027-02-01', $this->invoiceMade(['invoiceDate' => '2027-02-01']));
        $this->assertSame('2027-02-14', $this->invoiceMade());
        $res = $this->postJson('/api/crm/invoices/from-sales-order/' . $this->aSalesOrderWithLines(), [], $this->seller['h'])->assertCreated();
        $this->assertSame('2027-02-14', $res->json('data.dueDate'));
        $this->assertFalse($res->json('data.isOverdue'), 'due today is not overdue');
    }

    public function test_with_nothing_saved_every_invoice_route_leaves_exactly_what_the_request_made(): void
    {
        $this->forgetTerms(self::T);

        $this->assertNull($this->invoiceMade(['invoiceDate' => '2027-02-01']));
        $this->assertNull($this->invoiceMade());
        $this->assertSame('2027-02-20', $this->invoiceMade(['invoiceDate' => '2027-02-01', 'dueDate' => '2027-02-20']));
        $this->assertSame([null, null, null, '2027-02-02'], $this->invoicesImported([
            ['invoiceDate' => '2027-02-01'], ['invoiceDate' => '2027-02-01', 'dueDate' => ''], ['invoiceDate' => '2027-02-01', 'dueDate' => '   '], ['invoiceDate' => '2027-02-01', 'dueDate' => '2027-02-02'],
        ]), 'an import row is stored as the request made it: no date stays no date');

        $res = $this->postJson('/api/crm/invoices/from-sales-order/' . $this->aSalesOrderWithLines(), [], $this->seller['h'])->assertCreated();
        $this->assertNull($res->json('data.dueDate'), 'the button gave no due date before, and still gives none');
        $id = SalesDocuments::invoiceFromSalesOrder(DB::table('crm_sales_orders')->find($this->aSalesOrderWithLines()), self::T, $this->seller['id']);
        $this->assertNull(DB::table('crm_invoices')->where('id', $id)->value('due_date'));
    }

    public function test_an_invoice_edited_later_is_not_given_a_due_date(): void
    {
        $this->forgetTerms(self::T);
        $id = (int) $this->postJson('/api/crm/invoices', ['subject' => 'Old invoice', 'assignedTo' => $this->seller['id'], 'invoiceDate' => '2027-02-01'], $this->seller['h'])->assertCreated()->json('data.id');

        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => 45]);
        $this->putJson("/api/crm/invoices/{$id}", ['subject' => 'Old invoice, edited'], $this->seller['h'])->assertOk()->assertJsonPath('data.dueDate', null);
        $this->putJson("/api/crm/invoices/{$id}", ['dueDate' => '2027-02-25'], $this->seller['h'])->assertOk()->assertJsonPath('data.dueDate', '2027-02-25');
    }

    // ── the automation action that makes an invoice ──────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $params @return array<string, mixed> what the action reports, after checking it says what the invoice has */
    private function actionRun(array $params): array
    {
        $order = $this->aSalesOrderWithLines();
        $done = (new WorkflowActions())->run('create_invoice', $params, ['values' => [], 'ids' => ['sales_order' => $order]], (object) ['id' => 1, 'sub_institute_id' => self::T], (object) ['id' => 1, 'created_by' => $this->seller['id']]);
        $this->assertSame(DB::table('crm_invoices')->where('id', $done['invoice_id'])->value('due_date'), $done['due_date'], 'what the action reports is what the invoice has');

        return $done;
    }

    public function test_the_automation_action_keeps_the_days_of_its_own_workflow_and_asks_the_terms_otherwise(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => null, 'payment_days' => 45]);

        $this->assertSame('2027-03-16', $this->actionRun(['due_in_days' => 30])['due_date'], 'the recipe\'s own 30 days win over the organisation\'s 45');
        $this->assertSame('2027-02-14', $this->actionRun(['due_in_days' => 0])['due_date'], '0 is a number of its own too');
        $this->assertSame('2027-03-31', $this->actionRun([])['due_date'], 'a workflow with no number of its own gets the organisation\'s 45 days');

        $this->saveTerms(self::T, ['quote_valid_days' => null, 'payment_days' => null]);
        $this->assertNull($this->actionRun([])['due_date'], 'no number saved: no due date, as before');
    }

    public function test_with_nothing_saved_the_automation_action_does_what_it_always_did(): void
    {
        $this->forgetTerms(self::T);

        $this->assertSame('2027-03-16', $this->actionRun(['due_in_days' => 30])['due_date']);
        $this->assertNull($this->actionRun([])['due_date'], 'without its own days the invoice has no due date, as before');
    }

    // ── the organisation's own clock, month ends, the 29th of February ──────────────────────────────────────────────────────────

    public function test_a_document_made_near_midnight_counts_as_made_on_the_organisations_day(): void
    {
        $other = $this->sellerOf(self::T2);
        $this->setTimezone(self::T, 'Asia/Kolkata');
        $this->setTimezone(self::T2, 'America/Los_Angeles');
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => 45]);
        $this->saveTerms(self::T2, ['quote_valid_days' => 15, 'payment_days' => 45]);

        // 19:00 UTC on 14 Feb is 00:30 on the 15th in India and 11:00 on the 14th in Los Angeles
        $this->travelTo(CarbonImmutable::parse('2027-02-14 19:00:00', 'UTC'));

        $this->assertSame('2027-03-02', $this->quoteMade(), 'India: made on the 15th, valid till the 2nd of March');
        $this->assertSame('2027-03-01', $this->quoteMade([], $other), 'Los Angeles: made on the 14th, valid till the 1st of March');
        $this->assertSame('2027-04-01', $this->invoiceMade(), 'India: an invoice with no date is dated the 15th, due 45 days later');
        $this->assertSame('2027-03-31', $this->invoiceMade([], $other), 'Los Angeles: dated the 14th');
        $this->assertSame('2027-03-31', $this->invoiceMade(['invoiceDate' => '2027-02-14']), 'a date a person typed is used as it is, whatever the clock says');
    }

    public function test_month_ends_and_the_29th_of_february_are_worked_by_the_calendar(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 30, 'payment_days' => 30]);

        $this->assertSame('2027-03-02', $this->invoiceMade(['invoiceDate' => '2027-01-31']), '31 Jan + 30 days, February with 28 days');
        $this->assertSame('2028-03-01', $this->invoiceMade(['invoiceDate' => '2028-01-31']), '31 Jan + 30 days in a leap year');
        $this->assertSame('2028-03-30', $this->invoiceMade(['invoiceDate' => '2028-02-29']), 'from the 29th of February');
        $this->assertSame('2027-04-30', $this->invoiceMade(['invoiceDate' => '2027-03-31']), 'from a month end into a month with 30 days');
        $this->assertSame('2027-01-30', $this->invoiceMade(['invoiceDate' => '2026-12-31']), 'across the end of the year');

        // a year on, a person's sign-in of today is the one that works (the seller of the organisation, signed in again)
        $this->travelTo(CarbonImmutable::parse('2027-12-31 10:00:00', 'UTC'));
        $again = $this->sellerOf(self::T);
        $this->assertSame('2028-01-30', $this->quoteMade([], $again), 'a quote made on the last day of the year');
        $this->travelTo(CarbonImmutable::parse('2028-02-29 10:00:00', 'UTC'));
        $again = $this->sellerOf(self::T);
        $this->assertSame('2028-03-30', $this->quoteMade([], $again), 'a quote made on the 29th of February, valid for 30 days');
    }

    // ── isolation between organisations ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_organisations_terms_never_reach_another(): void
    {
        $other = $this->sellerOf(self::T2);
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => 45]);

        $this->assertSame('2027-03-01', $this->quoteMade(), 'T has saved 15 days');
        $this->assertNull($this->quoteMade([], $other), 'T2 has saved nothing: its quote has no date');
        $this->assertNull($this->invoiceMade(['invoiceDate' => '2027-02-14'], $other), 'T2\'s invoice has no due date');
        $this->assertSame('2027-03-31', $this->invoiceMade(['invoiceDate' => '2027-02-14']));

        $this->saveTerms(self::T2, ['quote_valid_days' => 90, 'payment_days' => 10]);
        $this->assertSame('2027-05-15', $this->quoteMade([], $other), 'T2 saved 90 days');
        $this->assertSame('2027-02-24', $this->invoiceMade(['invoiceDate' => '2027-02-14'], $other));
        $this->assertSame('2027-03-01', $this->quoteMade(), 'and T is where it was');
        $this->assertSame('2027-03-31', $this->invoiceMade(['invoiceDate' => '2027-02-14']));

        // a CSV import is the organisation of the person who sent it
        $this->assertSame(['2027-03-01'], $this->quotesImported([[]]));
        $this->assertSame(['2027-03-18'], $this->invoicesImported([['invoiceDate' => '2027-02-01']]));
    }

    public function test_a_version_that_starts_on_a_later_day_does_not_fill_anything_before_it(): void
    {
        $this->forgetTerms(self::T);
        (new PolicyStore())->append(self::T, SalesTerms::AREA, Scope::ORGANISATION, '', Version::SET, ['quote_valid_days' => 15, 'payment_days' => 45], '2027-03-01', self::DOC_LONG_AGO, null, 1);

        $this->assertNull($this->quoteMade(), 'before its day: nothing saved yet');
        $this->assertNull($this->invoiceMade(['invoiceDate' => '2027-02-14']));

        $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00:00', 'UTC'));
        $this->assertSame('2027-03-16', $this->quoteMade(), 'on its day it applies');
        $this->assertSame('2027-03-31', $this->invoiceMade(['invoiceDate' => '2027-02-14']), '14 Feb + 45 days: the invoice date + the days, wherever today is');
    }
}
