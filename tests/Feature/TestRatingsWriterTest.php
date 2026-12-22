<?php

namespace Tests\Feature;

use App\Services\Competency\ProficiencyService;
use App\Services\Competency\RatingWriter;
use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCompetencyEngineWorld;
use Tests\Support\RecordingEventRecorder;
use Tests\TestCase;

/**
 * X1, the writer: a real person who rates an item that holds a rating marked as test data is NEVER silently ignored, and the mark is taken off in the same write.
 *
 * Why it matters: the table keeps ONE row per organisation + person + item (uq_ckr) and RatingWriter updates it in place. Without this, a genuine "1" over a marked "1" would be
 * judged UNCHANGED, a genuine "2" over a marked "4" would be judged a lowering and refused, and a person's own rating over a marked assessor row would be refused as "somebody
 * else's verdict" - each time leaving the marked row in place, so the person is re-rated and still counts as unmeasured. Every case below is "post it, then read it back": the row, its
 * four marker columns, the history line, and the level the engine now answers.
 *
 * The same writer also owns the two writes of the mark itself (markAsTestData / unmarkTestData), because only RatingWriter may write the table (tests/Unit/EvidenceOnePathTest).
 */
class TestRatingsWriterTest extends TestCase
{
    use BuildsCompetencyEngineWorld;

