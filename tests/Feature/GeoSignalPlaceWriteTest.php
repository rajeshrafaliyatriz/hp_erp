<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoColumnsMigration;
use App\Domain\Geo\GeoWriter;
use App\Domain\Signals\AiSignals\AiSignalScope;
use App\Domain\Signals\Market\MarketFileReader;
use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Market\QualificationGate;
use App\Domain\Signals\Opportunities\ResearchRun;
use App\Domain\Signals\Support\PlacePlaceholders;
use App\Domain\Signals\Support\SignalPlace;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * Where a signal's and a company's place comes from, and what is stored (GEO-CONTRACT parts 3 and 7, T1 items 2 and 3), on the tiny geography of tests/Fixtures/geo.
 *
 * The rules each test pins (every one was also tried by hand-mutating the code: the test goes red):
 *   - a place comes ONLY from what the record says; the scope a run was generated for is never copied in;
 *   - the signals flow's India default is country_code IN and nothing more; a country alone ("India", "Singapore") is a country, not a state;
 *   - a placeholder ("Identified from Source") stores no place words, no state and no city;
 *   - wrong is worse than missing: an ambiguous or unknown place stays empty;
 *   - a value that is there is never overwritten by an automatic flow;
 *   - a host that has not run the database step (no id columns, or no geography tables) behaves as before.
 */
class GeoSignalPlaceWriteTest extends TestCase
{
    use BuildsGeoWorld;

