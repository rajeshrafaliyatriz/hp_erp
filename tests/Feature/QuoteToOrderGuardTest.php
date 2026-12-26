<?php

namespace Tests\Feature;

use App\Domain\Crm\Sales\OrderAlreadyExists;
use App\Domain\Crm\Sales\SalesDocuments;
use App\Domain\Gtm\Workflows\StepSkipped;
use App\Domain\Gtm\Workflows\WorkflowActions;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsDocumentNumbersWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * ONE live sales order per quote (chain effort, W1), and the rules around turning a quote into an order.
 *
 *   - `SalesDocuments::salesOrderFromQuote` locks the quote's row first and throws `OrderAlreadyExists` (carrying the order that is there) when a live, not deleted, order of the same organisation
 *     already exists. It carries NO stage or line rule: the automation has its own, and the document-numbers ledger names that method.
 *   - `POST /api/crm/sales-orders/from-quote/{id}` says 422 (the words name the order, its id is in the body) for a quote that already has its live order (a cancelled one does not count), whatever stage the quote is in now; refuses Rejected and
 *     Expired quotes and quotes with no line items with a 422; and lets Draft, Sent, Accepted, Revised (and any stage an organisation added, or none) through.
 *   - the `create_sales_order` workflow action records "skipped" when the order appears between its own check and the conversion.
 *   - `GET /api/crm/quotes/{id}` tells which order the quote has led to (`salesOrderId`, null when none) and `GET /api/crm/quotes?without_order=1` leaves out the quotes that have one.
 *
 * Which KIND of check this is: a feature test on in-memory sqlite, every table from the real migration files (the world of WiringLedgerDocumentNumbersTest), real users with real rights. SQLite ignores
 * `lockForUpdate`, so the RACE between two presses is not proved here (the caller's two-process check on dev proves it); what is proved here is the sequential refusal, the code's order (the lock is
 * the first thing the transaction asks) and, with a query listener that makes the order appear after the first check, that every caller copes with the guard firing late.
 */
class QuoteToOrderGuardTest extends TestCase
{
    use BuildsDocumentNumbersWorld;
    use BuildsFactsWorld;
    use BuildsLeadsWorld;

    private const QUOTES = '/module/crm/sales/quotes';

    private const ORDERS = '/module/crm/sales/sales-orders';

    /** @var array{id: int, h: array<string, string>} a person of T who may view and add on the two screens */
    private array $seller;

    private int $org;

    private int $seed = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();

        // the real files, in an order that satisfies their foreign keys (the same list the document-numbers ledger test builds)
        foreach (['2026_11_24_080100_create_crm_tax_rates_table', '2026_11_24_080200_create_crm_products_table'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        $this->buildDocumentNumbersWorld();
        foreach ([
            '2026_11_24_080500_create_crm_opportunity_products_table',
            '2026_11_24_080800_create_crm_quote_line_items_table',
            '2026_11_24_082500_create_crm_sales_order_line_items_table',
            '2026_11_24_082900_create_crm_invoice_line_items_table',
            '2026_11_30_080100_add_payment_tracking_to_crm_invoices_table',
            '2026_11_24_083000_create_crm_order_to_cash_status_history_tables',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 771, 'menu_name' => 'Quotes', 'access_link' => self::QUOTES],
            ['id' => 772, 'menu_name' => 'Sales Orders', 'access_link' => self::ORDERS],
        ]);
        $this->seller = $this->user([self::QUOTES => ['view', 'add', 'edit'], self::ORDERS => ['view', 'add', 'edit']], self::T);
        $this->org = $this->makeOrganization(self::T);
    }

    // ---- helpers ----

    /** A quote of an organisation, with one line unless told otherwise. @param array<string, mixed> $over */
    private function quote(array $over = [], bool $withLine = true, int $tenant = self::T): int
    {
        $id = $this->document('quote', $tenant, 'QT-GUARD' . str_pad((string) ++$this->seed, 4, '0', STR_PAD_LEFT), $over + ['organization_id' => $this->org, 'currency' => 'INR', 'assigned_to' => $this->seller['id'], 'quote_stage' => 'Draft']);
        if ($withLine) {
            DB::table('crm_quote_line_items')->insert(['quote_id' => $id, 'description' => 'ScholarClone', 'quantity' => 2, 'unit_price' => 500, 'line_total' => 1000, 'sequence_no' => 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('crm_quotes')->where('id', $id)->update(['subtotal' => 1000, 'total' => 1000]);
        }

        return $id;
    }

    /** @return \Illuminate\Testing\TestResponse */
    private function convert(int $quote)
    {
        return $this->postJson('/api/crm/sales-orders/from-quote/' . $quote, [], $this->seller['h']);
    }

    private function liveOrders(int $quote, int $tenant = self::T): int
    {
        return DB::table('crm_sales_orders')->where('sub_institute_id', $tenant)->where('quote_id', $quote)->whereNull('deleted_at')->count();
    }

    /** Make an order for this quote appear right after the first question asked about the quote's orders: the moment between "no order yet" and "make one" that a second press can land in. */
    private function orderAppearsAfterTheFirstCheck(int $quote): \Closure
    {
        $fired = false;
        $raced = 0;
        DB::listen(function ($query) use ($quote, &$fired, &$raced) {
            if (! $fired && str_contains($query->sql, 'from "crm_sales_orders"') && str_contains($query->sql, '"quote_id"') && in_array((string) $quote, array_map('strval', $query->bindings), true)) {
                $fired = true;
                $raced = (int) DB::table('crm_sales_orders')->insertGetId(['so_no' => 'SO-RACE-' . $quote, 'subject' => 'Made a moment ago', 'quote_id' => $quote, 'sub_institute_id' => self::T, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        return function () use (&$raced): int {
            return $raced;
        };
    }

    // ---- the guard in SalesDocuments ----

    public function test_a_quote_that_already_has_a_live_order_is_refused_with_the_order_it_has_and_a_second_quote_is_not_touched(): void
    {
        $quote = $this->quote(withLine: false);   // the domain method has no line rule: a bare quote converts
        $other = $this->quote();

        $first = SalesDocuments::salesOrderFromQuote(DB::table('crm_quotes')->find($quote), self::T, $this->seller['id']);

        try {
            SalesDocuments::salesOrderFromQuote(DB::table('crm_quotes')->find($quote), self::T, $this->seller['id']);
            $this->fail('a second order for the same quote must be refused');
        } catch (OrderAlreadyExists $e) {
            $this->assertSame($first, $e->salesOrderId, 'it carries the order that is there');
            $this->assertSame($quote, $e->quoteId);
        }
        $this->assertSame(1, $this->liveOrders($quote), 'still exactly one live order');

        $this->assertGreaterThan(0, SalesDocuments::salesOrderFromQuote(DB::table('crm_quotes')->find($other), self::T, $this->seller['id']), 'another quote converts normally');
        $this->assertSame(1, $this->liveOrders($other));
    }

    public function test_a_deleted_order_does_not_count_and_an_order_of_another_organisation_does_not_count(): void
    {
        $quote = $this->quote();
        $first = SalesDocuments::salesOrderFromQuote(DB::table('crm_quotes')->find($quote), self::T, $this->seller['id']);

        DB::table('crm_sales_orders')->where('id', $first)->update(['deleted_at' => now()]);
        $this->assertNull(SalesDocuments::liveOrderFor(self::T, $quote), 'a deleted order is not "the order"');
        $second = SalesDocuments::salesOrderFromQuote(DB::table('crm_quotes')->find($quote), self::T, $this->seller['id']);
        $this->assertNotSame($first, $second, 'the quote may be converted again once its order is deleted');

        // an older duplicate (two live orders for one quote, from before the guard) is answered with the OLDEST live one
        DB::table('crm_sales_orders')->insert(['so_no' => 'SO-LEGACY-DUPLICATE', 'subject' => 'An older duplicate', 'quote_id' => $quote, 'sub_institute_id' => self::T, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame($second, SalesDocuments::liveOrderFor(self::T, $quote), 'the lowest live id');

        // an order row of ANOTHER organisation that names this quote id is not this organisation's order
        $foreign = $this->quote();
        DB::table('crm_sales_orders')->insert(['so_no' => 'SO-OTHER', 'subject' => 'Not ours', 'quote_id' => $foreign, 'sub_institute_id' => self::T2, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(SalesDocuments::liveOrderFor(self::T, $foreign));
        $this->assertGreaterThan(0, SalesDocuments::salesOrderFromQuote(DB::table('crm_quotes')->find($foreign), self::T, $this->seller['id']));
    }

    public function test_the_lock_is_the_first_thing_the_conversion_asks_and_it_comes_before_the_check_and_the_insert(): void
    {
        // The in-memory database cannot hold a row lock, so the order of the code is pinned instead: lock the quote, look for its order, only then write.
        $code = '';
        foreach (token_get_all((string) file_get_contents(base_path('app/Domain/Crm/Sales/SalesDocuments.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $from = strpos($code, 'function salesOrderFromQuote(');
        $to = strpos($code, 'function invoiceFromSalesOrder(');
        $this->assertNotFalse($from);
        $this->assertNotFalse($to);
        $body = substr($code, (int) $from, (int) $to - (int) $from);

        $lock = strpos($body, 'lockForUpdate()');
        $check = strpos($body, 'liveOrderFor(');
        $write = strpos($body, 'insertGetId(');
        $this->assertNotFalse($lock, 'the conversion locks the quote');
        $this->assertNotFalse($check);
        $this->assertNotFalse($write);
        $this->assertTrue($lock < $check && $check < $write, 'lock, then look for the order, then write');
        $this->assertSame(1, preg_match('~DB::transaction\(function \([^)]*\)[^{]*\{\s*(?://[^\n]*\s*)*DB::table\(\'crm_quotes\'\)~', $body), 'the lock is the first statement of the transaction');
    }

    // ---- the screen's conversion ----

    public function test_a_quote_with_lines_becomes_one_order_and_every_further_press_is_a_422_that_names_it_whatever_the_stage_is_now(): void
    {
        $quote = $this->quote();

        $made = $this->convert($quote)->assertCreated();
        $order = (int) $made->json('data.id');
        $this->assertSame($quote, (int) DB::table('crm_sales_orders')->where('id', $order)->value('quote_id'));

        $number = (string) DB::table('crm_sales_orders')->where('id', $order)->value('so_no');
        $again = $this->convert($quote);
        $again->assertStatus(422)->assertJsonPath('status', 0)->assertJsonPath('message', 'This Quote already has Sales Order ' . $number . '. Cancel or delete it to make a new one.')->assertJsonPath('data.salesOrderId', (string) $order);
        $this->assertSame(1, $this->liveOrders($quote), 'the second press made nothing');

        // said first: a quote that has an order is "already converted" even after somebody rejected or expired it
        foreach (['Accepted', 'Rejected', 'Expired'] as $stage) {
            DB::table('crm_quotes')->where('id', $quote)->update(['quote_stage' => $stage]);
            $this->convert($quote)->assertStatus(422)->assertJsonPath('data.salesOrderId', (string) $order);
        }
        $this->assertSame(1, $this->liveOrders($quote));
    }

    public function test_an_order_that_appears_between_the_checks_and_the_conversion_is_still_a_422_that_names_it(): void
    {
        $quote = $this->quote();
        $raced = $this->orderAppearsAfterTheFirstCheck($quote);

        $response = $this->convert($quote);

        $response->assertStatus(422)->assertJsonPath('data.salesOrderId', (string) $raced());
        $this->assertGreaterThan(0, $raced(), 'the listener really made the order after the first check');
        $this->assertSame(1, $this->liveOrders($quote), 'the guard inside the transaction stopped the second order');
    }

    public function test_a_cancelled_order_does_not_count_so_the_quote_is_offered_and_converted_again(): void
    {
        $quote = $this->quote();
        $first = (int) $this->convert($quote)->assertCreated()->json('data.id');
        $this->convert($quote)->assertStatus(422);

        DB::table('crm_sales_orders')->where('id', $first)->update(['so_stage' => 'Cancelled']);
        $this->assertNull(SalesDocuments::liveOrderFor(self::T, $quote), 'a cancelled order is not "the order"');
        $this->getJson('/api/crm/quotes/' . $quote, $this->seller['h'])->assertOk()->assertJsonPath('data.salesOrderId', null);
        $offered = collect($this->getJson('/api/crm/quotes?without_order=1&per_page=100', $this->seller['h'])->assertOk()->json('data.items'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains($quote, $offered, 'a quote whose only order was cancelled is offered by the "Create from Quote" picker again');

        $second = (int) $this->convert($quote)->assertCreated()->json('data.id');
        $this->assertNotSame($first, $second);
        $this->assertSame($second, SalesDocuments::liveOrderFor(self::T, $quote));
        $this->convert($quote)->assertStatus(422)->assertJsonPath('data.salesOrderId', (string) $second);
    }

    public function test_a_rejected_or_an_expired_quote_and_a_quote_without_lines_are_refused_with_a_422_and_make_no_order(): void
    {
        foreach (['Rejected' => 'A rejected quote cannot be turned into an order.', 'Expired' => 'An expired quote cannot be turned into an order. Change its stage first.', 'rejected' => 'A rejected quote cannot be turned into an order.'] as $stage => $message) {
            $quote = $this->quote(['quote_stage' => $stage]);
            $this->convert($quote)->assertStatus(422)->assertJsonPath('message', $message);
            $this->assertSame(0, $this->liveOrders($quote), "{$stage}: no order was made");
        }

        $empty = $this->quote(withLine: false);
        $this->convert($empty)->assertStatus(422)->assertJsonPath('message', 'This quote has no line items, so there is nothing to order. Add the products first.');
        $this->assertSame(0, $this->liveOrders($empty));
    }

    public function test_draft_sent_accepted_revised_and_a_stage_nobody_listed_may_be_converted(): void
    {
        foreach (['Draft', 'Sent', 'Accepted', 'Revised', 'Created', null] as $stage) {
            $quote = $this->quote(['quote_stage' => $stage]);
            $this->convert($quote)->assertCreated();
            $this->assertSame(1, $this->liveOrders($quote), 'stage ' . var_export($stage, true));
        }
    }

    public function test_a_quote_of_another_organisation_is_not_found(): void
    {
        $foreign = $this->quote([], true, self::T2);

        $this->convert($foreign)->assertStatus(404);
        $this->assertSame(0, $this->liveOrders($foreign, self::T2));
    }

    // ---- the automation ----

    public function test_the_create_sales_order_action_skips_a_quote_whose_order_appears_after_its_own_check(): void
    {
        $quote = $this->quote(['quote_stage' => 'Accepted']);
        $raced = $this->orderAppearsAfterTheFirstCheck($quote);
        $run = (object) ['id' => 1, 'sub_institute_id' => self::T];
        $workflow = (object) ['id' => 1, 'created_by' => $this->seller['id']];

        try {
            (new WorkflowActions())->run('create_sales_order', ['required_stage' => 'Accepted'], ['values' => [], 'ids' => ['quote' => $quote]], $run, $workflow);
            $this->fail('the step must be skipped, not completed');
        } catch (StepSkipped $e) {
            $this->assertSame('A Sales Order already exists for this Quote.', $e->getMessage());
        }
        $this->assertGreaterThan(0, $raced(), 'the order really appeared after the action\'s own check');
        $this->assertSame(1, $this->liveOrders($quote), 'the action made no second order');
    }

    public function test_the_create_sales_order_action_still_makes_the_order_once_and_skips_the_next_time(): void
    {
        $quote = $this->quote(['quote_stage' => 'Accepted']);
        $run = (object) ['id' => 1, 'sub_institute_id' => self::T];
        $workflow = (object) ['id' => 1, 'created_by' => $this->seller['id']];
        $ctx = ['values' => [], 'ids' => ['quote' => $quote]];

        $result = (new WorkflowActions())->run('create_sales_order', ['required_stage' => 'Accepted'], $ctx, $run, $workflow);
        $this->assertSame($quote, $result['quote_id']);
        $this->assertSame(SalesDocuments::liveOrderFor(self::T, $quote), $result['sales_order_id']);

        $this->expectException(StepSkipped::class);
        (new WorkflowActions())->run('create_sales_order', ['required_stage' => 'Accepted'], $ctx, $run, $workflow);
    }

    // ---- what the quote page and the picker read ----

    public function test_the_quote_says_which_order_it_has_led_to_and_null_when_there_is_none(): void
    {
        $quote = $this->quote();

        $this->getJson('/api/crm/quotes/' . $quote, $this->seller['h'])->assertOk()->assertJsonPath('data.salesOrderId', null)->assertJsonPath('data.id', (string) $quote);

        $order = (int) $this->convert($quote)->assertCreated()->json('data.id');
        $this->getJson('/api/crm/quotes/' . $quote, $this->seller['h'])->assertOk()->assertJsonPath('data.salesOrderId', (string) $order);

        DB::table('crm_sales_orders')->where('id', $order)->update(['deleted_at' => now()]);
        $this->getJson('/api/crm/quotes/' . $quote, $this->seller['h'])->assertOk()->assertJsonPath('data.salesOrderId', null);
    }

    public function test_the_quote_still_draws_when_the_order_lookup_cannot_be_answered(): void
    {
        $quote = $this->quote();
        \Illuminate\Support\Facades\Schema::withoutForeignKeyConstraints(fn () => \Illuminate\Support\Facades\Schema::drop('crm_sales_orders'));

        $this->getJson('/api/crm/quotes/' . $quote, $this->seller['h'])->assertOk()->assertJsonPath('data.id', (string) $quote)->assertJsonPath('data.salesOrderId', null);
    }

    public function test_without_order_leaves_out_the_quotes_that_have_a_live_order_and_nothing_else(): void
    {
        $converted = $this->quote(['subject' => 'Converted']);
        $open = $this->quote(['subject' => 'Open']);
        $deletedOrder = $this->quote(['subject' => 'Order deleted']);
        $foreignOrder = $this->quote(['subject' => 'Other organisation has an order row']);
        $this->convert($converted)->assertCreated();
        $gone = (int) $this->convert($deletedOrder)->assertCreated()->json('data.id');
        DB::table('crm_sales_orders')->where('id', $gone)->update(['deleted_at' => now()]);
        DB::table('crm_sales_orders')->insert(['so_no' => 'SO-OTHER-1', 'subject' => 'Not ours', 'quote_id' => $foreignOrder, 'sub_institute_id' => self::T2, 'created_at' => now(), 'updated_at' => now()]);

        $names = fn (string $query) => collect($this->getJson('/api/crm/quotes' . $query, $this->seller['h'])->assertOk()->json('data.items'))->pluck('subject')->sort()->values()->all();

        $this->assertSame(['Converted', 'Open', 'Order deleted', 'Other organisation has an order row'], $names('?per_page=100'), 'no filter: every quote, as before');
        $this->assertSame(['Open', 'Order deleted', 'Other organisation has an order row'], $names('?without_order=1&per_page=100'));
        $this->assertSame(['Open', 'Order deleted', 'Other organisation has an order row'], $names('?without_order=true&per_page=100'));
        $this->assertSame(['Converted', 'Open', 'Order deleted', 'Other organisation has an order row'], $names('?without_order=0&per_page=100'), 'a false value is no filter');
        $this->assertSame(['Converted', 'Open', 'Order deleted', 'Other organisation has an order row'], $names('?without_order=false&per_page=100'), 'the word false is no filter either');
        $this->assertSame(['Open'], $names('?without_order=1&search=Open&per_page=100'), 'it composes with the other filters');
        $this->assertSame($open, (int) collect($this->getJson('/api/crm/quotes?without_order=1&search=Open', $this->seller['h'])->json('data.items'))->first()['id']);
    }
}
