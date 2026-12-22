<?php

namespace Tests\Unit\Intelligence\Central;

use App\Domain\Intelligence\Detectors\Hr\TaskWorkflowDetector;
use App\Domain\Intelligence\Support\Thresholds;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\Schema;
use Tests\Intelligence\Fixtures\CentralTables;
use Tests\Intelligence\Fixtures\HrTables;
use Tests\Intelligence\IntelligenceTestCase;

/**
 * The task workflow insight leaves an ONGOING responsibility out of "open" (Docs/task-integration/CONTRACT.md C10.2; audit AU1 B08).
 *
 * Fixed today = 2026-11-21. A responsibility (the organization owner's) is open for ever and has no due date: counted as an open task it dilutes the overdue share, and as an
 * undated one it fills the "not measured" evidence. One that still carries an old date (written before the owner's decision) must not be overdue either.
 */
class TaskWorkflowDetectorOngoingTest extends IntelligenceTestCase
{
    use HrTables, CentralTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPeopleTables();
        $this->createCentralTables();
        config(['task_links.enabled' => true, 'task_link_sources.organization.nature' => 'ongoing']);
        (include base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();
        LinkedTaskService::forgetTableCache();
        $this->people(6);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('task_links');
        LinkedTaskService::forgetTableCache();
        parent::tearDown();
    }

    private function ongoing(int $assignee, ?string $due): int
    {
        $id = $this->task($assignee, $due, 'PENDING');
        $this->db()->table('task_links')->insert(['sub_institute_id' => 1, 'task_id' => $id, 'source_type' => 'organization', 'source_id' => 900 + $id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function detect(): array
    {
        $result = (new TaskWorkflowDetector($this->db(), Thresholds::with(['tasks_min_assigned' => 3])))->detect($this->callerAs('hr_manager'), $this->clock());

        return [$result, $this->byCategory($result->insights)];
    }

    public function test_a_responsibility_is_neither_open_nor_overdue_nor_undated_work(): void
    {
        $this->task(100, '2026-11-01');
        $this->task(101, '2026-11-02');
        $this->task(102, '2026-11-03');
        $this->task(103, '2026-12-20');
        $this->task(104, '2026-12-21');
        $this->ongoing(105, '2026-10-01');   // still carries an old date
        $this->ongoing(105, null);
        $this->ongoing(104, null);

        [$result, $by] = $this->detect();

        $this->assertSame(5, $result->coverage->observed, 'the population is work: the three responsibilities are not in it');
        $this->assertSame(3, $this->metric($by['task_overdue'], 'Open tasks past their due date'));
        $this->assertSame(5, $this->metric($by['task_overdue'], 'Open tasks in total'), 'the overdue share is 3 of 5, not 4 of 8');
        $this->assertSame('high', $by['task_overdue']['severity']);
        $labels = array_column($by['task_overdue']['evidence'], 'label');
        $this->assertNotContains('Open tasks with no due date (not measured)', $labels, 'a responsibility has no due date by design; it is not "not measured"');
    }

    public function test_with_linked_tasks_off_the_responsibility_is_an_ordinary_task_again(): void
    {
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $this->task(100, '2026-11-01');
        $this->task(101, '2026-11-02');
        $this->task(102, '2026-12-20');
        $this->ongoing(105, '2026-10-01');

        [$result, $by] = $this->detect();

        $this->assertSame(4, $result->coverage->observed);
        $this->assertSame(3, $this->metric($by['task_overdue'], 'Open tasks past their due date'));
    }
}
