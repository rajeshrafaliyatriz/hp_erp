<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\AssessmentIntegrity;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAssessmentTimerWorld;
use Tests\TestCase;

/**
 * THE INTEGRITY HINTS: `POST /api/candidate-assessment/{token}/signal` (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * The candidate's page tells the server when it lost focus ("left the page") and when something was pasted. The server adds to ONE counter of the sitting with ONE atomic UPDATE, only while the sitting is
 * started and has not been handed in, replaced by a retake or removed, and never beyond 999. For a LIVE link the answer is always HTTP 200 `{status: 1}` and never says whether it counted. Another type, or a
 * count outside 1 to 20, is 422. A host without the two columns answers 200 and counts nowhere (AssessmentTimerUnmigratedHostTest). A hint is for a person to read: nothing here decides anything.
 */
class AssessmentSignalTest extends TestCase
{
    use BuildsAssessmentTimerWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTimerWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** A candidate whose test is running. @return array{application: int, sitting: int, token: string, url: string} */
    private function running(?array $test = null): array
    {
        $test ??= $this->timedTest();
        $c = $this->invited($test['blueprint']);
        $this->pressStart($c['token']);

        return $c;
    }

    /** @return array{0: int, 1: int} the two counters of a sitting */
    private function counters(int $sitting): array
    {
        $row = $this->sittingById($sitting);

        return [(int) $row->focus_losses, (int) $row->pastes];
    }

    // ── counting ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_two_hints_are_counted_each_on_its_own_counter_and_the_answer_is_always_the_same(): void
    {
        $c = $this->running();

        $this->assertSame([0, 0], $this->counters($c['sitting']));
        $this->assertSame([200, ['status' => 1]], $this->sendSignal($c['token'], ['type' => 'left_page']));
        $this->assertSame([1, 0], $this->counters($c['sitting']));
        $this->assertSame([200, ['status' => 1]], $this->sendSignal($c['token'], ['type' => 'pasted', 'count' => 3]));
        $this->assertSame([1, 3], $this->counters($c['sitting']));
        $this->assertSame([200, ['status' => 1]], $this->sendSignal($c['token'], ['type' => 'left_page', 'count' => 20]));
        $this->assertSame([21, 3], $this->counters($c['sitting']));
        $this->assertSame([200, ['status' => 1]], $this->sendSignal($c['token'], ['type' => 'left_page', 'count' => null]), 'no count is one');
        $this->assertSame([22, 3], $this->counters($c['sitting']));
    }

    public function test_a_counter_never_passes_999(): void
    {
        $c = $this->running();
        DB::table('talent_candidate_assessments')->where('id', $c['sitting'])->update(['focus_losses' => 998, 'pastes' => 990]);

        $this->assertSame(200, $this->sendSignal($c['token'], ['type' => 'left_page', 'count' => 5])[0]);
        $this->assertSame(200, $this->sendSignal($c['token'], ['type' => 'pasted', 'count' => 20])[0]);
        $this->assertSame([999, 999], $this->counters($c['sitting']), '998 + 5 and 990 + 20 stop at 999');

        $this->assertSame([200, ['status' => 1]], $this->sendSignal($c['token'], ['type' => 'left_page', 'count' => 20]), 'a full counter is not an error');
        $this->assertSame([999, 999], $this->counters($c['sitting']));

        // exactly at the edge
        DB::table('talent_candidate_assessments')->where('id', $c['sitting'])->update(['focus_losses' => 979]);
        $this->sendSignal($c['token'], ['type' => 'left_page', 'count' => 20]);
        $this->assertSame(999, $this->counters($c['sitting'])[0], '979 + 20 is exactly 999');
    }

