<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoFacets;
use App\Domain\Geo\GeoFilter;
use App\Domain\Geo\GeoPlace;
use App\Domain\Geo\GeoWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * GeoWriter (what may be written, and only where it is safe), GeoFilter (the one WHERE and its PHP twin) and GeoFacets (option counts that never promise rows that are not there).
 * Run on a bare `crm_leads`-shaped table built through the REAL column migration, and on one organisation-shaped table for the width and the renamed columns.
 */
class GeoWriterFilterTest extends TestCase
{
    use BuildsGeoWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGeoWorld();
        $this->buildGeoHostTable('lead');
    }

    private function place(string $state, ?string $city = null): GeoPlace
    {
        return $this->geoResolver()->resolve(['state' => $state, 'city' => $city, 'source' => 'selected'], 'IN');
    }

    // ── writer ───────────────────────────────────────────────────────────────

    public function test_attributes_carry_ids_words_and_source_for_a_new_record(): void
    {
        $a = GeoWriter::attributes('lead', $this->place('Gujarat', 'Ahmedabad'));

        $this->assertSame(['country_code' => 'IN', 'state_id' => $this->stateId('GJ'), 'city_id' => $this->cityId('Ahmedabad', 'GJ'), 'geo_source' => 'selected',
            'state' => 'Gujarat', 'city' => 'Ahmedabad', 'country' => 'India'], $a);
    }

    public function test_a_value_that_is_there_is_never_overwritten_by_an_automatic_flow(): void
    {
        $row = ['state_id' => $this->stateId('MH'), 'city_id' => null, 'state' => 'Maharashtra', 'city' => '', 'country' => 'India', 'country_code' => 'IN'];

        $a = GeoWriter::attributes('lead', $this->place('Gujarat', 'Ahmedabad'), $row);

        $this->assertArrayNotHasKey('state_id', $a, 'the recorded state stays');
        $this->assertArrayNotHasKey('city_id', $a, 'and a city of ANOTHER state is not attached to it');
        $this->assertArrayNotHasKey('state', $a);
        $this->assertArrayNotHasKey('country_code', $a);
        $this->assertSame('Ahmedabad', $a['city'] ?? null, 'the empty city WORD is filled; a word is not an id');

        $same = GeoWriter::attributes('lead', $this->place('Maharashtra', 'Pune'), $row);
        $this->assertSame($this->cityId('Pune', 'MH'), $same['city_id'], 'the same state is already recorded: its city may be added');
    }

    public function test_only_columns_that_exist_on_this_host_are_written(): void
    {
        Schema::drop('crm_leads');
        Schema::create('crm_leads', function ($t) {
            $t->id();
            $t->string('state')->nullable();
            $t->string('city')->nullable();
            $t->string('country')->nullable();
            $t->string('postal_code')->nullable();
        });
        GeoWriter::flush();

        $this->assertFalse(GeoWriter::ready('lead'));
        $a = GeoWriter::attributes('lead', $this->place('Gujarat', 'Ahmedabad'));
        $this->assertSame(['state' => 'Gujarat', 'city' => 'Ahmedabad', 'country' => 'India'], $a, 'no id column, no source column: only the words, as before');
        $this->assertSame([], GeoWriter::attributes('lead', GeoPlace::none()));
    }

    public function test_the_words_are_cut_to_the_width_of_the_column_in_code(): void
    {
        $this->buildGeoHostTable('organization');
        $long = new GeoPlace('IN', $this->stateId('GJ'), $this->cityId('Ahmedabad', 'GJ'), str_repeat('S', 80), str_repeat('C', 80), '380009', 'selected');

        $a = GeoWriter::attributes('organization', $long);

        $this->assertSame(50, mb_strlen($a['billing_state']), 'organisation words are 50 wide on live, which truncates silently');
        $this->assertSame(50, mb_strlen($a['billing_city']));
        $this->assertSame($this->stateId('GJ'), $a['billing_state_id']);
        $this->assertSame('380009', $a['billing_code']);
    }

    public function test_explicit_replaces_everything_and_clears_when_the_place_is_empty(): void
    {
        $id = DB::table('crm_leads')->insertGetId(['name' => 'L', 'state_id' => $this->stateId('MH'), 'city_id' => $this->cityId('Pune', 'MH'), 'state' => 'Maharashtra', 'city' => 'Pune', 'country' => 'India', 'country_code' => 'IN', 'geo_source' => 'text']);

        DB::table('crm_leads')->where('id', $id)->update(GeoWriter::explicit('lead', $this->place('Gujarat', 'Surat')));
        $row = DB::table('crm_leads')->find($id);
        $this->assertSame($this->stateId('GJ'), (int) $row->state_id);
        $this->assertSame($this->cityId('Surat', 'GJ'), (int) $row->city_id);
        $this->assertSame('Gujarat', $row->state);
        $this->assertSame('Surat', $row->city);

        DB::table('crm_leads')->where('id', $id)->update(GeoWriter::explicit('lead', GeoPlace::none()));
        $row = DB::table('crm_leads')->find($id);
        $this->assertNull($row->state_id);
        $this->assertNull($row->city_id);
        $this->assertNull($row->state);
        $this->assertNull($row->geo_source);
    }

    public function test_fill_row_fills_gaps_once_and_a_second_call_changes_nothing(): void
    {
        $id = DB::table('crm_leads')->insertGetId(['name' => 'L']);

        $first = GeoWriter::fillRow('lead', $id, $this->place('Gujarat', 'Ahmedabad'));
        $second = GeoWriter::fillRow('lead', $id, $this->place('Gujarat', 'Ahmedabad'));

        $this->assertSame($this->stateId('GJ'), $first['state_id']);
        $this->assertSame([], $second);
        $this->assertSame([], GeoWriter::fillRow('lead', 99999, $this->place('Gujarat')), 'a row that is not there');
    }

    public function test_place_of_reads_a_rows_own_ids_back_with_their_names(): void
    {
        $id = DB::table('crm_leads')->insertGetId(['name' => 'L', 'state_id' => $this->stateId('KA'), 'city_id' => $this->cityId('Bengaluru', 'KA'), 'country_code' => 'IN', 'geo_source' => 'text', 'postal_code' => '560001']);

        $p = GeoWriter::placeOf('lead', DB::table('crm_leads')->find($id));

        $this->assertSame('Bengaluru, Karnataka', $p->label());
        $this->assertSame('560001', $p->postalCode);
        $this->assertSame('text', $p->source);
        $this->assertTrue(GeoWriter::placeOf('lead', ['name' => 'x'])->isEmpty());
    }

    // ── filter ───────────────────────────────────────────────────────────────

    /** Eight leads: two in Ahmedabad, one in Surat (Gujarat, west), one in Pune (Maharashtra, west), one in Patna (Bihar, east), one in Delhi (north), one in Gujarat without a city, one nowhere. */
    private function seedLeads(): void
    {
        $rows = [['GJ', 'Ahmedabad'], ['GJ', 'Ahmedabad'], ['GJ', 'Surat'], ['MH', 'Pune'], ['BR', 'Patna'], ['DL', 'Delhi'], ['GJ', null], [null, null]];
        foreach ($rows as $i => [$state, $city]) {
            DB::table('crm_leads')->insert(['name' => 'Lead ' . ($i + 1), 'state_id' => $state ? $this->stateId($state) : null, 'city_id' => $city ? $this->cityId($city, $state) : null]);
        }
    }

    private function names(GeoFilter $f): array
    {
        $q = $f->apply(DB::table('crm_leads'), 'state_id', 'city_id');

        return $q->orderBy('id')->pluck('name')->all();
    }

    public function test_the_filter_reads_zone_state_and_city_with_none_and_drops_what_it_cannot_use(): void
    {
        $f = GeoFilter::fromInput(['zone' => 'west,nowhere,none', 'state' => '5,abc,none, 7', 'city' => '9;x']);

        $this->assertSame(['west'], $f->zones);
        $this->assertTrue($f->zoneNone);
        $this->assertSame([5, 7], $f->states);
        $this->assertTrue($f->stateNone);
        $this->assertSame([], $f->cities, 'not a list of ids');
        $this->assertTrue($f->isActive());
        $this->assertSame(['zone' => 'west,none', 'state' => '5,7,none'], $f->toQuery());
        $this->assertEquals($f, GeoFilter::fromInput($f->toQuery()), 'round-trips through the query string');
        $this->assertFalse(GeoFilter::fromInput([])->isActive());
    }

    public function test_zone_state_and_city_narrow_the_rows_and_none_means_not_recorded(): void
    {
        $this->seedLeads();
        $gj = (string) $this->stateId('GJ');

        $this->assertSame(['Lead 1', 'Lead 2', 'Lead 3', 'Lead 4', 'Lead 7'], $this->names(GeoFilter::fromInput(['zone' => 'west'])), 'Gujarat and Maharashtra are the west');
        $this->assertSame(['Lead 5'], $this->names(GeoFilter::fromInput(['zone' => 'east'])));
        $this->assertSame(['Lead 1', 'Lead 2', 'Lead 3', 'Lead 7'], $this->names(GeoFilter::fromInput(['state' => $gj])));
        $this->assertSame(['Lead 1', 'Lead 2'], $this->names(GeoFilter::fromInput(['state' => $gj, 'city' => (string) $this->cityId('Ahmedabad', 'GJ')])));
        $this->assertSame(['Lead 7'], $this->names(GeoFilter::fromInput(['state' => $gj, 'city' => 'none'])), 'in Gujarat, city not recorded');
        $this->assertSame(['Lead 8'], $this->names(GeoFilter::fromInput(['state' => 'none'])));
        $this->assertSame(['Lead 5', 'Lead 8'], $this->names(GeoFilter::fromInput(['zone' => 'east,none'])), 'a zone and Not recorded are OR');
        $this->assertSame([], $this->names(GeoFilter::fromInput(['zone' => 'east', 'state' => $gj])), 'a state outside the chosen zone: nothing, not everything');
        $this->assertSame(8, count($this->names(GeoFilter::fromInput([]))), 'no filter: every row');
    }

    public function test_matches_is_the_same_rule_as_apply_for_every_row_and_every_filter(): void
    {
        $this->seedLeads();
        $gj = (string) $this->stateId('GJ');
        $inputs = [['zone' => 'west'], ['zone' => 'east,none'], ['state' => $gj], ['state' => $gj, 'city' => 'none'], ['state' => 'none'], ['zone' => 'east', 'state' => $gj],
            ['city' => (string) $this->cityId('Pune', 'MH')], ['zone' => 'north,south'], []];

        foreach ($inputs as $input) {
            $f = GeoFilter::fromInput($input);
            $viaSql = $this->names($f);
            $viaPhp = DB::table('crm_leads')->orderBy('id')->get()->filter(fn ($r) => $f->matches($r->state_id !== null ? (int) $r->state_id : null, $r->city_id !== null ? (int) $r->city_id : null))->pluck('name')->values()->all();
            $this->assertSame($viaSql, $viaPhp, 'SQL and PHP agree for ' . json_encode($input));
        }
    }

    // ── facets ───────────────────────────────────────────────────────────────

    public function test_facets_count_each_level_with_the_choices_above_it_only(): void
    {
        $this->seedLeads();
        $gj = $this->stateId('GJ');

        $none = GeoFacets::compute(GeoFilter::groups(DB::table('crm_leads'), 'state_id', 'city_id'), GeoFilter::fromInput([]));
        $this->assertSame([['west', 5], ['east', 1], ['north', 1], ['none', 1]], array_map(fn ($o) => [$o['value'], $o['count']], $this->orderedZones($none)));
        $this->assertSame([], $none['cities'], 'no state chosen: no city list');
        $this->assertTrue($none['available']);

        $withState = GeoFacets::compute(GeoFilter::groups(DB::table('crm_leads'), 'state_id', 'city_id'), GeoFilter::fromInput(['state' => (string) $gj]));
        $this->assertEquals(['Ahmedabad' => 2, 'Surat' => 1, 'Not recorded' => 1], array_column($withState['cities'], 'count', 'label'));
        $this->assertEquals(['Gujarat' => 4, 'Maharashtra' => 1, 'Bihar' => 1, 'Delhi' => 1, 'Not recorded' => 1], array_column($withState['states'], 'count', 'label'), 'the state level ignores the state choice itself and counts every state');
    }

    /** @return list<array<string, mixed>> the zone options in a fixed order for the assertion */
    private function orderedZones(array $facets): array
    {
        $order = ['west' => 0, 'east' => 1, 'north' => 2, 'none' => 3];
        $zones = $facets['zones'];
        usort($zones, fn ($a, $b) => ($order[$a['value']] ?? 9) <=> ($order[$b['value']] ?? 9));

        return $zones;
    }

    public function test_every_option_of_every_level_promises_exactly_the_rows_it_gives_when_chosen(): void
    {
        $this->seedLeads();
        $base = fn () => DB::table('crm_leads');
        $gj = (string) $this->stateId('GJ');
        $starts = [[], ['zone' => 'west'], ['state' => $gj], ['zone' => 'west', 'state' => $gj], ['state' => $gj . ',' . $this->stateId('MH')]];

        foreach ($starts as $start) {
            $facets = GeoFacets::compute(GeoFilter::groups($base(), 'state_id', 'city_id'), GeoFilter::fromInput($start));
            foreach ($facets['zones'] as $o) {   // choosing a zone clears its children, so it is counted alone
                $real = count($this->names(GeoFilter::fromInput(['zone' => $o['value']])));
                $this->assertSame($o['count'], $real, "zone {$o['value']} after " . json_encode($start));
            }
            foreach ($facets['states'] as $o) {   // a state keeps the zone above it
                $keep = array_intersect_key($start, ['zone' => 1]);
                $real = count($this->names(GeoFilter::fromInput($keep + ['state' => $o['value']])));
                $this->assertSame($o['count'], $real, "state {$o['label']} after " . json_encode($start));
            }
            foreach ($facets['cities'] as $o) {   // a city keeps the zone and the state above it
                $keep = array_intersect_key($start, ['zone' => 1, 'state' => 1]);
                $real = count($this->names(GeoFilter::fromInput($keep + ['city' => $o['value']])));
                $this->assertSame($o['count'], $real, "city {$o['label']} after " . json_encode($start));
            }
        }
    }

    public function test_facets_say_unavailable_when_the_geography_is_not_set_up(): void
    {
        $this->assertFalse(GeoFacets::unavailable()['available']);
        $this->assertSame([], GeoFacets::unavailable()['zones']);

        $f = GeoFilter::fromInput(['state' => '1']);
        $this->assertTrue($f->canApply('lead'));
        Schema::drop('crm_leads');
        Schema::create('crm_leads', fn ($t) => $t->id());
        GeoWriter::flush();
        $this->assertFalse($f->canApply('lead'), 'a table without the id columns cannot be filtered: the caller skips the filter and sends unavailable');
        GeoCatalog::flush();
    }
}
