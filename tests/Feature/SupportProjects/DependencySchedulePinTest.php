<?php

namespace Tests\Feature\SupportProjects;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * WP-A5, first step: pin what `GET /task-management/dependencies` answers TODAY for the `schedule` of every edge (type FS / SS / FF / SF, with lag), BEFORE the logic is moved out of
 * DependencyController into DependencyScheduleRules. It must pass before and after the move: the Dependencies screen reads this JSON, and "its existing JSON output stays identical" is
 * the condition on which the Gantt may share the code.
 *
 * Each row below is: the type and lag, the four dates (predecessor start / due, successor start / due), and the `schedule` object the route answers with. They are written from the
 * rules in DependencyController::schedule()'s own comment: FS = predecessor due + lag + 1 day -> successor START; SS = predecessor start + lag -> successor START; FF = predecessor due
 * + lag -> successor DUE; SF = predecessor start + lag -> successor DUE; only a date EARLIER than implied violates (starting later is a delay, not a contradiction).
 */
class DependencySchedulePinTest extends TestCase
{
    use SupportProjectsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private const NO_ANCHOR_DUE = 'The predecessor has no due date, so no date can be implied.';

    private const NO_ANCHOR_START = 'This relationship is measured from the predecessor\'s planned start date, which has not been set.';

    /**
     * @return array<string,array{0:string,1:int,2:?string,3:?string,4:?string,5:?string,6:array<string,mixed>}>
     */
    public static function edges(): array
    {
        $s = fn (string $type, int $lag, ?string $field, ?string $implied, ?string $current, bool $violates, ?string $reason = null) => [
            'type' => $type, 'lag_days' => $lag, 'target_field' => $field, 'implied_date' => $implied, 'current_date' => $current, 'violates' => $violates, 'reason' => $reason,
        ];

        return [
            // type, lag, pred start, pred due, succ start, succ due, schedule
            'FS the day after: fine' => ['FS', 0, null, '2026-12-18', '2026-12-19', null, $s('FS', 0, 'planned_start_date', '2026-12-19', '2026-12-19', false)],
            'FS the same day: violates (it must start AFTER the predecessor finishes)' => ['FS', 0, null, '2026-12-18', '2026-12-18', null, $s('FS', 0, 'planned_start_date', '2026-12-19', '2026-12-18', true)],
            'FS later than needed is a delay, not a contradiction' => ['FS', 0, null, '2026-12-18', '2026-12-30', null, $s('FS', 0, 'planned_start_date', '2026-12-19', '2026-12-30', false)],
            'FS with a lag of 2 days' => ['FS', 2, null, '2026-12-18', '2026-12-21', null, $s('FS', 2, 'planned_start_date', '2026-12-21', '2026-12-21', false)],
            'FS with a lag of 2 days, one day short' => ['FS', 2, null, '2026-12-18', '2026-12-20', null, $s('FS', 2, 'planned_start_date', '2026-12-21', '2026-12-20', true)],
            'FS with a negative lag (a lead of 1 day)' => ['FS', -1, null, '2026-12-18', '2026-12-18', null, $s('FS', -1, 'planned_start_date', '2026-12-18', '2026-12-18', false)],
            'FS across a month and a year boundary' => ['FS', 5, null, '2026-12-29', '2027-01-04', null, $s('FS', 5, 'planned_start_date', '2027-01-04', '2027-01-04', false)],
            'FS where the successor has no start yet' => ['FS', 0, null, '2026-12-18', null, '2026-12-22', $s('FS', 0, 'planned_start_date', '2026-12-19', null, false, 'The successor has no planned start date set yet.')],
            'FS where the predecessor has no due date' => ['FS', 0, null, null, '2026-12-19', null, $s('FS', 0, null, null, null, false, self::NO_ANCHOR_DUE)],
            'SS lag 6: fine' => ['SS', 6, '2026-12-10', '2026-12-12', '2026-12-16', null, $s('SS', 6, 'planned_start_date', '2026-12-16', '2026-12-16', false)],
            'SS lag 6: one day early violates' => ['SS', 6, '2026-12-10', '2026-12-12', '2026-12-15', null, $s('SS', 6, 'planned_start_date', '2026-12-16', '2026-12-15', true)],
            'SS with no predecessor start says why' => ['SS', 6, null, '2026-12-12', '2026-12-16', null, $s('SS', 6, null, null, null, false, self::NO_ANCHOR_START)],
            'SS where the successor has no start yet' => ['SS', 0, '2026-12-10', '2026-12-12', null, '2026-12-20', $s('SS', 0, 'planned_start_date', '2026-12-10', null, false, 'The successor has no planned start date set yet.')],
            'FF the same day: fine (no +1 day for finish-to-finish)' => ['FF', 0, '2026-12-10', '2026-12-18', null, '2026-12-18', $s('FF', 0, 'due_date', '2026-12-18', '2026-12-18', false)],
            'FF a day earlier violates' => ['FF', 0, '2026-12-10', '2026-12-18', null, '2026-12-17', $s('FF', 0, 'due_date', '2026-12-18', '2026-12-17', true)],
            'FF with a lag of 3' => ['FF', 3, null, '2026-12-18', null, '2026-12-21', $s('FF', 3, 'due_date', '2026-12-21', '2026-12-21', false)],
            'FF where the successor has no due date yet' => ['FF', 0, null, '2026-12-18', '2026-12-19', null, $s('FF', 0, 'due_date', '2026-12-18', null, false, 'The successor has no due date set yet.')],
            'SF lag 2: one day early violates' => ['SF', 2, '2026-12-10', '2026-12-18', null, '2026-12-11', $s('SF', 2, 'due_date', '2026-12-12', '2026-12-11', true)],
            'SF lag 2: on the day is fine' => ['SF', 2, '2026-12-10', '2026-12-18', null, '2026-12-12', $s('SF', 2, 'due_date', '2026-12-12', '2026-12-12', false)],
            'SF with no predecessor start says why' => ['SF', 0, null, '2026-12-18', null, '2026-12-18', $s('SF', 0, null, null, null, false, self::NO_ANCHOR_START)],
        ];
    }

