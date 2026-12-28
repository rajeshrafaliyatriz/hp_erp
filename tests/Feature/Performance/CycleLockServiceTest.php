<?php

namespace Tests\Feature\Performance;

use App\Services\Performance\CycleLock;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPerformanceRatingWorld;
use Tests\TestCase;

/**
 * THE LOCK OF A CLOSED REVIEW CYCLE, the question on its own (25 Dec 2026, T3b of the Talent UI rework).
 *
 * `CycleLock` answers one thing: is the cycle this row belongs to closed? It answers with the one sentence the Performance screen shows (or null), and it must never invent a refusal: a missing
 * cycle, a cycle of another organisation and a deleted cycle all answer null. It remembers nothing between calls, so a cycle that was reopened a moment ago is open for the very next write.
 * The real Performance tables on in-memory sqlite (the migration file), as the other Performance tests have them.
 */
class CycleLockServiceTest extends TestCase
{
    use BuildsPerformanceRatingWorld;

    private const SENTENCE = 'This review cycle is closed. Reopen it to make changes.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPerformanceRatingWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformanceRatingWorld();
        parent::tearDown();
    }

    private function cycleIn(string $status, int $org = self::PERF_ORG): int
    {
        $id = $this->perfCycle(5, 'Lock ' . $status, $org);
        DB::table('s_performance_cycles')->where('id', $id)->update(['status' => $status]);

        return $id;
    }

    private function appraisalIn(int $cycleId, int $org = self::PERF_ORG): int
    {
        return (int) DB::table('s_performance_appraisals')->insertGetId([
            'sub_institute_id' => $org, 'cycle_id' => $cycleId, 'user_id' => $this->perfEmployee, 'status' => 'draft', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    public function test_a_closed_cycle_is_refused_in_the_one_sentence(): void
    {
        $closed = $this->cycleIn('closed');

        $this->assertSame(self::SENTENCE, CycleLock::refusal(self::PERF_ORG, $closed));
        $this->assertSame(self::SENTENCE, CycleLock::MESSAGE, 'the sentence the screen shows is the one the contract says');
    }

    public function test_a_cycle_in_any_other_state_is_open(): void
    {
        foreach (['draft', 'active', 'calibration'] as $status) {
            $this->assertNull(CycleLock::refusal(self::PERF_ORG, $this->cycleIn($status)), $status);
        }
    }

    public function test_it_never_invents_a_refusal(): void
    {
        $theirs = $this->cycleIn('closed', self::PERF_OTHER_ORG);
        $deleted = $this->cycleIn('closed');
        DB::table('s_performance_cycles')->where('id', $deleted)->update(['deleted_at' => '2026-12-10 10:00:00']);

        $this->assertNull(CycleLock::refusal(self::PERF_ORG, null), 'no cycle at all');
        $this->assertNull(CycleLock::refusal(self::PERF_ORG, 0), 'a zero is no cycle');
        $this->assertNull(CycleLock::refusal(self::PERF_ORG, 987654), 'an id nobody holds');
        $this->assertNull(CycleLock::refusal(self::PERF_ORG, $theirs), 'a closed cycle of ANOTHER organisation never locks this one');
        $this->assertNull(CycleLock::refusal(self::PERF_ORG, $deleted), 'a deleted cycle is not a cycle');
        $this->assertNull(CycleLock::refusal(0, $theirs), 'no organisation, no answer');
        $this->assertSame(self::SENTENCE, CycleLock::refusal(self::PERF_OTHER_ORG, $theirs), 'while its own organisation is refused as ever');
    }

    public function test_it_remembers_nothing_between_calls(): void
    {
        $cycle = $this->cycleIn('closed');
        $this->assertSame(self::SENTENCE, CycleLock::refusal(self::PERF_ORG, $cycle));

        DB::table('s_performance_cycles')->where('id', $cycle)->update(['status' => 'active']);
        $this->assertNull(CycleLock::refusal(self::PERF_ORG, $cycle), 'reopened a moment ago: open at once');

        DB::table('s_performance_cycles')->where('id', $cycle)->update(['status' => 'closed']);
        $this->assertSame(self::SENTENCE, CycleLock::refusal(self::PERF_ORG, $cycle), 'and closed again at once');
    }

    public function test_a_write_that_names_several_cycles_is_refused_when_any_is_closed(): void
    {
        $open = $this->cycleIn('active');
        $other = $this->cycleIn('draft');
        $closed = $this->cycleIn('closed');

        $this->assertNull(CycleLock::refusalAny(self::PERF_ORG, [$open, $other]));
        $this->assertSame(self::SENTENCE, CycleLock::refusalAny(self::PERF_ORG, [$open, $closed, $other]));
        $this->assertSame(self::SENTENCE, CycleLock::refusalAny(self::PERF_ORG, collect([$open, (string) $closed])), 'a collection and a number typed as text are read');
        $this->assertNull(CycleLock::refusalAny(self::PERF_ORG, []), 'nothing named, nothing asked');
    }

    public function test_what_is_not_a_cycle_id_is_not_asked_about(): void
    {
        $open = $this->cycleIn('active');

        $this->assertNull(CycleLock::refusalAny(self::PERF_ORG, [null, 0, -3, 'x', '7abc', 1.5, '', true, [], $open]));
    }

    public function test_the_cycle_of_a_named_review_or_appraisal_counts_too(): void
    {
        $closed = $this->cycleIn('closed');
        $open = $this->cycleIn('active');
        $inClosed = $this->perfReview($closed);
        $inOpen = $this->perfReview($open);
        $appraisalInClosed = $this->appraisalIn($closed);
        $appraisalInOpen = $this->appraisalIn($open);

        $this->assertSame(self::SENTENCE, CycleLock::refusalAny(self::PERF_ORG, [], [$inClosed]), 'a row stored without a cycle of its own is still in its review\'s');
        $this->assertNull(CycleLock::refusalAny(self::PERF_ORG, [], [$inOpen]));
        $this->assertSame(self::SENTENCE, CycleLock::refusalAny(self::PERF_ORG, [], [], [$appraisalInClosed]));
        $this->assertNull(CycleLock::refusalAny(self::PERF_ORG, [], [], [$appraisalInOpen]));
        $this->assertSame(self::SENTENCE, CycleLock::refusalAny(self::PERF_ORG, [$open], [$inOpen], [$appraisalInClosed]), 'any one of the three lists is enough');

        // a review that was removed from its cycle still belongs to it
        DB::table('s_performance_reviews')->where('id', $inClosed)->update(['deleted_at' => '2026-12-10 10:00:00']);
        $this->assertSame(self::SENTENCE, CycleLock::refusalAny(self::PERF_ORG, [], [$inClosed]));
    }

    public function test_a_review_or_an_appraisal_of_another_organisation_is_never_read(): void
    {
        $closed = $this->cycleIn('closed');
        $foreignReview = $this->perfReview($closed, 'self_review', ['sub_institute_id' => self::PERF_OTHER_ORG]);
        $foreignAppraisal = $this->appraisalIn($closed, self::PERF_OTHER_ORG);

        $this->assertNull(CycleLock::refusalAny(self::PERF_ORG, [], [$foreignReview]), 'a review row of another organisation says nothing about this one');
        $this->assertNull(CycleLock::refusalAny(self::PERF_ORG, [], [], [$foreignAppraisal]));
    }

    public function test_every_question_is_one_query(): void
    {
        $closed = $this->cycleIn('closed');
        $review = $this->perfReview($closed);
        $appraisal = $this->appraisalIn($closed);

        DB::enableQueryLog();
        DB::flushQueryLog();
        CycleLock::refusalAny(self::PERF_ORG, [$closed, 99], [$review], [$appraisal]);
        $asked = count(DB::getQueryLog());
        DB::flushQueryLog();
        CycleLock::refusal(self::PERF_ORG, null);
        $askedForNothing = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(1, $asked, 'cycles, reviews and appraisals are read in one statement');
        $this->assertSame(0, $askedForNothing, 'no cycle, no query');
    }
}
