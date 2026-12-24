<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoColumnsMigration;
use App\Domain\Geo\GeoWriter;
use App\Domain\Signals\Support\SignalPlace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsGeoWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * An imported customer list is filed under what the Outreach screen had chosen: the place (country / state / city) on every row that names none of its own, and the product,
 * sub-product and ICP per company, so the very filters that were chosen then find the imported companies. A choice that cannot be kept is refused before anything is stored.
 * In-memory sqlite, the tiny geography of tests/Fixtures/geo.
 */
class OutreachImportScopeTest extends TestCase
{
    use BuildsFactsWorld;
    use BuildsGeoWorld;
    use BuildsLeadsWorld;

    private const URL = '/api/signals/outreach/import';

    private const COMPANIES = '/api/signals/outreach/companies';

    private array $admin;

    private int $scholar;

    private int $eb;

    private int $admissions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();
        $this->buildSignalsWorld();
        foreach (['2026_12_28_100000_create_g2g_signal_contacts_table', '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies', '2027_01_28_090000_create_g2g_company_scope_table'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        Mail::fake();
        $this->admin = $this->signalsAdmin();
        $this->buildGeoWorld();
        foreach (['company', 'signal_contact'] as $entity) {
            GeoColumnsMigration::up($entity);
        }
        GeoWriter::flush();
        SignalPlace::flush();

        $this->scholar = $this->master('product', 'Scholar K-12', ['signal_key' => 'scholar', 'portfolio_name' => 'Scholar K-12']);
        $this->eb = $this->master('product', 'Enterprise Brain', ['signal_key' => 'eb', 'portfolio_name' => 'EB']);
        $offer = (int) DB::table('g2g_product_offers')->insertGetId(['sub_institute_id' => self::T, 'offer_id' => 'SCH-01', 'name' => 'Scholar admissions offer', 'parent_product' => 'Scholar K-12', 'readiness_status' => 'ready']);
        $this->admissions = $this->master('sub_product', 'Scholar Admissions', ['parent_id' => $this->scholar, 'offer_row_id' => $offer]);
    }

    protected function tearDown(): void
    {
        GeoCatalog::flush();
        GeoWriter::flush();
        SignalPlace::flush();
        parent::tearDown();
    }

    private function master(string $kind, string $name, array $over = []): int
    {
        return (int) DB::table('g2g_product_master')->insertGetId($over + ['sub_institute_id' => self::T, 'product_key' => 'k' . uniqid(), 'kind' => $kind, 'name' => $name, 'status' => 'active', 'origin' => 'manual']);
    }

    /** @return list<array<string, string>> */
    private function rows(): array
    {
        return [
            ['company' => 'Riverdale School', 'name' => 'Meera Patel', 'email' => 'meera@riverdale.example.org'],
            ['company' => 'Lakeside Academy'],
            ['company' => 'Hilltop College', 'state' => 'Maharashtra', 'name' => 'Nina Rao', 'email' => 'nina@hilltop.example.org'],
        ];
    }

    private function send(array $scope, bool $commit = true, ?array $rows = null)
    {
        return $this->postJson(self::URL, ['rows' => $rows ?? $this->rows(), 'dry_run' => ! $commit, 'scope' => $scope], $this->admin['h']);
    }

    private function place(string $table, string $where, string $value): array
    {
        $r = DB::table($table)->where($where, $value)->first();

        return [$r->state_id !== null ? (int) $r->state_id : null, $r->city_id !== null ? (int) $r->city_id : null];
    }

    public function test_the_chosen_place_goes_on_every_row_that_names_none_and_the_files_own_place_wins(): void
    {
        $this->send(['country' => 'India', 'state' => 'Gujarat', 'city' => 'Surat'])->assertOk();

        $gj = $this->stateId('GJ');
        $surat = $this->cityId('Surat', 'GJ');
        $this->assertSame([$gj, $surat], $this->place('g2g_companies', 'name', 'Riverdale School'));
        $this->assertSame([$gj, $surat], $this->place('g2g_companies', 'name', 'Lakeside Academy'));
        $this->assertSame([$gj, $surat], $this->place('g2g_signal_contacts', 'full_name', 'Meera Patel'));
        // the row that names Maharashtra keeps its own place
        $this->assertSame($this->stateId('MH'), $this->place('g2g_companies', 'name', 'Hilltop College')[0]);
    }

    public function test_a_state_alone_files_the_rows_under_the_state_with_no_city(): void
    {
        $this->send(['country' => 'India', 'state' => 'Gujarat'])->assertOk();

        $this->assertSame([$this->stateId('GJ'), null], $this->place('g2g_companies', 'name', 'Riverdale School'));
    }

    public function test_no_place_chosen_changes_nothing_about_a_row_with_no_place(): void
    {
        $this->send([])->assertOk();

        $this->assertSame([null, null], $this->place('g2g_companies', 'name', 'Riverdale School'));
    }

    public function test_a_place_that_is_not_in_the_list_is_refused_and_nothing_is_stored(): void
    {
        $res = $this->send(['country' => 'India', 'state' => 'Atlantis'])->assertStatus(422);

        $this->assertStringContainsString('not in the list of places', $res->json('message'));
        $this->assertSame(0, DB::table('g2g_companies')->count());
    }

    public function test_the_chosen_product_sub_product_and_icp_are_filed_per_company_and_the_same_filters_find_them(): void
    {
        $this->send(['product' => (string) $this->scholar, 'sub_product' => (string) $this->admissions, 'icp' => 'b2b'])->assertOk();

        $this->assertSame(3, DB::table('g2g_company_scope')->where('sub_institute_id', self::T)->count());
        $row = DB::table('g2g_company_scope')->orderBy('id')->first();
        $this->assertSame([$this->scholar, (string) $this->admissions, 'b2b'], [(int) $row->product_master_id, $row->sub_product_value, $row->customer_model]);

        $found = fn (array $query) => collect($this->getJson(self::COMPANIES . '?' . http_build_query($query), $this->admin['h'])->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
        $all = ['Hilltop College', 'Lakeside Academy', 'Riverdale School'];
        $this->assertSame($all, $found(['product' => $this->scholar]));
        $this->assertSame($all, $found(['sub_product' => $this->admissions]));
        $this->assertSame($all, $found(['icp' => 'b2b']));
        $this->assertSame([], $found(['product' => $this->eb]));
        $this->assertSame([], $found(['icp' => 'b2c']));
    }

    public function test_a_company_that_already_has_a_product_keeps_it_and_only_its_empty_parts_are_filled(): void
    {
        $this->send(['product' => (string) $this->scholar])->assertOk();
        $this->send(['product' => (string) $this->eb, 'icp' => 'b2g'], true, [['company' => 'Riverdale School']])->assertOk();

        $row = DB::table('g2g_company_scope')->join('g2g_companies', 'g2g_companies.id', '=', 'g2g_company_scope.company_id')->where('g2g_companies.name', 'Riverdale School')->first();
        $this->assertSame($this->scholar, (int) $row->product_master_id, 'the earlier product stays');
        $this->assertSame('b2g', $row->customer_model, 'the empty ICP was filled');
    }

    public function test_a_product_that_is_not_yours_is_refused_and_nothing_is_stored(): void
    {
        $other = (int) DB::table('g2g_product_master')->insertGetId(['sub_institute_id' => 2, 'product_key' => 'x', 'kind' => 'product', 'name' => 'Other tenant product', 'status' => 'active', 'origin' => 'manual']);

        $this->send(['product' => (string) $other])->assertStatus(422);
        $this->send(['icp' => 'b9'])->assertStatus(422);
        $this->send(['sub_product' => (string) $this->scholar])->assertStatus(422);   // a product is not a sub-product
        $this->assertSame(0, DB::table('g2g_companies')->count());
    }

    public function test_a_preview_with_a_scope_stores_neither_the_companies_nor_the_scope(): void
    {
        $res = $this->send(['product' => (string) $this->scholar, 'country' => 'India', 'state' => 'Gujarat'], false)->assertOk();

        $this->assertTrue($res->json('dry_run'));
        $this->assertSame(3, $res->json('data.summary.companies_created'));
        $this->assertSame(0, DB::table('g2g_companies')->count());
        $this->assertSame(0, DB::table('g2g_company_scope')->count());
    }

    public function test_a_server_without_the_scope_table_says_so_instead_of_dropping_the_choice(): void
    {
        Schema::drop('g2g_company_scope');

        $res = $this->send(['product' => (string) $this->scholar])->assertStatus(422);

        $this->assertStringContainsString('cannot be saved on this server yet', $res->json('message'));
        $this->assertSame(0, DB::table('g2g_companies')->count());
        // and with no product / sub-product / ICP chosen the import still works
        $this->send([])->assertOk();
        $this->assertSame(3, DB::table('g2g_companies')->count());
    }

    public function test_the_scope_of_one_organisation_never_reaches_another(): void
    {
        $this->send(['product' => (string) $this->scholar])->assertOk();

        $this->assertSame(0, DB::table('g2g_company_scope')->where('sub_institute_id', '<>', self::T)->count());
    }
}