    private RecordingEventRecorder $events;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCompetencyEngineWorld();
        UsableRatings::forget();
        $this->events = new RecordingEventRecorder();
    }

    protected function tearDown(): void
    {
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

    private function writer(): RatingWriter
    {
        return new RatingWriter($this->events);
    }

    /** One item, one rating of $rating by assessor 325 (the account of the 14 Oct fixture), marked or not. @return array{0:int,1:int} item id, rating row id */
    private function ratedItem(int $rating, bool $marked, string $source = 'manual'): array
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);
        $this->rate(self::PERSON_A, $item, $rating, $source, 325, '2026-10-14 13:16:32');
        $row = (int) DB::table('competency_kasba_rating')->where('kasba_item_id', $item)->value('id');
        if ($marked) {
            DB::table('competency_kasba_rating')->where('id', $row)->update(['is_test_data' => 1, 'test_marked_at' => '2026-12-07 09:00:00', 'test_marked_by' => 1, 'test_reason' => 'fixture']);
        }

        return [$item, $row];
    }

    private function write(int $item, int $rating, string $source, array $extra = []): string
    {
        return $this->writer()->writeItem($extra + [
            'tenant' => self::TENANT, 'user_id' => self::PERSON_A, 'kasba_item_id' => $item, 'rating' => $rating, 'source' => $source, 'competency_id' => 1,
        ]);
    }

    private function level(): ?float
    {
        $roll = app(ProficiencyService::class)->rollUp(self::TENANT, self::PERSON_A, [1])[1]['level'];

        return $roll === null ? null : (float) $roll;
    }

    public function test_a_real_rating_of_the_same_value_over_a_marked_one_is_written_and_counts(): void
    {
        $this->addFlagColumns();
        [$item, $row] = $this->ratedItem(1, true);
        $this->assertNull($this->level(), 'the marked "1" does not count');

        $outcome = $this->write($item, 1, 'manual', ['assessor_id' => 999, 'force' => true]);

        $this->assertSame(RatingWriter::WRITTEN, $outcome, 'was UNCHANGED (silently ignored) before this track');
        $after = DB::table('competency_kasba_rating')->where('id', $row)->first();
        $this->assertSame(1, (int) $after->rating);
        $this->assertSame(999, (int) $after->assessor_id);
        $this->assertSame(0, (int) $after->is_test_data);
        $this->assertNull($after->test_marked_at);
        $this->assertNull($after->test_marked_by);
        $this->assertNull($after->test_reason);
        $this->assertSame(1, DB::table('competency_kasba_rating')->count(), 'the same row, not a second one');
        $this->assertEqualsWithDelta(1.0, $this->level(), 0.0001, 'read back: the real rating counts');
        $line = DB::table('competency_rating_history')->orderByDesc('id')->first();
        $this->assertNull($line->old_rating, 'the marked "1" was never a measurement, so this is the first one');
        $this->assertSame(1, (int) $line->new_rating);
    }

    public function test_a_lower_rating_and_a_persons_own_rating_over_a_marked_assessor_row_are_written_not_refused(): void
    {
        $this->addFlagColumns();
        [$item, $row] = $this->ratedItem(4, true);

        // a person rating herself over the marked assessor row: before, "somebody else's verdict" (SKIPPED_ASSESSOR), and a drop (SKIPPED_LOWER) without allow_lower
        $outcome = $this->write($item, 2, 'self', ['assessor_id' => self::PERSON_A]);

        $this->assertSame(RatingWriter::WRITTEN, $outcome);
        $after = DB::table('competency_kasba_rating')->where('id', $row)->first();
        $this->assertSame([2, 'self', 0], [(int) $after->rating, $after->source, (int) $after->is_test_data]);
        $this->assertEqualsWithDelta(2.0, $this->level(), 0.0001);
    }

    public function test_a_rating_that_is_not_marked_is_judged_exactly_as_before_and_its_mark_columns_stay_untouched(): void
    {
        $this->addFlagColumns();
        [$item, $row] = $this->ratedItem(3, false);

        $this->assertSame(RatingWriter::UNCHANGED, $this->write($item, 3, 'manual', ['assessor_id' => 325, 'force' => true]), 'same value: nothing to write');
        $this->assertSame(RatingWriter::SKIPPED_ASSESSOR, $this->write($item, 5, 'lms_quiz'), 'a derived source still may not replace an assessor');
        $this->assertSame(RatingWriter::SKIPPED_LOWER, $this->write($item, 1, 'manual', ['assessor_id' => 325, 'force' => true]), 'a drop without allow_lower is still refused');
        $this->assertSame(3, (int) DB::table('competency_kasba_rating')->where('id', $row)->value('rating'));

        $this->assertSame(RatingWriter::WRITTEN, $this->write($item, 4, 'manual', ['assessor_id' => 999, 'force' => true]));
        $after = DB::table('competency_kasba_rating')->where('id', $row)->first();
        $this->assertSame(0, (int) $after->is_test_data);
        $this->assertNull($after->test_reason);
        $this->assertSame(3, (int) DB::table('competency_rating_history')->orderByDesc('id')->value('old_rating'), 'an ordinary overwrite still says what it replaced');
    }

    public function test_before_the_migration_the_writer_does_exactly_what_it_always_did(): void
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);

        $this->assertSame(RatingWriter::WRITTEN, $this->write($item, 3, 'manual', ['assessor_id' => 999]));
        $this->assertSame(RatingWriter::WRITTEN, $this->write($item, 4, 'manual', ['assessor_id' => 999, 'force' => true]));
        $this->assertSame(RatingWriter::UNCHANGED, $this->write($item, 4, 'manual', ['assessor_id' => 999, 'force' => true]));

        $this->assertSame(4, (int) DB::table('competency_kasba_rating')->value('rating'));
        $this->assertSame(0, $this->writer()->markAsTestData(self::TENANT, [1], 1, 'no column, so nothing can be marked'));
        $this->assertSame(0, $this->writer()->unmarkTestData(self::TENANT, [1]));
    }

    public function test_marking_writes_only_the_four_columns_in_this_organisation_and_unmarking_gives_them_back(): void
    {
        $this->addFlagColumns();
        [$item, $row] = $this->ratedItem(1, false);
        [$other] = $this->competency(2, 'Elsewhere', [1], self::OTHER_TENANT);
        $this->rate(self::PERSON_B, $other, 2, 'manual', 325, '2026-10-14 13:16:40', self::OTHER_TENANT);
        $otherRow = (int) DB::table('competency_kasba_rating')->where('kasba_item_id', $other)->value('id');
        $before = (array) DB::table('competency_kasba_rating')->where('id', $row)->first();

        $marked = $this->writer()->markAsTestData(self::TENANT, [$row, $otherRow], 42, 'Fixture of 14 Oct');

        $this->assertSame(1, $marked, 'the other organisation\'s row id was named but is not this organisation\'s: not touched');
        $mine = (array) DB::table('competency_kasba_rating')->where('id', $row)->first();
        $this->assertSame([1, 42, 'Fixture of 14 Oct'], [(int) $mine['is_test_data'], (int) $mine['test_marked_by'], $mine['test_reason']]);
        $this->assertNotNull($mine['test_marked_at']);
        $this->assertSame(
            array_diff_key($before, array_flip(['is_test_data', 'test_marked_at', 'test_marked_by', 'test_reason'])),
            array_diff_key($mine, array_flip(['is_test_data', 'test_marked_at', 'test_marked_by', 'test_reason'])),
            'value, source, assessor, dates and note are exactly as they were'
        );
        $this->assertSame(0, (int) DB::table('competency_kasba_rating')->where('id', $otherRow)->value('is_test_data'));
        $this->assertSame(0, $this->writer()->markAsTestData(self::TENANT, [$row], 42, 'again'), 'already marked: idempotent');
        $this->assertSame([], $this->events->lines, 'marking is not a rating change: no event, so no course is assigned and nobody is told');
        $this->assertSame(0, DB::table('competency_rating_history')->count());

        $this->assertSame(1, $this->writer()->unmarkTestData(self::TENANT, [$row, $otherRow]));
        $this->assertEquals($before, (array) DB::table('competency_kasba_rating')->where('id', $row)->first(), 'back to the byte-identical row');
    }
}
