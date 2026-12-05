<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoColumnsMigration;
use App\Domain\Geo\GeoWriter;
use App\Domain\Signals\Support\SignalPlace;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * The Ingestion Engine's lists by place (GEO-CONTRACT 2.2): /signals/ingestion/sources and /signals/ingestion/findings.
 *
 * What links them to a place: a finding records only its source (g2g_ingestion_findings has no column that points at a signal), and a source is linked to the signals it produced by
 * g2g_company_opportunities.ingestion_source_id. So a row's places are the places of the signals of its source - several possibly - and the rule is: a row passes when ONE signal of
 * its source matches every level chosen together; a source with no signal is Not recorded; an option's count is the number of rows with a signal in it (a row once per option).
 */
class GeoSignalIngestionListsTest extends TestCase
{
    use BuildsGeoWorld;

    private const T = 1;

    /** @var array<string, int> */
    private array $src = [];

    /** @var array<string, list<int>> finding ids by source letter */
    private array $finding = [];

    protected function setUp(): void
    {
        parent::setUp();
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
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        RoleKey::flushCache();
        Cache::flush();
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator']]);
        $this->buildGeoWorld();
        SignalPlace::flush();
    }

    protected function tearDown(): void
    {
        GeoCatalog::flush();
        GeoWriter::flush();
        SignalPlace::flush();
        parent::tearDown();
    }

    // ── the world ────────────────────────────────────────────────────────────

