<?php

namespace Tests\Feature;

use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCompetencyEngineWorld;
use Tests\TestCase;

/**
 * X1, the draft migration: it adds the four columns to a table that has rows, gives every existing row 0 (nothing changes the moment it runs), can run twice, runs where the table is missing,
 * and the readers see the flag column the moment it exists. (Run here on sqlite; the MariaDB 10.1 statement is the lead's dev run, with the SHOW COLUMNS before and after.)
 */
class TestRatingsMigrationDraftTest extends TestCase
{
    use BuildsCompetencyEngineWorld;

    private const MIGRATION = '2027_01_10_093000_add_test_data_flag_to_competency_kasba_rating.php';

    private function migration(): object
    {
        $real = database_path('migrations/' . self::MIGRATION);
        $path = is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/TF-test-ratings/migration-draft/' . self::MIGRATION);

        return require $path;
    }

    protected function tearDown(): void
    {
        UsableRatings::forget();
        parent::tearDown();
    }

    public function test_it_adds_the_four_columns_keeps_every_row_at_zero_runs_twice_and_goes_back(): void
    {
        $this->buildCompetencyEngineWorld();
        [$item] = $this->competency(1, 'Competency', [1]);
        $this->rate(101, $item, 3);
        $before = (array) DB::table('competency_kasba_rating')->first();
        $this->assertFalse(UsableRatings::present());

        $this->migration()->up();
        UsableRatings::forget();

        $this->assertSame([UsableRatings::FLAG, ...UsableRatings::MARKERS], UsableRatings::columns());
        $after = (array) DB::table('competency_kasba_rating')->first();
        $this->assertSame(0, (int) $after['is_test_data'], 'the existing rating is not marked');
        $this->assertSame([null, null, null], [$after['test_marked_at'], $after['test_marked_by'], $after['test_reason']]);
        $this->assertSame($before, array_diff_key($after, array_flip(['is_test_data', 'test_marked_at', 'test_marked_by', 'test_reason'])), 'every other column is what it was');

        $this->migration()->up(); // a second run adds nothing and does not fail
        $this->assertCount(1, DB::table('competency_kasba_rating')->get());

        $this->migration()->down();
        UsableRatings::forget();
        $this->assertFalse(UsableRatings::present());
        $this->assertSame($before, (array) DB::table('competency_kasba_rating')->first(), 'back to the table as it was');
    }

    public function test_it_does_nothing_where_the_rating_table_does_not_exist_and_adds_only_what_is_missing(): void
    {
        $this->migration()->up(); // no table: no error
        $this->assertFalse(Schema::hasTable('competency_kasba_rating'));

        $this->buildCompetencyEngineWorld();
        Schema::table('competency_kasba_rating', function ($t) {
            $t->boolean('is_test_data')->default(false); // a host that already has one of the four
        });
        $this->migration()->up();
        UsableRatings::forget();

        $this->assertSame([UsableRatings::FLAG, ...UsableRatings::MARKERS], UsableRatings::columns());
    }
}
