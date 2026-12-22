<?php

namespace Tests\Feature;

use App\Domain\Signals\AiSignals\AiDelivery;
use App\Domain\Signals\AiSignals\AiSignalScope;
use App\Domain\Signals\Connectors\DataConnectorRegistry;
use App\Domain\Signals\Ingestion\DataConnectorSync;
use App\Domain\Signals\Ingestion\IngestionAnalyzer;
use App\Domain\Signals\Ingestion\IngestionService;
use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Opportunities\Company;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Opportunities\ResearchRun;
use App\Jobs\SyncDataConnectorJob;
use App\Models\auth\tbluserModel;
use App\Support\QueueWorkerLauncher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Which product and offer an AI-delivered signal is given: only what is stated and verifiable. In-memory sqlite. */
class AiDeliveryOfferMappingTest extends TestCase
{
    private const T1 = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-11-27 10:00:00');
        Cache::flush();
        config(['signals.legacy_product_icp' => true, 'signals.web_search.driver' => 'none']);
        QueueWorkerLauncher::fake(fn () => null);
        Queue::fake();

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
        });
        foreach ([
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_200000_add_research_sources_and_signal_kind', '2026_09_30_220000_create_g2g_portfolio_and_partners_tables',
            '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_12_01_090000_add_product_key_to_signals_runs_and_sources', '2026_10_14_100000_create_g2g_icp_profiles_tables',
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_11_04_120000_create_g2g_data_connector_tables',
            '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync', '2026_12_10_100000_create_g2g_connector_provider_settings_tables',
            '2026_12_20_100000_add_sync_report_and_monitoring_columns', '2026_12_28_100000_create_g2g_signal_contacts_table',
            '2026_12_29_100000_create_g2g_ai_deliveries_table',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator'], ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee']]);
        ProductProfile::create([
            'sub_institute_id' => self::T1, 'product_name' => 'ScholarClone', 'description' => 'School ERP system', 'problems_solved' => 'Manual school operations',
            'features' => 'Fee collection', 'target_industries' => ['Education'], 'target_markets' => ['India'], 'keywords' => ['school erp'],
            'excluded' => [], 'research_enabled' => true, 'research_frequency' => 'daily', 'recency_days' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        QueueWorkerLauncher::fake(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function h(): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => self::T1, 'user_profile_id' => 1]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];
    }

    /** @return array{0: int, 1: string} */
    private function source(): array
    {
        $r = $this->postJson('/api/signals/ingestion/ai-signals/claude/enable', [], $this->h())->assertStatus(201);

        return [(int) $r->json('data.connector_id'), (string) $r->json('secret')];
    }

    private function deliver(string $secret, array $body)
    {
        return $this->call('POST', '/api/signals/ai-delivery', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $secret, 'HTTP_ACCEPT' => 'application/json'], json_encode($body));
    }

    private function sync(int $connectorId): DataConnectorSync
    {
        DataConnectorSync::where('connector_id', $connectorId)->whereIn('status', ['queued', 'running'])->delete();
        $this->postJson('/api/signals/ingestion/ai-signals/claude/sync', [], $this->h())->assertStatus(202);
        $sync = DataConnectorSync::where('connector_id', $connectorId)->where('status', 'queued')->orderByDesc('id')->firstOrFail();
        (new SyncDataConnectorJob(self::T1, $connectorId, (int) $sync->id, null))->handle(app(DataConnectorRegistry::class), app(IngestionService::class), app(IngestionAnalyzer::class));

        return $sync->refresh();
    }

    /** One delivery, imported. */
    private function importSignals(array $signals, string $ref = 'd'): array
    {
        [$id, $secret] = $this->source();
        $this->deliver($secret, ['delivery_id' => $ref, 'signals' => $signals])->assertStatus(202);
        $this->sync($id);

        return [$id, $secret];
    }

    private function signal(array $o = []): array
    {
        return $o + [
            'buyer' => ['name' => 'Sunrise Public School'], 'trigger_type' => 'vendor_search',
            'trigger_summary' => 'The school has invited school-ERP vendors to demonstrate for the 2027-28 academic year.',
            'what_happened' => 'A notice invites ERP vendors to register for demonstrations by 10 Dec.', 'source_url' => 'https://www.sunriseschool.in/notices/erp',
            'event_date' => '2026-11-24', 'claim_level' => 'inference', 'fetch_level' => 'search_snippet',
        ];
    }

    private function offer(string $id, string $parent): void
    {
        DB::table('g2g_product_offers')->insert(['sub_institute_id' => self::T1, 'offer_id' => $id, 'name' => $id, 'parent_product' => $parent, 'readiness_status' => 'Prototype']);
    }

    public function test_a_stated_offer_of_the_resolved_product_is_stored_with_that_product(): void
    {
        $this->offer('SCH-FEE', 'Scholar K-12');
        $this->importSignals([$this->signal(['business_fit' => 'scholar', 'market_context' => ['product' => 'scholarclone', 'offer_id' => 'SCH-FEE', 'customer_model' => 'b2b']])]);
        $row = CompanyOpportunity::sole();
        $this->assertSame('SCH-FEE', $row->offer_id);
        $this->assertSame('scholarclone', $row->product_key);
    }

    public function test_an_offer_of_another_product_is_never_assigned(): void
    {
        $this->offer('G2G-X', 'G2G');
        $this->importSignals([$this->signal(['business_fit' => 'scholar', 'market_context' => ['product' => 'scholarclone', 'offer_id' => 'G2G-X', 'customer_model' => 'b2b']])]);
        $this->assertNull(CompanyOpportunity::sole()->offer_id);
        $this->assertNull(CompanyOpportunity::sole()->customer_model, 'an invalid context is not repaired: the signal is Unassigned');
        $this->assertNull(CompanyOpportunity::sole()->product_key, 'and nothing of it is stamped');
    }

    public function test_no_stated_offer_leaves_offer_id_null_even_when_the_product_has_only_one_offer(): void
    {
        $this->offer('SCH-ONLY', 'Scholar K-12');
        $this->importSignals([$this->signal(['business_fit' => 'scholar'])]);
        $this->assertNull(CompanyOpportunity::sole()->offer_id);
        $this->assertNull(AiSignalScope::offerId('NOPE', CompanyOpportunity::sole()->product_key, self::T1));
    }

    public function test_without_a_resolvable_product_no_offer_is_stored(): void
    {
        $this->offer('SCH-FEE', 'Scholar K-12');
        $this->importSignals([$this->signal(['offer_id' => 'SCH-FEE'])]);
        $this->assertNull(CompanyOpportunity::sole()->offer_id);
        $this->assertNull(CompanyOpportunity::sole()->product_key);
    }

    public function test_an_offer_is_not_written_onto_a_signal_already_placed_under_another_product(): void
    {
        $this->offer('SCH-FEE', 'Scholar K-12');
        [$id, $secret] = $this->importSignals([$this->signal()]);
        CompanyOpportunity::query()->update(['product_key' => 'g2g']);
        $this->deliver($secret, ['delivery_id' => 'd2', 'signals' => [$this->signal(['business_fit' => 'scholar', 'offer_id' => 'SCH-FEE'])]])->assertStatus(202);
        $this->sync($id);
        $this->assertSame(1, CompanyOpportunity::count());
        $this->assertSame('g2g', CompanyOpportunity::sole()->product_key);
        $this->assertNull(CompanyOpportunity::sole()->offer_id);
    }

    public function test_a_later_scoped_record_for_the_same_event_does_not_duplicate_an_ai_row(): void
    {
        $this->offer('SCH-FEE', 'Scholar K-12');
        $this->importSignals([$this->signal(['business_fit' => 'scholar', 'market_context' => ['product' => 'scholarclone', 'offer_id' => 'SCH-FEE', 'customer_model' => 'b2b'], 'buyer' => ['name' => 'Sunrise Public School', 'type' => 'school', 'country' => 'India']])]);
        $row = CompanyOpportunity::sole();
        $this->assertSame('SCH-FEE', $row->offer_id);

        $scope = ['product_key' => $row->product_key, 'offer_id' => $row->offer_id, 'customer_model' => $row->customer_model, 'region_scope' => $row->region_scope,
            'icp_profile_id' => null, 'icp_version' => null];
        $res = app(MarketImporter::class)->import(self::T1, [$this->signal(['business_fit' => 'scholar', 'source_url' => 'https://other.example.com/erp-demo'])], ['scope' => $scope, 'source_label' => 'web']);

        $this->assertSame(0, $res['accepted'], 'recognised as the same event');
        $this->assertSame(1, CompanyOpportunity::count());
    }
}
