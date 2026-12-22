<?php

namespace Tests\Feature;

use App\Domain\Signals\AiSignals\AiDelivery;
use App\Domain\Signals\Context\MarketContext;
use App\Domain\Signals\Context\SignalSource;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\ResearchRun;
use App\Domain\Signals\Opportunities\SignalContactStore;
use App\Domain\Signals\Products\ProductCatalog;
use App\Jobs\EnrichSignalContactsJob;
use App\Domain\Signals\AiSignals\AiSignalScope;
use App\Domain\Signals\Connectors\DataConnectorRegistry;
use App\Domain\Signals\Ingestion\DataConnectorSync;
use App\Domain\Signals\Ingestion\IngestionAnalyzer;
use App\Domain\Signals\Ingestion\IngestionService;
use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Opportunities\Company;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ProductProfile;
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

/**
 * Unified Market Signals: every source stores its identity (type, provider, reference) apart from its Market Context; a signal with no valid context is
 * Unassigned, never defaulted; duplicates consolidate only on the same event; a person can classify an unassigned signal. In-memory sqlite, every
 * external request blocked.
 */
class UnifiedMarketSignalsTest extends TestCase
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
            '2026_12_01_090000_add_product_key_to_signals_runs_and_sources', '2026_10_31_090000_add_research_run_configuration_scope', '2026_12_31_090000_add_source_identity_and_context_audit_to_company_opportunities', '2026_10_14_100000_create_g2g_icp_profiles_tables',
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

    /** The documentation's sample: a school in Maharashtra, for ScholarClone. */
    private function schoolSample(): array
    {
        return $this->signal(['buyer' => ['name' => 'Sunrise Public School', 'type' => 'school', 'state' => 'Maharashtra', 'website' => 'https://www.sunriseschool.in'], 'business_fit' => 'scholar']);
    }

    /** A government body in Delhi. */
    private function governmentSample(): array
    {
        return $this->signal([
            'buyer' => ['name' => 'Delhi Directorate of Education', 'type' => 'government', 'state' => 'Delhi'], 'trigger_type' => 'tender', 'reference_no' => 'DoE/ERP/2026/41',
            'trigger_summary' => 'The Directorate has floated a tender for a school management system for its schools.', 'what_happened' => 'Tender notice published on the Directorate website.',
            'source_url' => 'https://edudel.example.gov.in/tenders/erp-2026', 'expires_at' => '2026-12-20', 'claim_level' => 'confirmed', 'fetch_level' => 'page_text', 'business_fit' => 'g2g',
        ]);
    }

    /** How many signals the Signals screen lists for these selectors, on the day of delivery. */
    private function listed(array $selectors): int
    {
        $q = ['run_date' => '2026-11-27', 'per_page' => 50, 'expired' => 'include', 'scope_filter' => 1] + $selectors;

        return count($this->getJson('/api/signals/opportunities?' . http_build_query($q), $this->h())->assertOk()->json('data'));
    }

    private function india(): array
    {
        return ['regions' => [['country' => 'India']]];
    }

    // ═════════════ Unified Market Signals: source identity, Market Context, dedupe, classification, filters ═════════════

    private const CTX = ['customer_model' => 'b2b', 'regions' => [['country' => 'India', 'state' => 'Maharashtra']]];

    private function api(string $query): array
    {
        return $this->getJson('/api/signals/opportunities?' . $query, $this->h())->assertOk()->json('data');
    }

    private function runFor(array $o = []): ResearchRun
    {
        return ResearchRun::create($o + [
            'sub_institute_id' => self::T1, 'report_date' => '2026-11-27', 'trigger' => 'manual', 'status' => 'success', 'stage' => 'completed',
            'search_provider' => 'tavily', 'product_key' => null, 'customer_model' => 'b2b', 'region_scope' => '[{"country":"India","state":"Maharashtra","city":null}]',
            'started_at' => now(),
        ]);
    }

    // 1. Web search with a valid context
    public function test_web_search_with_a_valid_context_stamps_it_and_its_source_identity(): void
    {
        $run = $this->runFor();
        app(MarketImporter::class)->import(self::T1, [$this->signal()], ['source_label' => 'web-research', 'origin' => 'research', 'research_run_id' => $run->id, 'context_assigned' => true] + SignalSource::web('tavily', (int) $run->id));

        $o = CompanyOpportunity::sole();
        $this->assertSame(['b2b', '[{"country":"India","state":"Maharashtra","city":null}]'], [$o->customer_model, $o->region_scope]);
        $this->assertSame(['web_search', 'tavily', 'run:' . $run->id], [$o->source_type, $o->source_provider, $o->source_ref]);
        $row = $this->api('all_signals=1&source=web_search')[0];
        $this->assertSame('assigned', $row['context']['status']);
        $this->assertSame('Web Search · Tavily', $row['source_label']);
        $this->assertNotNull($row['context']['id']);
    }

    // 2. Web search without a context
    public function test_web_search_without_a_context_saves_the_signal_unassigned_whatever_the_run_row_says(): void
    {
        $run = $this->runFor();   // even a run row that carries a scope is not used when the search was made without a context
        app(MarketImporter::class)->import(self::T1, [$this->signal()], ['source_label' => 'web-research', 'origin' => 'research', 'research_run_id' => $run->id, 'context_assigned' => false] + SignalSource::web('tavily', (int) $run->id));

        $o = CompanyOpportunity::sole();
        $this->assertNull($o->customer_model);
        $this->assertNull($o->region_scope);
        $this->assertSame('unassigned', $this->api('all_signals=1&context=unassigned')[0]['context']['status']);
    }

    // 3. LLM with a valid context
    public function test_an_llm_delivery_with_a_valid_context_attaches_it_and_keeps_the_provider_and_delivery_reference(): void
    {
        [$id, $secret] = $this->source();
        $this->deliver($secret, ['delivery_id' => 'ok-1', 'market_context' => self::CTX, 'signals' => [$this->signal()]])->assertStatus(202);
        $this->sync($id);

        $o = CompanyOpportunity::sole();
        $delivery = AiDelivery::sole();
        $this->assertSame(['b2b', 'llm', 'claude', 'delivery:' . $delivery->id], [$o->customer_model, $o->source_type, $o->source_provider, $o->source_ref]);
        $this->assertStringContainsString('Maharashtra', (string) $o->region_scope);
        $item = json_decode((string) $delivery->results, true)[0];
        $this->assertSame('assigned', $item['context_status']);
        $row = $this->api('all_signals=1&source=llm')[0];
        $this->assertSame('LLM · Claude', $row['source_label']);
    }

    // 4. LLM with a missing context: nothing inferred, not from the provider and not from the buyer's type or place
    public function test_an_llm_delivery_without_a_context_is_unassigned_and_nothing_is_inferred(): void
    {
        $this->importSignals([$this->schoolSample()]);   // a school in Maharashtra, for ScholarClone: the wording says plenty, none of it is used

        $o = CompanyOpportunity::sole();
        $this->assertNull($o->customer_model);
        $this->assertNull($o->region_scope);
        $this->assertNull($o->product_key);
        $this->assertNull($o->offer_id);
        $this->assertSame('llm', $o->source_type);
        $this->assertSame('unassigned', json_decode((string) AiDelivery::sole()->results, true)[0]['context_status']);
        $this->assertCount(1, $this->api('all_signals=1&context=unassigned'));
        $this->assertCount(0, $this->api('all_signals=1&context=assigned'));
    }

    // 5. LLM with an invalid context, and a context of another organisation
    public function test_an_llm_delivery_with_an_invalid_or_foreign_context_is_unassigned_and_says_why(): void
    {
        // Organisation 2 owns the built-in products here, organisation 1 has none: its context may not name one.
        config(['product_isolation.builtin_owner_tenants' => [2]]);
        ProductCatalog::forgetCustom();
        [$id, $secret] = $this->source();
        $this->deliver($secret, ['delivery_id' => 'bad-1', 'signals' => [
            $this->signal(['market_context' => ['product' => 'scholarclone', 'customer_model' => 'b2b']]),
            $this->signal(['buyer' => ['name' => 'Other School'], 'source_url' => 'https://other.example.in/n', 'market_context' => ['customer_model' => 'nonsense']]),
        ]])->assertStatus(202);
        $this->sync($id);

        $this->assertSame(2, CompanyOpportunity::count(), 'the signals are kept: a bad context never discards a valid signal');
        $this->assertSame([null, null], CompanyOpportunity::orderBy('id')->pluck('customer_model')->all());
        $this->assertSame([null, null], CompanyOpportunity::orderBy('id')->pluck('product_key')->all());
        $items = json_decode((string) AiDelivery::sole()->results, true);
        $this->assertSame(['unassigned', 'unassigned'], array_column($items, 'context_status'));
        $this->assertNotEmpty($items[0]['context_problems']);
        $this->assertNotEmpty($items[1]['context_problems']);

        // The validator itself: the same context is valid for the organisation that owns the product and invalid for the one that does not.
        $this->assertTrue(MarketContext::fromInput(2, ['product' => 'scholarclone', 'customer_model' => 'b2b'])->valid());
        $this->assertSame('invalid', MarketContext::fromInput(self::T1, ['product' => 'scholarclone', 'customer_model' => 'b2b'])->status);
        $this->assertSame('missing', MarketContext::fromInput(self::T1, [])->status);
        $this->assertSame('missing', MarketContext::fromInput(self::T1, null)->status);
        $this->assertNotSame(MarketContext::idFor(1, null, null, 'b2b', null), MarketContext::idFor(2, null, null, 'b2b', null), 'a context id is never shared between organisations');
    }

    // 10. Manual add
    public function test_a_manual_signal_with_a_context_is_assigned_and_without_one_is_saved_unassigned(): void
    {
        $body = ['product' => 'scholarclone', 'company_name' => 'Hand Added School', 'summary' => 'The school is looking for a new fee collection system this year.', 'source_url' => 'https://example.com/post/1'];
        $this->postJson('/api/signals/opportunities/manual', $body + ['customer_model' => 'b2b'], $this->h())->assertStatus(201);
        $this->postJson('/api/signals/opportunities/manual', ['company_name' => 'Second Hand School', 'source_url' => 'https://example.com/post/2'] + $body, $this->h())->assertStatus(201);

        $rows = CompanyOpportunity::orderBy('id')->get();
        $this->assertSame(['b2b', null], $rows->pluck('customer_model')->all(), 'no customer type: Unassigned, not a silent b2b');
        $this->assertSame(['manual', 'manual'], $rows->pluck('source_type')->all());
        $this->assertSame(['user', 'user'], $rows->pluck('source_provider')->all());
    }

    // 11. CSV / API import
    public function test_an_api_import_with_a_context_is_assigned_and_without_one_is_unassigned_and_never_dropped(): void
    {
        $record = $this->signal();
        $r = $this->postJson('/api/signals/market/import', ['records' => [$record]], $this->h())->assertOk();
        $this->assertSame('unassigned', $r->json('data.context.status'));
        $this->assertSame(1, $r->json('data.accepted'));

        $other = $this->signal(['buyer' => ['name' => 'Imported Co'], 'source_url' => 'https://imported.example.com/n']);
        $r = $this->postJson('/api/signals/market/import', ['market_context' => self::CTX, 'records' => [$other]], $this->h())->assertOk();
        $this->assertSame('assigned', $r->json('data.context.status'));

        $bad = $this->signal(['buyer' => ['name' => 'Bad Ctx Co'], 'source_url' => 'https://badctx.example.com/n']);
        $r = $this->postJson('/api/signals/market/import', ['market_context' => ['customer_model' => 'zzz'], 'records' => [$bad]], $this->h())->assertOk();
        $this->assertSame('unassigned', $r->json('data.context.status'));
        $this->assertSame('invalid', $r->json('data.context.validation'));
        $this->assertNotEmpty($r->json('data.context.problems'));

        $rows = CompanyOpportunity::orderBy('id')->get();
        $this->assertSame([null, 'b2b', null], $rows->pluck('customer_model')->all());
        $this->assertSame(['import', 'import', 'import'], $rows->pluck('source_type')->all());
        $this->assertSame(['api', 'api', 'api'], $rows->pluck('source_provider')->all());
        $this->assertSame('csv', SignalSource::import('csv')['source_provider']);
    }

    // 12. Same company + same underlying event + matching evidence -> ONE signal, every source kept
    public function test_the_same_event_from_two_sources_is_one_signal_with_both_sources_and_the_original_identity_kept(): void
    {
        [$id, $secret] = $this->source();
        $this->deliver($secret, ['delivery_id' => 'a', 'market_context' => self::CTX, 'signals' => [$this->signal()]])->assertStatus(202);
        $this->sync($id);
        $scope = ['product_key' => null, 'offer_id' => null, 'customer_model' => 'b2b', 'region_scope' => '[{"country":"India","state":"Maharashtra","city":null}]'];
        $res = app(MarketImporter::class)->import(self::T1, [$this->signal(['source_url' => 'https://news.example.com/sunrise-erp-demo', 'source_title' => 'News'])],
            ['scope' => $scope, 'source_label' => 'web-research', 'origin' => 'research'] + SignalSource::web('tavily', 9));

        $this->assertSame(1, $res['updated']);
        $o = CompanyOpportunity::sole();
        $this->assertCount(2, $o->sources, 'both references kept');
        $this->assertSame(['llm', 'claude'], [$o->source_type, $o->source_provider], 'the original source identity is not overwritten');
        $this->assertSame('tavily', $o->sources[1]['via']['provider'], 'the second source says who brought it');
        $this->assertSame(1, DB::table('g2g_opportunity_events')->where('event_type', 'corroborated')->count(), 'and the audit trail records it');
    }

    // 13. Same company, a different need / event -> separate
    public function test_the_same_company_with_a_different_event_is_a_separate_signal(): void
    {
        [$id, $secret] = $this->source();
        $tender = $this->governmentSample();
        $other = $this->signal(['buyer' => $tender['buyer'], 'trigger_type' => 'hiring', 'trigger_summary' => 'The Directorate is recruiting IT staff for its schools.', 'what_happened' => 'A recruitment notice for IT staff was published.',
            'source_url' => 'https://edudel.example.gov.in/careers/it-2026', 'event_date' => '2026-11-20', 'business_fit' => 'g2g']);
        $this->deliver($secret, ['delivery_id' => 'a', 'market_context' => self::CTX, 'signals' => [$tender, $other]])->assertStatus(202);
        $this->sync($id);

        $this->assertSame(2, CompanyOpportunity::count());
        $this->assertSame(1, Company::count(), 'one organisation, two different events');
    }

    // 14. Similar wording, not enough evidence -> never merged, only pointed at
    public function test_similar_wording_without_enough_evidence_is_not_merged_but_is_marked_for_review(): void
    {
        [$id, $secret] = $this->source();
        $a = $this->signal(['what_happened' => 'School invited vendors demonstrate management software', 'event_date' => '2026-10-20']);
        $b = $this->signal(['what_happened' => 'School invited vendors demonstrate management platform routing scheduling', 'event_date' => '2026-11-24', 'source_url' => 'https://www.sunriseschool.in/notices/erp-2']);
        $this->deliver($secret, ['delivery_id' => 'a', 'market_context' => self::CTX, 'signals' => [$a, $b]])->assertStatus(202);
        $this->sync($id);

        $this->assertSame(2, CompanyOpportunity::count(), 'two events a month apart are never auto-merged on wording');
        $rows = CompanyOpportunity::orderBy('id')->get();
        $this->assertNull($rows[0]->possible_duplicate_of);
        $this->assertSame((int) $rows[0]->id, (int) $rows[1]->possible_duplicate_of, 'but the likeness is pointed out for a person');
        $this->assertCount(1, $this->api('all_signals=1&context=needs_review'));
    }

    // 15-17. Contact enrichment never decides whether a signal exists or is visible
    public function test_a_delivered_contact_is_attached_with_its_source_and_a_signal_without_contacts_stays_visible(): void
    {
        $withContact = $this->signal(['market_context' => self::CTX, 'contacts' => [['full_name' => 'Asha Rao', 'designation' => 'Principal', 'source_url' => 'https://www.sunriseschool.in/team']]]);
        $without = $this->signal(['market_context' => self::CTX, 'buyer' => ['name' => 'No Contact School'], 'source_url' => 'https://nocontact.example.in/n']);
        $this->importSignals([$withContact, $without]);

        $this->assertSame(2, CompanyOpportunity::count());
        $this->assertSame(['Asha Rao'], DB::table('g2g_signal_contacts')->pluck('full_name')->all());
        $this->assertSame('https://www.sunriseschool.in/team', DB::table('g2g_signal_contacts')->value('source_url'));
        $this->assertSame('unverified', DB::table('g2g_signal_contacts')->value('verification_status'), 'nothing is marked verified by the import');
        $this->assertCount(2, $this->api('all_signals=1'), 'with or without a contact, both are listed');
    }

    public function test_a_failed_contact_lookup_is_recorded_and_the_signal_is_untouched(): void
    {
        $this->importSignals([$this->signal(['market_context' => self::CTX])]);
        $o = CompanyOpportunity::sole();
        $before = $o->only(['review_status', 'qualification', 'score_total', 'feed_section']);

        (new EnrichSignalContactsJob(self::T1, (int) $o->id))->failed(new \RuntimeException('the queue gave up'));

        $attempt = SignalContactStore::lastAttempt(self::T1, (int) $o->company_id);
        $this->assertSame('failed', $attempt['outcome'] ?? null);
        $this->assertSame($before, CompanyOpportunity::sole()->only(['review_status', 'qualification', 'score_total', 'feed_section']));
        $this->assertCount(1, $this->api('all_signals=1'));
        // A dispatch that cannot be made never throws into the import either.
        $this->assertFalse(EnrichSignalContactsJob::dispatchFor(self::T1, (int) $o->id));
    }

    // 18. Source filters show every source, exactly once
    public function test_every_source_tab_shows_its_signals_and_all_shows_everything_including_older_rows_with_no_source_type(): void
    {
        $run = $this->runFor();
        $importer = app(MarketImporter::class);
        $mk = fn (string $name) => $this->signal(['buyer' => ['name' => $name], 'source_url' => 'https://' . strtolower(str_replace(' ', '', $name)) . '.example.com/n']);
        $importer->import(self::T1, [$mk('Web Co')], ['research_run_id' => $run->id, 'source_label' => 'web-research'] + SignalSource::web('tavily', (int) $run->id));
        $importer->import(self::T1, [$mk('Llm Co')], ['source_label' => 'ai:gpt', 'strict_dates' => true] + SignalSource::llm('gpt', 5));
        $importer->import(self::T1, [$mk('Manual Co')], ['source_label' => MarketImporter::MANUAL_SOURCE] + SignalSource::manual());
        $importer->import(self::T1, [$mk('Import Co')], ['source_label' => 'batch'] + SignalSource::import('csv'));
        // A connector post and a submitted document (their ingestion sources are real rows, as the pipeline makes them).
        $post = IngestionSource::create(['sub_institute_id' => self::T1, 'type' => 'url', 'name' => 'Post', 'status' => 'ready', 'connector_id' => 1, 'source_platform' => 'linkedin', 'segments' => '[]']);
        $doc = IngestionSource::create(['sub_institute_id' => self::T1, 'type' => 'file', 'name' => 'Doc', 'status' => 'ready', 'segments' => '[]']);
        $importer->import(self::T1, [$mk('Social Co')], ['ingestion_source_id' => $post->id, 'source_label' => 'ingestion:Post'] + SignalSource::ingestion($post));
        $importer->import(self::T1, [$mk('Document Co')], ['ingestion_source_id' => $doc->id, 'source_label' => 'ingestion:Doc'] + SignalSource::ingestion($doc));
        // An older row: saved before source_type existed.
        $legacy = $importer->import(self::T1, [$mk('Legacy Co')], ['source_label' => 'ai:claude', 'strict_dates' => true]);
        $this->assertSame(1, $legacy['accepted']);

        $names = fn (string $tab) => collect($this->api("all_signals=1&per_page=50&source={$tab}"))->pluck('company_name')->sort()->values()->all();
        $this->assertSame(['Web Co'], $names('web_search'));
        $this->assertSame(['Web Co'], $names('generated'), 'the older name of the tab still works');
        $this->assertSame(['Legacy Co', 'Llm Co'], $names('llm'), 'a row with no source_type is placed by the rule the list always used');
        $this->assertSame(['Social Co'], $names('connectors'));
        $this->assertSame(['Document Co'], $names('ingestion'));
        $this->assertSame(['Import Co', 'Manual Co'], $names('manual'));
        $this->assertCount(7, $this->api('all_signals=1&per_page=50&source=all'));

        $by = collect($this->api('all_signals=1&per_page=50'))->keyBy('company_name');
        $this->assertSame('Connector · LinkedIn', $by['Social Co']['source_label']);
        $this->assertSame('Ingestion · Document', $by['Document Co']['source_label']);
        $this->assertSame('Import · CSV', $by['Import Co']['source_label']);
        $this->assertSame('Manual · User', $by['Manual Co']['source_label']);
        $this->assertSame(['llm', 'claude'], [$by['Legacy Co']['source_type'], $by['Legacy Co']['source_provider']], 'legacy rows are labelled from what they already say, never guessed');
    }

    // 19-21. Context filters isolate contexts; All Products; Unassigned stays reachable
    public function test_context_filters_isolate_contexts_all_products_includes_every_product_and_unassigned_stays_reachable(): void
    {
        $importer = app(MarketImporter::class);
        $mk = fn (string $name) => $this->signal(['buyer' => ['name' => $name], 'source_url' => 'https://' . strtolower(str_replace(' ', '', $name)) . '.example.com/n']);
        $s = fn (?string $product, string $model, ?string $region) => ['scope' => ['product_key' => $product, 'offer_id' => null, 'customer_model' => $model, 'region_scope' => $region]];
        $mh = '[{"country":"India","state":"Maharashtra","city":null}]';
        $importer->import(self::T1, [$mk('Scholar B2B Co')], ['source_label' => 'x'] + $s('scholarclone', 'b2b', $mh));
        $importer->import(self::T1, [$mk('Scholar B2G Co')], ['source_label' => 'x'] + $s('scholarclone', 'b2g', $mh));
        $importer->import(self::T1, [$mk('Other Product Co')], ['source_label' => 'x'] + $s('g2g', 'b2b', $mh));
        $importer->import(self::T1, [$mk('Unassigned Co')], ['source_label' => 'x', 'context_assigned' => false]);

        $names = fn (string $q) => collect($this->api("all_signals=1&per_page=50&{$q}"))->pluck('company_name')->sort()->values()->all();
        // One context: only its signals; the unassigned one is not in it.
        $this->assertSame(['Scholar B2B Co'], $names('scope_filter=1&context=assigned&product=scholarclone&customer_model=b2b'));
        $this->assertSame(['Scholar B2G Co'], $names('scope_filter=1&context=assigned&product=scholarclone&customer_model=b2g'));
        // All Products of the organisation: every product, still not the unassigned one.
        $this->assertSame(['Other Product Co', 'Scholar B2B Co'], $names('scope_filter=1&context=assigned&product=all&customer_model=b2b'));
        $this->assertSame(['Other Product Co', 'Scholar B2B Co', 'Scholar B2G Co'], $names('context=assigned&product=all'));
        // Unassigned: reachable on its own, and never shown as assigned.
        $this->assertSame(['Unassigned Co'], $names('context=unassigned'));
        $this->assertSame(['Unassigned Co'], $names('scope_filter=1&context=unassigned&customer_model=b2b'), 'the context selectors do not apply to signals that have no context');
        $this->assertCount(4, $this->api('all_signals=1&per_page=50&context=all'));
    }

    // 7 + 22. Classifying an unassigned signal, and tenant isolation
    public function test_a_person_classifies_an_unassigned_signal_with_preview_audit_and_no_overwrite_and_never_across_organisations(): void
    {
        app(MarketImporter::class)->import(self::T1, [$this->signal()], ['source_label' => 'ai:claude', 'context_assigned' => false] + SignalSource::llm('claude', 3));
        $o = CompanyOpportunity::sole();
        $body = ['customer_model' => 'b2g', 'regions' => [['country' => 'India', 'state' => 'Delhi']]];

        // Nothing is assigned by looking: a preview shows the details and writes nothing.
        $preview = $this->postJson("/api/signals/opportunities/{$o->id}/context", $body + ['dry_run' => 1], $this->h())->assertOk();
        $this->assertSame('All Products', $preview->json('data.context.product_label'));
        $this->assertNull(CompanyOpportunity::sole()->customer_model);

        // Invalid and missing contexts are refused, with the reason, and write nothing.
        $this->postJson("/api/signals/opportunities/{$o->id}/context", ['customer_model' => 'nope'], $this->h())->assertStatus(422)->assertJsonPath('code', 'context_invalid');
        $this->postJson("/api/signals/opportunities/{$o->id}/context", [], $this->h())->assertStatus(422)->assertJsonPath('code', 'context_missing');
        $this->assertNull(CompanyOpportunity::sole()->customer_model);

        $res = $this->postJson("/api/signals/opportunities/{$o->id}/context", $body, $this->h())->assertOk();
        $this->assertSame('assigned', $res->json('data.context.status'));
        $this->assertSame('b2g', $res->json('data.context.customer_model'));
        $row = CompanyOpportunity::sole();
        $this->assertSame(['llm', 'claude', 'delivery:3'], [$row->source_type, $row->source_provider, $row->source_ref], 'the source is untouched');
        $this->assertNotNull($row->context_classified_at);
        $this->assertNotNull($res->json('data.context.classified_at'));
        $this->assertSame(1, DB::table('g2g_opportunity_events')->where('event_type', 'context_classified')->count(), 'who and when are in the audit trail');

        // An assigned signal is never re-assigned here.
        $this->postJson("/api/signals/opportunities/{$o->id}/context", ['customer_model' => 'b2c'], $this->h())->assertStatus(409)->assertJsonPath('code', 'already_assigned');
        $this->assertSame('b2g', CompanyOpportunity::sole()->customer_model);

        // Another organisation cannot see or classify it.
        $tenant2 = DB::table('tbluser')->insertGetId(['user_name' => 'x', 'sub_institute_id' => 2, 'user_profile_id' => 1]);
        $h2 = ['Authorization' => 'Bearer ' . tbluserModel::find($tenant2)->createToken('t')->plainTextToken];
        $this->postJson("/api/signals/opportunities/{$o->id}/context", $body, $h2)->assertStatus(404);
    }

    // The unassigned signal is also protected from a user without the Signals edit right
    public function test_classifying_needs_the_same_right_as_the_other_review_actions(): void
    {
        app(MarketImporter::class)->import(self::T1, [$this->signal()], ['source_label' => 'ai:claude', 'context_assigned' => false] + SignalSource::llm('claude', 3));
        $o = CompanyOpportunity::sole();
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'emp', 'sub_institute_id' => self::T1, 'user_profile_id' => 2]);
        $employee = ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];

        $this->postJson("/api/signals/opportunities/{$o->id}/context", ['customer_model' => 'b2b'], $employee)->assertStatus(403);
        $this->assertNull(CompanyOpportunity::sole()->customer_model);
    }

    // 24. The market date is the signal's own date, never the import date
    public function test_the_market_date_filter_uses_the_published_or_event_date_and_never_the_import_date(): void
    {
        $importer = app(MarketImporter::class);
        $mk = fn (string $name, array $o) => $this->signal(['buyer' => ['name' => $name], 'source_url' => 'https://' . strtolower(str_replace(' ', '', $name)) . '.example.com/n'] + $o);
        $importer->import(self::T1, [$mk('Old Event Co', ['event_date' => '2026-09-01'])], ['source_label' => 'x']);
        $importer->import(self::T1, [$mk('New Event Co', ['event_date' => '2026-11-20'])], ['source_label' => 'x']);
        $importer->import(self::T1, [$mk('Undated Co', ['event_date' => null, 'source_published_at' => null, 'trigger_type' => 'other'])], ['source_label' => 'x', 'dry_run' => false]);   // may be rejected by the gate

        $names = fn (string $q) => collect($this->api("all_signals=1&per_page=50&expired=include&{$q}"))->pluck('company_name')->sort()->values()->all();
        // Both were IMPORTED today (2026-11-27): a range on the import day would show both. The market date does not.
        $this->assertSame(['New Event Co'], $names('event_from=2026-11-01&event_to=2026-11-30'));
        $this->assertSame(['Old Event Co'], $names('event_from=2026-08-01&event_to=2026-09-30'));
        $this->assertNotContains('Undated Co', $names('event_from=2026-01-01&event_to=2026-12-31'), 'an undated signal is not given a date to fall in a range');
    }

    // The existing signal actions and evidence still work on a signal of any source
    public function test_existing_review_and_conversion_actions_still_work_on_an_llm_signal(): void
    {
        $this->importSignals([$this->signal(['market_context' => self::CTX])]);
        $o = CompanyOpportunity::sole();

        $row = $this->api('all_signals=1')[0];
        $this->assertArrayHasKey('sources', $row);
        $this->assertArrayHasKey('found_via', $row);
        $this->assertArrayHasKey('contact', $row);
        $this->patchJson("/api/signals/opportunities/{$o->id}/review", [], $this->h())->assertOk();
        $this->assertSame('Reviewed', CompanyOpportunity::sole()->review_status);
        $this->assertSame('Reviewed', $this->api('all_signals=1&review_status=Reviewed')[0]['review_status']);
    }

    // The migration is additive and reversible
    public function test_the_migration_adds_nullable_columns_and_rolls_back_without_touching_the_rest(): void
    {
        $m = require base_path('database/migrations/2026_12_31_090000_add_source_identity_and_context_audit_to_company_opportunities.php');
        foreach (['source_type', 'source_provider', 'source_ref', 'context_classified_by', 'context_classified_at', 'possible_duplicate_of'] as $c) {
            $this->assertTrue(Schema::hasColumn('g2g_company_opportunities', $c), $c);
        }
        $m->up();   // running it again changes nothing
        $this->importSignals([$this->signal(['market_context' => self::CTX])]);
        $m->down();
        foreach (['source_type', 'source_provider', 'source_ref', 'context_classified_by', 'context_classified_at', 'possible_duplicate_of'] as $c) {
            $this->assertFalse(Schema::hasColumn('g2g_company_opportunities', $c), $c);
        }
        $this->assertSame(1, CompanyOpportunity::count(), 'the rows are untouched');
        $this->assertSame('b2b', CompanyOpportunity::sole()->customer_model);
    }
}
