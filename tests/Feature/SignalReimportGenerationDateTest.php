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

/** A re-found signal keeps the day it was generated on; only its last-seen marker moves. In-memory sqlite. */
class SignalReimportGenerationDateTest extends TestCase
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
            '2026_10_31_090000_add_research_run_configuration_scope', '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_11_04_120000_create_g2g_data_connector_tables',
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

    private function makeRun(string $date, string $key): ResearchRun
    {
        return ResearchRun::create([
            'sub_institute_id' => self::T1, 'report_date' => $date, 'trigger' => 'manual', 'status' => 'success', 'product_key' => 'g2g',
            'customer_model' => 'b2b', 'started_at' => now(), 'scope_key' => $key,
        ]);
    }

    private function advanced(array $o = []): array
    {
        return $this->signal($o + ['claim_level' => 'confirmed', 'fetch_level' => 'page_text']);
    }

    public function test_a_reimport_in_a_later_run_keeps_the_original_generation_and_updates_only_last_seen(): void
    {
        $r1 = $this->makeRun('2026-11-20', 'k1');
        $r2 = $this->makeRun('2026-11-27', 'k1');
        $imp = app(MarketImporter::class);

        Carbon::setTestNow('2026-11-20 09:00:00');
        $imp->import(self::T1, [$this->signal()], ['research_run_id' => $r1->id, 'source_label' => 'web']);
        $row = CompanyOpportunity::sole();
        $created = $row->created_at->toDateTimeString();
        $first = $row->first_discovered_at->toDateTimeString();
        $this->assertSame($r1->id, (int) $row->research_run_id);

        Carbon::setTestNow('2026-11-27 09:00:00');
        $res = $imp->import(self::T1, [$this->advanced()], ['research_run_id' => $r2->id, 'source_label' => 'web']);
        $this->assertSame(1, $res['updated']);

        $this->assertSame(1, CompanyOpportunity::count(), 'no duplicate');
        $row = CompanyOpportunity::sole();
        $this->assertSame('confirmed', $row->claim_level, 'the evidence was refreshed');
        $this->assertSame($created, $row->created_at->toDateTimeString());
        $this->assertSame($first, $row->first_discovered_at->toDateTimeString());
        $this->assertSame($r1->id, (int) $row->research_run_id, 'still linked to the run that generated it');
        $this->assertSame('2026-11-24', $row->event_date->toDateString());
        $this->assertSame('2026-11-27 09:00:00', $row->last_verified_at->toDateTimeString(), 'last seen moved');
        $this->assertSame('b2b', $row->customer_model);
        $this->assertSame('g2g', $row->product_key);
    }

    public function test_the_original_day_view_still_lists_it_and_the_newest_runs_day_does_not_gain_it(): void
    {
        $r1 = $this->makeRun('2026-11-20', 'k1');
        $r2 = $this->makeRun('2026-11-27', 'k1');
        $imp = app(MarketImporter::class);
        Carbon::setTestNow('2026-11-20 09:00:00');
        $imp->import(self::T1, [$this->signal()], ['research_run_id' => $r1->id, 'source_label' => 'web']);
        Carbon::setTestNow('2026-11-27 09:00:00');
        $imp->import(self::T1, [$this->advanced()], ['research_run_id' => $r2->id, 'source_label' => 'web']);

        $this->assertSame(1, CompanyOpportunity::where('research_run_id', $r1->id)->count());
        $this->assertSame(0, CompanyOpportunity::where('research_run_id', $r2->id)->count());
    }

    public function test_an_unchanged_reimport_is_a_duplicate_that_only_moves_last_seen(): void
    {
        $r1 = $this->makeRun('2026-11-20', 'k1');
        $r2 = $this->makeRun('2026-11-27', 'k1');
        $imp = app(MarketImporter::class);
        Carbon::setTestNow('2026-11-20 09:00:00');
        $imp->import(self::T1, [$this->signal()], ['research_run_id' => $r1->id, 'source_label' => 'web']);
        $before = CompanyOpportunity::sole();
        Carbon::setTestNow('2026-11-27 09:00:00');
        $res = $imp->import(self::T1, [$this->signal()], ['research_run_id' => $r2->id, 'source_label' => 'web']);

        $this->assertSame(1, $res['duplicate']);
        $this->assertSame(1, CompanyOpportunity::count());
        $row = CompanyOpportunity::sole();
        $this->assertSame($r1->id, (int) $row->research_run_id);
        $this->assertSame($before->first_discovered_at->toDateTimeString(), $row->first_discovered_at->toDateTimeString());
        $this->assertSame($before->created_at->toDateTimeString(), $row->created_at->toDateTimeString());
        $this->assertSame('2026-11-27 09:00:00', $row->last_verified_at->toDateTimeString());
    }

    public function test_a_reimport_from_a_new_source_still_corroborates_without_touching_generation(): void
    {
        $r1 = $this->makeRun('2026-11-20', 'k1');
        $r2 = $this->makeRun('2026-11-27', 'k1');
        $imp = app(MarketImporter::class);
        Carbon::setTestNow('2026-11-20 09:00:00');
        $imp->import(self::T1, [$this->signal()], ['research_run_id' => $r1->id, 'source_label' => 'web']);
        $first = CompanyOpportunity::sole()->first_discovered_at->toDateTimeString();
        Carbon::setTestNow('2026-11-27 09:00:00');
        $imp->import(self::T1, [$this->signal(['source_url' => 'https://news.example.com/sunrise-erp'])], ['research_run_id' => $r2->id, 'source_label' => 'web']);

        $this->assertSame(1, CompanyOpportunity::count());
        $row = CompanyOpportunity::sole();
        $this->assertCount(2, $row->sources);
        $this->assertSame($r1->id, (int) $row->research_run_id);
        $this->assertSame($first, $row->first_discovered_at->toDateTimeString());
    }

    public function test_a_stored_scope_is_never_replaced_by_a_reimport(): void
    {
        $r1 = $this->makeRun('2026-11-20', 'k1');
        $imp = app(MarketImporter::class);
        Carbon::setTestNow('2026-11-20 09:00:00');
        $imp->import(self::T1, [$this->signal()], ['research_run_id' => $r1->id, 'source_label' => 'web']);
        CompanyOpportunity::query()->update(['region_scope' => 'person-set']);
        Carbon::setTestNow('2026-11-27 09:00:00');
        $imp->import(self::T1, [$this->advanced()], ['research_run_id' => $r1->id, 'source_label' => 'web']);
        $this->assertSame('person-set', CompanyOpportunity::sole()->region_scope);
    }
}