    /**
     * A  two signals: Ahmedabad and Surat (Gujarat)        2 findings
     * B  two signals: Gujarat (no city) and Delhi          1 finding
     * C  one signal:  Patna (Bihar, east)                  1 finding
     * D  no signal at all                                  2 findings
     */
    private function world(bool $withPlaces = true): void
    {
        $this->src = [];
        $signalAt = function (string $letter, ?string $state, ?string $city) use ($withPlaces) {
            $company = DB::table('g2g_companies')->insertGetId(['sub_institute_id' => self::T, 'name' => "Co {$letter} " . uniqid(), 'normalized_name' => uniqid(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('g2g_company_opportunities')->insert([
                'sub_institute_id' => self::T, 'company_id' => $company, 'ingestion_source_id' => $this->src[$letter], 'title' => 'S ' . uniqid(), 'category' => 'hiring', 'observed_event' => 'e',
                'why_indicates_need' => 'w', 'product_fit' => 'f', 'recommended_action' => 'a', 'priority' => 'Medium', 'qualification' => 'Monitoring', 'confidence' => 'Medium',
                'review_status' => 'New', 'sources' => '[]', 'fingerprint' => uniqid(), 'first_discovered_at' => now(), 'last_verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ] + ($withPlaces && $state !== null ? ['state_id' => $this->stateId($state), 'city_id' => $city ? $this->cityId($city, $state) : null, 'country_code' => 'IN'] : []));
        };
        foreach (['A' => 2, 'B' => 1, 'C' => 1, 'D' => 2] as $letter => $findings) {
            $this->src[$letter] = (int) DB::table('g2g_ingestion_sources')->insertGetId(['sub_institute_id' => self::T, 'type' => 'file', 'name' => "Source {$letter}", 'status' => 'ready', 'created_at' => now(), 'updated_at' => now()]);
            $analysis = (int) DB::table('g2g_ingestion_analyses')->insertGetId(['sub_institute_id' => self::T, 'source_id' => $this->src[$letter], 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);
            for ($i = 1; $i <= $findings; $i++) {
                $this->finding[$letter][] = (int) DB::table('g2g_ingestion_findings')->insertGetId(['sub_institute_id' => self::T, 'source_id' => $this->src[$letter], 'analysis_id' => $analysis, 'kind' => 'insight',
                    'title' => "Finding {$letter}{$i}", 'detail' => 'd', 'evidence' => '[]', 'review_status' => 'New', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $signalAt('A', 'GJ', 'Ahmedabad');
        $signalAt('A', 'GJ', 'Surat');
        $signalAt('B', 'GJ', null);
        $signalAt('B', 'DL', null);
        $signalAt('C', 'BR', 'Patna');
    }

    private function columns(): void
    {
        GeoColumnsMigration::up('signal');
        GeoWriter::flush();
        SignalPlace::flush();
    }

    private function api(string $url)
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => self::T, 'user_profile_id' => 1]);

        return $this->getJson($url, ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken]);
    }

    /** @return list<int> */
    private function sourceIds(string $q = ''): array
    {
        $ids = array_map('intval', array_column($this->api('/api/signals/ingestion/sources?' . $q)->assertOk()->json('data'), 'id'));
        sort($ids);

        return $ids;
    }

    /** @return list<int> */
    private function findingIds(string $q = ''): array
    {
        $ids = array_map('intval', array_column($this->api('/api/signals/ingestion/findings?per_page=50&' . $q)->assertOk()->json('data'), 'id'));
        sort($ids);

        return $ids;
    }

    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    // ── sources ──────────────────────────────────────────────────────────────

    public function test_sources_are_filtered_by_the_place_of_the_signals_they_produced(): void
    {
        $this->columns();
        $this->world();
        $gj = $this->stateId('GJ');

        $this->assertSame($this->sorted(array_values($this->src)), $this->sourceIds(), 'no place filter: every source, as before');
        $this->assertSame($this->sorted([$this->src['A'], $this->src['B']]), $this->sourceIds("state={$gj}"), 'a source passes when ANY of its signals is in the state');
        $this->assertSame([$this->src['A']], $this->sourceIds("state={$gj}&city=" . $this->cityId('Surat', 'GJ')));
        $this->assertSame([$this->src['B']], $this->sourceIds("state={$gj}&city=none"), 'B has a Gujarat signal with no city');
        $this->assertSame([$this->src['C']], $this->sourceIds('zone=east'));
        $this->assertSame($this->sorted([$this->src['A'], $this->src['B']]), $this->sourceIds('zone=west'));
        $this->assertSame([$this->src['D']], $this->sourceIds('state=none'), 'a source that produced no signal has no place: Not recorded');
        $this->assertSame([], $this->sourceIds('zone=west&state=' . $this->stateId('DL')), 'one signal must match zone AND state together: B\'s Delhi signal is not in the west');
        $this->assertSame($this->sorted([$this->src['C'], $this->src['D']]), $this->sourceIds('zone=east,none'));
    }

    public function test_sources_carry_their_places_by_ids_and_words(): void
    {
        $this->columns();
        $this->world();

        $rows = collect($this->api('/api/signals/ingestion/sources')->assertOk()->json('data'))->keyBy('id');

        $a = $rows[$this->src['A']];
        $this->assertSame(['Ahmedabad, Gujarat; Surat, Gujarat', null, null], [$a['place'], $a['state_id'], $a['city_id']], 'several places: no single id');
        $this->assertCount(2, $a['places']);
        $c = $rows[$this->src['C']];
        $this->assertSame([$this->stateId('BR'), $this->cityId('Patna', 'BR'), 'Patna, Bihar'], [$c['state_id'], $c['city_id'], $c['place']]);
        $d = $rows[$this->src['D']];
        $this->assertSame([null, []], [$d['place'], $d['places']]);
    }

    public function test_the_source_options_never_promise_rows_that_are_not_there(): void
    {
        $this->columns();
        $this->world();
        $gj = (string) $this->stateId('GJ');

        $this->assertArrayNotHasKey('geo_facets', $this->api('/api/signals/ingestion/sources')->json(), 'not requested = not sent');
        foreach (['', 'zone=west', "state={$gj}", "zone=west&state={$gj}", 'zone=east,none', 'state=none'] as $start) {
            $f = $this->api('/api/signals/ingestion/sources?geo_facets=1&' . $start)->assertOk()->json('geo_facets');
            parse_str($start, $given);
            foreach ($f['zones'] as $o) {
                $this->assertSame($o['count'], count($this->sourceIds('zone=' . $o['value'])), "zone {$o['label']} after '{$start}'");
            }
            foreach ($f['states'] as $o) {
                $this->assertSame($o['count'], count($this->sourceIds((isset($given['zone']) ? 'zone=' . $given['zone'] . '&' : '') . 'state=' . $o['value'])), "state {$o['label']} after '{$start}'");
            }
            foreach ($f['cities'] as $o) {
                $keep = (isset($given['zone']) ? 'zone=' . $given['zone'] . '&' : '') . (isset($given['state']) ? 'state=' . $given['state'] . '&' : '');
                $this->assertSame($o['count'], count($this->sourceIds($keep . 'city=' . $o['value'])), "city {$o['label']} after '{$start}'");
            }
        }
        $f = $this->api('/api/signals/ingestion/sources?geo_facets=1')->json('geo_facets');
        $this->assertEquals(['west' => 2, 'east' => 1, 'north' => 1, 'none' => 1], array_column($f['zones'], 'count', 'value'), 'B is in the west AND the north: a source is counted once per zone it has a signal in');
        $withState = $this->api("/api/signals/ingestion/sources?geo_facets=1&state={$gj}")->json('geo_facets');
        $this->assertEquals(['Ahmedabad' => 1, 'Surat' => 1, 'Not recorded' => 1], array_column($withState['cities'], 'count', 'label'));
    }

    // ── findings ─────────────────────────────────────────────────────────────

    public function test_findings_take_the_place_of_the_signals_of_their_source(): void
    {
        $this->columns();
        $this->world();
        $gj = $this->stateId('GJ');
        $all = $this->sorted(array_merge(...array_values($this->finding)));

        $this->assertSame($all, $this->findingIds(), 'no place filter: every finding, as before');
        $this->assertSame($this->sorted(array_merge($this->finding['A'], $this->finding['B'])), $this->findingIds("state={$gj}"));
        $this->assertSame($this->finding['C'], $this->findingIds('zone=east'));
        $this->assertSame($this->finding['D'], $this->findingIds('state=none'), 'findings of a source with no signal: Not recorded');
        $this->assertSame($this->sorted(array_merge($this->finding['A'], $this->finding['B'])), $this->findingIds('zone=west&search=Finding'), 'ANDed with the search');
        $this->assertSame([$this->finding['A'][0]], $this->findingIds("state={$gj}&search=A1"));
        $row = collect($this->api('/api/signals/ingestion/findings?per_page=50&zone=east')->assertOk()->json('data'))->first();
        $this->assertSame([$this->stateId('BR'), 'Patna, Bihar'], [$row['state_id'], $row['place']]);
        $this->assertSame(1, $this->api('/api/signals/ingestion/findings?per_page=50&zone=east')->json('meta.total'), 'the page total follows the place filter');
    }

    public function test_the_finding_options_never_promise_rows_that_are_not_there(): void
    {
        $this->columns();
        $this->world();
        $gj = (string) $this->stateId('GJ');

        $this->assertArrayNotHasKey('geo_facets', $this->api('/api/signals/ingestion/findings')->json());
        foreach (['', 'zone=west', "state={$gj}", 'zone=east,none', 'search=Finding', 'zone=west&search=A'] as $start) {
            $f = $this->api('/api/signals/ingestion/findings?per_page=50&geo_facets=1&' . $start)->assertOk()->json('geo_facets');
            parse_str($start, $given);
            $others = http_build_query(array_diff_key($given, ['zone' => 1, 'state' => 1, 'city' => 1]));
            foreach ($f['zones'] as $o) {
                $this->assertSame($o['count'], count($this->findingIds($others . '&zone=' . $o['value'])), "zone {$o['label']} after '{$start}'");
            }
            foreach ($f['states'] as $o) {
                $this->assertSame($o['count'], count($this->findingIds($others . (isset($given['zone']) ? '&zone=' . $given['zone'] : '') . '&state=' . $o['value'])), "state {$o['label']} after '{$start}'");
            }
            foreach ($f['cities'] as $o) {
                $keep = (isset($given['zone']) ? '&zone=' . $given['zone'] : '') . (isset($given['state']) ? '&state=' . $given['state'] : '');
                $this->assertSame($o['count'], count($this->findingIds($others . $keep . '&city=' . $o['value'])), "city {$o['label']} after '{$start}'");
            }
        }
        $f = $this->api('/api/signals/ingestion/findings?per_page=50&geo_facets=1')->json('geo_facets');
        $this->assertEquals(['west' => 3, 'east' => 1, 'north' => 1, 'none' => 2], array_column($f['zones'], 'count', 'value'));
    }

    // ── a host without the columns ───────────────────────────────────────────

    public function test_a_host_without_the_columns_is_unchanged_and_says_unavailable(): void
    {
        $this->world(false);
        $sources = $this->sourceIds();

        $this->assertSame($sources, $this->sourceIds('state=5&zone=west'), 'the place filter is not applied');
        $this->assertArrayNotHasKey('place', $this->api('/api/signals/ingestion/sources')->json('data.0'), 'no place keys before the database step');
        $this->assertFalse($this->api('/api/signals/ingestion/sources?geo_facets=1')->json('geo_facets.available'));
        $this->assertFalse($this->api('/api/signals/ingestion/findings?geo_facets=1')->json('geo_facets.available'));
        $this->assertCount(6, $this->findingIds('state=5'));
    }
}
