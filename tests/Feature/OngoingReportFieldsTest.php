<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportModuleRegistry;
use App\Domain\Reports\ReportQueryExecutionService;
use App\Domain\Reports\SystemReportSeeds;
use App\Domain\Reports\TaskManagement\TaskManagementReportModules;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Tasks report: where a task came from, whether it is an ongoing responsibility, who may see it, and where an undated task sorts
 * (Docs/task-integration/CONTRACT.md C10.1, C10.4; audit AU1 B12, AU2 R26).
 *
 * Run through the REAL report engine over the in-memory database. The module registry caches its definitions for the life of the process, so each test resets that cache
 * (the definitions depend on whether linked tasks are on).
 */
class OngoingReportFieldsTest extends TestCase
{
    use OngoingCountersWorld;

    private const MODULE = 'task_management.tasks';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCountersWorld();
        $this->forgetRegistry();
    }

    protected function tearDown(): void
    {
        $this->forgetRegistry();
        $this->tearDownCountersWorld();
        parent::tearDown();
    }

    private function forgetRegistry(): void
    {
        $cache = new \ReflectionProperty(ReportModuleRegistry::class, 'cache');
        $cache->setAccessible(true);
        $cache->setValue(null, null);
    }

    private function col(string $field): array
    {
        return ['module' => self::MODULE, 'field' => $field, 'visible' => true];
    }

    /** @return list<array<string,mixed>> */
    private function report(array $definition): array
    {
        return app(ReportQueryExecutionService::class)->execute('tabular', self::MODULE, $definition, $this->T, true)['rows'];
    }

    private function cell(array $row, string $field)
    {
        return $row[self::MODULE . '.' . $field];
    }

    public function test_the_tasks_report_has_source_and_kind_fields_and_each_task_appears_once(): void
    {
        $plain = $this->task(['task_title' => 'By hand']);
        $lead = $this->leadTask(['task_title' => 'Lead task']);
        $ongoing = $this->ongoingTask(['task_title' => 'Ongoing task']);

        $rows = collect($this->report(['columns' => [$this->col('task_title'), $this->col('source_label'), $this->col('source_kind')]]))->keyBy(fn ($r) => $this->cell($r, 'task_title'));

        $this->assertCount(3, $rows, 'the join on task_links adds no row');
        $this->assertSame('action', $this->cell($rows['By hand'], 'source_kind'));
        $this->assertEmpty($this->cell($rows['By hand'], 'source_label'));
        $this->assertSame('Lead', $this->cell($rows['Lead task'], 'source_label'));
        $this->assertSame('action', $this->cell($rows['Lead task'], 'source_kind'));
        $this->assertSame('Organization', $this->cell($rows['Ongoing task'], 'source_label'));
        $this->assertSame('ongoing', $this->cell($rows['Ongoing task'], 'source_kind'));
    }

    public function test_with_linked_tasks_off_there_is_no_join_and_every_task_is_an_action(): void
    {
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $this->forgetRegistry();
        $this->leadTask();
        $this->ongoingTask();

        $module = app(ReportModuleRegistry::class)->get(self::MODULE);
        $this->assertSame([], array_values(array_filter($module->alwaysJoins, fn ($j) => $j['table'] === 'task_links')), 'no join on a table the live server does not have');

        foreach ($this->report(['columns' => [$this->col('source_label'), $this->col('source_kind')]]) as $row) {
            $this->assertEmpty($this->cell($row, 'source_label'));
            $this->assertSame('action', $this->cell($row, 'source_kind'));
        }
    }

    public function test_all_open_tasks_puts_a_task_with_no_date_last(): void
    {
        $this->ongoingTask(['task_title' => 'Ongoing']);
        $this->task(['task_title' => 'Later', 'task_date' => '2026-12-12']);
        $this->task(['task_title' => 'Sooner', 'task_date' => '2026-12-09']);
        $this->task(['task_title' => 'Done', 'task_date' => '2026-12-01', 'status' => 'COMPLETED']);

        $seeds = new \ReflectionMethod(SystemReportSeeds::class, 'taskManagementSeeds');
        $seeds->setAccessible(true);
        $seed = collect($seeds->invoke(null))->firstWhere('title', 'All Open Tasks');

        $rows = $this->report($seed['definition']);

        $this->assertSame(['Sooner', 'Later', 'Ongoing'], array_map(fn ($r) => $this->cell($r, 'task_title'), $rows), 'an ascending sort puts NULL first; the seed asks for undated last');
    }

    public function test_a_viewer_sees_a_linked_task_only_when_the_rule_of_the_other_readers_allows_it(): void
    {
        $plain = $this->task(['task_title' => 'By hand', 'task_allocated_to' => $this->bob]);
        $lead = $this->leadTask(['task_title' => 'Lead of Ann']);   // assigned to Ann, given by Dan

        $titles = function (int $viewer, bool $privileged): array {
            $query = DB::table('task as t')->orderBy('t.id');
            TaskManagementReportModules::scopeToViewer($query, self::MODULE, $viewer, $privileged);

            return $query->pluck('task_title')->all();
        };

        $this->assertSame(['By hand'], $titles($this->bob, false), 'a colleague sees the hand-made task and not the lead that carries a customer\'s details');
        $this->assertSame(['By hand', 'Lead of Ann'], $titles($this->ann, false), 'the assignee');
        $this->assertSame(['By hand', 'Lead of Ann'], $titles($this->dan, false), 'the person who gave it');
        $this->assertSame(['By hand', 'Lead of Ann'], $titles($this->bob, true), 'a privileged viewer');

        $other = DB::table('task as t');
        TaskManagementReportModules::scopeToViewer($other, 'task_management.events', $this->bob, false);
        $this->assertSame(2, $other->count(), 'another module is not touched');
    }
}
