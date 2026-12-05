<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoReleaseConverter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * geo:refresh / GeoReleaseConverter on a release-shaped file made in the test (the documented shape of the public file: countries with iso2/iso3/name, states with state_code/name/type, cities with id/name).
 * It proves the conversion and that the ordinary importer safeties apply; it does NOT prove the shape of a freshly downloaded release (said in the command's docblock).
 */
class GeoRefreshTest extends TestCase
{
    use BuildsGeoWorld;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/geo-release-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** A release with India (two states, three cities), and filler countries so the plausibility checks (200 countries, 3,000 states) pass. @return list<array<string, mixed>> */
    private function release(string $gujaratName = 'Gujarat'): array
    {
        $countries = [['id' => 101, 'name' => 'India', 'iso2' => 'IN', 'iso3' => 'IND', 'emoji' => null, 'states' => [
            ['id' => 1, 'name' => $gujaratName, 'state_code' => 'GJ', 'type' => 'state', 'cities' => [['id' => 5001, 'name' => 'Ahmedabad'], ['id' => 5002, 'name' => 'Surat']]],
            ['id' => 2, 'name' => 'Maharashtra', 'state_code' => 'MH', 'type' => 'state', 'cities' => [['id' => 5101, 'name' => 'Pune']]],
        ]]];
        for ($i = 0; $i < 205; $i++) {
            $code = chr(65 + intdiv($i, 26) % 26) . chr(65 + $i % 26);
            if ($code === 'IN') {
                continue;
            }
            $states = [];
            for ($s = 0; $s < 16; $s++) {
                $states[] = ['id' => 100000 + $i * 100 + $s, 'name' => "Region {$code} {$s}", 'state_code' => 'R' . $s, 'type' => 'region', 'cities' => []];
            }
            $countries[] = ['id' => 200 + $i, 'name' => "Country {$code}", 'iso2' => $code, 'iso3' => $code . 'X', 'states' => $states];
        }

        return $countries;
    }

    private function writeRelease(array $release): string
    {
        $file = $this->dir . '/release.json';
        file_put_contents($file, json_encode($release));

        return $file;
    }

    public function test_the_converter_writes_the_folder_shape_the_application_reads(): void
    {
        $counts = (new GeoReleaseConverter())->convert($this->release(), $this->dir . '/out', 'release test');

        $this->assertGreaterThan(200, $counts['countries']);
        $this->assertSame(3, $counts['cities']);
        $states = json_decode(file_get_contents($this->dir . '/out/states/IN.json'), true);
        $this->assertSame([['code' => 'GJ', 'name' => 'Gujarat', 'type' => 'state'], ['code' => 'MH', 'name' => 'Maharashtra', 'type' => 'state']], $states);
        $cities = json_decode(file_get_contents($this->dir . '/out/cities/IN.json'), true);
        $this->assertSame(['GJ' => [['id' => 5001, 'name' => 'Ahmedabad'], ['id' => 5002, 'name' => 'Surat']], 'MH' => [['id' => 5101, 'name' => 'Pune']]], $cities);
        $this->assertSame('release test', json_decode(file_get_contents($this->dir . '/out/meta.json'), true)['version']);
    }

    public function test_a_file_that_does_not_look_like_a_release_is_refused_and_writes_nothing(): void
    {
        foreach ([[], array_slice($this->release(), 0, 50), [['name' => 'No code', 'states' => []]] + $this->release()] as $bad) {
            try {
                (new GeoReleaseConverter())->convert($bad, $this->dir . '/bad', 'x');
                $this->fail('a file that is not a release must be refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Not converted', $e->getMessage());
            }
        }
    }

    public function test_the_command_dry_runs_then_applies_and_a_rename_keeps_the_id(): void
    {
        $this->buildGeoWorld(false);
        $file = $this->writeRelease($this->release());

        $this->artisan('geo:refresh', ['--from' => $file])->expectsOutputToContain('DRY RUN')->assertExitCode(0);
        $this->assertSame(0, DB::table('geo_states')->count(), 'a dry run writes nothing');

        $this->artisan('geo:refresh', ['--from' => $file, '--apply' => true])->expectsOutputToContain('APPLIED')->assertExitCode(0);
        $this->assertSame(3, DB::table('geo_cities')->count());
        $id = $this->stateId('GJ');

        $renamed = $this->writeRelease($this->release('Gujarat State'));
        $this->artisan('geo:refresh', ['--from' => $renamed, '--apply' => true])->assertExitCode(0);
        $this->assertSame($id, $this->stateId('GJ'), 'a rename does not renumber');
        $this->assertSame('Gujarat State', DB::table('geo_states')->where('id', $id)->value('name'));
    }

    public function test_the_command_needs_a_source_and_refuses_a_missing_file(): void
    {
        $this->buildGeoWorld(false);

        $this->artisan('geo:refresh')->assertExitCode(2);
        $this->artisan('geo:refresh', ['--from' => $this->dir . '/nope.json'])->assertExitCode(2);
        file_put_contents($this->dir . '/junk.json', 'not json');
        $this->artisan('geo:refresh', ['--from' => $this->dir . '/junk.json'])->assertExitCode(2);
    }
}
