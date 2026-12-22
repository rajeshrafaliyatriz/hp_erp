<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoColumnsMigration;
use App\Domain\Geo\GeoWriter;
use App\Domain\Portfolio\ProductOffer;
use App\Domain\Signals\Icp\IcpProfile;
use App\Domain\Signals\Icp\IcpProfileValidator;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Opportunities\ResearchRun;
use App\Domain\Signals\Opportunities\ResearchRunScope;
use App\Domain\Signals\Products\SubProductIcp;
use App\Domain\Signals\Support\RegionInvalid;
use App\Domain\Signals\Support\RegionScope;
use App\Domain\Signals\Support\SignalPlace;
use App\Models\auth\tbluserModel;
use App\Support\QueueWorkerLauncher;
use App\Support\RoleKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * An India ZONE as a place of a Generate Signals request (GEO-CONTRACT 2.4, T1 item 1), on the geography of tests/Fixtures/geo (west = Gujarat + Maharashtra, east = Bihar, north =
 * Delhi). A zone is one place of the five, stands for every state of the zone, is stored on the run as {country, state: null, city: null, zone}, and matches a signal that names ANY of
 * its states. A state or city place is stored exactly as before, so the fingerprints and the rows already found keep matching. Real POST /api/signals/research/run and the real feed.
 */
class GeoSignalZoneScopeTest extends TestCase
{
    use BuildsGeoWorld;

    private const T = 1;

    protected function setUp(): void
    {
        parent::setUp();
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
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_10_08_120000_add_readiness_confirmation_to_g2g_product_offers',
            '2026_11_29_090000_add_assessment_to_g2g_company_opportunities', '2026_12_01_090000_add_product_key_to_signals_runs_and_sources',
            '2026_10_31_090000_add_research_run_configuration_scope', '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_10_14_100000_create_g2g_icp_profiles_tables',
            '2026_11_29_100000_add_date_provenance_to_g2g_research_sources', '2026_11_29_110000_add_modified_date_to_g2g_research_sources',
            '2026_10_13_100000_create_g2g_target_accounts_table', '2026_10_27_200000_add_icp_config_to_g2g_product_offers_table',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        RoleKey::flushCache();
        Cache::flush();
        Storage::fake('local');
        Carbon::setTestNow('2026-10-20 10:00:00');
        config([
            'ai.provider.gemini.api_key' => 'test-key', 'signals.ai_attempts' => 2, 'signals.web_search.driver' => 'tavily', 'signals.web_search.tavily_key' => 'tvly-test-key',
            'signals.web_search.min_interval_ms' => 0, 'signals.icp.scholar_k12_tenants' => [self::T], 'signals.queue_pickup_seconds' => 180, 'signals.stale_run_minutes' => 15,
        ]);
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator']]);
        ProductProfile::create([
            'sub_institute_id' => self::T, 'product_name' => 'ScholarClone K-12 Bundle', 'description' => 'School ERP and LMS.', 'problems_solved' => 'Disconnected school systems',
            'features' => 'ERP, LMS', 'target_industries' => ['Education'], 'target_markets' => ['Gujarat'], 'keywords' => ['school erp'], 'excluded' => [], 'research_enabled' => true,
            'research_frequency' => 'daily', 'recency_days' => 30,
        ]);
        $this->buildGeoWorld();
        SignalPlace::flush();
    }

