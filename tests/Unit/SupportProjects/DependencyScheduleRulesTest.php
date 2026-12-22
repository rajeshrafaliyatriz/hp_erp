<?php

namespace Tests\Unit\SupportProjects;

use App\Services\TaskManagement\DependencyScheduleRules;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * WP-A5 / CONTRACT D6, DT-14, DT-15: the state of a dependency edge, from the dates the two tasks have now.
 *
 * Pure: no database. The rows are the rules of DependencyScheduleRules written out, with the real shapes of SP-17 called by name: 19 of the 22 real FS edges join two tasks with the SAME due
 * date and NO start dates (they must be `incomplete`, never `violated`), 1 has the successor due BEFORE the predecessor (a plain contradiction: `violated`), 2 have it after, and the one
 * SS edge (lag 6) has no start date on either end.
 */
class DependencyScheduleRulesTest extends TestCase
{
    /** @return array<string,array{0:string,1:int,2:?string,3:?string,4:?string,5:?string,6:string}> type, lag, pred start, pred due, succ start, succ due, expected state */
    public static function edges(): array
    {
        $ok = DependencyScheduleRules::OK;
        $bad = DependencyScheduleRules::VIOLATED;
        $inc = DependencyScheduleRules::INCOMPLETE;

        return [
            // ── FS, both dates known: the arithmetic (DT-14) ───────────────────────────────────────────────────────────────────────────────────
            'FS: the successor starts the day after the predecessor is due' => ['FS', 0, null, '2026-12-18', '2026-12-19', '2026-12-22', $ok],
            'FS: the predecessor is moved later than the successor start (DT-14)' => ['FS', 0, null, '2026-12-20', '2026-12-19', '2026-12-22', $bad],
            'FS: the successor starts on the day the predecessor is due' => ['FS', 0, null, '2026-12-18', '2026-12-18', '2026-12-22', $bad],
            'FS: a successor that starts long after is a delay, not a contradiction' => ['FS', 0, null, '2026-12-18', '2027-02-01', null, $ok],
            'FS: lag of 2 is met exactly' => ['FS', 2, null, '2026-12-18', '2026-12-21', null, $ok],
            'FS: lag of 2 is one day short' => ['FS', 2, null, '2026-12-18', '2026-12-20', null, $bad],
            'FS: a lead of 1 day lets it start on the predecessor\'s due date' => ['FS', -1, null, '2026-12-18', '2026-12-18', null, $ok],

            // ── FS between due-only tasks (DT-15, SP-17): the real shapes ──────────────────────────────────────────────────────────────────────
            'FS, 19 of 22 real edges: the SAME due date, no start dates: incomplete, never violated' => ['FS', 0, null, '2026-12-18', null, '2026-12-18', $inc],
            'FS, 2 of 22: the successor is due AFTER the predecessor, no start dates: incomplete' => ['FS', 0, null, '2026-12-18', null, '2026-12-24', $inc],
            'FS, 1 of 22: the successor is due BEFORE the predecessor: a plain contradiction' => ['FS', 0, null, '2026-12-18', null, '2026-12-17', $bad],
            'FS due-only: due one day after is incomplete' => ['FS', 0, null, '2026-12-18', null, '2026-12-19', $inc],
            'FS due-only with a lag of 3: due 2 days after is already a contradiction (needs 3)' => ['FS', 3, null, '2026-12-18', null, '2026-12-20', $bad],
            'FS due-only with a lag of 3: due 3 days after is incomplete' => ['FS', 3, null, '2026-12-18', null, '2026-12-21', $inc],
            'FS due-only with a lead of 3: due 3 days BEFORE is incomplete' => ['FS', -3, null, '2026-12-18', null, '2026-12-15', $inc],
            'FS due-only with a lead of 3: due 4 days before is a contradiction' => ['FS', -3, null, '2026-12-18', null, '2026-12-14', $bad],
            'FS where the predecessor has no due date at all: incomplete whatever the successor has' => ['FS', 0, '2026-12-01', null, '2026-12-19', '2026-12-30', $inc],
            'FS where neither task has any date' => ['FS', 0, null, null, null, null, $inc],
            'FS where the successor has no dates at all' => ['FS', 0, null, '2026-12-18', null, null, $inc],

            // ── SS ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
            'SS, the one real edge: lag 6, no start date on either end: incomplete' => ['SS', 6, null, '2026-12-12', null, '2026-12-20', $inc],
            'SS: lag 6 is met' => ['SS', 6, '2026-12-10', '2026-12-12', '2026-12-16', null, $ok],
            'SS: lag 6, one day early' => ['SS', 6, '2026-12-10', '2026-12-12', '2026-12-15', null, $bad],
            'SS: the successor has no start but is due before it could start: a contradiction' => ['SS', 6, '2026-12-10', '2026-12-12', null, '2026-12-15', $bad],
            'SS: the successor has no start and is due on the earliest start day: incomplete' => ['SS', 6, '2026-12-10', '2026-12-12', null, '2026-12-16', $inc],
            'SS: the predecessor has no start: incomplete whatever the successor has' => ['SS', 0, null, '2026-12-12', '2026-12-01', '2026-12-02', $inc],

            // ── FF: both dates are due dates, so a due-only edge is complete ───────────────────────────────────────────────────────────────────
            'FF: due-only on the same day is ok (nothing is missing)' => ['FF', 0, null, '2026-12-18', null, '2026-12-18', $ok],
            'FF: the successor is due a day before' => ['FF', 0, null, '2026-12-18', null, '2026-12-17', $bad],
            'FF: lag 3 is met' => ['FF', 3, null, '2026-12-18', null, '2026-12-21', $ok],
            'FF: the successor has no due date: incomplete (a start date cannot fill it)' => ['FF', 0, '2026-12-01', '2026-12-18', '2026-12-19', null, $inc],
            'FF: the predecessor has no due date: incomplete' => ['FF', 0, '2026-12-01', null, null, '2026-12-19', $inc],

            // ── SF ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
            'SF: lag 2, one day early' => ['SF', 2, '2026-12-10', '2026-12-18', null, '2026-12-11', $bad],
            'SF: lag 2, on the day' => ['SF', 2, '2026-12-10', '2026-12-18', null, '2026-12-12', $ok],
            'SF: the predecessor has no start, however early the successor is due: incomplete' => ['SF', 0, null, '2026-12-18', null, '2026-12-01', $inc],
            'SF: the successor has no due date: incomplete' => ['SF', 0, '2026-12-10', '2026-12-18', '2026-12-11', null, $inc],
        ];
    }

