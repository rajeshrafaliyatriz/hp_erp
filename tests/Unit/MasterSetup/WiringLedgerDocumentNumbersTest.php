<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Sales\QuoteBuilder;
use App\Domain\Crm\Sales\SalesDocuments;
use App\Domain\MasterSetup\Areas\DocumentNumbersArea;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Http\Controllers\Api\Crm\CrmInvoiceController;
use App\Http\Controllers\Api\Crm\CrmQuoteController;
use App\Http\Controllers\Api\Crm\CrmSalesOrderController;
use App\Services\Crm\DocumentNumbers;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsDocumentNumbersWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Document numbers (the twin of `WiringLedgerCredentialRemindersTest`).
 *
 * Each setting names the `Class::method` list that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are values a person could
 * really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite, the real migration files, real users with real rights): the lookup and the counter (`DocumentNumbers::policy`, `::claim`,
 * `::peek`), and every route that makes a document: `POST /api/crm/invoices`, `/quotes`, `/sales-orders`, the three CSV imports, `POST /api/crm/invoices/from-sales-order/{id}` and
 * `/sales-orders/from-quote/{id}`, the two conversions the automation calls (`SalesDocuments`) and the quote it prepares from an opportunity (`QuoteBuilder`). Each is asked for ONE new document of
 * its kind, from a clean start, and what it is asked about is the number the document was saved with.
 *
 * The organisation under test is T (the facts world's). "Today" is 14 Feb 2027 (the financial year 2026-27), whatever day this runs on.
 */
class WiringLedgerDocumentNumbersTest extends TestCase
{
    use BuildsDocumentNumbersWorld;
    use BuildsFactsWorld;
    use BuildsLeadsWorld;

    private const QUOTES = '/module/crm/sales/quotes';

    private const ORDERS = '/module/crm/sales/sales-orders';

    private const INVOICES = '/module/crm/sales/invoices';

    private DocumentNumbersArea $area;

    /** @var array{id: int, h: array<string, string>} a person of T who may add to the three screens */
    private array $seller;

    private int $org;

    private int $opportunity;

    private int $seed = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();

        // the real files, in an order that satisfies their foreign keys; the three document tables and the policy table are the document numbers world's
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
        // the leads world's cut-down opportunity table has no currency, which the quote builder reads
        Schema::table('crm_opportunities', fn ($t) => $t->string('currency', 10)->nullable());

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 771, 'menu_name' => 'Quotes', 'access_link' => self::QUOTES],
            ['id' => 772, 'menu_name' => 'Sales Orders', 'access_link' => self::ORDERS],
            ['id' => 773, 'menu_name' => 'Invoices', 'access_link' => self::INVOICES],
        ]);
        $this->seller = $this->user([self::QUOTES => ['view', 'add', 'edit'], self::ORDERS => ['view', 'add', 'edit'], self::INVOICES => ['view', 'add', 'edit']], self::T);
        $this->org = $this->makeOrganization(self::T);

        // an opportunity with one priced product, which the quote builder turns into a draft quote
        $product = (int) DB::table('crm_products')->insertGetId(['name' => 'ScholarClone', 'item_type' => 'product', 'product_no' => 'P-1', 'unit_price' => 1000, 'currency' => 'INR', 'is_active' => 1, 'sub_institute_id' => self::T, 'created_at' => now(), 'updated_at' => now()]);
        $this->opportunity = (int) DB::table('crm_opportunities')->insertGetId([
            'opportunity_no' => 'OPP-1', 'name' => 'Greenfield', 'organization_id' => $this->org, 'sales_stage' => 'Proposal/Quotation', 'assigned_to' => $this->seller['id'], 'currency' => 'INR',
            'sub_institute_id' => self::T, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('crm_opportunity_products')->insert(['opportunity_id' => $this->opportunity, 'product_id' => $product, 'quantity' => 2, 'created_at' => now()]);

        $this->area = new DocumentNumbersArea();
        $this->travelTo(CarbonImmutable::parse('2027-02-14 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        LeaveEngineSwitch::flush();   // the financial-year month is asked of the leave engine's switch, which remembers its answer for a minute
        parent::tearDown();
    }

    // ── the world: a clean start, a version, a document to convert ───────────────────────────────────────────────────────────────

    /** No document of the three kinds and no counter of any series: every observation starts from the same place. */
    private function fresh(): void
    {
        Schema::withoutForeignKeyConstraints(function () {
            foreach (['crm_invoice_line_items', 'crm_sales_order_line_items', 'crm_quote_line_items', 'crm_invoices', 'crm_sales_orders', 'crm_quotes'] as $table) {
                DB::table($table)->delete();
            }
        });
        DB::table('g2g_number_sequences')->where('seq_key', 'like', 'doc:%')->delete();
    }

    /** Ask something of one fresh start. @param callable(): mixed $ask */
    private function afresh(callable $ask): mixed
    {
        $this->fresh();

        return $ask();
    }

    /** The numbering a flip starts from: every kind a numbered series with the example's own letters, one setting set to `$value`. @return array<string, mixed> */
    private function payloadWith(string $key, mixed $value): array
    {
        $payload = $this->area->presets()[0]['rules'];
        if ($key === 'separator') {
            $payload['separator'] = $value;
        } else {
            [$type, $field] = explode('.', $key, 2);
            $payload[$type][$field] = $value;
        }

        return $payload;
    }

    /** Save a payload as the organisation's own version (cleaned by the area itself, replacing any earlier flip). */
    private function saved(array $payload): void
    {
        $this->saveNumbering(self::T, $payload);
        $this->assertSame('organisation', (new DocumentNumbers())->policy(self::T)['source'], 'the flipped version is read through the organisation level');
    }

    /** A random code with its eight letters made steady, so a random answer can be compared with itself. */
    private function seen(string $number): string
    {
        return (string) preg_replace('/^((?:INV|QT|SO)-)[A-Z0-9]{8}$/', '$1RANDOM', $number);
    }

    /** The number the newest document of a kind was saved with. */
    private function newest(string $type): string
    {
        $meta = DocumentNumbers::TYPES[$type];

        return (string) DB::table($meta['table'])->orderByDesc('id')->value($meta['column']);
    }

    private function aSalesOrder(): int
    {
        return $this->document('order', self::T, 'SO-SEED' . str_pad((string) ++$this->seed, 4, '0', STR_PAD_LEFT), ['organization_id' => $this->org, 'currency' => 'INR', 'assigned_to' => $this->seller['id']]);
    }

    private function aQuote(): int
    {
        return $this->document('quote', self::T, 'QT-SEED' . str_pad((string) ++$this->seed, 4, '0', STR_PAD_LEFT), ['organization_id' => $this->org, 'currency' => 'INR', 'assigned_to' => $this->seller['id']]);
    }

    // ── the readers, each making ONE document the way a person or the automation does ───────────────────────────────────────────

    private function viaInvoiceStore(): string
    {
        $res = $this->postJson('/api/crm/invoices', ['subject' => 'Invoice', 'assignedTo' => $this->seller['id'], 'invoiceDate' => '2027-02-14'], $this->seller['h'])->assertCreated();

        return $this->seen((string) $res->json('data.invoiceNo'));
    }

    private function viaInvoiceImport(): string
    {
        // The two amounts are NOT NULL columns and the invoice and quote imports (unlike the sales order import) do not default them, so a CSV row has to carry them: that is how the import is today, and not
        // this area's to change.
        $row = ['subject' => 'Invoice', 'assignedTo' => $this->seller['id'], 'invoiceDate' => '2027-02-14', 'shippingHandlingAmount' => 0, 'adjustment' => 0];
        $this->postJson('/api/crm/invoices/import', ['rows' => [$row]], $this->seller['h'])->assertOk()->assertJsonPath('data.created', 1);

        return $this->seen($this->newest('invoice'));
    }

    private function viaInvoiceFromSalesOrder(): string
    {
        $res = $this->postJson('/api/crm/invoices/from-sales-order/' . $this->aSalesOrder(), [], $this->seller['h'])->assertCreated();

        return $this->seen((string) $res->json('data.invoiceNo'));
    }

    private function viaInvoiceFromSalesOrderDocument(): string
    {
        $id = SalesDocuments::invoiceFromSalesOrder(DB::table('crm_sales_orders')->find($this->aSalesOrder()), self::T, $this->seller['id']);

        return $this->seen((string) DB::table('crm_invoices')->where('id', $id)->value('invoice_no'));
    }

    private function viaQuoteStore(): string
    {
        $res = $this->postJson('/api/crm/quotes', ['subject' => 'Quote', 'assignedTo' => $this->seller['id']], $this->seller['h'])->assertCreated();

        return $this->seen((string) $res->json('data.quoteNo'));
    }

    private function viaQuoteImport(): string
    {
        $row = ['subject' => 'Quote', 'assignedTo' => $this->seller['id'], 'shippingHandlingAmount' => 0, 'adjustment' => 0];   // as for the invoice import above
        $this->postJson('/api/crm/quotes/import', ['rows' => [$row]], $this->seller['h'])->assertOk()->assertJsonPath('data.created', 1);

        return $this->seen($this->newest('quote'));
    }

    private function viaQuoteFromOpportunity(): string
    {
        $made = QuoteBuilder::fromOpportunity(DB::table('crm_opportunities')->find($this->opportunity), self::T, $this->seller['id'], $this->seller['id']);
        $this->assertTrue($made['ok'], json_encode($made));

        return $this->seen((string) DB::table('crm_quotes')->where('id', $made['quote_id'])->value('quote_no'));
    }

    private function viaOrderStore(): string
    {
        $res = $this->postJson('/api/crm/sales-orders', ['subject' => 'Order', 'assignedTo' => $this->seller['id'], 'organizationId' => $this->org], $this->seller['h'])->assertCreated();

        return $this->seen((string) $res->json('data.soNo'));
    }

    private function viaOrderImport(): string
    {
        $this->postJson('/api/crm/sales-orders/import', ['rows' => [['subject' => 'Order', 'assignedTo' => $this->seller['id'], 'organizationId' => $this->org]]], $this->seller['h'])->assertOk()->assertJsonPath('data.created', 1);

        return $this->seen($this->newest('order'));
    }

    private function viaOrderFromQuote(): string
    {
        // the screen's conversion refuses a quote with no line items (nothing to order, 422), so this one carries a line; SalesDocuments::salesOrderFromQuote (below) has no such rule and still takes the bare quote
        $quote = $this->aQuote();
        DB::table('crm_quote_line_items')->insert(['quote_id' => $quote, 'description' => 'A line', 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100, 'sequence_no' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $res = $this->postJson('/api/crm/sales-orders/from-quote/' . $quote, [], $this->seller['h'])->assertCreated();

        return $this->seen((string) $res->json('data.soNo'));
    }

    private function viaOrderFromQuoteDocument(): string
    {
        $id = SalesDocuments::salesOrderFromQuote(DB::table('crm_quotes')->find($this->aQuote()), self::T, $this->seller['id']);

        return $this->seen((string) DB::table('crm_sales_orders')->where('id', $id)->value('so_no'));
    }

    /** The lookup: what the saved version says about one box of the form (`$field` null: the separator). */
    private function viaPolicy(string $type, ?string $field): mixed
    {
        $policy = (new DocumentNumbers())->policy(self::T);

        return $field === null ? $policy['separator'] : $policy[$type][$field];
    }

    private function viaClaim(string $type): string
    {
        return $this->seen((new DocumentNumbers())->claim(self::T, $type, CarbonImmutable::parse('2027-02-14', 'UTC'), fn () => DocumentNumbers::TYPES[$type]['prefix'] . '-ABCD1234'));
    }

    private function viaPeek(string $type): ?string
    {
        return (new DocumentNumbers())->peek(self::T, $type, CarbonImmutable::parse('2027-02-14', 'UTC'));
    }

    // ── the cases ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What makes (or shows) a document of one kind, named the way a setting names it, each asked from a clean start.
     *
     * @return array<string, callable(): mixed>
     */
    private function makers(string $type): array
    {
        $one = fn (callable $make): callable => fn () => $this->afresh($make);

        return match ($type) {
            DocumentNumbers::INVOICE => [
                CrmInvoiceController::class . '::store' => $one(fn () => $this->viaInvoiceStore()),
                CrmInvoiceController::class . '::import' => $one(fn () => $this->viaInvoiceImport()),
                CrmInvoiceController::class . '::fromSalesOrder' => $one(fn () => $this->viaInvoiceFromSalesOrder()),
                SalesDocuments::class . '::invoiceFromSalesOrder' => $one(fn () => $this->viaInvoiceFromSalesOrderDocument()),
            ],
            DocumentNumbers::QUOTE => [
                CrmQuoteController::class . '::store' => $one(fn () => $this->viaQuoteStore()),
                CrmQuoteController::class . '::import' => $one(fn () => $this->viaQuoteImport()),
                QuoteBuilder::class . '::fromOpportunity' => $one(fn () => $this->viaQuoteFromOpportunity()),
            ],
            DocumentNumbers::ORDER => [
                CrmSalesOrderController::class . '::store' => $one(fn () => $this->viaOrderStore()),
                CrmSalesOrderController::class . '::import' => $one(fn () => $this->viaOrderImport()),
                CrmSalesOrderController::class . '::fromQuote' => $one(fn () => $this->viaOrderFromQuote()),
                SalesDocuments::class . '::salesOrderFromQuote' => $one(fn () => $this->viaOrderFromQuoteDocument()),
            ],
        };
    }

    /**
     * The lookup, the claim and the preview of the counter, asked about one kind (`$field`: the box of the form the lookup is asked for, null for the separator).
     *
     * @return array<string, callable(): mixed>
     */
    private function counters(string $type, ?string $field): array
    {
        return [
            DocumentNumbers::class . '::policy' => fn () => $this->viaPolicy($type, $field),
            DocumentNumbers::class . '::claim' => fn () => $this->afresh(fn () => $this->viaClaim($type)),
            DocumentNumbers::class . '::peek' => fn () => $this->afresh(fn () => $this->viaPeek($type)),
        ];
    }

    /**
     * setting key => value A, value B and every reader the setting names with what it is asked
     *
     * @return array<string, array{a: mixed, b: mixed, readers: array<string, callable(): mixed>}>
     */
    private function cases(): array
    {
        $cases = [];
        foreach ([
            DocumentNumbers::INVOICE => ['BILL', 'INV'],
            DocumentNumbers::QUOTE => ['OFFER', 'QT'],
            DocumentNumbers::ORDER => ['ORD', 'SO'],
        ] as $type => [$otherLetters, $standardLetters]) {
            $readers = $this->counters($type, 'mode') + $this->makers($type);
            // a numbered series or a random code: the number is `INV/2026-27/00001` or the old `INV-XXXXXXXX`
            $cases[$type . '.mode'] = ['a' => 'series', 'b' => 'random', 'readers' => $readers];
            $cases[$type . '.prefix'] = ['a' => $standardLetters, 'b' => $otherLetters, 'readers' => $this->counters($type, 'prefix') + $this->makers($type)];
            // five digits is 00001, three is 001
            $cases[$type . '.digits'] = ['a' => 5, 'b' => 3, 'readers' => $this->counters($type, 'digits') + $this->makers($type)];
            // with the year the number has 2026-27 in it and without it does not
            $cases[$type . '.with_year'] = ['a' => true, 'b' => false, 'readers' => $this->counters($type, 'with_year') + $this->makers($type)];
        }
        // a slash or a dash: asked of the lookup, the claim and the preview for the invoices, and of every route of every kind
        $cases['separator'] = ['a' => '/', 'b' => '-', 'readers' => $this->counters(DocumentNumbers::INVOICE, null) + $this->makers(DocumentNumbers::INVOICE) + $this->makers(DocumentNumbers::QUOTE) + $this->makers(DocumentNumbers::ORDER)];

        return $cases;
    }

    // ── the tests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertCount(13, $declared);
        $this->assertContains('separator', $declared);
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
                $this->assertTrue(DocumentNumbersArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new DocumentNumbersArea())->settings() as $setting) {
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

    public function test_the_numbers_every_creation_path_makes_under_a_series_are_the_hand_worked_ones(): void
    {
        $this->saved($this->area->presets()[0]['rules']);
        $this->fresh();

        // invoices: the form, the CSV, the conversion of a sales order (route and automation) count on in one series
        $this->assertSame('INV/2026-27/00001', $this->viaInvoiceStore());
        $this->assertSame('INV/2026-27/00002', $this->viaInvoiceImport());
        $this->assertSame('INV/2026-27/00003', $this->viaInvoiceFromSalesOrder());
        $this->assertSame('INV/2026-27/00004', $this->viaInvoiceFromSalesOrderDocument());
        // quotes: the form, the CSV and the draft the automation prepares from an opportunity (one at a time: a live quote stops a second)
        $this->assertSame('QT/2026-27/00001', $this->viaQuoteStore());
        $this->assertSame('QT/2026-27/00002', $this->viaQuoteImport());
        $this->assertSame('QT/2026-27/00003', $this->viaQuoteFromOpportunity());
        // sales orders: the form, the CSV, and the two conversions of a quote
        $this->assertSame('SO/2026-27/00001', $this->viaOrderStore());
        $this->assertSame('SO/2026-27/00002', $this->viaOrderImport());
        $this->assertSame('SO/2026-27/00003', $this->viaOrderFromQuote());
        $this->assertSame('SO/2026-27/00004', $this->viaOrderFromQuoteDocument());

        $this->assertSame(['INV/2026-27/00001', 'INV/2026-27/00002', 'INV/2026-27/00003', 'INV/2026-27/00004'], $this->numbersOf('invoice', self::T));
        $this->assertSame(5, $this->counterOf('doc:invoice:' . self::T . ':2026'));
        $this->assertSame(5, $this->counterOf('doc:order:' . self::T . ':2026'));
    }

    public function test_an_invoice_is_numbered_in_the_financial_year_of_its_own_date(): void
    {
        $this->saved($this->area->presets()[0]['rules']);
        $this->fresh();

        $on = fn (string $date) => $this->postJson('/api/crm/invoices', ['subject' => 'Invoice', 'assignedTo' => $this->seller['id'], 'invoiceDate' => $date], $this->seller['h'])->assertCreated()->json('data.invoiceNo');

        $this->assertSame('INV/2026-27/00001', $on('2027-03-31'));
        $this->assertSame('INV/2027-28/00001', $on('2027-04-01'));
        $this->assertSame('INV/2026-27/00002', $on('2026-04-01'), 'back-dated into the old year: that year\'s series goes on');
        $this->assertSame('INV/2026-27/00003', $this->postJson('/api/crm/invoices', ['subject' => 'No date', 'assignedTo' => $this->seller['id']], $this->seller['h'])->assertCreated()->json('data.invoiceNo'), 'no date: today, which is in 2026-27');
    }

    public function test_nothing_saved_every_creation_path_makes_the_old_random_code_and_no_counter(): void
    {
        $this->fresh();
        $this->assertSame('default', (new DocumentNumbers())->policy(self::T)['source']);

        $paths = [
            'invoice' => ['INV-RANDOM', [fn () => $this->viaInvoiceStore(), fn () => $this->viaInvoiceImport(), fn () => $this->viaInvoiceFromSalesOrder(), fn () => $this->viaInvoiceFromSalesOrderDocument()]],
            'quote' => ['QT-RANDOM', [fn () => $this->viaQuoteStore(), fn () => $this->viaQuoteImport(), fn () => $this->viaQuoteFromOpportunity()]],
            'order' => ['SO-RANDOM', [fn () => $this->viaOrderStore(), fn () => $this->viaOrderImport(), fn () => $this->viaOrderFromQuote(), fn () => $this->viaOrderFromQuoteDocument()]],
        ];
        foreach ($paths as $type => [$steady, $makers]) {
            foreach ($makers as $make) {
                $this->assertSame($steady, $make(), "{$type}: the code is the eight capitals it always was");
            }
        }

        $this->assertSame(0, DB::table('g2g_number_sequences')->where('seq_key', 'like', 'doc:%')->count(), 'no counter was made for any kind');
        foreach (DB::table('crm_invoices')->pluck('invoice_no') as $number) {
            $this->assertMatchesRegularExpression('/^INV-[A-Z0-9]{8}$/', (string) $number);
        }
    }

    public function test_a_kind_that_is_a_random_code_keeps_it_while_another_kind_is_a_series(): void
    {
        $this->saveNumbering(self::T, ['quote' => ['mode' => 'series']]);
        $this->fresh();

        $this->assertSame('QT/2026-27/00001', $this->viaQuoteStore());
        $this->assertSame('INV-RANDOM', $this->viaInvoiceStore());
        $this->assertSame('SO-RANDOM', $this->viaOrderStore());
        $this->assertNull($this->counterOf('doc:invoice:' . self::T . ':2026'));
    }

    public function test_a_save_that_fails_gives_its_number_back_through_the_real_route(): void
    {
        $this->saved($this->area->presets()[0]['rules']);
        $this->fresh();
        DB::unprepared("CREATE TRIGGER t13b_refuse BEFORE INSERT ON crm_invoices WHEN NEW.subject = 'refuse me' BEGIN SELECT RAISE(ABORT, 'refused by the test'); END");

        $this->assertSame('INV/2026-27/00001', $this->viaInvoiceStore());

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/crm/invoices', ['subject' => 'refuse me', 'assignedTo' => $this->seller['id'], 'invoiceDate' => '2027-02-14'], $this->seller['h']);
            $this->fail('the insert should have been refused');
        } catch (QueryException $e) {
            $this->assertStringContainsString('refused by the test', $e->getMessage());
        }
        $this->withExceptionHandling();

        $this->assertSame('INV/2026-27/00002', $this->viaInvoiceStore(), 'the refused save took no number: no gap');
        $this->assertSame(['INV/2026-27/00001', 'INV/2026-27/00002'], $this->numbersOf('invoice', self::T));
        $this->assertSame(3, $this->counterOf('doc:invoice:' . self::T . ':2026'));
    }

    public function test_two_organisations_count_separately_through_the_real_routes_and_hold_the_same_number(): void
    {
        $other = $this->user([self::QUOTES => ['view', 'add', 'edit'], self::INVOICES => ['view', 'add', 'edit']], self::T2);
        $this->saved($this->area->presets()[0]['rules']);
        $this->saveNumbering(self::T2, $this->area->presets()[0]['rules']);
        $this->fresh();

        $as = fn (array $who, string $path, array $body) => $this->postJson($path, $body, $who['h'])->assertCreated()->json('data');

        $this->assertSame('INV/2026-27/00001', $as($this->seller, '/api/crm/invoices', ['subject' => 'A', 'assignedTo' => 1])['invoiceNo']);
        $this->assertSame('INV/2026-27/00001', $as($other, '/api/crm/invoices', ['subject' => 'B', 'assignedTo' => 1])['invoiceNo'], 'the second organisation\'s first invoice is its own number 1');
        $this->assertSame('INV/2026-27/00002', $as($this->seller, '/api/crm/invoices', ['subject' => 'C', 'assignedTo' => 1])['invoiceNo']);
        $this->assertSame('QT/2026-27/00001', $as($other, '/api/crm/quotes', ['subject' => 'D', 'assignedTo' => 1])['quoteNo']);

        $this->assertSame(['INV/2026-27/00001', 'INV/2026-27/00002'], $this->numbersOf('invoice', self::T));
        $this->assertSame(['INV/2026-27/00001'], $this->numbersOf('invoice', self::T2));
    }

    public function test_the_download_of_a_numbered_document_has_no_slash_in_its_file_name(): void
    {
        Schema::create('school_setup', function ($t) {
            $t->integer('id')->primary();
            $t->string('ReceiptHeader')->nullable();
        });
        // the real migration adds a FULLTEXT index, which sqlite has not got: these are the columns the two download routes write
        Schema::create('document_library', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('title', 191)->nullable();
            $t->string('original_file_name')->nullable();
            $t->string('mime_type')->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('checksum_sha256', 64)->nullable();
            $t->string('storage_path', 512)->nullable();
            $t->unsignedInteger('current_version')->default(1);
            $t->string('category', 32)->nullable();
            $t->string('document_type', 64)->nullable();
            $t->date('document_date')->nullable();
            $t->string('visibility', 32)->nullable();
            $t->string('processing_status', 32)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Storage::fake('local');
        config(['documents.disk' => 'local']);
        $this->saved($this->area->presets()[0]['rules']);
        $this->fresh();

        $invoice = (int) $this->postJson('/api/crm/invoices', ['subject' => 'Invoice', 'assignedTo' => 1, 'invoiceDate' => '2027-02-14'], $this->seller['h'])->assertCreated()->json('data.id');
        $quote = (int) $this->postJson('/api/crm/quotes', ['subject' => 'Quote', 'assignedTo' => 1], $this->seller['h'])->assertCreated()->json('data.id');

        $this->get("/api/crm/invoices/{$invoice}/pdf", $this->seller['h'])->assertOk()->assertHeader('Content-Disposition', 'inline; filename="invoice_INV-2026-27-00001.pdf"');
        $this->get("/api/crm/quotes/{$quote}/pdf", $this->seller['h'])->assertOk()->assertHeader('Content-Disposition', 'inline; filename="quote_QT-2026-27-00001.pdf"');
        $this->assertEqualsCanonicalizing(['invoice_INV-2026-27-00001.pdf', 'quote_QT-2026-27-00001.pdf'], DB::table('document_library')->pluck('original_file_name')->all(), 'the library holds the same safe name');
        $this->assertEqualsCanonicalizing(['Invoice INV/2026-27/00001', 'Quote QT/2026-27/00001'], DB::table('document_library')->pluck('title')->all(), 'the title is the number as it is: a title is not a file name');

        // and a random code is named exactly as before
        $this->saved(['quote' => ['mode' => 'random']]);
        $old = $this->document('quote', self::T, 'QT-AB12CD34', ['organization_id' => $this->org]);
        $this->get("/api/crm/quotes/{$old}/pdf", $this->seller['h'])->assertOk()->assertHeader('Content-Disposition', 'inline; filename="quote_QT-AB12CD34.pdf"');
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"crm.document_numbers"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerDocumentNumbersTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
