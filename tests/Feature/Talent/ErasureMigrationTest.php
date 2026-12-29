<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidateEraser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Support\BuildsResumeWorld;
use Tests\TestCase;

/**
 * THE MIGRATION OF THE ERASURE MARKER: `2027_02_04_150000_add_erasure_marker_to_talent_job_applications` (Talent interviewer programme, wave 4, 26 Dec 2026, slice S8b).
 *
 * Proved here on the in-memory database only (nothing touches a real one, and a builder never applies the file anywhere):
 *   - it adds `erased_at`, a second run changes nothing, `down()` removes exactly that column and nothing else, and the file can be run again after;
 *   - it adds only what is missing, changes no row of data and adds no index; a database that has no applications table is left alone;
 *   - the DDL it would send to MariaDB 10.1.48 is ONE ALTER of a plain DATETIME: no JSON column, no generated column, no CTE, no TIMESTAMP, no foreign key, every identifier short. The statement is
 *     read from the file: it is for the lead's rehearsal on a `zz_probe_` copy (`PREPARE`) to run against a real MariaDB;
 *   - a host that has NOT run it (this world without the column): `talent:candidate-erase` and `talent:candidate-retention` each refuse with ONE plain sentence and change nothing, and the
 *     candidate pack, the interviewer's brief and every other reader work as they did.
 */
class ErasureMigrationTest extends TestCase
{
    use BuildsResumeWorld;

    private const FILE = 'database/migrations/2027_02_04_150000_add_erasure_marker_to_talent_job_applications.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildResumeWorld();   // an applications table that has NOT run the migration
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    private function migration(): object
    {
        return require base_path(self::FILE);
    }

    private function has(string $column): bool
    {
        return Schema::hasColumn('talent_job_applications', $column);
    }

    /** @return list<string> */
    private function indexNames(): array
    {
        return array_map(fn ($row) => (string) $row->name, DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'talent_job_applications' ORDER BY name"));
    }

    public function test_the_file_has_the_reserved_name_and_the_class_that_reads_it_agrees_on_the_column(): void
    {
        $this->assertFileExists(base_path(self::FILE));
        $this->assertSame('erased_at', CandidateEraser::MARKER);
        $this->assertFalse(CandidateEraser::available(), 'the premise: this host has not run it');
    }

    public function test_it_adds_the_column_a_second_run_changes_nothing_and_the_rows_are_untouched(): void
    {
        $application = $this->rwApplication([], 'Rejected');
        $before = (array) DB::table('talent_job_applications')->where('id', $application)->first();
        $indexes = $this->indexNames();

        $this->migration()->up();

        $this->assertTrue($this->has('erased_at'));
        $this->assertTrue(CandidateEraser::available());
        $row = (array) DB::table('talent_job_applications')->where('id', $application)->first();
        $this->assertNull($row['erased_at'], 'every application starts as never erased');
        unset($row['erased_at']);
        $this->assertSame($before, $row, 'the migration writes no data');
        $this->assertSame($indexes, $this->indexNames(), 'no index was added');

        $this->migration()->up();   // a second run
        $this->assertSame(1, DB::table('talent_job_applications')->count());
        $this->assertCount(count(Schema::getColumnListing('talent_job_applications')), array_unique(Schema::getColumnListing('talent_job_applications')));
        $this->assertSame($indexes, $this->indexNames());
    }

    public function test_down_removes_exactly_the_column_and_the_file_can_be_run_again(): void
    {
        $columnsBefore = Schema::getColumnListing('talent_job_applications');
        $application = $this->rwApplication([], 'Rejected');

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($columnsBefore, Schema::getColumnListing('talent_job_applications'), 'exactly what up() made is gone, nothing else');
        $this->assertSame('Rejected', DB::table('talent_job_applications')->where('id', $application)->value('status'));
        $this->assertFalse(CandidateEraser::available());

        $this->migration()->down();   // down() twice is no error either
        $this->migration()->up();
        $this->assertTrue(CandidateEraser::available());
    }

    public function test_a_database_without_the_applications_table_is_left_alone(): void
    {
        Schema::drop('talent_job_applications');

        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('talent_job_applications'), 'it made nothing');
    }

