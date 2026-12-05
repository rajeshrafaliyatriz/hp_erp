<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoColumnsMigration;
use App\Domain\Geo\GeoWriter;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Support\SafeUrlFetcher;
use App\Domain\Signals\Support\SignalPlace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * The extraction step (GEO-CONTRACT part 3, T1 item 2): a signal's place is read OUT OF THE SOURCE the model was shown, never from the scope the run was aimed at and never from what
 * the model "knows". The real research pipeline runs here (search and model answers are mocked, nothing leaves the machine) on the tiny geography of tests/Fixtures/geo:
 *   - the prompt asks for state, city, pincode and address, each only if a source states it;
 *   - a place the source text does not state is dropped (as a whole word or number: "mp" inside "ramp" is not a state), however sure the model was;
 *   - what is stated is stored as ids, with `evidence` as the source of the place;
 *   - the India default still applies to a signal that states no place at all, and a placeholder stores nothing.
 */
class GeoSignalExtractionTest extends TestCase
{
    use BuildsGeoWorld;

    private const T = 1;

    private const SNIPPET = 'Podar World School, Alkapuri Road, Vadodara, Gujarat 390007 announced a new campus and is hiring an ERP administrator ahead of admissions 2027.';

    private const QUOTE = 'Podar World School, Alkapuri Road, Vadodara, Gujarat 390007 announced a new campus and is hiring an ERP administrator';

