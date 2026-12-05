<?php

namespace Tests\Feature;

use App\Domain\Signals\Connectors\DataConnectorRegistry;
use App\Domain\Signals\Context\SignalSource;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\DataConnectorSync;
use App\Domain\Signals\Ingestion\IngestionAnalyzer;
use App\Domain\Signals\Ingestion\IngestionService;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Market\MarketImporter;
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
 * Unified connector signals: one stored signal (g2g_company_opportunities) is what BOTH the connector's "Signals Received" list and the Market
 * Signals list read. These tests prove the shared record, the source attribution, the three distinct dates, no duplicates on a repeated sync,
 * tenant isolation and the filters. In-memory sqlite; every external request is blocked or faked.
 *
 * The connector rows, syncs and ingestion sources are fixtures (a fixture is not a real post). Only the Facebook test drives the real sync job
 * (platform API faked, AI step faked).
 */
class UnifiedConnectorSignalsTest extends TestCase
{
    private const T1 = 1;
    private const T2 = 2;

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

    private function h(int $tenant = self::T1): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => 1]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];
    }

    private function connector(string $type, string $name, int $tenant = self::T1): DataConnector
    {
        return DataConnector::create([
            'sub_institute_id' => $tenant, 'type' => $type, 'name' => $name, 'url' => 'https://example.com/' . $type, 'external_account_id' => 'ACC-' . $type,
            'product_key' => 'scholarclone', 'connection_status' => 'connected', 'sync_enabled' => true, 'credentials' => ['access_token' => 'tok'],
            'account_name' => $name . ' account',
        ]);
    }

    private function syncRow(DataConnector $c, string $at): DataConnectorSync
    {
        return DataConnectorSync::create(['sub_institute_id' => $c->sub_institute_id, 'connector_id' => $c->id, 'status' => 'success', 'started_at' => $at, 'completed_at' => $at, 'created_by' => 1]);
    }

    /** A post the connector stored (its published date is the source's own, its created_at is when G2G received it). */
    private function ingested(DataConnector $c, string $platform, string $published, string $received, ?DataConnectorSync $sync = null, string $url = ''): IngestionSource
    {
        $sync ??= $this->syncRow($c, $received);
        $p = IngestionSource::create([
            'sub_institute_id' => $c->sub_institute_id, 'type' => 'url', 'name' => ucfirst($platform) . ' post', 'status' => 'ready', 'segments' => '[]',
            'url' => $url !== '' ? $url : "https://{$platform}.example.com/post/" . uniqid(), 'connector_id' => $c->id, 'connector_sync_id' => $sync->id, 'source_platform' => $c->type,
            'external_content_id' => $platform . '-' . uniqid(), 'published_at' => $published,
        ]);
        $p->forceFill(['created_at' => $received, 'updated_at' => $received])->save();

        return $p;
    }

    /** The signal a qualified post became: stored through the one importer, as the pipeline stores it. */
    private function qualify(IngestionSource $post, string $company, ?string $eventDate = null, int $tenant = self::T1): array
    {
        return app(MarketImporter::class)->import($tenant, [[
            'buyer' => ['name' => $company, 'type' => 'school'], 'trigger_type' => 'vendor_search',
            'trigger_summary' => "{$company} has invited school-ERP vendors to demonstrate for the 2027-28 academic year.",
            'what_happened' => 'A post invites ERP vendors to register for demonstrations by 10 Dec.', 'source_url' => (string) $post->url,
            'event_date' => $eventDate ?? Carbon::parse($post->published_at)->toDateString(), 'claim_level' => 'inference', 'fetch_level' => 'search_snippet',
        ]], ['ingestion_source_id' => $post->id, 'source_label' => 'ingestion:' . $post->name, 'context_assigned' => true] + SignalSource::ingestion($post));
    }

    private function market(string $query = '', int $tenant = self::T1): array
    {
        return $this->getJson('/api/signals/opportunities?all_signals=1&per_page=50' . ($query !== '' ? '&' . $query : ''), $this->h($tenant))->assertOk()->json('data');
    }

    private function received(string $query = '', int $tenant = self::T1): array
    {
        return $this->getJson('/api/signals/ingestion/received/social?per_page=50' . ($query !== '' ? '&' . $query : ''), $this->h($tenant))->assertOk()->json('data');
    }

    /** @return list<array{0: DataConnector, 1: IngestionSource, 2: string}> */
    private function fiveConnectors(): array
    {
        $out = [];
        foreach ([['linkedin', 'LinkedIn', 'LinkedIn Co'], ['facebook_page', 'Facebook', 'Facebook Co'], ['instagram_business', 'Instagram', 'Instagram Co'], ['youtube', 'YouTube', 'YouTube Co'], ['x_account', 'X', 'X Co']] as [$type, $label, $company]) {
            $c = $this->connector($type, "{$label} connector");
            $post = $this->ingested($c, strtolower($label), '2026-11-10 08:00:00', '2026-11-27 09:30:00');
            $this->qualify($post, $company);
            $out[] = [$c, $post, $company];
        }

        return $out;
    }

    public function test_a_signal_from_each_connector_appears_in_both_screens_as_the_same_record_with_its_connector(): void
    {
        $this->fiveConnectors();
        $market = collect($this->market())->keyBy('company_name');
        $received = collect($this->received()['items']);

        $this->assertCount(5, $market);
        $this->assertCount(5, $received->where('status', 'imported'));
        foreach ([['LinkedIn Co', 'linkedin', 'LinkedIn'], ['Facebook Co', 'facebook_page', 'Facebook'], ['Instagram Co', 'instagram_business', 'Instagram'], ['YouTube Co', 'youtube', 'YouTube'], ['X Co', 'x_account', 'X']] as [$company, $platform, $label]) {
            $m = $market[$company];
            $this->assertSame('connector', $m['source_type']);
            $this->assertSame('Connector · ' . $label, $m['source_label']);
            $this->assertSame($platform, $m['connector']['platform']);
            $this->assertSame($label, $m['connector']['platform_label']);
            $this->assertSame($label . ' connector', $m['connector']['name']);
            $this->assertSame($label . ' connector account', $m['connector']['account']);
            // The Signals Received entry of that post points at the very same opportunity row.
            $r = $received->firstWhere('opportunity_id', $m['id']);
            $this->assertNotNull($r, "{$label}: the received list links to the market signal");
            $this->assertSame('imported', $r['status']);
            $this->assertSame($m['connector']['original_url'], $r['source_url']);
        }
        $this->assertSame(5, DB::table('g2g_company_opportunities')->count(), 'one row per signal: no second table or copy');
    }

    public function test_published_received_and_synced_dates_stay_distinct_and_the_published_date_is_never_replaced(): void
    {
        $c = $this->connector('linkedin', 'LinkedIn connector');
        $sync = $this->syncRow($c, '2026-11-27 09:45:00');
        $post = $this->ingested($c, 'linkedin', '2026-11-10 08:00:00', '2026-11-27 09:30:00', $sync);
        $this->qualify($post, 'Dated Co');

        $m = $this->market()[0];
        $this->assertSame('2026-11-10', Carbon::parse($m['connector']['published_at'])->toDateString());
        $this->assertSame('2026-11-27', Carbon::parse($m['connector']['received_at'])->toDateString());
        $this->assertSame('2026-11-27', Carbon::parse($m['connector']['synced_at'])->toDateString());
        $this->assertNotSame($m['connector']['published_at'], $m['connector']['received_at']);
        $this->assertSame('2026-11-10', Carbon::parse($m['event_date'])->toDateString(), 'the Market Signals date stays the published/event date');

        $r = $this->received()['items'][0];
        $this->assertSame('2026-11-10', Carbon::parse($r['published_at'])->toDateString());
        $this->assertSame('2026-11-27', Carbon::parse($r['received_at'])->toDateString());
    }

    public function test_the_market_signals_date_range_uses_the_published_date_not_the_received_date(): void
    {
        $c = $this->connector('linkedin', 'LinkedIn connector');
        // Received today, but published in October: it is an October signal.
        $this->qualify($this->ingested($c, 'linkedin', '2026-10-05 08:00:00', '2026-11-27 09:30:00'), 'October Co');
        $this->qualify($this->ingested($c, 'linkedin', '2026-11-25 08:00:00', '2026-11-27 09:30:00'), 'November Co');

        $names = fn (string $q) => collect($this->market($q))->pluck('company_name')->sort()->values()->all();
        $this->assertSame(['November Co'], $names('event_from=2026-11-20&event_to=2026-11-27'));
        $this->assertSame(['October Co'], $names('event_from=2026-10-01&event_to=2026-10-31'));
        $this->assertSame(['November Co', 'October Co'], $names(''));
    }

    public function test_an_ai_signal_keeps_its_provider_label_and_has_no_connector_post_block(): void
    {
        app(MarketImporter::class)->import(self::T1, [[
            'buyer' => ['name' => 'Llm Co', 'type' => 'school'], 'trigger_type' => 'vendor_search', 'trigger_summary' => 'Llm Co invited school-ERP vendors to demonstrate for 2027-28.',
            'what_happened' => 'A notice invites vendors.', 'source_url' => 'https://llm.example.com/n', 'event_date' => '2026-11-24', 'claim_level' => 'inference', 'fetch_level' => 'search_snippet',
        ]], ['source_label' => 'ai:claude', 'strict_dates' => true, 'context_assigned' => true] + SignalSource::llm('claude', 7));

        $m = $this->market()[0];
        $this->assertSame('LLM · Claude', $m['source_label']);
        $this->assertSame('llm', $m['source_type']);
        $this->assertNull($m['connector'], 'an LLM signal never gets a connector name invented for it');
    }

    public function test_a_signal_whose_source_cannot_be_identified_gets_no_invented_connector(): void
    {
        app(MarketImporter::class)->import(self::T1, [[
            'buyer' => ['name' => 'Old Co', 'type' => 'school'], 'trigger_type' => 'vendor_search', 'trigger_summary' => 'Old Co invited school-ERP vendors to demonstrate for 2027-28.',
            'what_happened' => 'A notice invites vendors.', 'source_url' => 'https://old.example.com/n', 'event_date' => '2026-11-24', 'claim_level' => 'inference', 'fetch_level' => 'search_snippet',
        ]], ['source_label' => '', 'context_assigned' => true]);

        $m = $this->market()[0];
        $this->assertNull($m['connector']);
        $this->assertNull($m['source_label'], 'no label is fabricated; the screen shows "Unknown source"');
    }

    public function test_the_provider_filter_narrows_within_a_source_and_every_existing_tab_still_works(): void
    {
        $this->fiveConnectors();
        $names = fn (string $q) => collect($this->market($q))->pluck('company_name')->sort()->values()->all();
        $this->assertSame(['LinkedIn Co'], $names('source=connectors&source_provider=linkedin'));
        $this->assertSame(['Facebook Co'], $names('source=connectors&source_provider=facebook'));
        $this->assertSame(['X Co'], $names('source_provider=x'));
        $this->assertSame([], $names('source=llm&source_provider=linkedin'), 'a provider inside the wrong tab matches nothing');
        $this->assertCount(5, $this->market('source=connectors'));
        $this->assertCount(5, $this->market('source=all&source_provider=all'));
        $this->assertCount(5, $this->market('source_provider=' . urlencode('x; drop')), 'an unsafe value is ignored, never run');
    }

    public function test_search_and_pagination_work_across_connector_signals(): void
    {
        $this->fiveConnectors();
        $this->assertSame(['YouTube Co'], collect($this->market('search=YouTube'))->pluck('company_name')->all());
        $page1 = $this->getJson('/api/signals/opportunities?all_signals=1&per_page=2&page=1', $this->h())->assertOk();
        $page2 = $this->getJson('/api/signals/opportunities?all_signals=1&per_page=2&page=2', $this->h())->assertOk();
        $ids = array_merge(collect($page1->json('data'))->pluck('id')->all(), collect($page2->json('data'))->pluck('id')->all());
        $this->assertCount(4, array_unique($ids), 'pages do not repeat a signal');
    }

    public function test_another_organisation_sees_neither_the_signal_nor_the_connector(): void
    {
        $this->fiveConnectors();
        $this->assertSame([], $this->market('', self::T2));
        $this->assertSame([], $this->received('', self::T2)['items']);
    }

    public function test_a_rejected_or_unqualified_post_is_in_signals_received_only_and_makes_no_market_signal(): void
    {
        $c = $this->connector('linkedin', 'LinkedIn connector');
        $this->ingested($c, 'linkedin', '2026-11-10 08:00:00', '2026-11-27 09:30:00');
        $this->assertSame([], $this->market(), 'a post that never qualified is not a market signal');
        $item = $this->received()['items'][0];
        $this->assertNotSame('imported', $item['status']);
        $this->assertNull($item['opportunity_id']);
    }

    public function test_importing_the_same_event_again_never_creates_a_second_signal(): void
    {
        $c = $this->connector('linkedin', 'LinkedIn connector');
        $post = $this->ingested($c, 'linkedin', '2026-11-10 08:00:00', '2026-11-27 09:30:00');
        $first = $this->qualify($post, 'Same Co');
        $again = $this->qualify($post, 'Same Co');

        $this->assertSame(1, $first['accepted']);
        $this->assertSame(0, $again['accepted'], 'the repeat is not stored as new');
        $this->assertSame(1, DB::table('g2g_company_opportunities')->count());
        $this->assertCount(1, $this->market());
    }

    public function test_a_real_facebook_sync_run_twice_stores_each_post_once(): void
    {
        $this->app->instance(\App\Domain\Signals\Support\SafeUrlFetcher::class, new \App\Domain\Signals\Support\SafeUrlFetcher(fn () => ['93.184.216.34']));
        $this->mock(\App\Domain\Signals\Opportunities\SignalRunner::class, fn ($m) => $m->shouldReceive('aiConfigured')->andReturn(true));
        $this->mock(\App\Domain\Signals\Opportunities\OpportunityResearcher::class, fn ($m) => $m->shouldReceive('leadsFromSources')->andReturnUsing(function (array $docs) {
            $per = [];
            foreach ($docs as $d) {
                $per[(int) $d->id] = ['code' => 'NO_BUYING_EVENT', 'detail' => 'none', 'quote' => null, 'organisation' => null];
            }

            return ['qualified' => 0, 'new' => 0, 'rejected' => 0, 'candidates' => 0, 'per_source' => $per];
        }));
        Http::fake([
            '*/PAGE1/feed*' => Http::response(['data' => [['id' => 'PAGE1_1', 'message' => 'Our ScholarClone team shared an update about fee collection and attendance for schools.',
                'permalink_url' => 'https://www.facebook.com/ourpage/posts/1', 'from' => ['id' => 'PAGE1'], 'is_published' => true, 'created_time' => '2026-11-18T08:00:00+0000']]], 200),
            '*/comments*' => Http::response(['data' => []], 200),
        ]);
        $c = $this->connector('facebook_page', 'Our Page');
        $c->forceFill(['external_account_id' => 'PAGE1', 'url' => 'https://www.facebook.com/ourpage'])->save();

        foreach ([1, 2] as $_) {
            $sync = DataConnectorSync::create(['sub_institute_id' => self::T1, 'connector_id' => $c->id, 'status' => 'queued', 'started_at' => now(), 'created_by' => 1]);
            (new SyncDataConnectorJob(self::T1, (int) $c->id, (int) $sync->id, 1))->handle(app(DataConnectorRegistry::class), app(IngestionService::class), app(IngestionAnalyzer::class));
        }

        $this->assertSame(1, IngestionSource::where('connector_id', $c->id)->count(), 'the second sync adds no copy of the post');
        $post = IngestionSource::where('connector_id', $c->id)->first();
        $this->assertSame('2026-11-18', $post->published_at->toDateString(), 'published_at is the platform date, not the sync day (2026-11-20)');
    }
}