    #[DataProvider('edges')]
    public function test_the_schedule_of_an_edge_is_what_it_has_always_been(string $type, int $lag, ?string $predStart, ?string $predDue, ?string $succStart, ?string $succDue, array $expected): void
    {
        $pred = $this->task(['planned_start_date' => $predStart, 'task_date' => $predDue, 'task_title' => 'Predecessor']);
        $succ = $this->task(['planned_start_date' => $succStart, 'task_date' => $succDue, 'task_title' => 'Successor']);
        $edge = $this->dependency($pred, $succ, $type, $lag);

        $response = $this->api('GET', 'task-management/dependencies', $this->admin);

        $response->assertOk();
        $row = collect($response->json('data.dependencies'))->firstWhere('id', (string) $edge);
        $this->assertNotNull($row, 'the edge is listed');
        $this->assertSame($expected, $row['schedule']);
        $this->assertSame($type, $row['type']);
        $this->assertSame($lag, $row['lag_days']);
        $this->assertSame(['id' => (string) $pred, 'title' => 'Predecessor', 'status' => 'PENDING', 'due_date' => $predDue, 'start_date' => $predStart], $row['predecessor']);
        $this->assertSame(['id' => (string) $succ, 'title' => 'Successor', 'status' => 'PENDING', 'due_date' => $succDue, 'start_date' => $succStart], $row['successor']);
    }

    public function test_the_rest_of_the_edge_is_unchanged_too(): void
    {
        $done = $this->task(['status' => 'COMPLETED']);
        $open = $this->task();
        $edge = $this->dependency($done, $open, 'FS', 0);

        $row = collect($this->api('GET', 'task-management/dependencies', $this->admin)->json('data.dependencies'))->firstWhere('id', (string) $edge);

        $this->assertFalse($row['blocking'], 'a completed predecessor does not block');
        $this->assertSame('Unassigned', $row['project']);
        $this->assertNull($row['project_id']);
    }
}