    public function test_one_signal_is_one_atomic_update_that_reads_nothing_and_uses_nothing_sqlite_or_mariadb_lacks(): void
    {
        $c = $this->running();
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->sendSignal($c['token'], ['type' => 'pasted', 'count' => 2]);

        $updates = array_values(array_filter($statements, fn (string $sql): bool => str_starts_with(strtolower($sql), 'update')));
        $this->assertCount(1, $updates, 'ONE statement moves the counter');
        $this->assertStringContainsString('CASE WHEN pastes + 2 > 999 THEN 999 ELSE pastes + 2 END', $updates[0], 'a CASE (which both sqlite and MariaDB 10.1 run), added in the database, never read-then-write in PHP');
        $this->assertStringNotContainsString('least(', strtolower($updates[0]), 'LEAST does not exist in sqlite');
        [, $afterSet] = explode(' set ', $updates[0], 2);
        [$setClause] = explode(' where ', $afterSet, 2);
        $this->assertStringNotContainsString('?', $setClause, 'nothing the browser sent is in the statement: the type chose a column from a fixed list and the count is a clamped whole number');
        $this->assertSame([0, 2], $this->counters($c['sitting']));
    }

    public function test_a_signal_writes_the_counter_and_nothing_else(): void
    {
        $c = $this->running();
        $before = (array) $this->sittingById($c['sitting']);

        $this->clockAt('2026-12-23 10:05:00');
        $this->sendSignal($c['token'], ['type' => 'left_page']);
        $after = (array) $this->sittingById($c['sitting']);

        $changed = array_keys(array_filter($after, fn ($value, $column) => $value != $before[$column], ARRAY_FILTER_USE_BOTH));

        $this->assertSame(['focus_losses'], $changed, 'not the status, not the deadline, not even updated_at');
        $this->assertSame($this->storedAnswers($c['sitting']), 0);
    }

    // ── when a hint is not counted ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_hint_before_start_is_answered_200_and_not_counted(): void
    {
        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);

