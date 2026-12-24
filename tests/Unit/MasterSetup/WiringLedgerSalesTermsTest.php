<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Sales\QuoteBuilder;
use App\Domain\Crm\Sales\QuoteSweep;
use App\Domain\Crm\Sales\SalesDocuments;
use App\Domain\Gtm\Workflows\WorkflowActions;
use App\Domain\MasterSetup\Areas\SalesTermsArea;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Http\Controllers\Api\Crm\CrmInvoiceController;
use App\Http\Controllers\Api\Crm\CrmQuoteController;
use App\Services\Crm\SalesTerms;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsDocumentNumbersWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsSalesTermsWorld;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Quote and invoice terms (the twin of `WiringLedgerDocumentNumbersTest`).
 *
 * Each setting names the `Class::method` list that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are values a person could
 * really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite, the real migration files, real users with real rights): the lookups (`SalesTerms::for`, `::quoteValidTill`,
 * `::fillValidTill`, `::expiresQuotes`, `::invoiceDueDate`, `::fillDueDate`), every route that makes a quote or an invoice (`POST /api/crm/quotes` and `/invoices`, the two CSV imports,
 * `POST /api/crm/invoices/from-sales-order/{id}`), the conversion and the automation action that call it (`SalesDocuments::invoiceFromSalesOrder`, `WorkflowActions::createInvoice`), the quote
 * the automation prepares from an opportunity (`QuoteBuilder`) and the daily check (`QuoteSweep::run`). Each is asked for ONE new document, or one pass, from a clean start.
 *
 * What is flipped: the number of days for quotes between 15 and "none" (an empty box is a choice a person can save, and it is what turns the daily check off), and the days for invoices between
 * 45 and "none". A second test flips each number between two NUMBERS and shows the date follows it through every route.
 *
 * The organisation under test is T (the facts world's). "Today" is 14 Feb 2027, whatever day this runs on.
 */
class WiringLedgerSalesTermsTest extends TestCase
{
    use BuildsDocumentNumbersWorld;
    use BuildsFactsWorld;
    use BuildsLeadsWorld;
    use BuildsSalesTermsWorld;

    private SalesTermsArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSalesTermsWorld();
        $this->area = new SalesTermsArea();
    }

    protected function tearDown(): void
    {
        $this->finishSalesTermsWorld();
        parent::tearDown();
    }

    // ── the world: a clean start and a version ────────────────────────────────────────────────────────────────────────────────────

    /** No document of the three kinds: every observation starts from the same place. */
    private function fresh(): void
    {
        Schema::withoutForeignKeyConstraints(function () {
            foreach (['crm_quote_status_history', 'crm_invoice_line_items', 'crm_sales_order_line_items', 'crm_quote_line_items', 'crm_invoices', 'crm_sales_orders', 'crm_quotes'] as $table) {
                DB::table($table)->delete();
            }
        });
    }

    /** Ask something of one fresh start. @param callable(): mixed $ask */
    private function afresh(callable $ask): mixed
    {
        $this->fresh();

        return $ask();
    }

    /** The terms a flip starts from: both numbers set, one of them set to `$value`. @return array<string, mixed> */
    private function payloadWith(string $key, mixed $value): array
    {
        return ['quote_valid_days' => 15, 'payment_days' => 45, $key => $value];
    }

    /** Save a payload as the organisation's own version (cleaned by the area itself, replacing any earlier flip). */
    private function saved(array $payload): void
    {
        $this->saveTerms(self::T, $payload);
        $this->assertSame('organisation', (new SalesTerms())->for(self::T)['source'], 'the flipped version is read through the organisation level');
    }

    // ── the readers, each making ONE document the way a person or the automation does ───────────────────────────────────────────

    private function viaQuoteStore(): ?string
    {
        $res = $this->postJson('/api/crm/quotes', ['subject' => 'Quote', 'assignedTo' => $this->seller['id']], $this->seller['h'])->assertCreated();

        return $res->json('data.validTill');
    }

    private function viaQuoteImport(): ?string
    {
        // the quote import (unlike the sales order import) does not default the two amounts, so a CSV row carries them: that is how the import is today
        $row = ['subject' => 'Quote', 'assignedTo' => $this->seller['id'], 'shippingHandlingAmount' => 0, 'adjustment' => 0];
        $this->postJson('/api/crm/quotes/import', ['rows' => [$row]], $this->seller['h'])->assertOk()->assertJsonPath('data.created', 1);

        return DB::table('crm_quotes')->orderByDesc('id')->value('valid_till');
    }

    private function viaQuoteFromOpportunity(): ?string
    {
        $made = QuoteBuilder::fromOpportunity(DB::table('crm_opportunities')->find($this->opportunity), self::T, $this->seller['id'], $this->seller['id']);
        $this->assertTrue($made['ok'], json_encode($made));

        return DB::table('crm_quotes')->where('id', $made['quote_id'])->value('valid_till');
    }

    /** The daily check: a Sent quote that was valid till yesterday, and what stage it is in after one pass. */
    private function viaSweep(): string
    {
        $id = $this->aQuoteRow(['quote_stage' => 'Sent', 'valid_till' => '2027-02-13']);
        QuoteSweep::run();

        return (string) DB::table('crm_quotes')->where('id', $id)->value('quote_stage');
    }

    private function viaInvoiceStore(): ?string
    {
        $res = $this->postJson('/api/crm/invoices', ['subject' => 'Invoice', 'assignedTo' => $this->seller['id'], 'invoiceDate' => '2027-02-14'], $this->seller['h'])->assertCreated();

        return $res->json('data.dueDate');
    }

    private function viaInvoiceImport(): ?string
    {
        $row = ['subject' => 'Invoice', 'assignedTo' => $this->seller['id'], 'invoiceDate' => '2027-02-14', 'shippingHandlingAmount' => 0, 'adjustment' => 0];
        $this->postJson('/api/crm/invoices/import', ['rows' => [$row]], $this->seller['h'])->assertOk()->assertJsonPath('data.created', 1);

        return DB::table('crm_invoices')->orderByDesc('id')->value('due_date');
    }

    private function viaInvoiceFromSalesOrder(): ?string
    {
        $res = $this->postJson('/api/crm/invoices/from-sales-order/' . $this->aSalesOrderWithLines(), [], $this->seller['h'])->assertCreated();

        return $res->json('data.dueDate');
    }

    private function viaInvoiceFromSalesOrderDocument(): ?string
    {
        $id = SalesDocuments::invoiceFromSalesOrder(DB::table('crm_sales_orders')->find($this->aSalesOrderWithLines()), self::T, $this->seller['id']);

        return DB::table('crm_invoices')->where('id', $id)->value('due_date');
    }

    /** The automation action that makes an invoice, with no number of days of its own: the date it reports is the date the invoice has. */
    private function viaWorkflowAction(): ?string
    {
        $order = $this->aSalesOrderWithLines();
        $done = (new WorkflowActions())->run('create_invoice', [], ['values' => [], 'ids' => ['sales_order' => $order]], (object) ['id' => 1, 'sub_institute_id' => self::T], (object) ['id' => 1, 'created_by' => $this->seller['id']]);
        $this->assertSame(DB::table('crm_invoices')->where('id', $done['invoice_id'])->value('due_date'), $done['due_date'], 'what the action reports is what the invoice has');

        return $done['due_date'];
    }

    // ── the cases ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B and every reader the setting names with what it is asked
     *
     * @return array<string, array{a: mixed, b: mixed, readers: array<string, callable(): mixed>}>
     */
    private function cases(bool $twoNumbers = false): array
    {
        $terms = SalesTerms::class;
        $one = fn (callable $make): callable => fn () => $this->afresh($make);
        $day = '2027-02-14';

        $quoteReaders = [
            $terms . '::for' => fn () => (new SalesTerms())->for(self::T)['quote_valid_days'],
            $terms . '::quoteValidTill' => fn () => (new SalesTerms())->quoteValidTill(self::T, $day),
            $terms . '::fillValidTill' => fn () => (new SalesTerms())->fillValidTill(self::T, null, $day),
            $terms . '::expiresQuotes' => fn () => (new SalesTerms())->expiresQuotes(self::T),
            CrmQuoteController::class . '::store' => $one(fn () => $this->viaQuoteStore()),
            CrmQuoteController::class . '::import' => $one(fn () => $this->viaQuoteImport()),
            QuoteBuilder::class . '::fromOpportunity' => $one(fn () => $this->viaQuoteFromOpportunity()),
            QuoteSweep::class . '::run' => $one(fn () => $this->viaSweep()),
        ];
        $invoiceReaders = [
            $terms . '::for' => fn () => (new SalesTerms())->for(self::T)['payment_days'],
            $terms . '::invoiceDueDate' => fn () => (new SalesTerms())->invoiceDueDate(self::T, $day),
            $terms . '::fillDueDate' => fn () => (new SalesTerms())->fillDueDate(self::T, null, $day),
            CrmInvoiceController::class . '::store' => $one(fn () => $this->viaInvoiceStore()),
            CrmInvoiceController::class . '::import' => $one(fn () => $this->viaInvoiceImport()),
            CrmInvoiceController::class . '::fromSalesOrder' => $one(fn () => $this->viaInvoiceFromSalesOrder()),
            SalesDocuments::class . '::invoiceFromSalesOrder' => $one(fn () => $this->viaInvoiceFromSalesOrderDocument()),
            WorkflowActions::class . '::createInvoice' => $one(fn () => $this->viaWorkflowAction()),
        ];

        if ($twoNumbers) {
            // between two numbers the daily check and the yes-or-no lookups answer the same: the sweep acts on a saved number, whatever it is
            unset($quoteReaders[$terms . '::expiresQuotes'], $quoteReaders[QuoteSweep::class . '::run']);
        }

        return [
            // 15 days or none: with a number the quote has a date and the daily check marks it Expired; with none it has no date and nothing is marked
            'quote_valid_days' => ['a' => 15, 'b' => $twoNumbers ? 30 : null, 'readers' => $quoteReaders],
            // 45 days or none: with a number an invoice has a due date, with none it has none unless one is typed
            'payment_days' => ['a' => 45, 'b' => $twoNumbers ? 0 : null, 'readers' => $invoiceReaders],
        ];
    }

    // ── the tests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertCount(2, $declared);
        $this->assertContains('quote_valid_days', $declared);
        $this->assertContains('payment_days', $declared);
    }

    public function test_each_setting_is_flipped_through_exactly_the_readers_it_names(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }

        foreach ($this->cases() as $key => $case) {
            $named = $byKey[$key]->readers;
            $flipped = array_keys($case['readers']);
            sort($named);
            sort($flipped);

            $this->assertSame($named, $flipped, "{$key}: every reader it names is flipped here, and nothing is flipped that it does not name");
        }
    }

    public function test_every_reader_a_setting_names_exists(): void
    {
        foreach ($this->area->settings() as $setting) {
            $this->assertNotSame([], $setting->readers, "{$setting->key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(SalesTermsArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new SalesTermsArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        $case = $this->cases()[$key];

        foreach ($case['readers'] as $reader => $observe) {
            $this->saved($this->payloadWith($key, $case['a']));
            $withA = $observe();
            $this->saved($this->payloadWith($key, $case['b']));
            $withB = $observe();

            $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($case['a']) . ' or ' . json_encode($case['b']) . " gives the same answer from {$reader}: nothing reads it");
        }
    }

    #[DataProvider('settingKeys')]
    public function test_a_different_number_gives_a_different_date_through_every_place_that_makes_a_date(string $key): void
    {
        $case = $this->cases(true)[$key];

        foreach ($case['readers'] as $reader => $observe) {
            $this->saved($this->payloadWith($key, $case['a']));
            $withA = $observe();
            $this->saved($this->payloadWith($key, $case['b']));
            $withB = $observe();

            $this->assertNotNull($withA, "{$reader} with " . json_encode($case['a']) . ' gives a date');
            $this->assertNotEquals($withA, $withB, "{$key} {$case['a']} or {$case['b']} gives the same date from {$reader}");
        }
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => $case) {
            foreach ($case['readers'] as $reader => $observe) {
                $this->saved($this->payloadWith($key, $case['a']));
                $first = $observe();
                $this->saved($this->payloadWith($key, $case['a']));

                $this->assertEquals($first, $observe(), "{$key} through {$reader}: the reader is steady for one value");
            }
        }
    }

    public function test_the_dates_every_creation_path_makes_with_15_and_45_days_are_the_hand_worked_ones(): void
    {
        $this->saved(['quote_valid_days' => 15, 'payment_days' => 45]);
        $this->fresh();

        // today is 14 Feb 2027 (15:30 on the organisation's clock): + 15 days is 1 March, and an invoice dated the 14th + 45 days is 31 March
        $this->assertSame('2027-03-01', $this->viaQuoteStore());
        $this->assertSame('2027-03-01', $this->viaQuoteImport());
        $this->assertSame('2027-03-01', $this->viaQuoteFromOpportunity());
        $this->assertSame('2027-03-31', $this->viaInvoiceStore());
        $this->assertSame('2027-03-31', $this->viaInvoiceImport());
        $this->assertSame('2027-03-31', $this->viaInvoiceFromSalesOrder());
        $this->assertSame('2027-03-31', $this->viaInvoiceFromSalesOrderDocument());
        $this->assertSame('2027-03-31', $this->viaWorkflowAction());
    }

    public function test_nothing_saved_every_creation_path_makes_no_date_and_the_daily_check_moves_nothing(): void
    {
        $this->forgetTerms(self::T);
        $this->fresh();
        $this->assertSame('default', (new SalesTerms())->for(self::T)['source']);

        foreach (['quote store' => fn () => $this->viaQuoteStore(), 'quote import' => fn () => $this->viaQuoteImport(), 'quote from an opportunity' => fn () => $this->viaQuoteFromOpportunity(),
            'invoice store' => fn () => $this->viaInvoiceStore(), 'invoice import' => fn () => $this->viaInvoiceImport(), 'invoice from a sales order' => fn () => $this->viaInvoiceFromSalesOrder(),
            'invoice from a sales order, by the automation' => fn () => $this->viaInvoiceFromSalesOrderDocument(), 'the automation action' => fn () => $this->viaWorkflowAction()] as $path => $make) {
            $this->assertNull($make(), "{$path}: no date until the organisation saves a number");
        }
        $this->assertSame('Sent', $this->viaSweep(), 'a quote past its date keeps its stage');
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"crm.sales_terms"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerSalesTermsTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
