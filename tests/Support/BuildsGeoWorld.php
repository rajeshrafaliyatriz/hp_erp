<?php

namespace Tests\Support;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoImporter;
use App\Domain\Geo\GeoResolver;
use App\Domain\Geo\GeoWriter;
use App\Domain\Signals\Locations\LocationCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The geography tables the geo tests run on (in-memory sqlite): the REAL migration of the four reference tables, filled by the REAL importer from a tiny hand-made catalogue
 * (tests/Fixtures/geo: 12 Indian states and territories with their zones, 18 cities - Aurangabad in two states, Salem in two states and in the US - and two other countries).
 * Call buildGeoWorld() in setUp(). The real shipped data is checked by GeoSeedTest.
 */
trait BuildsGeoWorld
{
    protected function geoFixtureDir(): string
    {
        return base_path('tests/Fixtures/geo');
    }

    protected function buildGeoWorld(bool $load = true): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        GeoCatalog::flush();
        GeoWriter::flush();
        (require base_path('database/migrations/2027_01_01_090000_create_geo_reference_tables.php'))->up();
        if ($load) {
            (new GeoImporter(new LocationCatalog($this->geoFixtureDir())))->run(['IN', 'US'], true, true);
        }
        GeoCatalog::flush();
    }

    protected function geoResolver(): GeoResolver
    {
        return new GeoResolver(new GeoCatalog(), new LocationCatalog($this->geoFixtureDir()));
    }

    protected function stateId(string $code, string $country = 'IN'): int
    {
        return (int) DB::table('geo_states')->where('country_code', $country)->where('code', $code)->value('id');
    }

    protected function cityId(string $name, string $stateCode, string $country = 'IN'): int
    {
        return (int) DB::table('geo_cities')->where('state_id', $this->stateId($stateCode, $country))->where('name', $name)->value('id');
    }

    /** A bare host table with the columns of one entity (the real names from GeoSchema, plus the text columns), made through the REAL column migration. */
    protected function buildGeoHostTable(string $entity, array $extraColumns = []): void
    {
        $table = \App\Domain\Geo\GeoSchema::table($entity);
        Schema::create($table, function ($t) use ($entity, $extraColumns) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->default(6);
            $t->string('name')->nullable();
            $def = \App\Domain\Geo\GeoSchema::of($entity);
            foreach (['text_country', 'text_state', 'text_city', 'text_postal', 'text_location'] as $k) {
                if (isset($def[$k]) && ! in_array($def[$k], $extraColumns, true)) {
                    $t->string($def[$k], 191)->nullable();
                }
            }
            foreach ($extraColumns as $c) {
                $t->string($c)->nullable();
            }
        });
        \App\Domain\Geo\GeoColumnsMigration::up($entity);
        GeoWriter::flush();
    }
}