        $this->assertSame([200, ['status' => 1]], $this->sendSignal($c['token'], ['type' => 'left_page', 'count' => 5]));
        $this->assertSame([0, 0], $this->counters($c['sitting']), 'the test has not started');
        $this->assertSame('invited', $this->sittingById($c['sitting'])->status, 'a hint never starts anything');
        $this->assertNull($this->sittingById($c['sitting'])->attempt_id);
    }

    public function test_a_hint_is_counted_after_the_time_is_over_while_the_test_is_still_open(): void
    {
        $c = $this->running();

        $this->clockAt('2026-12-23 10:31:00');
        $this->assertSame(200, $this->sendSignal($c['token'], ['type' => 'pasted'])[0]);
        $this->assertSame([0, 1], $this->counters($c['sitting']), 'the test is still open: the candidate can still press Submit');
    }

    public function test_the_service_counts_nothing_for_a_sitting_that_is_handed_in_replaced_removed_or_not_started(): void
    {
        $test = $this->timedTest();
        $paper = $test['paper']['test'];
        $open = $this->handMadeSitting($test['blueprint'], $paper);

        foreach ([
            'handed in' => ['status' => 'submitted', 'submitted_at' => '2026-12-23 10:10:00'],
            'graded' => ['status' => 'graded', 'submitted_at' => '2026-12-23 10:10:00'],
            'only invited' => ['status' => 'invited'],
            'replaced by a retake' => ['superseded_at' => '2026-12-23 10:10:00'],
            'removed' => ['deleted_at' => '2026-12-23 10:10:00'],
            'handed in, status not yet moved' => ['submitted_at' => '2026-12-23 10:10:00'],
        ] as $why => $state) {
            $sitting = $this->handMadeSitting($test['blueprint'], $paper, $state);

            $this->assertFalse(AssessmentIntegrity::record($this->sittingById($sitting), AssessmentIntegrity::LEFT_PAGE, 3), $why);
            $this->assertSame([0, 0], $this->counters($sitting), $why . ': nothing was counted');
        }

        $this->assertTrue(AssessmentIntegrity::record($this->sittingById($open), AssessmentIntegrity::LEFT_PAGE, 3), 'the control: a running test is counted');
        $this->assertSame([3, 0], $this->counters($open));
        $this->assertFalse(AssessmentIntegrity::record($this->sittingById($open), 'copied'), 'a type nobody knows');
    }

    public function test_after_submit_the_link_is_dead_and_a_late_hint_is_the_same_410_and_counts_nothing(): void
    {
        $c = $this->running();
        $this->sendSignal($c['token'], ['type' => 'left_page']);
        $this->assertSame(200, $this->pressSubmit($c['token'])[0]);

        [$code, $body] = $this->sendSignal($c['token'], ['type' => 'left_page', 'count' => 9]);

        $this->assertSame(410, $code);
        $this->assertSame('used', $body['reason']);
        $this->assertSame([1, 0], $this->counters($c['sitting']));
    }

    public function test_one_sittings_hints_never_reach_another_sitting_or_another_organisation(): void
    {
        $test = $this->timedTest();
        $a = $this->running($test);
        $b = $this->running($test);

        $other = $this->timedTest([], 1, self::R_OTHER, self::HS_T2);
        $otherHr = $this->hsPerson('Olga', 22, self::HS_T2);
        $o = $this->invited($other['blueprint'], $otherHr, self::HS_T2);
        $this->pressStart($o['token']);

        $this->sendSignal($a['token'], ['type' => 'left_page', 'count' => 4]);

        $this->assertSame([4, 0], $this->counters($a['sitting']));
        $this->assertSame([0, 0], $this->counters($b['sitting']));
        $this->assertSame([0, 0], $this->counters($o['sitting']));
    }

    // ── what is refused ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_type_or_a_count_out_of_range_is_422_and_counts_nothing(): void
    {
        $c = $this->running();

        foreach ([
            'another type' => ['type' => 'copied'],
            'no type' => [],
            'a type that is not text' => ['type' => ['left_page']],
            'a count of zero' => ['type' => 'left_page', 'count' => 0],
            'a count over twenty' => ['type' => 'left_page', 'count' => 21],
            'a negative count' => ['type' => 'pasted', 'count' => -1],
            'a count that is not a number' => ['type' => 'pasted', 'count' => 'many'],
            'a fraction' => ['type' => 'pasted', 'count' => 1.5],
        ] as $why => $body) {
            [$code, $answer] = $this->sendSignal($c['token'], $body);

            $this->assertSame(422, $code, $why);
            $this->assertSame(0, $answer['status'], $why);
            $this->assertNotSame('', trim((string) ($answer['message'] ?? '')), $why . ': says why');
        }

        $this->assertSame([0, 0], $this->counters($c['sitting']));
    }

    // ── what HR is told ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_hr_reads_the_two_counts_and_the_two_flags_and_nothing_is_decided_by_them(): void
    {
        $test = $this->timedTest();
        $q = $test['paper']['questions'];
        $c = $this->running($test);
        $this->sendSignal($c['token'], ['type' => 'left_page', 'count' => 12]);
        $this->sendSignal($c['token'], ['type' => 'pasted', 'count' => 2]);
        foreach ($q as $question) {
            $this->saveAnswer($c['token'], $question);
        }
        $this->pressSubmit($c['token']);

        $row = $this->sittingById($c['sitting']);
        $this->assertSame('graded', $row->status);
        $this->assertEquals(100, $row->percent);
        $this->assertSame(1, (int) $row->qualified, 'a hint is not a verdict: a perfect paper with 12 departures and 2 pastes still passes');

        $round = app(\App\Services\Talent\CandidatePack::class)->for($c['application'], self::HS_T, \App\Services\Talent\CandidatePack::HR)['assessment']['rounds'][0];
        $this->assertSame(['left_page' => 12, 'pasted' => 2], $round['integrity']);
        $this->assertContains('left_page', $round['flags']);
        $this->assertContains('pasted', $round['flags']);
        $this->assertSame('strong', $round['band'], 'and the band is what the marks say');
    }
}