    protected function setUp(): void
    {
        parent::setUp();
        config(['signals.legacy_product_icp' => true, 'signals.discovery.screen_off_topic' => false]);
        foreach ([
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_200000_add_research_sources_and_signal_kind', '2026_09_30_220000_create_g2g_portfolio_and_partners_tables',
            '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities', '2026_12_01_090000_add_product_key_to_signals_runs_and_sources', '2026_10_14_100000_create_g2g_icp_profiles_tables', '2026_10_13_100000_create_g2g_target_accounts_table', '2026_10_31_090000_add_research_run_configuration_scope', '2026_12_07_090000_add_scope_to_g2g_company_opportunities',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        Cache::flush();
        Storage::fake('local');
        Carbon::setTestNow('2026-10-20 10:00:00');
        config([
            'ai.provider.gemini.api_key' => 'test-key', 'signals.ai_attempts' => 1,
            'signals.web_search.driver' => 'tavily', 'signals.web_search.tavily_key' => 'tvly-test-key',
            'signals.web_search.min_interval_ms' => 0, 'signals.icp.scholar_k12_tenants' => [self::T],
        ]);
        $this->app->instance(SafeUrlFetcher::class, new SafeUrlFetcher(fn () => ['93.184.216.34']));
        ProductProfile::create([
            'sub_institute_id' => self::T, 'product_name' => 'ScholarClone K-12 Bundle', 'description' => 'School ERP, LMS, teacher and career intelligence.',
            'problems_solved' => 'Disconnected school systems', 'features' => 'ERP, LMS', 'target_industries' => ['Education'], 'target_markets' => ['Gujarat'],
            'keywords' => ['school erp'], 'excluded' => [], 'research_enabled' => true, 'research_frequency' => 'daily', 'recency_days' => 30,
        ]);
        $this->buildGeoWorld();
        GeoColumnsMigration::up('signal');
        GeoColumnsMigration::up('company');
        GeoWriter::flush();
        SignalPlace::flush();
    }

    protected function tearDown(): void
    {
        GeoCatalog::flush();
        GeoWriter::flush();
        SignalPlace::flush();
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** What the model returns for the snippet: the place fields are what each test varies. */
    private function lead(array $place = [], string $quote = self::QUOTE): array
    {
        return $place + [
            'company_name' => 'Podar World School', 'website' => null, 'industry' => null, 'location' => null, 'state' => null, 'city' => null, 'pincode' => null, 'address' => null,
            'buyer_type' => 'school', 'context' => null, 'trigger_type' => 'expansion',
            'needs_statement' => 'Podar World School is growing and needs a school system running from day one.',
            'closing_date' => null, 'what_happened' => 'Podar World School is opening a new campus. It is also hiring an ERP administrator.',
            'trigger_summary' => 'Growth points to systems being set up now.',
            'likely_problem' => 'Growth needs admissions, fees and attendance working from the first day. Our school management system covers all three.',
            'what_we_could_sell' => 'school management system for the new campus covering admissions, fees and attendance', 'product_part' => 'school_erp',
            'fit_reason' => 'A new campus needs admissions, fees and attendance set up from day one.', 'intent_indicators' => [],
            'entry_point' => 'discovery_meeting', 'entry_point_reason' => null, 'soft_marketing_angle' => 'Ask for the principal or the trustee. Open with running every campus from one system.',
            'likely_stakeholder' => null,
            'scores' => ['buying_signal' => 5, 'problem_fit' => 5, 'product_fit' => 5, 'accessibility' => 4, 'urgency' => 5, 'potential_value' => 5, 'evidence_quality' => 4, 'reasoning' => 'Strong.'],
            'inference_reasoning' => null, 'event_date' => null, 'source_ids' => ['S1'], 'evidence_quote' => $quote,
        ];
    }

    private function research(array $lead, string $content = self::SNIPPET): void
    {
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
        Http::fake([
            'api.tavily.com/*' => Http::response(['results' => [['url' => 'https://news.example.com/podar-campus', 'title' => 'Podar opens a campus', 'content' => $content, 'published_date' => '2026-10-15']]], 200),
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['opportunities' => [$lead]])]]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
            ], 200),
            '*/robots.txt' => Http::response('', 404),
            '*' => Http::response('<html><body><p>nothing</p></body></html>', 200, ['Content-Type' => 'text/html']),
        ]);
        $this->artisan('signals:research', ['--tenant' => self::T, '--trigger' => 'manual'])->assertExitCode(0);
    }

    /** @return array{0: ?int, 1: ?int, 2: ?string, 3: ?string} state id, city id, country code, how it was found */
    private function placeOf(string $table): array
    {
        $row = DB::table($table)->orderBy('id')->first();
        $this->assertNotNull($row, "a row in {$table}");

        return [$row->state_id !== null ? (int) $row->state_id : null, $row->city_id !== null ? (int) $row->city_id : null, $row->country_code, $row->geo_source];
    }

    // ── what is asked ────────────────────────────────────────────────────────

    public function test_the_prompt_asks_for_state_city_pincode_and_address_only_if_a_source_states_them(): void
    {
        $this->research($this->lead());

        $body = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Request $r) => str_contains($r->url(), 'generativelanguage'));
        $strings = [];
        $data = $body->data();
        array_walk_recursive($data, function ($v) use (&$strings) {
            if (is_string($v)) {
                $strings[] = $v;
            }
        });
        $prompt = implode("\n", $strings);

        foreach (['"state":"<state or union territory of the organisation, only if a source states it, else null>"', '"city":"<city or town of the organisation', '"pincode":"<6-digit PIN code', '"address":"<street address',
            'never use the region this search was aimed at', 'Never work out a city from a state or a state from a city'] as $needle) {
            $this->assertStringContainsString($needle, $prompt, $needle);
        }
    }

    // ── what is kept ─────────────────────────────────────────────────────────

    public function test_a_place_the_source_states_is_stored_as_ids_with_evidence_as_its_source(): void
    {
        $this->research($this->lead(['state' => 'Gujarat', 'city' => 'Vadodara', 'pincode' => '390007', 'address' => 'Alkapuri Road']));

        $expected = [$this->stateId('GJ'), $this->cityId('Vadodara', 'GJ'), 'IN', 'evidence'];
        $this->assertSame($expected, $this->placeOf('g2g_company_opportunities'));
        $this->assertSame($expected, $this->placeOf('g2g_companies'));
        $company = DB::table('g2g_companies')->first();
        $this->assertSame(['390007', 'Alkapuri Road', 'Gujarat'], [$company->postal_code, $company->address_line, $company->state]);
    }

    public function test_a_place_the_source_does_not_state_is_dropped_however_sure_the_model_was(): void
    {
        // The model "knows" the school is in Mumbai, Maharashtra, PIN 400001, on Marine Drive: none of it is in the source.
        $this->research($this->lead(['state' => 'Maharashtra', 'city' => 'Mumbai', 'pincode' => '400001', 'address' => 'Marine Drive']));

        $this->assertSame([null, null, 'IN', null], $this->placeOf('g2g_company_opportunities'), 'nothing stated, nothing stored but the India default');
        $company = DB::table('g2g_companies')->first();
        $this->assertNull($company->postal_code);
        $this->assertNull($company->address_line);
        $this->assertNull($company->state);
    }

    public function test_part_of_another_word_is_not_a_state_and_a_two_letter_code_is_not_accepted(): void
    {
        // "MP" sits inside "ramp" (not a whole word). "UP" IS a whole word here ("ramping up"), but it is also the code of Uttar Pradesh: two letters are too easily another word, so
        // it is not accepted as a state. Wrong is worse than missing.
        $this->research($this->lead(['state' => 'MP'], 'Podar World School opened a new ramp and is hiring an ERP administrator ahead of admissions 2027'), 'Podar World School opened a new ramp and is hiring an ERP administrator ahead of admissions 2027.');
        $this->assertSame([null, null, 'IN', null], $this->placeOf('g2g_company_opportunities'), 'inside another word');

        DB::table('g2g_company_opportunities')->delete();
        DB::table('g2g_companies')->delete();
        $this->research($this->lead(['state' => 'UP'], 'Podar World School is ramping up with a new campus and hiring an ERP administrator'), 'Podar World School is ramping up with a new campus and hiring an ERP administrator ahead of admissions 2027.');
        $this->assertSame([null, null, 'IN', null], $this->placeOf('g2g_company_opportunities'), 'a two-letter code is not accepted');
    }

    public function test_a_pin_code_must_be_in_the_source_and_a_placeholder_stores_nothing(): void
    {
        $this->research($this->lead(['state' => 'Gujarat', 'pincode' => '380009', 'location' => 'Identified from Source']));

        $this->assertSame([$this->stateId('GJ'), null, 'IN', 'evidence'], $this->placeOf('g2g_company_opportunities'), 'the state is stated, the city is not');
        $company = DB::table('g2g_companies')->first();
        $this->assertNull($company->postal_code, '380009 is not in the source (390007 is)');
        $this->assertNull($company->location, 'a placeholder is not stored as words');
    }

    public function test_the_scope_the_run_was_aimed_at_never_becomes_the_signals_place(): void
    {
        // The run is aimed at Surat, Gujarat and the source names Surat (so the region rule keeps the candidate as "confirmed"); the model gives no state and no city.
        // The signal is NOT given Surat: a place is only what the record states for the organisation, never what the run was looking for.
        $content = 'Podar World School announced a new campus in Surat and is hiring an ERP administrator ahead of admissions 2027.';
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
        Http::fake([
            'api.tavily.com/*' => Http::response(['results' => [['url' => 'https://news.example.com/podar-surat', 'title' => 'Podar opens a campus', 'content' => $content, 'published_date' => '2026-10-15']]], 200),
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['opportunities' => [$this->lead([], 'Podar World School announced a new campus in Surat and is hiring an ERP administrator')]])]]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
            ], 200),
            '*/robots.txt' => Http::response('', 404),
            '*' => Http::response('<html><body><p>nothing</p></body></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $run = app(\App\Domain\Signals\Opportunities\OpportunityResearcher::class)->run(self::T, 'manual', null, null, null, null, 'scholarclone', [['country' => 'India', 'state' => 'Gujarat', 'city' => 'Surat']]);

        $signal = DB::table('g2g_company_opportunities')->first();
        $this->assertNotNull($signal, 'the candidate was kept: ' . (string) $run->stage_message);
        $this->assertStringContainsString('Surat', (string) $signal->region_scope, 'the signal remembers the scope it was found for');
        $this->assertSame('confirmed', json_decode((string) $signal->assessment, true)['region']['status'], 'and the source names the requested place');
        $this->assertSame([null, null, 'IN', null], $this->placeOf('g2g_company_opportunities'), 'but it states no place for the organisation, so none is stored');
        $this->assertSame([null, null, 'IN', null], $this->placeOf('g2g_companies'));
    }
}
