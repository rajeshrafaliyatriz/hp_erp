<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoImporter;
use App\Domain\Signals\Locations\LocationCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * geo:import / GeoImporter on the tiny catalogue of tests/Fixtures/geo: a dry run writes nothing, a run is idempotent, ids never change when a name does, a state that left the source is
 * retired (never deleted) and a source that drops too much is refused. The shipped data itself is checked by GeoSeedTest.
 */
class GeoImporterTest extends TestCase
{
    use BuildsGeoWorld;

    /** @var list<string> */
    private array $temp = [];

    protected function tearDown(): void
    {
        foreach ($this->temp as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    private function importer(?string $dir = null): GeoImporter
    {
        return new GeoImporter(new LocationCatalog($dir ?? $this->geoFixtureDir()));
    }

    /** A copy of the fixture the test may change. */
    private function copyOfFixture(): string
    {
        $dir = sys_get_temp_dir() . '/geo-fixture-' . bin2hex(random_bytes(4));
        File::copyDirectory($this->geoFixtureDir(), $dir);
        $this->temp[] = $dir;

        return $dir;
    }

    public function test_a_dry_run_counts_and_writes_nothing(): void
    {
        $this->buildGeoWorld(false);

        $r = $this->importer()->run(['IN', 'US'], false);

        $this->assertTrue($r['ready']);
        $this->assertFalse($r['apply']);
        $this->assertSame(['new' => 6, 'same' => 0], $r['zones']);
        $this->assertSame(15, $r['states']['new']);
        $this->assertSame(17, $r['cities']['IN']['new']);
        $this->assertSame(1, $r['cities']['US']['new']);
        foreach (['geo_zones', 'geo_states', 'geo_cities', 'geo_aliases'] as $t) {
            $this->assertSame(0, DB::table($t)->count(), "{$t} is untouched by a dry run");
        }
    }

    public function test_apply_loads_the_zones_states_cities_and_aliases(): void
    {
        $this->buildGeoWorld(false);

        $r = $this->importer()->run(['IN', 'US'], true);

        $this->assertSame(6, DB::table('geo_zones')->count());
        $this->assertSame(15, DB::table('geo_states')->count());
        $this->assertSame(18, DB::table('geo_cities')->count());
        $this->assertSame($r['aliases']['new'], DB::table('geo_aliases')->count());
        $this->assertSame($this->stateId('OR'), (int) DB::table('geo_aliases')->where('kind', 'state')->where('alias_key', 'orissa')->value('target_id'));
        $this->assertSame($this->cityId('Bengaluru', 'KA'), (int) DB::table('geo_aliases')->where('kind', 'city')->where('alias_key', 'bangalore')->value('target_id'));
        $this->assertSame(0, DB::table('geo_aliases')->where('alias_key', 'allahabad')->count(), 'Prayagraj is not in the fixture, so its alias is not loaded');
        $this->assertContains('city allahabad -> Prayagraj (UP)', $r['aliases']['missing'], 'and the report names it');
        $this->assertSame(0, DB::table('geo_aliases')->where('alias_key', 'gujarat')->count(), 'an alias equal to a name is never stored');
    }

    public function test_every_state_gets_its_zone_and_the_three_assumptions_are_marked(): void
    {
        $this->buildGeoWorld();

        $zone = fn (string $code) => DB::table('geo_states as s')->join('geo_zones as z', 'z.id', '=', 's.zone_id')->where('s.country_code', 'IN')->where('s.code', $code)->value('z.code');
        $basis = fn (string $code) => DB::table('geo_states')->where('country_code', 'IN')->where('code', $code)->value('zone_basis');

        $this->assertSame('west', $zone('GJ'));
        $this->assertSame('central', $zone('UP'));
        $this->assertSame('north', $zone('JK'));
        $this->assertSame('east', $zone('OR'));
        $this->assertSame('south', $zone('AN'));
        $this->assertSame('north_east', $zone('SK'));
        $this->assertSame('council', $basis('GJ'));
        foreach (['AN', 'SK'] as $assumed) {
            $this->assertSame('assumed', $basis($assumed));
        }
        $this->assertNull(DB::table('geo_states')->where('country_code', 'US')->where('code', 'OR')->value('zone_id'), 'zones are India only');
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->buildGeoWorld();
        $before = [DB::table('geo_states')->orderBy('id')->get()->toArray(), DB::table('geo_cities')->orderBy('id')->get()->toArray()];

        $r = $this->importer()->run(['IN', 'US'], true);

        $this->assertSame(['new' => 0, 'changed' => 0, 'same' => 15, 'retired' => 0], $r['states']);
        $this->assertSame(['new' => 0, 'changed' => 0, 'same' => 17, 'retired' => 0, 'without_state' => 0], $r['cities']['IN']);
        $this->assertSame(0, $r['aliases']['new']);
        $this->assertEquals($before, [DB::table('geo_states')->orderBy('id')->get()->toArray(), DB::table('geo_cities')->orderBy('id')->get()->toArray()]);
    }

    public function test_a_renamed_state_and_city_keep_their_ids(): void
    {
        $this->buildGeoWorld();
        $stateId = $this->stateId('OR');
        $cityId = $this->cityId('Bhubaneswar', 'OR');
        $dir = $this->copyOfFixture();
        $states = json_decode(file_get_contents($dir . '/states/IN.json'), true);
        foreach ($states as &$s) {
            if ($s['code'] === 'OR') {
                $s['name'] = 'Odisha State';
            }
        }
        unset($s);
        file_put_contents($dir . '/states/IN.json', json_encode($states));
        $cities = json_decode(file_get_contents($dir . '/cities/IN.json'), true);
        $cities['OR'][0]['name'] = 'Bhubaneshwar';
        file_put_contents($dir . '/cities/IN.json', json_encode($cities));

        $r = $this->importer($dir)->run(['IN', 'US'], true);

        $this->assertSame(1, $r['states']['changed']);
        $this->assertSame(1, $r['cities']['IN']['changed']);
        $this->assertSame($stateId, $this->stateId('OR'), 'the state id did not change');
        $this->assertSame('Odisha State', DB::table('geo_states')->where('id', $stateId)->value('name'));
        $this->assertSame('odisha state', DB::table('geo_states')->where('id', $stateId)->value('name_key'));
        $this->assertSame('Bhubaneshwar', DB::table('geo_cities')->where('id', $cityId)->value('name'));
    }

    public function test_a_source_that_drops_too_many_rows_is_refused_and_nothing_is_retired(): void
    {
        $this->buildGeoWorld();
        $dir = $this->copyOfFixture();
        $states = array_slice(json_decode(file_get_contents($dir . '/states/IN.json'), true), 0, 6);   // half of India vanishes
        file_put_contents($dir . '/states/IN.json', json_encode($states));

        $r = $this->importer($dir)->run(['IN', 'US'], true);

        $this->assertTrue($r['refused']);
        $this->assertSame(0, $r['states']['retired']);
        $this->assertSame(0, DB::table('geo_states')->whereNotNull('retired_at')->count());
        $this->assertNotEmpty($r['warnings']);
    }

    public function test_with_force_a_vanished_state_is_retired_not_deleted_and_comes_back_when_the_source_does(): void
    {
        $this->buildGeoWorld();
        $wb = $this->stateId('WB');
        $dir = $this->copyOfFixture();
        $states = array_values(array_filter(json_decode(file_get_contents($dir . '/states/IN.json'), true), fn ($s) => $s['code'] !== 'WB'));
        file_put_contents($dir . '/states/IN.json', json_encode($states));

        $r = $this->importer($dir)->run(['IN'], true, true, true);

        $this->assertSame(1, $r['states']['retired']);
        $row = DB::table('geo_states')->where('id', $wb)->first();
        $this->assertNotNull($row, 'the row is still there');
        $this->assertNotNull($row->retired_at);
        $this->assertNotContains($wb, array_column(GeoCatalog::shared()->states('IN'), 'id'), 'a retired state is not offered in a picker');
        $this->assertSame('West Bengal', (string) GeoCatalog::shared()->state($wb)?->name, 'but an id stored long ago still shows its name');

        $this->importer()->run(['IN', 'US'], true);   // the original source again
        $this->assertNull(DB::table('geo_states')->where('id', $wb)->value('retired_at'));
    }

    public function test_without_the_tables_it_says_so_and_does_nothing(): void
    {
        $r = $this->importer()->run(['IN'], true);

        $this->assertFalse($r['ready']);
        $this->assertNotEmpty($r['warnings']);
    }

    public function test_the_command_defaults_to_a_dry_run_and_apply_writes(): void
    {
        $this->buildGeoWorld(false);

        $this->artisan('geo:import', ['--dir' => $this->geoFixtureDir(), '--country' => 'IN,US'])->expectsOutputToContain('DRY RUN')->assertExitCode(0);
        $this->assertSame(0, DB::table('geo_states')->count());

        $this->artisan('geo:import', ['--dir' => $this->geoFixtureDir(), '--country' => 'IN,US', '--apply' => true])->expectsOutputToContain('APPLIED')->assertExitCode(0);
        $this->assertSame(15, DB::table('geo_states')->count());

        $this->artisan('geo:import', ['--dir' => $this->geoFixtureDir(), '--country' => 'in!'])->assertExitCode(2);
        $this->artisan('geo:import', ['--dir' => '/no/such/folder'])->assertExitCode(2);
    }
}
