<?php

namespace Tests\Feature;

use App\Domain\Geo\GeoSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The nine geography migrations (1 Dec 2026), run from their real files on sqlite. The raw DDL for MariaDB cannot run here; it is run on the dev database one file at a time with `--path`
 * and its SHOW CREATE TABLE is saved under Docs/agentic-crm/_evidence/geo-2026-12-01. What this proves: every file is guarded (a second run changes nothing), down() removes what up() made
 * and nothing else, the columns are exactly the ones GeoSchema lists, and the files sort after every other migration.
 */
class GeoMigrationsTest extends TestCase
{
    private const REFERENCE = '2027_01_01_090000_create_geo_reference_tables';

    /** The newest migration of the repository when the geography files were added (commit a764d6dca, 2 Dec 2026). */
    private const NEWEST_WHEN_ADDED = '2026_12_31_090400_create_group_switch_audit_table';

    private function migration(string $file): object
    {
        return require base_path("database/migrations/{$file}.php");
    }

    private function columnFile(string $entity): string
    {
        $found = glob(base_path('database/migrations/*_add_geo_columns_to_' . GeoSchema::table($entity) . '.php'));
        $this->assertCount(1, $found, "one migration file for {$entity}");

        return basename($found[0], '.php');
    }

    public function test_the_files_sort_after_every_other_migration_with_the_reference_tables_first(): void
    {
        $names = array_map(fn ($f) => basename($f, '.php'), glob(base_path('database/migrations/*.php')));
        sort($names);
        $ours = array_merge([self::REFERENCE], array_map(fn ($e) => $this->columnFile($e), GeoSchema::entities()));
        $others = array_values(array_diff($names, $ours));

        // Later than the newest file there was when these were written (2 Dec 2026, commit a764d6dca); other tracks add files after them, so "the very newest" is not asserted.
        $this->assertGreaterThan(self::NEWEST_WHEN_ADDED, self::REFERENCE, 'after the newest migration that existed when the files were added, not by the calendar');
        $this->assertSame($ours, array_values(array_intersect($names, $ours)), 'the reference tables, then one file per entity, in order');
        $this->assertCount(9, $ours);

        $theirStamps = array_map(fn ($n) => substr($n, 0, 17), $others);
        foreach ($ours as $file) {
            $this->assertNotContains(substr($file, 0, 17), $theirStamps, "nobody else uses the timestamp of {$file}");
        }
    }

    public function test_the_reference_tables_have_the_contract_columns_and_indexes(): void
    {
        $this->migration(self::REFERENCE)->up();

        $this->assertSame(['id', 'code', 'name', 'sort_order', 'created_at', 'updated_at'], Schema::getColumnListing('geo_zones'));
        $this->assertSame(['id', 'country_code', 'code', 'name', 'kind', 'zone_id', 'zone_basis', 'name_key', 'source_version', 'retired_at', 'created_at', 'updated_at'], Schema::getColumnListing('geo_states'));
        $this->assertSame(['id', 'state_id', 'country_code', 'name', 'name_key', 'source_id', 'retired_at', 'created_at', 'updated_at'], Schema::getColumnListing('geo_cities'));
        $this->assertSame(['id', 'country_code', 'kind', 'alias_key', 'target_id', 'created_at', 'updated_at'], Schema::getColumnListing('geo_aliases'));
        $idx = function (string $table) {
            $out = [];
            foreach (Schema::getIndexes($table) as $i) {
                $out[$i['name']] = ['columns' => $i['columns'], 'unique' => $i['unique']];
            }

            return $out;
        };
        $this->assertSame(['country_code', 'code'], $idx('geo_states')['geo_states_country_code']['columns']);
        $this->assertTrue($idx('geo_states')['geo_states_country_code']['unique'], 'a state is unique by country and code');
        $this->assertSame(['country_code', 'source_id'], $idx('geo_cities')['geo_cities_country_source']['columns']);
        $this->assertTrue($idx('geo_cities')['geo_cities_country_source']['unique'], 'a city is unique by the source data id: the refresh matches on it');
        $this->assertSame(['state_id', 'name_key'], $idx('geo_cities')['geo_cities_state_name']['columns'], 'the lookup the resolver does');
        $this->assertSame(['country_code', 'kind', 'alias_key'], $idx('geo_aliases')['geo_aliases_lookup']['columns']);
    }

