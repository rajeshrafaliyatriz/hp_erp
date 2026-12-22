<?php

namespace Tests\Feature;

use App\Services\Competency\ProficiencyService;
use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * X1, the command `capability:mark-test-ratings`: a DRY RUN by default, a before-image of every column before the first write, exactly the named group and nothing else, an undo.
 *
 * The world is organisation 6101 (the live fixture in miniature) and a second organisation 6102 that holds the same shapes, so a leak between organisations would show:
 *
 *   C1 "Competency One" items 1a 1b    C2 items 2a    C3 items 3a    C4 items 4a
 *   user 28 (the admin test account): 3 ratings of 1 by account 325 (1a, 1b, 2a) + 3a rated 3 by 28 himself with source manual (the "self-assessor" group) + 4a rated 2 by 28 with source self
 *   user 33: 3a rated 1 by 325                user 61: 1a rated 1 by 325, 2a rated 3 and 3a rated 4 by assessor 999
 *   organisation 6102: user 7001 has a rating of 1 by 325 and a manual self-rating
 *
 * Worked by hand, `--only=assessor:325` marks 5 rows (3 + 1 + 1):
 *   user 28: 3 of 5 ratings stop counting; C1 and C2 become unmeasured, C3 and C4 stay measured    user 33: 1 of 1; C3 becomes unmeasured
 *   user 61: 1 of 3; C1 becomes unmeasured (C2 and C3 stay)
 * and `--only=self-assessor` marks 1 row (user 28, 3a): 1 of 5; C3 becomes unmeasured.
 */
class TestRatingsMarkCommandTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private string $imageDir;

    /** @var array<string,int> item ids by name */
    private array $item = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tf-mark-' . bin2hex(random_bytes(4));
        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        UsableRatings::forget();
        // the one test that re-rates for real writes an event: keep it in memory
        $this->app->instance(\App\Services\Events\EventRecorder::class, new \Tests\Support\RecordingEventRecorder());
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        UsableRatings::forget();
        parent::tearDown();
    }

    private function addFlagColumns(): void
    {
        Schema::table('competency_kasba_rating', function ($t) {
            $t->boolean('is_test_data')->default(false);
            $t->dateTime('test_marked_at')->nullable();
            $t->unsignedBigInteger('test_marked_by')->nullable();
            $t->string('test_reason', 191)->nullable();
        });
        UsableRatings::forget();
    }

    private function fixture(): void
    {
        [$this->item['1a'], $this->item['1b']] = $this->competency(1, 'Competency One', [1, 1]);
        [$this->item['2a']] = $this->competency(2, 'Competency Two', [1]);
        [$this->item['3a']] = $this->competency(3, 'Competency Three', [1]);
        [$this->item['4a']] = $this->competency(4, 'Competency Four', [1]);
        [$this->item['9a']] = $this->competency(9, 'Elsewhere', [1], self::OTHER_TENANT);

        foreach ([28 => 'Admin', 33 => 'Thirty', 61 => 'Sixty'] as $id => $name) {
            $this->person($id, null, self::TENANT, 1, $name);
        }
        $this->person(7001, null, self::OTHER_TENANT, 1, 'Other');

        $at = '2026-10-14 13:16:32';
        $this->rate(28, $this->item['1a'], 1, 'manual', 325, $at);
        $this->rate(28, $this->item['1b'], 1, 'manual', 325, '2026-10-14 13:16:33');
        $this->rate(28, $this->item['2a'], 1, 'manual', 325, '2026-10-14 13:16:34');
        $this->rate(28, $this->item['3a'], 3, 'manual', 28, '2026-08-18 09:00:00');
        $this->rate(28, $this->item['4a'], 2, 'self', 28, '2026-08-18 09:05:00');
        $this->rate(33, $this->item['3a'], 1, 'manual', 325, '2026-10-14 13:16:40');
        $this->rate(61, $this->item['1a'], 1, 'manual', 325, '2026-10-14 13:16:45');
        $this->rate(61, $this->item['2a'], 3, 'manual', 999, '2026-11-01 10:00:00');
        $this->rate(61, $this->item['3a'], 4, 'manual', 999, '2026-11-01 10:00:00');
        $this->rate(7001, $this->item['9a'], 1, 'manual', 325, $at, self::OTHER_TENANT);
    }

    /** @return list<array<string,mixed>> every row, every column, in id order */
    private function rows(): array
    {
        return DB::table('competency_kasba_rating')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function command(array $args)
    {
        return $this->artisan('capability:mark-test-ratings', array_merge(['--tenant' => (string) self::TENANT, '--image-dir' => $this->imageDir], $args));
    }

    private function files(string $pattern): array
    {
        return glob($this->imageDir . '/' . $pattern) ?: [];
    }

    private function marked(): array
    {
        return array_map('intval', DB::table('competency_kasba_rating')->where('is_test_data', 1)->orderBy('id')->pluck('id')->all());
    }

    private function level(int $user, int $competency): ?float
    {
        $level = app(ProficiencyService::class)->rollUp(self::TENANT, $user, [$competency])[$competency]['level'];

        return $level === null ? null : (float) $level;
    }

    // ── the dry run ─────────────────────────────────────────────────────────────────────────

    public function test_the_dry_run_lists_every_row_and_the_effect_on_each_person_and_writes_nothing(): void
    {
        $this->addFlagColumns();
        $this->fixture();
        $before = $this->rows();

        $this->command(['--only' => 'assessor:325'])
            ->expectsOutputToContain('DRY RUN (nothing is written)')
            ->expectsOutputToContain('Group "assessor:325": ratings to mark 5, already marked 0')
            ->expectsOutputToContain('user 28 Admin 28 | Competency One / Competency One item 1 | rating 1 | assessor 325 | manual | 2026-10-14 13:16:32')
            ->expectsOutputToContain('user 28 (Admin 28): ratings that stop counting 3 of 5; competencies left unmeasured 2; still measured 2')
            ->expectsOutputToContain('user 33 (Thirty 33): ratings that stop counting 1 of 1; competencies left unmeasured 1; still measured 0')
            ->expectsOutputToContain('user 61 (Sixty 61): ratings that stop counting 1 of 3; competencies left unmeasured 1; still measured 2')
            ->expectsOutputToContain('Nothing was written')
            ->assertExitCode(0);

        $this->assertSame($before, $this->rows(), 'not one column of one row moved');
        $this->assertSame([], $this->files('*'), 'a dry run writes no file either');
    }

    public function test_the_self_assessor_group_is_its_own_group_and_never_the_person_who_rated_themselves_by_self_source(): void
    {
        $this->addFlagColumns();
        $this->fixture();

        $this->command(['--only' => 'self-assessor'])
            ->expectsOutputToContain('Group "self-assessor": ratings to mark 1, already marked 0')
            ->expectsOutputToContain('user 28 (Admin 28): ratings that stop counting 1 of 5; competencies left unmeasured 1; still measured 3')
            ->assertExitCode(0);
        // (organisation 6102's own self-rating is not in the list: the group is asked per organisation)
    }

    // ── apply ───────────────────────────────────────────────────────────────────────────────

    public function test_apply_saves_the_before_image_marks_exactly_the_group_and_every_reader_stops_counting_it(): void
    {
        $this->addFlagColumns();
        $this->fixture();
        $before = $this->rows();
        $this->assertEqualsWithDelta(1.0, $this->level(33, 3), 0.0001);

        $this->command(['--only' => 'assessor:325', '--apply' => true])
            ->expectsOutputToContain('Before-image saved to')
            ->expectsOutputToContain('Ratings marked as test data: 5 (organisation ' . self::TENANT . ')')
            ->assertExitCode(0);

        $expected = array_values(array_map(fn ($r) => (int) $r['id'], array_filter($before, fn ($r) => (int) $r['assessor_id'] === 325 && (int) $r['sub_institute_id'] === self::TENANT)));
        $this->assertCount(5, $expected);
        $this->assertSame($expected, $this->marked(), 'exactly the five rows of account 325 in this organisation');

        // nothing but the four marker columns moved
        $drop = array_flip(['is_test_data', 'test_marked_at', 'test_marked_by', 'test_reason']);
        $after = $this->rows();
        $this->assertSame(array_map(fn ($r) => array_diff_key($r, $drop), $before), array_map(fn ($r) => array_diff_key($r, $drop), $after));
        $row = DB::table('competency_kasba_rating')->where('id', $expected[0])->first();
        $this->assertNotNull($row->test_marked_at);
        $this->assertNull($row->test_marked_by, 'a command has no logged-in person');
        $this->assertStringContainsString('assessor:325', (string) $row->test_reason);

        // the before-image: every column, the old values
        $images = $this->files('mark-test-ratings-*-before.csv');
        $this->assertCount(1, $images);
        $lines = array_map('str_getcsv', file($images[0], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $header = array_shift($lines);
        $this->assertSame(array_keys($before[0]), $header, 'every column of the table, in the table\'s order');
        $this->assertCount(5, $lines);
        $this->assertSame($expected, array_map(fn ($l) => (int) $l[array_search('id', $header, true)], $lines));
        $this->assertSame(['0'], array_values(array_unique(array_map(fn ($l) => $l[array_search('is_test_data', $header, true)], $lines))), 'the flag was 0');

        // the summary: the ids, the undo
        $summaries = $this->files('mark-test-ratings-*-summary.json');
        $this->assertCount(1, $summaries);
        $summary = json_decode((string) file_get_contents($summaries[0]), true);
        $this->assertSame($expected, $summary['rating_ids']);
        $this->assertSame(self::TENANT, $summary['tenant']);
        $this->assertStringContainsString('--rollback=' . $summaries[0], $summary['undo']);

        // read back: the engine no longer counts them, and what was not marked still counts
        $this->assertNull($this->level(33, 3));
        $this->assertNull($this->level(28, 1));
        $this->assertNull($this->level(61, 1));
        $this->assertEqualsWithDelta(3.0, (float) $this->level(28, 3), 0.0001, 'his self-assessor rating is another group and still counts');
        $this->assertEqualsWithDelta(3.0, (float) $this->level(61, 2), 0.0001, 'a real assessor\'s rating of the same person still counts');
    }

    public function test_a_second_apply_marks_nothing_and_writes_no_second_image(): void
    {
        $this->addFlagColumns();
        $this->fixture();
        $this->command(['--only' => 'assessor:325', '--apply' => true])->assertExitCode(0);
        $marked = $this->marked();
        $rows = $this->rows();

        $this->command(['--only' => 'assessor:325', '--apply' => true])
            ->expectsOutputToContain('Group "assessor:325": ratings to mark 0, already marked 5')
            ->expectsOutputToContain('Nothing to do. Nothing was written.')
            ->assertExitCode(0);

        $this->assertSame($marked, $this->marked());
        $this->assertSame($rows, $this->rows());
        $this->assertCount(1, $this->files('mark-test-ratings-*-before.csv'));
        $this->assertCount(1, $this->files('mark-test-ratings-*-summary.json'));
    }

    // ── the undo ────────────────────────────────────────────────────────────────────────────

    public function test_the_rollback_restores_exactly_those_rows_byte_for_byte_and_a_dry_run_of_it_changes_nothing(): void
    {
        $this->addFlagColumns();
        $this->fixture();
        $original = $this->rows();
        $this->command(['--only' => 'assessor:325', '--apply' => true])->assertExitCode(0);
        $marked = $this->rows();
        $summary = $this->files('mark-test-ratings-*-summary.json')[0];

        $this->artisan('capability:mark-test-ratings', ['--rollback' => $summary])
            ->expectsOutputToContain('ROLLBACK DRY RUN (nothing is written)')
            ->expectsOutputToContain('Ratings marked now and would be restored: 5 of 5')
            ->assertExitCode(0);
        $this->assertSame($marked, $this->rows(), 'the dry run of the undo changed nothing');

        $this->artisan('capability:mark-test-ratings', ['--rollback' => $summary, '--apply' => true])
            ->expectsOutputToContain('Ratings restored: 5')
            ->assertExitCode(0);

        $this->assertEquals($original, $this->rows(), 'every column of every row is what it was before the run');
        $this->assertEqualsWithDelta(1.0, $this->level(33, 3), 0.0001, 'and the rating counts again');
    }

    public function test_a_rating_a_real_person_gave_after_the_run_is_not_taken_back_by_the_rollback(): void
    {
        $this->addFlagColumns();
        $this->fixture();
        $this->command(['--only' => 'assessor:325', '--apply' => true])->assertExitCode(0);
        $summary = $this->files('mark-test-ratings-*-summary.json')[0];
        $id = (int) DB::table('competency_kasba_rating')->where('user_id', 33)->value('id');

        // user 33 is re-rated for real: the writer clears the mark in the same write
        app(\App\Services\Competency\RatingWriter::class)->writeItem([
            'tenant' => self::TENANT, 'user_id' => 33, 'kasba_item_id' => $this->item['3a'], 'rating' => 3, 'source' => 'manual', 'assessor_id' => 999, 'force' => true, 'competency_id' => 3,
        ]);
        $this->assertSame(0, (int) DB::table('competency_kasba_rating')->where('id', $id)->value('is_test_data'));

        $this->artisan('capability:mark-test-ratings', ['--rollback' => $summary, '--apply' => true])->expectsOutputToContain('Ratings restored: 4')->assertExitCode(0);

        $row = DB::table('competency_kasba_rating')->where('id', $id)->first();
        $this->assertSame([3, 999, 0], [(int) $row->rating, (int) $row->assessor_id, (int) $row->is_test_data], 'the real rating is untouched');
    }

    // ── isolation, refusals, the named connection ───────────────────────────────────────────

    public function test_another_organisations_rows_are_never_marked_even_when_their_ids_are_named(): void
    {
        $this->addFlagColumns();
        $this->fixture();
        $otherId = (int) DB::table('competency_kasba_rating')->where('sub_institute_id', self::OTHER_TENANT)->where('assessor_id', 325)->value('id');

        $this->command(['--only' => 'assessor:325', '--apply' => true])->assertExitCode(0);
        $this->assertNotContains($otherId, $this->marked(), 'the same account in organisation 6102 is another organisation\'s business');

        // a hand-edited summary that names the other organisation's row: the writer is scoped to the summary's organisation
        $summaryPath = $this->files('mark-test-ratings-*-summary.json')[0];
        $summary = json_decode((string) file_get_contents($summaryPath), true);
        $summary['rating_ids'][] = $otherId;
        file_put_contents($summaryPath, json_encode($summary));
        DB::table('competency_kasba_rating')->where('id', $otherId)->update(['is_test_data' => 1]);
        $this->artisan('capability:mark-test-ratings', ['--rollback' => $summaryPath, '--apply' => true])->assertExitCode(0);

        $this->assertSame(1, (int) DB::table('competency_kasba_rating')->where('id', $otherId)->value('is_test_data'), 'not restored by an organisation 6101 summary');
    }

    public function test_nothing_is_guessed_a_group_and_an_organisation_must_be_named_and_a_bad_group_is_refused(): void
    {
        $this->addFlagColumns();
        $this->fixture();
        $before = $this->rows();

        $this->command([])->expectsOutputToContain('Name the group with --only=')->assertExitCode(2);
        $this->command(['--only' => 'everyone'])->expectsOutputToContain('is not a group')->assertExitCode(2);
        $this->command(['--only' => 'assessor:abc', '--apply' => true])->expectsOutputToContain('is not a group')->assertExitCode(2);
        $this->artisan('capability:mark-test-ratings', ['--only' => 'self-assessor', '--image-dir' => $this->imageDir])->expectsOutputToContain('Name the organisation with --tenant=')->assertExitCode(2);
        $this->command(['--only' => 'self-assessor', '--connection' => 'no-such-connection'])->expectsOutputToContain("There is no database connection named 'no-such-connection'")->assertExitCode(2);

        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->files('*'));
    }

    public function test_apply_is_refused_while_the_migration_has_not_run_but_the_dry_run_still_lists_the_rows(): void
    {
        $this->fixture(); // no flag columns
        $before = $this->rows();

        $this->command(['--only' => 'assessor:325'])
            ->expectsOutputToContain('The flag columns are not on this connection yet')
            ->expectsOutputToContain('Group "assessor:325": ratings to mark 5')
            ->assertExitCode(0);
        $this->command(['--only' => 'assessor:325', '--apply' => true])
            ->expectsOutputToContain('Nothing was written')
            ->assertExitCode(2);

        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->files('*'));
    }

    public function test_the_named_connection_is_the_one_that_is_read_and_written_not_the_default(): void
    {
        $this->addFlagColumns();
        $this->fixture();
        config(['database.connections.tfother' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        $schema = Schema::connection('tfother');
        $schema->create('competency_kasba_rating', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->tinyInteger('rating');
            $t->unsignedBigInteger('assessor_id')->nullable();
            $t->string('source')->default('manual');
            $t->unsignedBigInteger('source_ref_id')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('rated_at');
            $t->timestamps();
            $t->boolean('is_test_data')->default(false);
            $t->dateTime('test_marked_at')->nullable();
            $t->unsignedBigInteger('test_marked_by')->nullable();
            $t->string('test_reason', 191)->nullable();
        });
        foreach (['competency_kasba_item' => fn ($t) => [$t->bigIncrements('id'), $t->unsignedBigInteger('sub_institute_id'), $t->unsignedBigInteger('competency_id')->nullable(), $t->string('item_label')->nullable()],
                  'competency' => fn ($t) => [$t->bigIncrements('id'), $t->unsignedBigInteger('sub_institute_id'), $t->string('name')->nullable()],
                  'tbluser' => fn ($t) => [$t->bigIncrements('id'), $t->unsignedBigInteger('sub_institute_id')->nullable(), $t->string('first_name')->nullable(), $t->string('last_name')->nullable()]] as $table => $columns) {
            $schema->create($table, function ($t) use ($columns) {
                $columns($t);
            });
        }
        DB::connection('tfother')->table('competency_kasba_rating')->insert(['sub_institute_id' => self::TENANT, 'user_id' => 500, 'kasba_item_id' => null, 'rating' => 1, 'assessor_id' => 325, 'source' => 'manual', 'rated_at' => '2026-10-14 13:16:32']);
        $defaultBefore = $this->rows();

        $this->command(['--only' => 'assessor:325', '--connection' => 'tfother', '--apply' => true])
            ->expectsOutputToContain('connection tfother')
            ->expectsOutputToContain('Ratings marked as test data: 1 (organisation ' . self::TENANT . ')')
            ->assertExitCode(0);

        $this->assertSame(1, DB::connection('tfother')->table('competency_kasba_rating')->where('is_test_data', 1)->count(), 'the named connection was written');
        $this->assertSame($defaultBefore, $this->rows(), 'the default connection was not touched');
        $this->assertSame(DB::getDefaultConnection(), config('database.default'), 'the default connection is put back');
        DB::purge('tfother');
    }
}