    #[DataProvider('edges')]
    public function test_the_state_of_an_edge(string $type, int $lag, ?string $ps, ?string $pd, ?string $ss, ?string $sd, string $expected): void
    {
        $this->assertSame($expected, DependencyScheduleRules::state($type, $lag, $ps, $pd, $ss, $sd));
    }

    public function test_a_blank_or_unknown_type_is_read_as_finish_to_start_like_the_screen_always_did(): void
    {
        $this->assertSame('FS', DependencyScheduleRules::schedule(null, 0, null, '2026-12-18', null, null)['type']);
        $this->assertSame('FS', DependencyScheduleRules::schedule('', 0, null, '2026-12-18', null, null)['type']);
        $this->assertSame('FS', DependencyScheduleRules::schedule('fs', 0, null, '2026-12-18', null, null)['type'], 'case is ignored');
        $this->assertSame(DependencyScheduleRules::VIOLATED, DependencyScheduleRules::state(null, 0, null, '2026-12-18', '2026-12-18', null));
    }

    public function test_state_and_schedule_agree_on_the_implied_date(): void
    {
        // The Gantt shows `implied_date` beside `state`; both come from schedule(), so the line the person is told about is the one that was judged.
        $schedule = DependencyScheduleRules::schedule('FS', 2, null, '2026-12-29', '2027-01-01', null);

        $this->assertSame('2027-01-01', $schedule['implied_date'], 'across a year boundary: 29 Dec + 2 + 1');
        $this->assertSame('planned_start_date', $schedule['target_field']);
        $this->assertTrue($schedule['violates'] === false && DependencyScheduleRules::state('FS', 2, null, '2026-12-29', '2027-01-01', null) === DependencyScheduleRules::OK);
    }
}
