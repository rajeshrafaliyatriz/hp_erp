<?php

namespace Tests\Support;

use App\Domain\MasterSetup\Areas\SalesTermsArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\SalesTerms;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the Master Setup > Quote and invoice terms tests run in (the in-memory sqlite database): the documents of the document numbers world (quotes, sales orders, invoices, their line items
 * and stage history, the counter and the policy table, all from their REAL migration files), the facts world's people and rights, the event store, an opportunity with one priced product that the
 * quote builder turns into a draft, and a seller of organisation T who may add to the three screens. A test class that uses this trait also uses `BuildsFactsWorld`, `BuildsLeadsWorld` and
 * `BuildsDocumentNumbersWorld` (it calls their builders) and calls `buildSalesTermsWorld()` in `setUp()` and `finishSalesTermsWorld()` in `tearDown()`.
 *
 * "Today" is 14 Feb 2027 at 10:00 UTC, which is 15:30 the same day on the organisation's own clock (Asia/Kolkata, UTC+05:30, unless a test says otherwise), whatever day the test runs on.
 * The organisations under test are T (1) and T2 (2).
 */
trait BuildsSalesTermsWorld
{
    protected const QUOTES = '/module/crm/sales/quotes';

    protected const ORDERS = '/module/crm/sales/sales-orders';

    protected const INVOICES = '/module/crm/sales/invoices';

    /** @var array{id: int, h: array<string, string>} a person of T who may add to the three screens */
    protected array $seller;

    protected int $org;

    protected int $opportunity;

    protected int $seed = 0;

    protected function buildSalesTermsWorld(): void
    {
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
            '2026_11_24_084500_create_crm_quote_status_history_table',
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
        $this->seller = $this->sellerOf(self::T);
        $this->org = $this->makeOrganization(self::T);

        // an opportunity with one priced product, which the quote builder turns into a draft quote
        $product = (int) DB::table('crm_products')->insertGetId(['name' => 'ScholarClone', 'item_type' => 'product', 'product_no' => 'P-1', 'unit_price' => 1000, 'currency' => 'INR', 'is_active' => 1, 'sub_institute_id' => self::T, 'created_at' => now(), 'updated_at' => now()]);
        $this->opportunity = (int) DB::table('crm_opportunities')->insertGetId([
            'opportunity_no' => 'OPP-1', 'name' => 'Greenfield', 'organization_id' => $this->org, 'sales_stage' => 'Proposal/Quotation', 'assigned_to' => $this->seller['id'], 'currency' => 'INR',
            'sub_institute_id' => self::T, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('crm_opportunity_products')->insert(['opportunity_id' => $this->opportunity, 'product_id' => $product, 'quantity' => 2, 'created_at' => now()]);

        $this->travelTo(CarbonImmutable::parse('2027-02-14 10:00:00', 'UTC'));
    }

    protected function finishSalesTermsWorld(): void
    {
        $this->travelBack();
        LeaveEngineSwitch::flush();
    }

    /** A person of an organisation who may view, add and edit the three screens. @return array{id: int, h: array<string, string>} */
    protected function sellerOf(int $tenant): array
    {
        return $this->user([self::QUOTES => ['view', 'add', 'edit'], self::ORDERS => ['view', 'add', 'edit'], self::INVOICES => ['view', 'add', 'edit']], $tenant);
    }

    /**
     * Save the terms of an organisation exactly as the screen would: cleaned by the area itself, so only values a person could really save are ever used, in force from long ago. Replaces
     * whatever version the test saved before (the test's own reset: the application never deletes a version).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the cleaned payload
     */
    protected function saveTerms(int $tenant, array $payload): array
    {
        $clean = (new SalesTermsArea())->normalise($tenant, $payload);
        $this->forgetTerms($tenant);
        (new PolicyStore())->append($tenant, SalesTerms::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::DOC_LONG_AGO, self::DOC_LONG_AGO, null, 1);

        return $clean;
    }

    /** Nothing saved: the organisation is back to how it was before it ever opened the screen. */
    protected function forgetTerms(int $tenant): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->where('area_key', SalesTerms::AREA)->delete();
    }

    /** The organisation's own timezone (a row of its settings), which is what "today" is asked of. */
    protected function setTimezone(int $tenant, string $zone): void
    {
        if (! Schema::hasTable('tenant_setting')) {
            Schema::create('tenant_setting', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->string('setting_key', 96);
                $t->text('setting_value')->nullable();
                $t->timestamps();
            });
        }
        DB::table('tenant_setting')->where('sub_institute_id', $tenant)->where('setting_key', 'org.timezone')->delete();
        DB::table('tenant_setting')->insert(['sub_institute_id' => $tenant, 'setting_key' => 'org.timezone', 'setting_value' => $zone, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** One quote row, by hand (not through a route): stage, valid-till and anything else, for the organisation under test unless another is named. @param array<string, mixed> $over */
    protected function aQuoteRow(array $over = [], int $tenant = self::T): int
    {
        return $this->document('quote', $tenant, 'QT-SEED' . str_pad((string) ++$this->seed, 4, '0', STR_PAD_LEFT), $over + ['organization_id' => $this->org, 'currency' => 'INR']);
    }

    /**
     * One sales order made from a quote (a row, not through a route): live unless the test gives it a `deleted_at`, and of the organisation under test unless another is named. The organisation of the
     * ORDER is the one given, whatever the quote's own is, so a test can make an order of another organisation that names the same quote.
     *
     * @param  array<string, mixed>  $over
     */
    protected function anOrderFromQuote(int $quoteId, array $over = [], int $tenant = self::T): int
    {
        return $this->document('order', $tenant, 'SO-FROM' . str_pad((string) ++$this->seed, 4, '0', STR_PAD_LEFT), $over + ['quote_id' => $quoteId, 'organization_id' => $this->org, 'currency' => 'INR']);
    }

    /** A sales order that can be turned into an invoice: one line item and a total. @param array<string, mixed> $over */
    protected function aSalesOrderWithLines(array $over = [], int $tenant = self::T): int
    {
        $id = $this->document('order', $tenant, 'SO-SEED' . str_pad((string) ++$this->seed, 4, '0', STR_PAD_LEFT), $over + ['organization_id' => $this->org, 'currency' => 'INR', 'assigned_to' => $this->seller['id'], 'subtotal' => 500, 'total' => 500]);
        DB::table('crm_sales_order_line_items')->insert([
            'sales_order_id' => $id, 'description' => 'ScholarClone', 'quantity' => 1, 'unit_price' => 500, 'line_total' => 500, 'sequence_no' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** The stage history rows of one quote, oldest first. @return list<array<string, mixed>> */
    protected function quoteHistory(int $quoteId): array
    {
        return DB::table('crm_quote_status_history')->where('quote_id', $quoteId)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** The `crm.quote.stage_changed` events of one quote, oldest first. @return list<object> */
    protected function quoteStageEvents(int $quoteId): array
    {
        return DB::table('g2g_event')->where('type', 'crm.quote.stage_changed')->where('entity_type', 'crm_quotes')->where('entity_id', $quoteId)->orderBy('id')->get()->all();
    }
}
