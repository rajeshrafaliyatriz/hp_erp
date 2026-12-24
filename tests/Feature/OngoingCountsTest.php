<?php

namespace Tests\Feature;

use App\Domain\AI\Conversation\OrganisationContext;
use App\Domain\AI\Reports\ModuleDataSourceCatalog;
use App\Domain\AI\Support\SchemaCache;
use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Ai\AiRequestScope;
use App\Services\Dashboard\HrDashboardService;
use App\Services\Dashboard\MeDashboardService;
use App\Services\Dashboard\WorkforceMetricsService;
use App\Services\Readiness\ReadinessGateRecomputer;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskSla;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every figure that counts "work" leaves an ONGOING responsibility out (Docs/task-integration/CONTRACT.md C9, C10.2; audit AU1 B01, B03, B07, B09, B10, B13, A17-A19, section 4).
 *
 * An organization's owner holds a responsibility that can never be finished: it has no due date and the person cannot complete it. If it sat in a total, a completion rate, a capacity
 * limit or an "overdue" list it would dilute the first, fill the second for ever and (when an old row still carries the assignment day) sit in the third. Each test below puts an ongoing
 * task and ordinary tasks of the SAME organisation side by side: the ordinary figure must not move, and the ongoing one must be absent (or in its own `ongoing` count).
 * An ongoing task that still carries a date (rows written before the owner's decision) is included on purpose: it must not be overdue either.
 *
 * With linked tasks off every figure is exactly what it was: the last test asserts it for each reader.
 */
class OngoingCountsTest extends TestCase
{
    use OngoingCountersWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCountersWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownCountersWorld();
        parent::tearDown();
    }

    private function me(): MeDashboardService
    {
        return app(MeDashboardService::class);
    }

    /** One task of Ann's that was dated before the owner's decision: an ongoing responsibility that still carries the assignment day. */
    private function legacyDatedOngoing(array $over = []): int
    {
        return $this->ongoingTask($over + ['task_date' => '2020-01-01', 'task_title' => 'Look after customer: Old Co']);
    }

    // ── the Employee's own dashboard ─────────────────────────────────────────────

    public function test_the_me_dashboard_leaves_a_responsibility_out_of_every_figure_and_counts_it_apart(): void
    {
        $this->task(['task_date' => '2026-12-20']);
        $this->task(['task_date' => '2026-11-01']);
        $this->task(['task_date' => '2026-12-01', 'status' => 'COMPLETED']);
        $this->task(['task_date' => '2026-12-30', 'status' => 'IN-PROGRESS', 'task_type' => 'High']);
        $this->ongoingTask(['task_allocated_to' => $this->ann]);
        $this->legacyDatedOngoing(['task_allocated_to' => $this->ann]);
        $this->ongoingTask(['task_allocated_to' => $this->bob]);

        $s = $this->me()->taskSummary($this->T, '2025', $this->ann);

        $this->assertSame(4, $s['total']);
        $this->assertSame(1, $s['completed']);
        $this->assertSame(25.0, $s['completion_rate'], 'a responsibility can never be finished, so it must not hold the rate down');
        $this->assertSame(2, $s['pending']);
        $this->assertSame(1, $s['in_progress']);
        $this->assertSame(1, $s['overdue'], 'only the ordinary task; the responsibility that still has an old date is not late');
        $this->assertSame(2, $s['ongoing'], 'counted in its own number, only the caller\'s own');
        $this->assertSame(4, array_sum(array_column($s['status_breakdown'], 'value')), 'the status donut');
        $this->assertSame(4, array_sum(array_column($s['priority_breakdown'], 'value')), 'the priority bars');
    }

    public function test_the_me_dashboard_due_soon_window_is_the_seven_days_of_the_dashboard(): void
    {
        // Today is 8 Dec: the Dashboard's "Due this week" is 8..14 Dec. The Employee's "Due in 7 days" was 8..15 (eight days).
        $this->task(['task_date' => '2026-12-08']);
        $this->task(['task_date' => '2026-12-14']);
        $this->task(['task_date' => '2026-12-15']);
        $this->task(['task_date' => '2026-12-10', 'status' => 'COMPLETED']);

        $s = $this->me()->taskSummary($this->T, '2025', $this->ann);

        $this->assertSame(2, $s['due_next_7_days']);
    }

    // ── the HR / admin dashboard ─────────────────────────────────────────────────

    public function test_the_hr_task_card_counts_work_and_not_responsibilities(): void
    {
        $this->task(['task_date' => '2099-01-01']);
        $this->task(['status' => 'COMPLETED']);
        $this->task(['task_date' => '2020-01-01']);
        $this->ongoingTask();
        $this->legacyDatedOngoing();
        $this->task(['sub_institute_id' => $this->OTHER_T]);

        $card = collect(app(HrDashboardService::class)->moduleSummary($this->T, '2025'))->firstWhere('key', 'tasks');
        $figures = collect($card['figures'])->pluck('value', 'label');

        $this->assertSame(3, $figures['Total Tasks']);
        $this->assertSame(1, $figures['Completed']);
        $this->assertSame(1, $figures['Overdue']);
    }

    public function test_the_hr_overdue_and_blocked_tiles_never_count_a_responsibility(): void
    {
        $this->task(['task_date' => '2020-01-01']);
        $this->task(['status' => 'ON HOLD', 'task_date' => '2099-01-01']);
        $this->legacyDatedOngoing();
        $this->ongoingTask(['status' => 'ON HOLD']);

        $workforce = app(WorkforceMetricsService::class);

        $this->assertSame(1, $workforce->overdueTasks($this->T, '2025')['value']);
        $this->assertSame(1, $workforce->blockedTasks($this->T, '2025'));
        $this->assertSame(1, $workforce->overdueTasks($this->T, '2025', $this->ann)['value'], 'for one person too');
    }

    // ── the task reports and the capacity check ─────────────────────────────────

    public function test_the_productivity_report_does_not_count_a_responsibility_in_total_open_or_rate(): void
    {
        $this->task();
        $this->task(['status' => 'COMPLETED']);
        $this->task(['task_date' => '2020-01-01']);
        $this->ongoingTask(['task_allocated_to' => $this->ann]);
        $this->legacyDatedOngoing(['task_allocated_to' => $this->ann]);
        $this->ongoingTask(['task_allocated_to' => $this->bob]);

        $rows = collect($this->api('GET', 'reports/productivity', $this->admin)->assertOk()->json('data.rows'))->keyBy('user_id');

        $ann = $rows[(string) $this->ann];
        $this->assertSame(3, $ann['total']);
        $this->assertSame(1, $ann['completed']);
        $this->assertSame(2, $ann['open']);
        $this->assertSame(1, $ann['overdue']);
        $this->assertSame(33.3, $ann['completion_rate']);
        $this->assertArrayNotHasKey((string) $this->bob, $rows->all(), 'a person who only holds a responsibility has no work to report');
    }

    public function test_the_delay_report_does_not_list_or_group_a_responsibility(): void
    {
        $this->task(['task_date' => '2020-01-01', 'task_title' => 'Late work']);
        $this->task(['status' => 'ON HOLD', 'delay_category' => 'Vendor']);
        $this->legacyDatedOngoing();
        $this->ongoingTask(['status' => 'ON HOLD', 'delay_category' => 'Vendor']);

        $data = $this->api('GET', 'reports/delays', $this->admin)->assertOk()->json('data');

        $this->assertSame([['category' => 'Vendor', 'total' => 1]], $data['by_category']);
        $this->assertSame(['Late work'], array_column($data['overdue'], 'title'));
    }

    public function test_the_capacity_check_does_not_count_a_responsibility_against_the_limit_of_ten(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->task();
        }
        $this->ongoingTask(['task_allocated_to' => $this->ann]);
        $olive = $this->person('Olive', 'Outsider', 9661, $this->OTHER_T);

        $rows = collect($this->api('POST', 'assignment-capacity', $this->admin, ['assignee_ids' => [$this->ann, $olive]])->assertOk()->json('data.assignees'))->keyBy('assignee_id');

        $this->assertSame(9, $rows[(string) $this->ann]['open_tasks']);
        $this->assertFalse($rows[(string) $this->ann]['over_capacity'], 'nine real tasks and a responsibility is not "ten open tasks"');
        $this->assertSame('', $rows[(string) $olive]['name'], 'another organisation\'s person is not looked up by id');
        $this->assertSame('Ann Assignee', $rows[(string) $this->ann]['name']);
    }

    // ── readiness gate, AI briefing and AI data sources ──────────────────────────

    public function test_the_readiness_task_hygiene_gate_measures_work_only(): void
    {
        $this->task();
        $this->task();
        $this->task();
        $this->task(['task_date' => '2020-01-01']);
        $this->task(['task_date' => '2020-01-01', 'deleted_at' => now()]);
        $this->ongoingTask();
        $this->legacyDatedOngoing();

        $service = (new \ReflectionClass(ReadinessGateRecomputer::class))->newInstanceWithoutConstructor();
        $measure = new \ReflectionMethod($service, 'measure');
        $measure->setAccessible(true);

        [$value, $numerator, $denominator] = $measure->invoke($service, 'task_hygiene', $this->T);

        $this->assertSame(4, $denominator, 'the responsibilities and the archived task are not in the population');
        $this->assertSame(3, $numerator);
        $this->assertSame(75.0, $value);
    }

    public function test_the_ai_briefing_counts_open_work_only(): void
    {
        $this->app->instance(SchemaCache::class, new class extends SchemaCache {
            public function hasTable(string $table): bool
            {
                return Schema::hasTable($table);
            }

            public function hasColumn(string $table, string $column): bool
            {
                return Schema::hasColumn($table, $column);
            }
        });
        $this->task();
        $this->task(['task_date' => '2020-01-01']);
        $this->task(['status' => 'COMPLETED']);
        $this->task(['deleted_at' => now()]);
        $this->task(['sub_institute_id' => $this->OTHER_T]);
        $this->ongoingTask();

        $briefing = (string) app(OrganisationContext::class)->briefing($this->T);

        $this->assertStringContainsString('- Open tasks: 2', $briefing);
    }

    private function scope(): AiRequestScope
    {
        return new AiRequestScope($this->admin, 'admin', $this->T, [$this->T], 9662, null, true, false);
    }

    /** @return list<array<string,mixed>> */
    private function source(string $name, array $arguments = []): array
    {
        return app(ModuleDataSourceCatalog::class)->run($name, $this->scope(), $arguments)['rows'];
    }

    public function test_the_task_sources_of_the_ai_leave_a_responsibility_out_of_workload_status_and_priority(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('CURDATE', fn () => '2026-12-08', 0);
        $this->task(['task_date' => '2020-01-01']);
        $this->task(['status' => 'COMPLETED', 'task_type' => 'High']);
        $this->ongoingTask();
        $this->legacyDatedOngoing();

        $workload = $this->source('tasks.workload');
        $this->assertSame(2, $workload[0]['total_tasks']);
        $this->assertSame(1, (int) $workload[0]['overdue']);

        $byStatus = collect($this->source('tasks.status_summary'))->pluck('tasks', 'status');
        $this->assertSame(['COMPLETED' => 1, 'PENDING' => 1], $byStatus->sortKeys()->all(), 'no PENDING for the responsibilities');

        $byPriority = collect($this->source('tasks.priority_summary'));
        $this->assertSame(2, (int) $byPriority->sum('tasks'));

        $schedule = $this->source('tasks.schedule', ['from' => '2019-01-01', 'to' => '2027-01-01']);
        $this->assertSame(2, (int) collect($schedule)->sum('tasks'), 'a responsibility that still has an old date is not scheduled work');

        $dashboardStatus = collect($this->source('dashboard.task_status'))->pluck('tasks', 'status');
        $this->assertSame(['COMPLETED' => 1, 'PENDING' => 1], $dashboardStatus->sortKeys()->all());

        $overdue = $this->source('dashboard.overdue_tasks');
        $this->assertCount(1, $overdue);
        $this->assertSame('Task', $overdue[0]['task_title']);
    }

    public function test_the_ai_priority_summary_says_the_word_the_organisation_gives_a_level_and_groups_by_it(): void
    {
        // Master Setup, Task priority words (the owner's D34): Urgent is "P1" from 1 Dec 2026; the answer says "P1", the stored word stays "Urgent"
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        try {
            DB::connection()->getPdo()->sqliteCreateFunction('CURDATE', fn () => '2026-12-08', 0);
            $this->task(['task_type' => 'Urgent']);
            $this->task(['task_type' => 'Urgent']);
            $this->task(['task_type' => 'High']);

            // nothing saved: today's words, byte for byte
            app(TaskSla::class)->forget();
            $plain = collect($this->source('tasks.priority_summary'))->pluck('tasks', 'priority')->map(fn ($n) => (int) $n)->sortKeys()->all();
            $this->assertSame(['High' => 1, 'Urgent' => 2], $plain);

            (new PolicyStore())->append($this->T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, (new TaskPrioritySlaArea())->normalise($this->T, ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['label' => 'P1']]]), '2026-12-01', '2026-12-01', null, $this->admin);
            app(TaskSla::class)->forget();

            $named = collect($this->source('tasks.priority_summary'))->pluck('tasks', 'priority')->map(fn ($n) => (int) $n)->sortKeys()->all();
            $this->assertSame(['High' => 1, 'P1' => 2], $named, 'grouped by the word, and the stored key is never what the answer says');
            $this->assertSame(['Urgent'], DB::table('task')->where('task_type', 'Urgent')->distinct()->pluck('task_type')->all(), 'nothing stored was changed');
        } finally {
            Schema::dropIfExists(PolicyStore::TABLE);
            app(TaskSla::class)->forget();
        }
    }

    public function test_the_ai_task_sources_ask_the_application_for_today_not_the_database(): void
    {
        // The database runs on India time and the application on UTC: between midnight and 05:30 IST its CURDATE() is a day ahead of every other screen.
        DB::connection()->getPdo()->sqliteCreateFunction('CURDATE', fn () => '2026-12-09', 0);
        $this->task(['task_date' => '2026-12-08']);

        $byStatus = collect($this->source('tasks.status_summary'))->firstWhere('status', 'PENDING');

        $this->assertSame(0, (int) $byStatus['overdue'], 'due today is not overdue');
    }

    public function test_the_my_tasks_source_says_where_each_task_came_from(): void
    {
        $plain = $this->task(['task_title' => 'By hand']);
        $lead = $this->leadTask();
        $ongoing = $this->ongoingTask();

        $rows = collect($this->source('tasks.my_tasks'))->keyBy('task_id');

        $this->assertSame('action', $rows[$plain]['kind']);
        $this->assertNull($rows[$plain]['source']);
        $this->assertSame('action', $rows[$lead]['kind']);
        $this->assertSame('Lead', $rows[$lead]['source']);
        $this->assertSame('ongoing', $rows[$ongoing]['kind']);
        $this->assertSame('Organization', $rows[$ongoing]['source']);
    }

    // ── with linked tasks off nothing moves ──────────────────────────────────────

    public function test_with_linked_tasks_off_every_reader_answers_as_it_always_did(): void
    {
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $this->task();
        $this->task(['status' => 'COMPLETED']);
        $this->ongoingTask();   // the link row is there, but the switch is off: it is an ordinary task again

        $this->assertSame(3, $this->me()->taskSummary($this->T, '2025', $this->ann)['total']);
        $this->assertArrayHasKey('ongoing', $this->me()->taskSummary($this->T, '2025', $this->ann));
        $this->assertSame(0, $this->me()->taskSummary($this->T, '2025', $this->ann)['ongoing']);

        $figures = collect(collect(app(HrDashboardService::class)->moduleSummary($this->T, '2025'))->firstWhere('key', 'tasks')['figures'])->pluck('value', 'label');
        $this->assertSame(3, $figures['Total Tasks']);

        $rows = collect($this->api('GET', 'reports/productivity', $this->admin)->assertOk()->json('data.rows'))->keyBy('user_id');
        $this->assertSame(3, $rows[(string) $this->ann]['total']);
        $this->assertSame(2, $rows[(string) $this->ann]['open']);
    }
}