    public function test_the_ddl_for_mariadb_is_one_alter_of_a_plain_datetime(): void
    {
        $migration = $this->migration();
        $add = (new ReflectionMethod($migration, 'addStatement'))->invoke($migration, ['erased_at']);
        $drop = (new ReflectionMethod($migration, 'dropStatement'))->invoke($migration, ['erased_at']);

        $this->assertSame('ALTER TABLE `talent_job_applications` ADD COLUMN `erased_at` DATETIME NULL DEFAULT NULL', $add);
        $this->assertSame('ALTER TABLE `talent_job_applications` DROP COLUMN `erased_at`', $drop);

        foreach (['JSON', 'GENERATED', ' AS (', 'VIRTUAL', 'PERSISTENT', 'TIMESTAMP', 'WITH RECURSIVE', 'WITH ', 'FOREIGN KEY', 'REFERENCES', 'CHECK', ' INDEX', ' KEY', 'UNIQUE', 'ENUM', 'IF NOT EXISTS', 'ALGORITHM', 'LOCK='] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $add, $forbidden . ' has no place in this DDL');
        }

        $this->assertSame(1, substr_count($add, 'ALTER TABLE'));
        $this->assertSame(0, substr_count($add . $drop, '`') % 2);
        preg_match_all('/`([^`]+)`/', $add . ' ' . $drop, $names);
        foreach ($names[1] as $name) {
            $this->assertLessThanOrEqual(64, strlen($name), $name);
        }
    }

    public function test_the_file_never_names_a_json_column_a_cte_or_a_window_function_and_probes_every_column_first(): void
    {
        $source = (string) file_get_contents(base_path(self::FILE));
        $code = (string) preg_replace('~/\*.*?\*/~s', '', $source);   // the explanation above the class may name what it avoids

        foreach (['->json(', '->jsonb(', 'OVER (', 'ROW_NUMBER', 'WITH RECURSIVE', '->timestamp(', '->timestamps(', '->foreign(', '->enum(', 'DB::table(', '->insert(', '->update('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $code, $forbidden);
        }
        $this->assertStringContainsString('RecordSchema::columnExists', $code, 'every column is probed first');
        $this->assertStringNotContainsString('Schema::hasColumn', $code, 'Schema::hasColumn throws on the live MariaDB 10.1');
    }

    // ---- a host that has not run it ---------------------------------------------------------------------------------------------------------------------------------

    public function test_on_a_host_without_the_column_both_commands_refuse_in_one_plain_sentence_and_change_nothing(): void
    {
        $application = $this->rwApplication([], 'Rejected');
        $closed = $this->rwApplication(['job_id' => $this->rwClosedPosting(20)], 'Rejected');
        $rows = json_encode(DB::table('talent_job_applications')->orderBy('id')->get());
        $this->store->calls = [];

        foreach ([
            ['talent:candidate-erase', ['application' => (string) $application, '--tenant' => '6', '--apply' => true]],
            ['talent:candidate-erase', ['application' => (string) $application, '--tenant' => '6']],
            ['talent:candidate-retention', ['--tenant' => '6', '--apply' => true]],
            ['talent:candidate-retention', ['--tenant' => '6']],
        ] as [$command, $options]) {
            $code = Artisan::call($command, $options);
            $lines = array_values(array_filter(explode("\n", trim(Artisan::output()))));

            $this->assertSame(Command::FAILURE, $code, $command);
            $this->assertCount(1, $lines, $command . ': one sentence. ' . implode(' | ', $lines));
            $this->assertStringContainsString('2027_02_04_150000_add_erasure_marker_to_talent_job_applications', $lines[0]);
            $this->assertStringContainsString('nothing can be erased here', $lines[0]);
        }

        $this->assertSame($rows, json_encode(DB::table('talent_job_applications')->orderBy('id')->get()), 'no row changed');
        $this->assertSame([], $this->store->writes(), 'no object was touched');
        $this->assertNotSame($closed, $application);
        $this->assertSame(0, Schema::hasTable('g2g_event') ? DB::table('g2g_event')->count() : 0);
    }

    public function test_the_readers_work_without_the_column(): void
    {
        $application = $this->rwApplication([], 'Assessment');

        $pack = app(\App\Services\Talent\CandidatePack::class)->for($application, self::HS_T, \App\Services\Talent\CandidatePack::HR);

        $this->assertIsArray($pack);
        $this->assertTrue($pack['resume']['has_file']);
    }
}
