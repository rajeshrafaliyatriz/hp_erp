<?php

namespace Tests\Feature\Releases;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE MIGRATION (CONTRACT.md section 4), run for real on the in-memory test database (its sqlite branch; the raw MariaDB branch is read, not run, by the safety test, and is run on dev by
 * the lead): the three tables with exactly the contract's columns, repeatable, and `down()` removes those three and nothing else.
 */
class ReleaseMigrationTest extends TestCase
{
    private const FILE = 'database/migrations/2027_01_26_090000_create_release_tables.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
    }

    private function migration(): object
    {
        return require base_path(self::FILE);
    }

    /** @return array<string, list<string>> */
    private function contract(): array
    {
        return [
            'g2g_releases' => [
                'id', 'version', 'ver_major', 'ver_minor', 'ver_patch', 'title', 'summary', 'status', 'release_date', 'published_at', 'published_by', 'revised_at', 'revised_by',
                'withdrawn_at', 'withdrawn_by', 'withdraw_reason', 'rev', 'source', 'created_by', 'updated_by', 'created_at', 'updated_at',
            ],
            'g2g_release_items' => ['id', 'release_id', 'kind', 'module_link', 'module_label', 'title', 'detail', 'admin_action', 'refs', 'sort_order', 'created_at', 'updated_at'],
            'g2g_release_docs' => ['id', 'release_id', 'slug', 'title', 'module_link', 'module_label', 'body', 'sort_order', 'created_by', 'updated_by', 'created_at', 'updated_at'],
        ];
    }

    public function test_up_creates_the_three_tables_with_exactly_the_columns_of_the_contract_and_no_tenant_column(): void
    {
        foreach (array_keys($this->contract()) as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} is not there before");
        }

        $this->migration()->up();

        foreach ($this->contract() as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertSame($columns, Schema::getColumnListing($table), $table);
            $this->assertNotContains('sub_institute_id', Schema::getColumnListing($table), 'a release is the same for every organisation');
        }
    }

    public function test_a_second_run_changes_nothing_and_keeps_what_is_there(): void
    {
        $this->migration()->up();
        DB::table('g2g_releases')->insert(['version' => '1.0.0', 'ver_major' => 1, 'ver_minor' => 0, 'ver_patch' => 0, 'title' => 'Kept']);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(['Kept'], DB::table('g2g_releases')->pluck('title')->all());
        $this->assertSame($this->contract()['g2g_releases'], Schema::getColumnListing('g2g_releases'));
    }

    public function test_a_run_that_finds_one_of_the_three_already_there_creates_only_the_other_two(): void
    {
        Schema::create('g2g_release_items', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('release_id');
            $t->string('title');
        });

        $this->migration()->up();

        $this->assertTrue(Schema::hasTable('g2g_releases'));
        $this->assertTrue(Schema::hasTable('g2g_release_docs'));
        $this->assertSame(['id', 'release_id', 'title'], Schema::getColumnListing('g2g_release_items'), 'the table that was there is not touched');
    }

    public function test_down_drops_exactly_the_three_tables_and_nothing_else_and_can_be_run_again(): void
    {
        $this->migration()->up();
        Schema::create('zz_sentinel', fn ($t) => $t->id());
        Schema::create('g2g_releases_archive', fn ($t) => $t->id());          // a neighbour whose name starts like ours
        Schema::create('g2g_release_items_old', fn ($t) => $t->id());
        DB::table('zz_sentinel')->insert(['id' => 1]);

        $this->migration()->down();

        foreach (array_keys($this->contract()) as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} is gone");
        }
        foreach (['zz_sentinel', 'g2g_releases_archive', 'g2g_release_items_old'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} is untouched");
        }
        $this->assertSame(1, DB::table('zz_sentinel')->count());

        $this->migration()->down();        // nothing left to drop: not an error

        $this->migration()->up();
        foreach (array_keys($this->contract()) as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} is back");
        }
    }

    public function test_the_version_is_unique_and_an_address_is_unique_inside_one_release_only(): void
    {
        $this->migration()->up();
        $release = ['ver_major' => 1, 'ver_minor' => 0, 'ver_patch' => 0, 'title' => 'x'];
        $one = DB::table('g2g_releases')->insertGetId(['version' => '1.0.0'] + $release);
        $two = DB::table('g2g_releases')->insertGetId(['version' => '1.1.0'] + $release);

        try {
            DB::table('g2g_releases')->insert(['version' => '1.0.0'] + $release);
            $this->fail('two releases with the same version');
        } catch (QueryException $e) {
            $this->assertStringContainsString('g2g_releases.version', $e->getMessage());
        }

        $doc = ['slug' => 'guide', 'title' => 'x', 'body' => 'x'];
        DB::table('g2g_release_docs')->insert(['release_id' => $one] + $doc);
        DB::table('g2g_release_docs')->insert(['release_id' => $two] + $doc);       // the same address in another release is fine

        try {
            DB::table('g2g_release_docs')->insert(['release_id' => $one] + $doc);
            $this->fail('two documents with the same address in one release');
        } catch (QueryException $e) {
            $this->assertStringContainsString('g2g_release_docs.release_id, g2g_release_docs.slug', $e->getMessage());
        }
    }

    public function test_the_defaults_are_the_contracts(): void
    {
        $this->migration()->up();
        $release = DB::table('g2g_releases')->insertGetId(['version' => '1.0.0', 'ver_major' => 1, 'ver_minor' => 0, 'ver_patch' => 0, 'title' => 'x']);
        DB::table('g2g_release_items')->insert(['release_id' => $release, 'kind' => 'new', 'title' => 'x']);
        DB::table('g2g_release_docs')->insert(['release_id' => $release, 'slug' => 'x', 'title' => 'x', 'body' => 'x']);

        $row = (array) DB::table('g2g_releases')->first();
        $this->assertSame(['draft', 1, 'manual'], [$row['status'], $row['rev'], $row['source']]);
        $this->assertSame([null, null, null, null, null, null, null], [$row['summary'], $row['release_date'], $row['published_at'], $row['published_by'], $row['withdrawn_at'], $row['withdraw_reason'], $row['revised_at']]);
        $this->assertSame(0, (int) DB::table('g2g_release_items')->value('sort_order'));
        $this->assertSame(0, (int) DB::table('g2g_release_docs')->value('sort_order'));
    }
}