    protected function tearDown(): void
    {
        QueueWorkerLauncher::fake(null);
        ResearchRun::flushEventListeners();
        GeoCatalog::flush();
        GeoWriter::flush();
        SignalPlace::flush();
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function h(): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => self::T, 'user_profile_id' => 1]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];
    }

    private function offer(string $id = 'FEE-1'): ProductOffer
    {
        return ProductOffer::create(['sub_institute_id' => self::T, 'offer_id' => $id, 'name' => 'Fee Suite', 'parent_product' => 'Scholar K-12', 'readiness_status' => 'In development',
            'what_it_does' => 'Online fee collection, receipts and parent reminders for schools.', 'modules_components' => 'Fee engine; receipts', 'needs_solved' => ['N13'],
            'primary_segments' => ['K12-PVT'], 'trigger_signals' => ['expansion'], 'is_user_edited' => true]);
    }

    private function generate(array $body)
    {
        return $this->postJson('/api/signals/research/run', $body + ['product' => 'scholarclone'], $this->h());
    }

    private function zone(string $code = 'west'): array
    {
        return ['country' => 'India', 'zone' => $code];
    }

    // ── the scope itself ─────────────────────────────────────────────────────

    public function test_a_zone_is_one_place_stored_with_its_zone_and_every_other_place_is_stored_exactly_as_before(): void
    {
        $scope = RegionScope::fromInput([$this->zone('west'), ['country' => 'India', 'state' => 'Gujarat', 'city' => 'Surat'], ['country' => 'India', 'state' => 'Bihar']]);

        $this->assertSame([
            ['country' => 'India', 'state' => null, 'city' => null, 'zone' => 'west'],
            ['country' => 'India', 'state' => 'Gujarat', 'city' => 'Surat'],
            ['country' => 'India', 'state' => 'Bihar', 'city' => null],
        ], $scope->selections(), 'a state or city place gains no field; only a zone carries `zone`');
        $this->assertSame('[{"country":"India","state":"Gujarat","city":"Surat"}]', ResearchRunScope::regionJson([$scope->selections()[1]]), 'the stored text of a state place is byte-for-byte what it was');
        $this->assertSame('[{"country":"India","state":null,"city":null,"zone":"west"}]', ResearchRunScope::regionJson([$scope->selections()[0]]));
        $this->assertEquals($scope, RegionScope::fromInput($scope->selections()), 'what is stored reads back as the same scope (the job receives the selections)');
        $this->assertSame(RegionScope::fromInput([$this->zone('north_east')])->selections(), RegionScope::fromInput([['country' => 'india', 'zone' => 'North-East']])->selections(), 'a zone as people write it');
        $this->assertNotSame(ResearchRunScope::key(1, 'p', null, 'b2b', [$this->zone('west') + ['state' => null, 'city' => null]]), ResearchRunScope::key(1, 'p', null, 'b2b', [$this->zone('east') + ['state' => null, 'city' => null]]), 'another zone is another scope');
    }

    public function test_a_zone_counts_as_one_place_against_the_cap_of_five(): void
    {
        $four = array_map(fn ($s) => ['country' => 'India', 'state' => $s], ['Gujarat', 'Maharashtra', 'Bihar', 'Karnataka']);

        $this->assertCount(5, RegionScope::fromInput([...$four, $this->zone('north')])->selections(), 'four states and a zone: five places');
        $this->expectException(RegionInvalid::class);
        RegionScope::fromInput([...$four, $this->zone('north'), $this->zone('east')]);
    }

    public function test_a_zone_that_makes_no_sense_is_refused_with_a_reason(): void
    {
        $cases = [
            'an unknown zone' => [$this->zone('atlantis')],
            'a zone with a state' => [['country' => 'India', 'zone' => 'west', 'state' => 'Gujarat']],
            'a zone with a city' => [['country' => 'India', 'zone' => 'west', 'city' => 'Surat']],
            'a zone of another country' => [['country' => 'United States', 'zone' => 'west']],
        ];
        foreach ($cases as $why => $input) {
            try {
                RegionScope::fromInput($input);
                $this->fail("{$why} should be refused");
            } catch (RegionInvalid $e) {
                $this->assertNotSame([], $e->problems, $why);
            }
        }
    }

    public function test_a_zone_is_refused_while_the_geography_is_not_set_up_on_this_host(): void
    {
        foreach (['geo_aliases', 'geo_cities', 'geo_states', 'geo_zones'] as $table) {
            Schema::dropIfExists($table);
        }
        GeoCatalog::flush();

        try {
            RegionScope::fromInput([$this->zone('west')]);
            $this->fail('no tables, no zone');
        } catch (RegionInvalid $e) {
            $this->assertStringContainsString('not set up', $e->getMessage());
        }
        $this->assertSame('Gujarat, India', RegionScope::fromInput([['country' => 'India', 'state' => 'Gujarat']])->label(), 'places without a zone are read as always');
    }

    public function test_a_zone_stands_for_every_one_of_its_states_in_the_query_the_label_the_cover_and_the_evidence(): void
    {
        $scope = RegionScope::fromInput([$this->zone('west')]);

        $this->assertSame(['Gujarat', 'Maharashtra'], $scope->terms());
        $this->assertSame('West India (Gujarat, Maharashtra)', $scope->label());
        $this->assertStringEndsWith('("Gujarat" OR "Maharashtra")', $scope->applyToQuery('school ERP', []));
        $this->assertTrue($scope->covers(['Maharashtra']));
        $this->assertFalse($scope->covers(['Bihar']), 'a state of another zone is not covered');
        $this->assertSame('india', $scope->singleCountry());
        // the source must name one of the states (the same rule as a state place)
        $this->assertEquals(['status' => 'confirmed', 'matched' => 'Maharashtra', 'level' => 'zone', 'basis' => 'source_text'], $scope->evidence('Pune', 'A new campus opens in Pune, Maharashtra next year'));
        $this->assertSame('outside', $scope->evidence('Patna', 'A new campus opens in Patna, Bihar next year')['status'], 'another zone is outside');
        $this->assertSame('outside', $scope->evidence(null, 'A new campus opens next year')['status'], 'a source that names no state of the zone is outside, like a state request');
    }

    // ── the real run endpoint ────────────────────────────────────────────────

    public function test_generating_for_a_zone_stores_the_zone_on_the_run_and_hands_the_job_the_same_selection(): void
    {
        $res = $this->generate(['regions' => [$this->zone('west')]])->assertStatus(202);

        $run = ResearchRun::findOrFail($res->json('data.run_id'));
        $this->assertSame('[{"country":"India","state":null,"city":null,"zone":"west"}]', $run->region_scope);
        Queue::assertPushed(\App\Jobs\RunOpportunityResearchJob::class, fn ($job) => $job->regions === [['country' => 'India', 'state' => null, 'city' => null, 'zone' => 'west']]);
        $this->assertStringContainsString('West India', (string) $run->stage_message, 'the first run message names the zone and its states');
    }

    public function test_a_sub_products_icp_keeps_the_zone_as_its_region(): void
    {
        $this->offer();

        $res = $this->generate(['offer_id' => 'FEE-1', 'customer_model' => 'b2b', 'regions' => [$this->zone('west')]])->assertStatus(202);

        $res->assertJsonPath('data.icp_sync.status', 'created');
        $icp = IcpProfile::where('key', SubProductIcp::key('FEE-1', 'b2b'))->firstOrFail();
        $this->assertSame(['Gujarat', 'Maharashtra'], $icp->config['regions'], 'research searches with the states of the zone');
        $this->assertSame('west', $icp->config['locations'][0]['zone']);
        $this->assertSame([], app(IcpProfileValidator::class)->validate($icp->config), 'a valid ICP: the zone is a known setting, not dropped and not refused');
    }

    public function test_a_bad_zone_or_a_sixth_place_is_refused_by_the_endpoint_before_a_run_is_made(): void
    {
        $this->generate(['regions' => [['country' => 'India', 'zone' => 'west', 'state' => 'Gujarat']]])->assertStatus(422)->assertJsonPath('code', 'invalid_region');
        $this->generate(['regions' => [$this->zone('nowhere')]])->assertStatus(422)->assertJsonPath('code', 'invalid_region');
        $six = array_map(fn ($s) => ['country' => 'India', 'state' => $s], ['Gujarat', 'Maharashtra', 'Bihar', 'Karnataka', 'Delhi']);
        $this->generate(['regions' => [...$six, $this->zone('east')]])->assertStatus(422)->assertJsonPath('code', 'invalid_region');
        $this->assertSame(0, ResearchRun::count());
    }

    // ── the feed: a zone matches the signals whose state is in it ────────────

    private function signal(string $name, ?string $regionScope, ?string $stateCode = null): int
    {
        $company = DB::table('g2g_companies')->insertGetId(['sub_institute_id' => self::T, 'name' => $name, 'normalized_name' => strtolower($name), 'created_at' => now(), 'updated_at' => now()]);

        return (int) DB::table('g2g_company_opportunities')->insertGetId([
            'sub_institute_id' => self::T, 'company_id' => $company, 'title' => $name, 'category' => 'hiring', 'observed_event' => 'e', 'why_indicates_need' => 'w', 'product_fit' => 'f',
            'recommended_action' => 'a', 'priority' => 'Medium', 'qualification' => 'Monitoring', 'confidence' => 'Medium', 'review_status' => 'New', 'sources' => '[]', 'fingerprint' => uniqid(),
            'first_discovered_at' => now(), 'last_verified_at' => now(), 'region_scope' => $regionScope, 'created_at' => now(), 'updated_at' => now(),
        ] + ($stateCode !== null ? ['state_id' => $this->stateId($stateCode)] : []));
    }

    private function feed(array $regions): array
    {
        $q = http_build_query(['scope_filter' => 1, 'expired' => 'include', 'per_page' => 50, 'regions' => $regions]);

        return collect($this->getJson("/api/signals/opportunities?{$q}", $this->h())->assertOk()->json('data'))->pluck('title')->sort()->values()->all();
    }

    public function test_the_feed_matches_a_zone_to_signals_in_its_states_and_never_to_a_state_less_one(): void
    {
        GeoColumnsMigration::up('signal');
        GeoWriter::flush();
        $this->signal('Gujarat run', '[{"country":"India","state":"Gujarat","city":null}]');
        $this->signal('Pune run', '[{"country":"India","state":"Maharashtra","city":"Pune"}]');
        $this->signal('Bihar run', '[{"country":"India","state":"Bihar","city":null}]');
        $this->signal('India-wide run', '[{"country":"India","state":null,"city":null}]');
        $this->signal('Own state only', null, 'GJ');
        $this->signal('Zone run west', '[{"country":"India","state":null,"city":null,"zone":"west"}]');
        $this->signal('Zone run east', '[{"country":"India","state":null,"city":null,"zone":"east"}]');
        $this->signal('Unplaced', null);

        $west = $this->feed([$this->zone('west')]);
        $east = $this->feed([$this->zone('east')]);

        $this->assertSame(['Gujarat run', 'Own state only', 'Pune run', 'Zone run west'], $west, 'its states (by the stored scope or by the signal\'s own state) and its own zone');
        $this->assertNotContains('India-wide run', $west, 'a signal with no state is not in a zone');
        $this->assertNotContains('Unplaced', $west);
        $this->assertSame(['Bihar run', 'Zone run east'], $east);
        $this->assertSame(['Gujarat run'], $this->feed([['country' => 'India', 'state' => 'Gujarat']]), 'a state request still reads the stored scope exactly as before');
    }
}
