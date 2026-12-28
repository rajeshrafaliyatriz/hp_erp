<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2027_02_02_090000_drop_gtm_health_snapshots_and_renewals: the two tables only the removed Customer Success screen used are dropped, guarded, and come back EMPTY with the exact columns and
 * indexes of 2026_10_11_120000_gtm_customers when it is rolled back. Run here on sqlite (the PHPUnit database); the MariaDB branch is raw DDL written for 10.1 and is rehearsed on the dev host and
 * on a scratch table before live, as DB-RULES says.
 */
class GtmDropCustomerSuccessTablesMigrationTest extends TestCase
{
    private const ORIGINAL = 'database/migrations/2026_10_11_120000_gtm_customers.php';

    private const DROP = 'database/migrations/2027_02_02_090000_drop_gtm_health_snapshots_and_renewals.php';

    private const TABLES = ['gtm_renewals', 'gtm_health_snapshots'];

    private function original(): object
    {
        return require base_path(self::ORIGINAL);
    }

    private function drop(): object
    {
        return require base_path(self::DROP);
    }

    /** @return array<string, array{columns: list<array<string, mixed>>, indexes: list<array<string, mixed>>}> */
    private function shape(): array
    {
        $out = [];
        foreach (self::TABLES as $table) {
            $columns = array_map(fn (array $c) => array_intersect_key($c, array_flip(['name', 'nullable', 'default', 'auto_increment'])), Schema::getColumns($table));
            $indexes = array_map(fn (array $i) => array_intersect_key($i, array_flip(['name', 'columns', 'unique', 'primary'])), Schema::getIndexes($table));
            usort($columns, fn ($a, $b) => strcmp($a['name'], $b['name']));
            usort($indexes, fn ($a, $b) => strcmp($a['name'], $b['name']));
            $out[$table] = ['columns' => $columns, 'indexes' => $indexes];
        }

        return $out;
    }

    public function test_up_drops_both_tables_and_a_second_run_does_nothing(): void
    {
        $this->original()->up();
        $this->assertTrue(Schema::hasTable('gtm_renewals') && Schema::hasTable('gtm_health_snapshots'));

        $this->drop()->up();
        $this->assertFalse(Schema::hasTable('gtm_renewals'));
        $this->assertFalse(Schema::hasTable('gtm_health_snapshots'));

        $this->drop()->up();   // guarded: nothing left to drop, no error
        $this->assertFalse(Schema::hasTable('gtm_renewals'));
    }

    public function test_up_drops_the_tables_with_their_rows(): void
    {
        $this->original()->up();
        DB::table('gtm_renewals')->insert(['sub_institute_id' => 6, 'account_id' => 1, 'name' => 'R1', 'renewal_date' => '2027-03-01']);
        DB::table('gtm_health_snapshots')->insert(['sub_institute_id' => 6, 'account_id' => 1, 'snapshot_date' => '2026-12-25', 'band' => 'watch', 'components' => '{}']);

        $this->drop()->up();

        $this->assertFalse(Schema::hasTable('gtm_renewals'), 'the table and its rows are gone: dump first if it matters');
        $this->assertFalse(Schema::hasTable('gtm_health_snapshots'));
    }

    public function test_up_drops_only_these_two_tables(): void
    {
        $this->original()->up();
        foreach (['gtm_accounts', 'gtm_deals', 'gtm_activities', 'gtm_contacts'] as $table) {
            Schema::create($table, fn ($t) => $t->id());
        }

        $this->drop()->up();

        foreach (['gtm_accounts', 'gtm_deals', 'gtm_activities', 'gtm_contacts'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} stays: the customer stage, deals and activity are shared");
        }
    }

    public function test_down_recreates_both_tables_empty_with_the_original_columns_and_indexes(): void
    {
        $this->original()->up();
        $original = $this->shape();
        $this->drop()->up();

        $this->drop()->down();

        $this->assertSame($original, $this->shape());
        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), "{$table} comes back empty");
        }

        $this->drop()->down();   // guarded: they exist, so a second rollback does nothing
        $this->assertSame($original, $this->shape());
    }

    public function test_the_named_indexes_of_the_original_are_kept(): void
    {
        $this->drop()->down();

        $named = fn (string $table) => collect(Schema::getIndexes($table))->where('primary', false)->map(fn ($i) => [$i['name'], $i['columns'], (bool) $i['unique']])->sortBy(0)->values()->all();
        $this->assertSame([
            ['gtm_renewals_tenant_account_idx', ['sub_institute_id', 'account_id'], false],
            ['gtm_renewals_tenant_status_date_idx', ['sub_institute_id', 'status', 'renewal_date'], false],
        ], $named('gtm_renewals'));
        $this->assertSame([['gtm_health_snapshots_unique', ['sub_institute_id', 'account_id', 'snapshot_date'], true]], $named('gtm_health_snapshots'));
    }

    public function test_the_migration_sorts_after_the_newest_one_it_was_written_against(): void
    {
        $files = array_map('basename', glob(base_path('database/migrations/*.php')) ?: []);
        sort($files);

        $this->assertGreaterThan('2027_02_01_090700', basename(self::DROP, '.php'), 'it must sort after the newest migration it was written against');
        $this->assertContains(basename(self::DROP), $files);
    }
}