    public function test_the_reference_migration_is_guarded_and_its_down_drops_only_its_own_tables(): void
    {
        $m = $this->migration(self::REFERENCE);
        Schema::create('sentinel', fn ($t) => $t->id());

        $m->up();
        DB::table('geo_zones')->insert(['code' => 'north', 'name' => 'North', 'sort_order' => 1]);
        $m->up();   // the tables are there already: nothing happens and the row survives

        $this->assertSame(1, DB::table('geo_zones')->count());
        $m->down();
        foreach (['geo_zones', 'geo_states', 'geo_cities', 'geo_aliases'] as $t) {
            $this->assertFalse(Schema::hasTable($t), "{$t} dropped");
        }
        $this->assertTrue(Schema::hasTable('sentinel'), 'a table that is not ours is untouched');
        $m->down();   // and a second down() is harmless
    }

    public function test_each_column_migration_adds_exactly_the_schema_columns_and_indexes_and_removes_only_those(): void
    {
        foreach (GeoSchema::entities() as $entity) {
            $table = GeoSchema::table($entity);
            Schema::create($table, function ($t) {
                $t->id();
                $t->string('keep_me')->nullable();
            });
            $before = Schema::getColumnListing($table);
            $m = $this->migration($this->columnFile($entity));

            $m->up();
            $added = array_values(array_diff(Schema::getColumnListing($table), $before));
            $this->assertEqualsCanonicalizing(array_keys(GeoSchema::definitions($entity)), $added, "{$entity}: the columns GeoSchema lists, no more, no fewer");
            $indexed = [];
            foreach (Schema::getIndexes($table) as $i) {
                if (str_starts_with($i['name'], 'geo_')) {
                    $indexed[] = $i['columns'][0];
                }
            }
            $this->assertEqualsCanonicalizing(GeoSchema::indexed($entity), $indexed, "{$entity}: state and city are indexed");

            $m->up();   // a second run changes nothing
            $this->assertEqualsCanonicalizing($added, array_values(array_diff(Schema::getColumnListing($table), $before)), "{$entity}: a second up() adds nothing");

            $m->down();
            $this->assertSame($before, Schema::getColumnListing($table), "{$entity}: down() leaves the table as it was");
        }
    }

    public function test_a_column_migration_does_nothing_on_a_host_without_the_table_and_keeps_existing_values(): void
    {
        $this->migration($this->columnFile('lead'))->up();   // crm_leads does not exist here: no error
        $this->assertFalse(Schema::hasTable('crm_leads'));

        Schema::create('crm_leads', function ($t) {
            $t->id();
            $t->string('city')->nullable();
            $t->string('postal_code')->nullable();
        });
        DB::table('crm_leads')->insert(['city' => 'Pune', 'postal_code' => '411001']);
        $this->migration($this->columnFile('lead'))->up();

        $row = DB::table('crm_leads')->first();
        $this->assertSame('Pune', $row->city);
        $this->assertSame('411001', $row->postal_code, 'an existing column is never retyped or cleared');
        $this->assertNull($row->state_id);
    }

    public function test_the_company_table_also_gets_the_postal_code_and_address_line(): void
    {
        $this->assertSame(['country_code', 'state_id', 'city_id', 'geo_source', 'postal_code', 'address_line'], array_keys(GeoSchema::definitions('company')));
        $this->assertSame(['country_code', 'state_id', 'city_id', 'geo_source'], array_keys(GeoSchema::definitions('signal')));
        $this->assertSame(['billing_state_id', 'billing_city_id', 'geo_source'], array_keys(GeoSchema::definitions('organization')), 'the CRM address blocks already say the country in words');
        $this->assertSame(['mailing_state_id', 'mailing_city_id', 'geo_source'], array_keys(GeoSchema::definitions('contact')));
    }
}