    private const T = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['signals.legacy_product_icp' => true]);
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
            '2026_10_31_090000_add_research_run_configuration_scope', '2026_12_07_090000_add_scope_to_g2g_company_opportunities',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        RoleKey::flushCache();
        Cache::flush();
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator']]);
        Carbon::setTestNow('2026-10-05 10:00:00');
        $this->buildGeoWorld();
        SignalPlace::flush();
    }

    protected function tearDown(): void
    {
        // The geography caches are process-wide statics: leave them clean for the next test file.
        GeoCatalog::flush();
        GeoWriter::flush();
        SignalPlace::flush();
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** Run the database step for these entities on this host (the REAL column migration). */
    private function columns(array $entities = ['signal', 'company']): void
    {
        foreach ($entities as $entity) {
            GeoColumnsMigration::up($entity);
        }
        GeoWriter::flush();
        SignalPlace::flush();
    }

    private function rec(array $over = []): array
    {
        return array_replace_recursive([
            'buyer' => ['name' => 'Place Test Pvt Ltd', 'type' => 'enterprise', 'state' => null, 'location' => null],
            'trigger_type' => 'tender', 'trigger_summary' => 'Tender for a school management platform',
            'what_happened' => 'The company published a tender.', 'source_url' => 'https://example.invalid/tenders/' . uniqid(),
            'reference_no' => 'REF/' . uniqid(), 'event_date' => '2026-10-01', 'expires_at' => '2026-10-30',
            'claim_level' => 'confirmed', 'fetch_level' => 'full_document', 'business_fit' => 'g2g',
            'candidate_need_codes' => ['N01'], 'what_we_could_sell' => 'Capability gap assessment',
            'scores' => ['buying_signal' => 4, 'problem_fit' => 4, 'product_fit' => 4, 'accessibility' => 4, 'urgency' => 4, 'potential_value' => 4, 'evidence_quality' => 4, 'reasoning' => 'r'],
        ], $over);
    }

    /** @param list<array<string, mixed>> $records */
    private function import(array $records, array $meta = ['source_label' => 'test']): array
    {
        return app(MarketImporter::class)->import(self::T, $records, $meta);
    }

    private function company(string $name = 'Place Test Pvt Ltd'): object
    {
        return DB::table('g2g_companies')->where('name', $name)->first();
    }

    /** @return list<object> the signals of a company, oldest first */
    private function signals(string $name = 'Place Test Pvt Ltd'): array
    {
        return DB::table('g2g_company_opportunities')->where('company_id', $this->company($name)->id)->orderBy('id')->get()->all();
    }

    /** @return array{0: ?int, 1: ?int, 2: ?string, 3: ?string} state id, city id, country code, how it was found */
    private function placeOf(object $row): array
    {
        return [$row->state_id !== null ? (int) $row->state_id : null, $row->city_id !== null ? (int) $row->city_id : null, $row->country_code, $row->geo_source];
    }

    // ── 1. the real texts on production that nothing could match ─────────────

    /** The texts of live-readonly-place-text.txt (1 Dec 2026): [text, the words the company keeps, the country stored]. */
    public static function theRealUnmatchedTexts(): array
    {
        return [
            'a country: India' => ['India', 'India', 'IN'],
            'a country: Singapore' => ['Singapore', 'Singapore', 'SG'],
            'a place in a country: Tuas, Singapore' => ['Tuas, Singapore', 'Tuas, Singapore', 'SG'],
            'a placeholder' => ['Identified from Source', null, 'IN'],
            'two cities in one box' => ['Ahmednagar and Pune', 'Ahmednagar and Pune', 'IN'],
        ];
    }

    #[DataProvider('theRealUnmatchedTexts')]
    public function test_the_real_unmatched_place_texts_store_exactly_this(string $text, ?string $words, string $country): void
    {
        $this->columns();

        $out = $this->import([$this->rec(['buyer' => ['location' => $text]])]);

        $this->assertSame(1, $out['accepted']);
        $company = $this->company();
        $signal = $this->signals()[0];
        // A country alone is a country: country_code and nothing more. A placeholder is nothing: the signals flow's India default, no words. Two cities are not guessed between.
        $this->assertSame([null, null, $country, null], $this->placeOf($company), "company for '{$text}'");
        $this->assertSame([null, null, $country, null], $this->placeOf($signal), "signal for '{$text}'");
        $this->assertSame($words, $company->location, 'the words are kept as written, and a placeholder is not kept as words');
        $this->assertNull($company->state, 'no state words either');
    }

    public function test_the_same_table_has_a_control_that_does_resolve_so_it_is_not_vacuous(): void
    {
        $this->columns();

        $this->import([$this->rec(['buyer' => ['location' => 'Pune, Maharashtra']])]);

        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH'), 'IN', 'text'], $this->placeOf($this->company()));
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH'), 'IN', 'text'], $this->placeOf($this->signals()[0]));
    }

    public function test_every_placeholder_the_outreach_facets_know_is_no_place(): void
    {
        $this->columns();
        foreach (['null', 'N/A', 'na', 'Unknown', 'Not available', 'not specified', 'Not Recorded', 'TBD', 'Identified from Source', ' identified   from source. '] as $i => $text) {
            $this->assertTrue(PlacePlaceholders::is($text), "'{$text}' is a placeholder");
            $this->import([$this->rec(['buyer' => ['name' => "Placeholder Co {$i}", 'location' => $text, 'state' => $text]])]);
            $c = $this->company("Placeholder Co {$i}");
            $this->assertSame([null, null, 'IN', null], $this->placeOf($c), $text);
            $this->assertNull($c->location, "'{$text}' is not stored as words");
            $this->assertNull($c->state);
        }
        $this->assertFalse(PlacePlaceholders::is('Unknown Road, Pune'), 'a real place that merely contains the word is not a placeholder');
        $this->assertSame('Pune', PlacePlaceholders::clean('  Pune '));
    }

    // ── 2. what the source states is what is stored ──────────────────────────

    public function test_the_place_a_source_states_is_stored_as_ids_for_the_company_and_the_signal_with_evidence_as_the_source(): void
    {
        $this->columns();

        $this->import([$this->rec(['buyer' => ['state' => 'Gujarat', 'city' => 'Surat', 'pincode' => '395007', 'address' => 'Ring Road, Surat', 'place_source' => 'evidence']])]);

        $company = $this->company();
        $signal = $this->signals()[0];
        $expected = [$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'evidence'];
        $this->assertSame($expected, $this->placeOf($company));
        $this->assertSame($expected, $this->placeOf($signal));
        $this->assertSame('Gujarat', $company->state, 'the words follow what the record said');
        $this->assertSame('395007', $company->postal_code);
        $this->assertSame('Ring Road, Surat', $company->address_line);
    }

    public function test_a_state_alone_gives_a_state_and_no_city(): void
    {
        $this->columns();

        $this->import([$this->rec(['buyer' => ['state' => 'Karnataka', 'place_source' => 'evidence']])]);

        $this->assertSame([$this->stateId('KA'), null, 'IN', 'evidence'], $this->placeOf($this->signals()[0]));
    }

    public function test_the_scope_a_run_was_generated_for_is_never_copied_into_a_signal_that_names_no_place(): void
    {
        $this->columns();
        $run = ResearchRun::create([
            'sub_institute_id' => self::T, 'report_date' => '2026-10-05', 'trigger' => 'manual', 'status' => 'running', 'product_key' => 'scholarclone', 'customer_model' => 'b2b',
            'region_scope' => '[{"country":"India","state":"Gujarat","city":"Surat"}]', 'scope_key' => str_repeat('a', 64),
        ]);

        $this->import([$this->rec()], ['source_label' => 'web-research', 'research_run_id' => $run->id]);

        $signal = $this->signals()[0];
        $this->assertStringContainsString('Surat', (string) $signal->region_scope, 'the run was aimed at Surat and the signal remembers the scope it was found for');
        $this->assertSame([null, null, 'IN', null], $this->placeOf($signal), 'but the signal states no place, so it is India-wide: no state, no city');
        $this->assertSame([null, null, 'IN', null], $this->placeOf($this->company()));
    }

    public function test_a_signal_that_names_no_place_takes_its_companys_place_when_it_is_created(): void
    {
        $this->columns();
        $this->import([$this->rec(['buyer' => ['state' => 'Gujarat', 'city' => 'Surat', 'place_source' => 'evidence']])]);

        $this->import([$this->rec(['trigger_summary' => 'A second, different tender for a library system'])]);

        [$first, $second] = $this->signals();
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'evidence'], $this->placeOf($second), 'copied from the company');
        $this->assertSame($this->placeOf($first), $this->placeOf($second));
    }

    public function test_a_value_that_is_there_is_never_overwritten_by_a_later_record(): void
    {
        $this->columns();
        $this->import([$this->rec(['buyer' => ['state' => 'Gujarat', 'city' => 'Surat', 'place_source' => 'evidence']])]);

        $this->import([$this->rec(['buyer' => ['state' => 'Maharashtra', 'city' => 'Pune', 'place_source' => 'evidence']])]);

        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'evidence'], $this->placeOf($this->company()), 'the company keeps the place it already had');
        [, $second] = $this->signals();
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH'), 'IN', 'evidence'], $this->placeOf($second), 'the second signal names its own place');
    }

    public function test_a_company_that_says_its_place_in_words_is_not_given_ids_from_a_record_that_disagrees(): void
    {
        $this->columns();
        DB::table('g2g_companies')->insert(['sub_institute_id' => self::T, 'name' => 'Old Words Ltd', 'normalized_name' => 'old words ltd', 'state' => 'Gujarat', 'location' => 'Surat']);
        DB::table('g2g_companies')->insert(['sub_institute_id' => self::T, 'name' => 'Agreeing Ltd', 'normalized_name' => 'agreeing ltd', 'state' => 'Gujarat', 'location' => 'Surat']);

        $this->import([$this->rec(['buyer' => ['name' => 'Old Words Ltd', 'state' => 'Maharashtra', 'city' => 'Pune', 'place_source' => 'evidence']])]);
        $this->import([$this->rec(['buyer' => ['name' => 'Agreeing Ltd', 'state' => 'Gujarat', 'city' => 'Surat', 'place_source' => 'evidence']])]);

        $old = $this->company('Old Words Ltd');
        $this->assertNull($old->state_id, 'two places for one company: neither is guessed, the words stay as they were');
        $this->assertSame('Gujarat', $old->state);
        $this->assertSame([$this->stateId('MH'), $this->cityId('Pune', 'MH'), 'IN', 'evidence'], $this->placeOf($this->signals('Old Words Ltd')[0]), 'the signal still names the place its own record states');
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'evidence'], $this->placeOf($this->company('Agreeing Ltd')), 'words and record agree: the ids are filled in');
    }

    public function test_an_ambiguous_or_unknown_place_stays_empty_and_a_clear_one_resolves(): void
    {
        $this->columns();
        $cases = [
            'Aurangabad' => [null, null],                                                  // Bihar and Maharashtra both have one
            'Salem' => [null, null],                                                       // Tamil Nadu and Uttar Pradesh both have one in the fixture
            'Atlantis' => [null, null],                                                    // not in the data
            'Aurangabad, Maharashtra' => [$this->stateId('MH'), $this->cityId('Aurangabad', 'MH')],
            'Patna' => [$this->stateId('BR'), $this->cityId('Patna', 'BR')],
        ];
        $i = 0;
        foreach ($cases as $text => [$state, $city]) {
            $name = 'Ambiguity Co ' . ++$i;
            $this->import([$this->rec(['buyer' => ['name' => $name, 'location' => $text]])]);
            $this->assertSame([$state, $city], array_slice($this->placeOf($this->company($name)), 0, 2), $text);
            $this->assertSame([$state, $city], array_slice($this->placeOf($this->signals($name)[0]), 0, 2), $text);
        }
    }

    public function test_an_unknown_state_a_producer_typed_keeps_its_words_and_gets_no_ids(): void
    {
        $this->columns();

        $this->import([$this->rec(['buyer' => ['state' => 'Exampleland']])]);

        $company = $this->company();
        $this->assertSame('Exampleland', $company->state);
        $this->assertSame([null, null, 'IN', null], $this->placeOf($company));
    }

    // ── 3. a host that has not run the database step ─────────────────────────

    public function test_a_host_without_the_id_columns_stores_what_it_always_did(): void
    {
        // The geography tables are there, the columns of the eight host tables are not (the code deployed first).
        $this->assertFalse(GeoWriter::ready('company'));
        $this->assertFalse(Schema::hasColumn('g2g_companies', 'state_id'));

        $out = $this->import([$this->rec(['buyer' => ['state' => 'Gujarat', 'city' => 'Surat', 'location' => 'Surat, Gujarat', 'place_source' => 'evidence']])]);

        $this->assertSame(1, $out['accepted']);
        $company = $this->company();
        $this->assertSame('Gujarat', $company->state, 'the words as before, not the catalogue');
        $this->assertSame('Surat, Gujarat', $company->location);
        $this->assertFalse(Schema::hasColumn('g2g_company_opportunities', 'state_id'), 'no column was added or written');
        $this->assertSame(1, DB::table('g2g_company_opportunities')->count());
    }

    public function test_a_host_without_the_geography_tables_stores_what_it_always_did(): void
    {
        foreach (['geo_aliases', 'geo_cities', 'geo_states', 'geo_zones'] as $table) {
            Schema::dropIfExists($table);
        }
        GeoCatalog::flush();
        GeoWriter::flush();
        SignalPlace::flush();
        $this->assertFalse(GeoCatalog::ready());

        $out = $this->import([$this->rec(['buyer' => ['state' => 'Gujarat', 'location' => 'Surat']])]);

        $this->assertSame(1, $out['accepted']);
        $company = $this->company();
        $this->assertSame(['Gujarat', 'Surat'], [$company->state, $company->location]);
        $this->assertTrue(SignalPlace::ofBuyer(['state' => 'Gujarat'])->isEmpty());
        $this->assertNull(SignalPlace::ofBuyer(['state' => 'Gujarat'])->countryCode, 'not even the India default without the tables');
    }

    // ── 4. other ways a record arrives ───────────────────────────────────────

    public function test_a_csv_with_city_pincode_country_and_address_columns_gives_a_placed_signal(): void
    {
        $this->columns();
        $csv = "buyer_name,buyer_type,buyer_city,buyer_pincode,buyer_country,buyer_address,trigger_type,trigger_summary,what_happened,source_url,event_date,claim_level,fetch_level,business_fit\n"
            . "CSV School Trust,school,Surat,395007,India,\"Ring Road, Surat\",expansion,A new campus opens,The trust opens a campus.,https://example.invalid/csv-1,2026-10-01,confirmed,full_document,scholar\n"
            . "Lion City Learning,enterprise,,,Singapore,,expansion,A new office opens,The company opens an office.,https://example.invalid/csv-2,2026-10-01,confirmed,full_document,scholar\n";

        $records = (new MarketFileReader())->read($csv, 'csv')['records'];
        $this->assertSame(['name', 'type', 'city', 'pincode', 'country', 'address'], array_keys($records[0]['buyer']), 'the documented headers are read');
        $out = $this->import($records, ['source_label' => 'csv']);

        $this->assertSame(2, $out['accepted'], json_encode($out['results']));
        $trust = $this->company('CSV School Trust');
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'text'], $this->placeOf($trust));
        $this->assertSame('395007', $trust->postal_code);
        $this->assertSame('Ring Road, Surat', $trust->address_line);
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'text'], $this->placeOf($this->signals('CSV School Trust')[0]));
        $this->assertSame([null, null, 'SG', null], $this->placeOf($this->company('Lion City Learning')), 'a country alone gives the country only');
    }

    public function test_the_ai_delivery_region_reads_the_city_and_drops_what_the_data_does_not_have(): void
    {
        $this->assertSame('[{"country":"India","state":"Gujarat","city":"Surat"}]', AiSignalScope::region(['state' => 'Gujarat', 'city' => 'Surat']));
        $this->assertSame('[{"country":"India","state":"Gujarat","city":null}]', AiSignalScope::region(['state' => 'Gujarat', 'city' => 'Nowhereville']), 'a city the data does not have is left out, never guessed');
        $this->assertSame('[{"country":"Singapore","state":null,"city":null}]', AiSignalScope::region(['country' => 'Singapore']));
        $this->assertNull(AiSignalScope::region(['state' => 'Identified from Source']), 'a placeholder is no place');
        $this->assertSame('[{"country":"India","state":"Gujarat","city":null}]', AiSignalScope::region(['state' => 'Gujarat']), 'unchanged without a city');
    }

    public function test_an_ai_delivery_record_is_placed_by_the_same_importer(): void
    {
        $this->columns();
        $record = $this->rec(['buyer' => ['state' => 'Gujarat', 'city' => 'Surat', 'country' => 'India']]);
        $scope = AiSignalScope::forRecord($record, self::T);

        $this->import([$record], ['source_label' => 'ai:claude']);

        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'text'], $this->placeOf($this->signals()[0]), 'ids on the row, not only the region_scope text');
        $this->assertSame('[{"country":"India","state":"Gujarat","city":"Surat"}]', $scope['region_scope']);
    }

    public function test_the_gate_passes_the_place_through_drops_placeholders_and_keeps_the_government_track_rule(): void
    {
        $gate = new QualificationGate();
        $r = $this->rec(['buyer' => ['name' => 'NCERT', 'type' => 'government', 'state' => 'Delhi', 'city' => 'New Delhi', 'pincode' => '110016', 'address' => 'Sri Aurobindo Marg',
            'location' => 'Identified from Source', 'country' => 'India', 'place_source' => 'evidence', 'state_id' => '7', 'city_id' => 'x'],
            'trigger_summary' => 'Mission Karmayogi capacity building programme']);

        $v = $gate->evaluate($r);

        $this->assertTrue($v['ok'], json_encode($v));
        $buyer = $v['record']['buyer'];
        $this->assertSame(['Delhi', 'New Delhi', '110016', 'Sri Aurobindo Marg', 'India', 'evidence', 7, null], [$buyer['state'], $buyer['city'], $buyer['pincode'], $buyer['address'], $buyer['country'], $buyer['place_source'], $buyer['state_id'], $buyer['city_id']]);
        $this->assertNull($buyer['location'], 'a placeholder never leaves the gate');
        $this->assertTrue($v['record']['is_government_track'], 'a state READ from a source text does not make a central body a state body');

        $declared = $r;
        unset($declared['buyer']['place_source']);
        $this->assertFalse($gate->evaluate($declared)['record']['is_government_track'], 'a state the producer DECLARED still does, as before');
    }

    // ── 5. a signal typed by hand ────────────────────────────────────────────

    private function manualBody(array $over = []): array
    {
        return $over + ['product' => 'enterprise_brain', 'customer_model' => 'b2b', 'company_name' => 'Hand Typed Plastics Pvt Ltd',
            'summary' => 'Hand Typed Plastics announced on LinkedIn that it is opening a second plant and hiring a plant IT head.',
            'source_url' => 'https://www.linkedin.com/posts/hand-typed_expansion-' . uniqid()];
    }

    private function h(): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => self::T, 'user_profile_id' => 1]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];
    }

    public function test_a_signal_typed_by_hand_is_placed_from_its_location_or_its_picked_ids_and_from_nothing_else(): void
    {
        $this->columns();
        $typed = $this->postJson('/api/signals/opportunities/manual', $this->manualBody(['location' => 'Surat, Gujarat']), $this->h());
        $picked = $this->postJson('/api/signals/opportunities/manual', $this->manualBody(['company_name' => 'Picked Forge Ltd', 'state_id' => $this->stateId('KA'), 'city_id' => $this->cityId('Mysuru', 'KA')]), $this->h());
        $none = $this->postJson('/api/signals/opportunities/manual', $this->manualBody(['company_name' => 'Nowhere Mills Ltd']), $this->h());
        $mismatch = $this->postJson('/api/signals/opportunities/manual', $this->manualBody(['company_name' => 'Mismatch Ltd', 'state_id' => $this->stateId('GJ'), 'city_id' => $this->cityId('Pune', 'MH')]), $this->h());

        $this->assertSame([201, 201, 201, 201], [$typed->status(), $picked->status(), $none->status(), $mismatch->status()], json_encode([$typed->json(), $picked->json(), $none->json()]));
        $this->assertSame([$this->stateId('GJ'), $this->cityId('Surat', 'GJ'), 'IN', 'text'], $this->placeOf(DB::table('g2g_company_opportunities')->find($typed->json('data.id'))));
        $this->assertSame([$this->stateId('KA'), $this->cityId('Mysuru', 'KA'), 'IN', 'selected'], $this->placeOf(DB::table('g2g_company_opportunities')->find($picked->json('data.id'))));
        $this->assertSame([null, null, 'IN', null], $this->placeOf(DB::table('g2g_company_opportunities')->find($none->json('data.id'))), 'nothing typed, nothing stored but the India default');
        $this->assertSame([null, null, 'IN', null], $this->placeOf(DB::table('g2g_company_opportunities')->find($mismatch->json('data.id'))), 'a city that is not in the state is not guessed into a place');
    }
}
