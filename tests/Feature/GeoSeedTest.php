<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoImporter;
use App\Domain\Geo\GeoKey;
use App\Domain\Geo\GeoZones;
use App\Domain\Signals\Locations\LocationCatalog;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * The SHIPPED data (resources/data/locations) loaded by the real importer: what India really has once geo:import has run. Slower than the fixture tests (about 4,400 cities), so there is one load per test.
 */
class GeoSeedTest extends TestCase
{
    use BuildsGeoWorld;

    private function load(): array
    {
        $this->buildGeoWorld(false);

        return (new GeoImporter(LocationCatalog::shared()))->run(['IN'], true, false);
    }

    public function test_india_loads_every_state_and_city_of_the_shipped_files(): void
    {
        $report = $this->load();

        $files = json_decode((string) file_get_contents(base_path('resources/data/locations/states/IN.json')), true);
        $cities = json_decode((string) file_get_contents(base_path('resources/data/locations/cities/IN.json')), true);
        $cityTotal = array_sum(array_map('count', $cities));

        $this->assertSame(count($files), DB::table('geo_states')->where('country_code', 'IN')->count());
        $this->assertSame(36, DB::table('geo_states')->where('country_code', 'IN')->count());
        $this->assertSame($cityTotal, DB::table('geo_cities')->where('country_code', 'IN')->count(), 'every city of the file, none dropped, none twice');
        $this->assertSame(0, $report['cities']['IN']['without_state'], 'no city is left without a state');
        $this->assertSame(0, DB::table('geo_cities')->where('name_key', '')->count());
        $this->assertSame(0, DB::table('geo_cities as c')->leftJoin('geo_states as s', 's.id', '=', 'c.state_id')->whereNull('s.id')->count(), 'every city points at a real state');
    }

    public function test_every_indian_state_has_exactly_one_zone_and_the_zone_sizes_are_the_expected_ones(): void
    {
        $this->load();

        $this->assertSame(0, DB::table('geo_states')->where('country_code', 'IN')->whereNull('zone_id')->count(), 'no Indian state is left without a zone');
        $sizes = DB::table('geo_states as s')->join('geo_zones as z', 'z.id', '=', 's.zone_id')->where('s.country_code', 'IN')->groupBy('z.code')->selectRaw('z.code as code, COUNT(*) as n')->pluck('n', 'code')->all();
        ksort($sizes);
        $this->assertSame(['central' => 4, 'east' => 4, 'north' => 8, 'north_east' => 8, 'south' => 8, 'west' => 4], $sizes);
        $this->assertSame(36, array_sum($sizes));
        $this->assertSame(36, count(GeoZones::INDIA), 'the zone table lists exactly the 36 states of the data');
        $codes = array_column(json_decode((string) file_get_contents(base_path('resources/data/locations/states/IN.json')), true), 'code');
        sort($codes);
        $listed = array_keys(GeoZones::INDIA);
        sort($listed);
        $this->assertSame($codes, $listed, 'the same codes, none missing and none invented');
    }

    public function test_every_alias_points_at_a_state_or_city_the_data_really_has(): void
    {
        $report = $this->load();

        $this->assertSame([], $report['aliases']['missing'], 'an alias whose target is not in the shipped data would silently never match');
        $this->assertGreaterThan(40, DB::table('geo_aliases')->count());
    }

    public function test_the_famous_ambiguities_are_really_ambiguous_in_the_data(): void
    {
        $this->load();

        $states = fn (string $name) => DB::table('geo_cities')->where('name_key', GeoKey::of($name))->pluck('state_id')->unique()->count();
        $this->assertGreaterThan(1, $states('Aurangabad'), 'Aurangabad is in two states, so the resolver must not guess it');
        $this->assertSame(1, $states('Ahmedabad'));
    }
}
