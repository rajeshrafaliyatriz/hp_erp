<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Library\Snapshot;
use App\Services\Platform\ProcedureParser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * `process:migrate-legacy` (B6, CONTRACT.md section 7): the old Add process moves into the one process model without losing anything, on a world built from what was measured on
 * live on 15 Dec 2026 (`_evidence/db/pb_measure-live-20261215.json`).
 *
 * LIVE, FOR THE FIXTURES. Three old processes in one organisation (6 there, 1 here): 1 "New Joiner Onboarding" (hrms, draft), 2 "Q4 Reporting Dashboard Kickoff" (task, published,
 * four tasks, all PENDING and stamped SYEAR 2026 in an organisation whose school year is 2025), 3 "Department Lifecycle" (organization, draft). The texts are the real starter
 * procedures read by the REAL old parser. A native run (Department engine) holds one task (live: run 1, task 3686) that has no link. An old process that was deleted left tasks
 * behind (live: organisation 16, process 4, tasks 4560 to 4563).
 */
class LegacyMigrationTest extends TestCase
{
    use BuildsProcessApiWorld;

    private const TOUCHED = [
        'department_processes', 'department_process_steps', 'department_process_edges', 'department_process_versions', 'department_process_runs', 'department_process_run_steps',
        'department_process_run_events', 'task_links', 'task', 'g2g_process', 'g2g_process_task', 'task_management_idempotency_keys',
    ];

    private const TEXTS = [
        1 => "Objective: Onboard a new joiner before their first day\nTrigger: An offer is accepted\n\n1. Raise the IT equipment request (IT)\n2. Confirm the signed contract is filed (HR)\n3. [approval] Approve the seating allocation (Facilities Head)\n4. Send the welcome email with the first-day schedule (HR)\n\nCompletion: The joiner has a laptop, a desk and a signed contract",
        2 => "Objective: Get a new project from approval to its first tasks in flight\nTrigger: A project charter is proposed\n\n1. [approval] Approve the project charter and budget (Department Head)\n2. Assign a project owner (Department Head)\n3. Break the charter into the first set of tasks (Project Owner)\n4. Assign the first tasks to the team (Project Owner)\n\nCompletion: The project exists, has an owner, and its first tasks are assigned",
        3 => "Objective: Create a new department and get it ready to receive employees\nTrigger: Leadership approves a new department\n\n1. Create the department record (HR)\n2. Assign a department head (HR)\n3. [approval] Approve the department's budget code (Finance)\n4. Announce the new department (HR)\n\nCompletion: The department exists, has a head, and can receive transfers",
    ];

    /** @var list<string> */
    private array $files = [];

    /** @var list<int> the four tasks of old process 2 */
    private array $oldTasks = [];

    private int $nativeTask;

    private int $nativeRun;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
        (include base_path('database/migrations/2026_09_26_130000_create_g2g_process_tables.php'))->up();

        $this->oldProcess(1, 'New Joiner Onboarding', 'hrms', 'draft');
        $this->oldTasks = $this->oldProcess(2, 'Q4 Reporting Dashboard Kickoff', 'task', 'published', [$this->ann, $this->bob, $this->cat, $this->dan]);
        $this->oldProcess(3, 'Department Lifecycle', 'organization', 'draft');

        // a native run (the Department engine's) that holds a task nobody ever linked: live run 1, task 3686
        $native = $this->makeProcess(['name' => 'Candidate Hiring', 'scope_type' => 'department', 'department_id' => $this->makeDepartment('Hiring'), 'start_policy' => 'everyone'], $this->ann);
        $this->makePublished($native);
        $made = $this->makeRun($native, DB::table('department_process_steps')->where('process_id', $native)->where('step_type', 'task')->value('node_key'), $this->ann);
        $this->nativeRun = $made['run'];
        $this->nativeTask = $this->task(['task_title' => 'Do the work', 'SYEAR' => '2026', 'task_date' => '2026-10-05']);
        DB::table('department_process_run_steps')->where('id', array_values($made['steps'])[1])->update(['task_id' => $this->nativeTask]);

        // an old process that was deleted left two tasks behind (live: organisation 16, process 4)
        foreach ([1, 2] as $n) {
            $task = $this->task(['task_title' => "Orphan {$n}", 'task_allocated_to' => null, 'SYEAR' => '2026']);
            DB::table('task_management_idempotency_keys')->insert(['sub_institute_id' => $this->T, 'idempotency_key' => "process-4-step-{$n}", 'task_id' => $task, 'created_at' => now()]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    /**
     * One old process, read by the real old parser, as the old store/publish wrote it. With `$assignees` it is published and raises one task per step it read a role for.
     *
     * @param  list<int>  $assignees
     * @return list<int> the ids of the tasks it raised
     */
    private function oldProcess(int $id, string $name, string $module, string $status, array $assignees = [], ?int $tenant = null): array
    {
        $tenant ??= $this->T;
        $spec = (new ProcedureParser())->parse(self::TEXTS[$id], $name);
        DB::table('g2g_process')->insert([
            'id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'module' => $module, 'source_text' => self::TEXTS[$id], 'spec' => json_encode($spec), 'status' => $status,
            'created_by' => 'Ada (' . $this->admin . ')', 'updated_by' => 'Ada (' . $this->admin . ')', 'created_at' => '2026-09-28 10:30:07', 'updated_at' => '2026-09-28 10:30:08',
        ]);

        $tasks = [];
        foreach ($assignees as $i => $assignee) {
            $task = $spec['tasks'][$i];
            $taskId = $this->task(['task_title' => $task['title'], 'task_allocated_to' => $assignee, 'task_allocated' => $this->admin, 'SYEAR' => '2026', 'task_date' => '2026-10-05', 'sub_institute_id' => $tenant]);
            DB::table('g2g_process_task')->insert([
                'process_id' => $id, 'sub_institute_id' => $tenant, 'task_id' => $taskId, 'task_ref' => $task['ref'], 'title' => $task['title'], 'assignee_id' => $assignee,
                'idempotency_key' => "process-{$id}-{$task['ref']}", 'created_at' => '2026-09-28 10:30:08', 'updated_at' => '2026-09-28 10:30:08',
            ]);
            DB::table('task_management_idempotency_keys')->insert(['sub_institute_id' => $tenant, 'idempotency_key' => "process-{$id}-{$task['ref']}", 'task_id' => $taskId, 'created_at' => now()]);
            $tasks[] = $taskId;
        }

        return $tasks;
    }

    /** @return array<string, list<array<string, mixed>>> every table the migration may touch, as rows */
    private function state(): array
    {
        $out = [];
        foreach (self::TOUCHED as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $out;
    }

    /** @return array<string, mixed> the report the command wrote */
    private function migrate(array $options = []): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'B-legacy-' . uniqid() . '.json';
        $this->files[] = $path;

        $exit = Artisan::call('process:migrate-legacy', $options + ['--report' => $path]);
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertFileExists($path);

        return json_decode((string) file_get_contents($path), true);
    }

    private function process(string $ref): ?object
    {
        return DB::table('department_processes')->where('sub_institute_id', $this->T)->where('legacy_ref', $ref)->first();
    }

    // ─── dry run ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_dry_run_is_the_default_writes_nothing_and_says_what_it_would_do(): void
    {
        $before = $this->state();
        $events = DB::table('g2g_event')->count();

        $report = $this->migrate();

        $this->assertSame($before, $this->state(), 'not one row changed');
        $this->assertSame($events, DB::table('g2g_event')->count());
        $this->assertSame('dry-run', $report['mode']);
        $this->assertSame(['would create', 'would create', 'would create'], array_column($report['tenants'][0]['processes'], 'action'));
        $this->assertNull($report['tenants'][0]['written'], 'nothing was written');
        $this->assertSame(3, $report['totals']['processes']);
        $this->assertSame(1, $report['totals']['native_links']);
        $this->assertSame(0, $report['totals']['parity_mismatches']);
    }

    public function test_the_report_says_what_each_old_process_becomes_and_proves_nothing_is_lost(): void
    {
        $report = $this->migrate();
        $second = collect($report['tenants'][0]['processes'])->firstWhere('legacy_ref', 'g2g_process:2');

        $this->assertSame('published', $second['old_status']);
        $this->assertSame(['status' => 'active', 'scope_type' => 'module', 'module_key' => 'task-management'], $second['becomes']);
        $this->assertSame(['start', 'approval', 'task', 'task', 'task', 'end'], array_column($second['steps'], 'type'));
        $this->assertSame(['s1_steps' => 4, 's2_steps' => 4, 's1_tasks' => 4, 'run_steps_with_task' => 4, 'task_links' => 4, 'version_1' => true, 'match' => true], $second['parity']);
        $this->assertSame(['running', ['completed', 'in_progress', 'in_progress', 'in_progress', 'in_progress']], [$second['run']['status'], array_column($second['run']['steps'], 'status')]);
    }

    // ─── apply ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_apply_makes_each_old_process_with_its_steps_in_a_straight_line_and_keeps_its_words(): void
    {
        $this->migrate(['--apply' => true]);

        $p = $this->process('g2g_process:2');
        $this->assertSame(['Q4 Reporting Dashboard Kickoff', 0, 'module', 'task-management', 'Task Management', 'builders', 0], [$p->name, (int) $p->department_id, $p->scope_type, $p->module_key, $p->module_label, $p->start_policy, (int) $p->is_template]);
        $this->assertSame('Get a new project from approval to its first tasks in flight', $p->description, 'the objective is the description');
        $this->assertSame(['active', 1], [$p->status, (int) $p->current_version]);

        $legacy = json_decode($p->canvas_meta, true)['legacy'];
        $this->assertSame([self::TEXTS[2], 'A project charter is proposed', 'The project exists, has an owner, and its first tasks are assigned', 'g2g_process', 2], [$legacy['source_text'], $legacy['trigger'], $legacy['completion'], $legacy['source'], $legacy['id']], 'the original text, trigger and completion are kept');

        $steps = DB::table('department_process_steps')->where('process_id', $p->id)->orderBy('id')->get();
        $this->assertSame(['A project charter is proposed', 'Approve the project charter and budget', 'Assign a project owner', 'Break the charter into the first set of tasks', 'Assign the first tasks to the team', 'The project exists, has an owner, and its first tasks are assigned'], $steps->pluck('title')->all());
        $this->assertSame(['start', 'approval', 'task', 'task', 'task', 'end'], $steps->pluck('step_type')->all());
        $this->assertSame([$this->ann, $this->bob, $this->cat, $this->dan], $steps->slice(1, 4)->pluck('assignee_value')->map(fn ($v) => (int) $v)->values()->all(), 'the person the old publish raised each task for');
        $this->assertSame(['specific_user'], $steps->slice(1, 4)->pluck('assignee_type')->unique()->values()->all());
        $this->assertSame([2, 7, 7, 7], $steps->slice(1, 4)->pluck('sla_value')->map(fn ($v) => (int) $v)->values()->all(), 'due as long as the old page suggested: 2 days for an approval, 7 for a task');
        $this->assertSame(['Department Head', 'Department Head', 'Project Owner', 'Project Owner'], $steps->slice(1, 4)->map(fn ($s) => json_decode($s->config, true)['legacy_actor'])->values()->all(), 'the old (Role) is kept, as it was written');
        $this->assertNull(json_decode($steps[1]->config, true)['actor_hint'] ?? null, 'a step with a person needs no suggestion');

        $edges = DB::table('department_process_edges')->where('process_id', $p->id)->orderBy('order')->get();
        $this->assertCount(5, $edges);
        foreach ($edges as $i => $edge) {
            $this->assertSame([$steps[$i]->node_key, $steps[$i + 1]->node_key], [$edge->source_node_key, $edge->target_node_key]);
        }
    }

    public function test_a_draft_old_process_becomes_a_draft_with_no_version_and_no_run_and_the_role_is_never_made_into_an_assignment(): void
    {
        $this->migrate(['--apply' => true]);

        foreach ([1 => 'hrit-solutions', 3 => 'organizational-management'] as $id => $module) {
            $p = $this->process("g2g_process:{$id}");
            $this->assertSame(['draft', 0, 'module', $module], [$p->status, (int) $p->current_version, $p->scope_type, $p->module_key]);
            $this->assertSame(0, DB::table('department_process_versions')->where('process_id', $p->id)->count());
            $this->assertSame(0, DB::table('department_process_runs')->where('process_id', $p->id)->count());
        }

        $steps = DB::table('department_process_steps')->where('process_id', $this->process('g2g_process:1')->id)->orderBy('id')->get();
        $this->assertSame([null, null, null, null], $steps->slice(1, 4)->pluck('assignee_type')->values()->all(), 'nobody was chosen: nobody is');
        $this->assertSame([['legacy_actor' => 'IT', 'actor_hint' => 'IT'], ['legacy_actor' => 'HR', 'actor_hint' => 'HR']], [json_decode($steps[1]->config, true), json_decode($steps[2]->config, true)], 'the role is a suggestion and a record, never a "role" assignee that no profile has');
        $this->assertSame('approval', $steps[3]->step_type);
    }

    public function test_a_published_old_process_gets_version_one_in_the_shape_the_old_publish_writes(): void
    {
        $this->migrate(['--apply' => true]);

        $p = $this->process('g2g_process:2');
        $version = DB::table('department_process_versions')->where('process_id', $p->id)->first();
        $this->assertSame(1, (int) $version->version_number);

        $snapshot = json_decode($version->snapshot, true);
        $this->assertSame(['name', 'category', 'description', 'steps', 'edges'], array_keys($snapshot));
        $this->assertSame('Q4 Reporting Dashboard Kickoff', $snapshot['name']);
        $this->assertCount(6, $snapshot['steps']);
        $this->assertCount(5, $snapshot['edges']);
        $this->assertSame(array_keys((array) DB::table('department_process_steps')->where('process_id', $p->id)->first()), array_keys($snapshot['steps'][0]), 'the rows as the database returns them');
        $this->assertSame(Snapshot::decode($version->snapshot)['steps'][1]['title'], 'Approve the project charter and budget');
        $this->assertSame((int) $this->admin, (int) $version->published_by);
    }

    public function test_the_legacy_run_carries_the_tasks_that_already_exist_and_links_them_without_touching_them(): void
    {
        $tasksBefore = DB::table('task')->orderBy('id')->get()->map(fn ($t) => (array) $t)->all();
        $this->migrate(['--apply' => true]);

        $p = $this->process('g2g_process:2');
        $run = DB::table('department_process_runs')->where('process_id', $p->id)->first();
        $this->assertSame(['g2g_process:2', 'running', 1, 0, 'module', 'task-management'], [$run->legacy_ref, $run->status, (int) $run->process_version, (int) $run->department_id, $run->scope_type, $run->module_key]);
        $this->assertSame($this->admin, (int) $run->started_by);
        $this->assertNull($run->syear, 'no school year is invented for it');

        $steps = DB::table('department_process_run_steps')->where('run_id', $run->id)->orderBy('id')->get();
        $this->assertSame(['start', 'approval', 'task', 'task', 'task'], $steps->pluck('step_type_snapshot')->all(), 'End is not reached while tasks are open');
        $this->assertSame(['completed', 'in_progress', 'in_progress', 'in_progress', 'in_progress'], $steps->pluck('status')->all());
        $this->assertSame([null, ...$this->oldTasks], $steps->pluck('task_id')->map(fn ($v) => $v === null ? null : (int) $v)->all(), 'the existing task ids, in the order the process lists its steps');
        $this->assertSame([$this->ann, $this->bob, $this->cat, $this->dan], $steps->slice(1)->pluck('assignee_user_id')->map(fn ($v) => (int) $v)->values()->all());
        $this->assertSame('2026-10-05', substr((string) $steps[1]->due_at, 0, 10), 'due when the old task is due');
        $this->assertEqualsCanonicalizing(json_decode($run->current_step_node_keys, true), $steps->slice(1)->pluck('step_node_key')->all(), 'four steps open at once, as the old publish left them');

        $links = DB::table('task_links')->where('source_type', 'process_step')->whereIn('task_id', $this->oldTasks)->orderBy('task_id')->get();
        $this->assertSame($this->oldTasks, $links->pluck('task_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($steps->slice(1)->pluck('id')->map(fn ($v) => (int) $v)->values()->all(), $links->pluck('source_id')->map(fn ($v) => (int) $v)->values()->all(), 'each task is linked to its own run step');
        $this->assertSame([0], $links->pluck('created_by')->map(fn ($v) => (int) $v)->unique()->values()->all(), 'marked, so a rollback finds exactly these');

        $this->assertSame($tasksBefore, DB::table('task')->orderBy('id')->get()->map(fn ($t) => (array) $t)->all(), 'not one task was touched: title, owner, status and school year are as they were');
    }

    public function test_a_step_the_old_publish_raised_no_task_for_is_tracked_as_skipped_so_the_engine_raises_none(): void
    {
        // an old published process whose second step named nobody ("(Role)" missing): the old publish raised no task for it
        $spec = (new ProcedureParser())->parse("1. Do the first thing (HR)\n2. Think about it\n3. Do the last thing (HR)", 'Gap');
        DB::table('g2g_process')->insert(['id' => 9, 'sub_institute_id' => $this->T, 'name' => 'Gap', 'module' => 'lms', 'source_text' => 'x', 'spec' => json_encode($spec), 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[1, $this->ann], [3, $this->bob]] as [$n, $who]) {
            $t = $this->task(['task_title' => "Task {$n}", 'task_allocated_to' => $who]);
            DB::table('g2g_process_task')->insert(['process_id' => 9, 'sub_institute_id' => $this->T, 'task_id' => $t, 'task_ref' => "step-{$n}", 'title' => "Task {$n}", 'assignee_id' => $who, 'idempotency_key' => "process-9-step-{$n}", 'created_at' => now(), 'updated_at' => now()]);
        }

        $report = $this->migrate(['--apply' => true]);

        $run = DB::table('department_process_runs')->where('legacy_ref', 'g2g_process:9')->first();
        $steps = DB::table('department_process_run_steps')->where('run_id', $run->id)->orderBy('id')->get();
        $this->assertSame(['completed', 'in_progress', 'skipped', 'in_progress'], $steps->pluck('status')->all());
        $this->assertStringContainsString('raised no task', (string) $steps[2]->notes);
        $this->assertTrue(collect($report['tenants'][0]['processes'])->firstWhere('legacy_ref', 'g2g_process:9')['parity']['match'], 'and the parity still holds: every old task is carried');
    }

    public function test_when_every_old_task_is_already_done_the_legacy_run_is_completed_and_reached_its_end(): void
    {
        DB::table('task')->whereIn('id', $this->oldTasks)->update(['status' => 'COMPLETED', 'updated_at' => '2026-10-06 10:00:00']);

        $this->migrate(['--apply' => true]);

        $run = DB::table('department_process_runs')->where('legacy_ref', 'g2g_process:2')->first();
        $steps = DB::table('department_process_run_steps')->where('run_id', $run->id)->orderBy('id')->get();
        $this->assertSame('completed', $run->status);
        $this->assertNotNull($run->completed_at);
        $this->assertSame(['completed', 'completed', 'completed', 'completed', 'completed', 'completed'], $steps->pluck('status')->all());
        $this->assertSame('end', $steps->last()->step_type_snapshot);
        $this->assertSame([], json_decode($run->current_step_node_keys, true));
    }

    // ─── the tasks of native runs ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_native_run_that_holds_a_task_with_no_link_gets_the_link_and_nothing_else(): void
    {
        $runs = DB::table('department_process_runs')->count();
        $steps = DB::table('department_process_run_steps')->count();
        $processes = DB::table('department_processes')->where('legacy_ref', null)->count();

        $this->migrate(['--apply' => true]);

        $stepId = (int) DB::table('department_process_run_steps')->where('task_id', $this->nativeTask)->value('id');
        $link = DB::table('task_links')->where('task_id', $this->nativeTask)->first();
        $this->assertSame(['process_step', $stepId, 0], [$link->source_type, (int) $link->source_id, (int) $link->created_by]);
        $this->assertSame($processes, DB::table('department_processes')->where('legacy_ref', null)->count(), 'no process was made for it');
        $this->assertSame($runs + 1, DB::table('department_process_runs')->count(), 'the only new run is the one the old process 2 needed');
        $this->assertSame($steps + 5, DB::table('department_process_run_steps')->count());
        $this->assertSame('in_progress', DB::table('department_process_run_steps')->where('id', $stepId)->value('status'), 'the run step itself is as it was');
    }

    public function test_a_task_that_already_has_a_source_or_is_deleted_or_belongs_to_another_organisation_is_not_linked(): void
    {
        $other = $this->task(['task_title' => 'Linked elsewhere']);
        $gone = $this->task(['task_title' => 'Deleted', 'deleted_at' => now()]);
        $theirs = $this->task(['task_title' => 'Theirs', 'sub_institute_id' => $this->OTHER_T]);
        $this->link($other, 'ticket', 77);
        foreach ([$other, $gone, $theirs] as $task) {
            DB::table('department_process_run_steps')->insert(['run_id' => $this->nativeRun, 'sub_institute_id' => $this->T, 'step_node_key' => "extra-{$task}", 'step_title_snapshot' => 'Extra', 'step_type_snapshot' => 'task', 'status' => 'in_progress', 'task_id' => $task, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->migrate(['--apply' => true]);

        $this->assertSame(['ticket'], DB::table('task_links')->where('task_id', $other)->pluck('source_type')->all(), 'the task keeps the one source it has');
        $this->assertSame(0, DB::table('task_links')->where('task_id', $gone)->count());
        $this->assertSame(0, DB::table('task_links')->where('task_id', $theirs)->count());
    }

    // ─── a second run, and one organisation at a time ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_running_it_again_adds_nothing_at_all(): void
    {
        $this->migrate(['--apply' => true]);
        $after = $this->state();

        $report = $this->migrate(['--apply' => true]);

        $this->assertSame($after, $this->state(), 'not one row, in any table');
        $this->assertSame(['already migrated', 'already migrated', 'already migrated'], array_column($report['tenants'][0]['processes'], 'action'));
        $this->assertSame(0, $report['totals']['processes']);
        $this->assertSame(3, $report['totals']['already_migrated']);
        $this->assertSame(0, $report['totals']['native_links'], 'the link is already there');
        $this->assertSame(0, array_sum(array_filter($report['totals'], fn ($k) => str_starts_with($k, 'written_'), ARRAY_FILTER_USE_KEY)) - $report['totals']['written_already_there'], 'written nothing but "already there"');
    }

    public function test_an_old_process_added_after_the_first_run_is_added_by_the_second_and_only_it(): void
    {
        $this->migrate(['--apply' => true]);
        $first = $this->state();
        $this->oldProcessIn($this->T, 10, 'Later', 'lms');

        $report = $this->migrate(['--apply' => true]);

        $this->assertSame(1, $report['totals']['processes'], 'the new one');
        $this->assertSame(3, $report['totals']['already_migrated']);
        $this->assertSame(4, DB::table('department_processes')->where('sub_institute_id', $this->T)->whereNotNull('legacy_ref')->count());
        $this->assertSame($first['department_process_runs'], $this->state()['department_process_runs'], 'the first three were not touched');
        $this->assertSame($first['task_links'], $this->state()['task_links']);
        $this->assertSame('lms', $this->process('g2g_process:10')->module_key);
    }

    public function test_only_the_named_organisation_is_touched(): void
    {
        $this->oldProcessIn($this->OTHER_T, 11, 'Theirs', 'lms');

        $this->migrate(['--apply' => true, '--tenant' => (string) $this->T]);

        $this->assertSame(0, DB::table('department_processes')->where('sub_institute_id', $this->OTHER_T)->count(), 'the other organisation was not looked at');
        $this->assertSame(3, DB::table('department_processes')->where('sub_institute_id', $this->T)->whereNotNull('legacy_ref')->count());

        $report = $this->migrate(['--apply' => true]);
        $this->assertSame([$this->T, $this->OTHER_T], array_column($report['tenants'], 'tenant'));
        $this->assertSame(1, DB::table('department_processes')->where('sub_institute_id', $this->OTHER_T)->count());
        $this->assertSame('lms', DB::table('department_processes')->where('sub_institute_id', $this->OTHER_T)->value('module_key'));
        $this->assertSame(3, DB::table('department_processes')->where('sub_institute_id', $this->T)->whereNotNull('legacy_ref')->count(), 'and ours were not made twice');
    }

    // ─── what is only reported ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_tasks_of_a_deleted_old_process_are_reported_and_left_exactly_as_they_are(): void
    {
        $tasks = DB::table('task')->where('task_title', 'like', 'Orphan%')->orderBy('id')->get();
        $before = $tasks->map(fn ($t) => (array) $t)->all();

        $report = $this->migrate(['--apply' => true]);

        $orphans = $report['tenants'][0]['orphans_reported_not_touched'];
        $this->assertSame([4, 4], array_column($orphans, 'process_id'));
        $this->assertSame(['step-1', 'step-2'], array_column($orphans, 'ref'));
        $this->assertSame($tasks->pluck('id')->map(fn ($v) => (int) $v)->all(), array_column($orphans, 'task_id'));
        $this->assertSame(['PENDING', 'PENDING'], array_column($orphans, 'status'));
        $this->assertSame([null, null], array_column($orphans, 'assignee_id'), 'ownerless, as on live');
        $this->assertSame(2, $report['totals']['orphan_tasks']);
        $this->assertSame($before, DB::table('task')->where('task_title', 'like', 'Orphan%')->orderBy('id')->get()->map(fn ($t) => (array) $t)->all(), 'untouched');
        $this->assertSame(0, DB::table('task_links')->whereIn('task_id', $tasks->pluck('id'))->count(), 'not even linked');
        $this->assertNull(DB::table('department_processes')->where('legacy_ref', 'g2g_process:4')->first(), 'no process is made for a process that was deleted');
    }

    public function test_tasks_stamped_with_a_school_year_the_organisation_does_not_run_are_flagged_and_never_restamped(): void
    {
        $report = $this->migrate(['--apply' => true]);

        $flagged = collect($report['tenants'][0]['school_year_mismatch_reported_not_restamped'])->keyBy('task_id');
        $this->assertEqualsCanonicalizing([...$this->oldTasks, $this->nativeTask, ...DB::table('task')->where('task_title', 'like', 'Orphan%')->pluck('id')->map(fn ($v) => (int) $v)->all()], $flagged->keys()->all());
        $this->assertSame(['2026', '2025'], [$flagged[$this->oldTasks[0]]['task_syear'], $flagged[$this->oldTasks[0]]['organisation_syear']], 'tasks the organisation\'s own My Tasks cannot show');
        $this->assertSame(['2026'], DB::table('task')->whereIn('id', $this->oldTasks)->pluck('SYEAR')->unique()->values()->all(), 'still 2026: restamping is a separate, flagged action');
        $this->assertSame(7, $report['totals']['school_year_mismatches']);
    }

    // ─── rollback ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_rollback_removes_exactly_what_apply_made_and_nothing_else(): void
    {
        $somebodyElses = $this->task(['task_title' => 'Linked by the engine']);
        $this->link($somebodyElses, 'process_step', 5000);   // a link the new engine made: created_by is a real person
        $before = $this->state();

        $this->migrate(['--apply' => true]);
        $this->assertNotSame($before, $this->state());
        $report = $this->migrate(['--rollback' => true]);

        $this->assertSame($before, $this->state(), 'every table is exactly as it was before the migration');
        $this->assertSame('rollback', $report['mode']);
        $this->assertSame(3, $report['totals']['removed_processes']);
        $this->assertSame(1, $report['totals']['removed_runs']);
        $this->assertSame(5, $report['totals']['removed_run_steps']);
        $this->assertSame(5, $report['totals']['removed_task_links'], 'four of the old process and one of the native run');
        $this->assertSame(1, DB::table('task_links')->where('task_id', $somebodyElses)->count(), 'a link somebody else made is theirs');
    }

    public function test_a_rollback_is_refused_once_a_run_was_started_from_a_migrated_process_and_nothing_at_all_is_removed(): void
    {
        $this->migrate(['--apply' => true]);
        $migrated = (int) $this->process('g2g_process:2')->id;
        $started = $this->makeRun($migrated);   // somebody started it after the migration: it carries no legacy_ref, so it is theirs
        $before = $this->state();

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'B-legacy-' . uniqid() . '.json';
        $this->files[] = $path;
        $exit = Artisan::call('process:migrate-legacy', ['--rollback' => true, '--tenant' => $this->T, '--report' => $path]);

        $this->assertSame(1, $exit, 'a refusal is a failure the operator sees');
        $this->assertSame($before, $this->state(), 'not one row was removed: the process, its version and its run are all still there');
        $report = json_decode((string) file_get_contents($path), true);
        $this->assertSame('Rollback refused: 1 run was started from the migrated processes after the migration, and removing those processes would break them. Nothing was removed.', $report['tenants'][0]['error']);
        $this->assertSame('Nothing of this organisation was removed.', $report['tenants'][0]['note']);

        // once nobody has run it, the same rollback goes through (the migration's own legacy run never blocks it)
        DB::table('department_process_run_steps')->where('run_id', $started['run'])->delete();
        DB::table('department_process_runs')->where('id', $started['run'])->delete();
        $report = $this->migrate(['--rollback' => true]);
        $this->assertSame(3, $report['totals']['removed_processes']);
    }

    public function test_rollback_leaves_the_old_tables_and_every_native_process_alone_and_apply_can_follow_it(): void
    {
        // as arrays: two lists of row OBJECTS are never "the same" to assertSame, whatever they hold
        $old = fn () => [DB::table('g2g_process')->get()->map(fn ($r) => (array) $r)->all(), DB::table('g2g_process_task')->get()->map(fn ($r) => (array) $r)->all()];
        $oldBefore = $old();
        $native = DB::table('department_processes')->whereNull('legacy_ref')->count();

        $this->migrate(['--apply' => true]);
        $this->migrate(['--rollback' => true]);
        $this->assertSame($oldBefore, $old());
        $this->assertSame($native, DB::table('department_processes')->whereNull('legacy_ref')->count());

        $this->migrate(['--apply' => true]);
        $this->assertSame(3, DB::table('department_processes')->whereNotNull('legacy_ref')->count(), 'it can be applied again after a rollback');
    }

    // ─── the command itself ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_apply_and_rollback_together_are_refused_and_nothing_happens(): void
    {
        $before = $this->state();

        $this->assertSame(2, Artisan::call('process:migrate-legacy', ['--apply' => true, '--rollback' => true]));
        $this->assertSame(2, Artisan::call('process:migrate-legacy', ['--tenant' => 'abc']));
        $this->assertSame(2, Artisan::call('process:migrate-legacy', ['--database' => 'no-such-connection']));
        $this->assertSame($before, $this->state());
    }

    public function test_the_report_goes_where_it_is_told_in_every_mode_and_a_default_place_exists(): void
    {
        $this->migrate();                                 // dry run: the report is still written
        $this->assertCount(1, $this->files);
        $this->assertFileExists($this->files[0]);

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'B-legacy-nested-' . uniqid() . DIRECTORY_SEPARATOR . 'deeper' . DIRECTORY_SEPARATOR . 'parity.json';
        $this->files[] = $path;
        Artisan::call('process:migrate-legacy', ['--report' => $path]);
        $this->assertFileExists($path, 'the folders are made');
        unlink($path);
        rmdir(dirname($path));
        rmdir(dirname($path, 2));
        $this->files = [$this->files[0]];
    }

    public function test_a_failure_in_one_organisation_rolls_that_organisation_back_whole_and_is_named(): void
    {
        $before = $this->state();
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'department_process_runs')  && str_starts_with(strtolower($query->sql), 'insert')) {
                throw new \RuntimeException('the disk is full');
            }
        });
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'B-legacy-' . uniqid() . '.json';
        $this->files[] = $path;

        $exit = Artisan::call('process:migrate-legacy', ['--apply' => true, '--report' => $path]);

        $this->assertSame(1, $exit);
        $this->assertSame($before, $this->state(), 'not one process of the organisation was left half made');
        $report = json_decode((string) file_get_contents($path), true);
        $this->assertSame('the disk is full', $report['tenants'][0]['error']);
        $this->assertSame(1, $report['totals']['errors']);
    }

    public function test_an_old_process_whose_structure_cannot_be_read_still_arrives_as_a_draft_with_its_text(): void
    {
        DB::table('g2g_process')->insert(['id' => 12, 'sub_institute_id' => $this->T, 'name' => 'Broken', 'module' => 'lms', 'source_text' => 'Some words nobody parsed', 'spec' => '{not json', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);

        $report = $this->migrate(['--apply' => true]);

        $p = $this->process('g2g_process:12');
        $this->assertSame(['draft', 'Broken'], [$p->status, $p->name]);
        $this->assertSame('Some words nobody parsed', json_decode($p->canvas_meta, true)['legacy']['source_text'], 'the words are not lost');
        $this->assertSame(['start', 'end'], DB::table('department_process_steps')->where('process_id', $p->id)->orderBy('id')->pluck('step_type')->all());
        $this->assertStringContainsString('could not be read', collect($report['tenants'][0]['processes'])->firstWhere('legacy_ref', 'g2g_process:12')['issues'][0]);
    }

    public function test_events_and_unknown_modules_belong_to_the_whole_organisation_and_are_told(): void
    {
        DB::table('g2g_process')->insert(['id' => 13, 'sub_institute_id' => $this->T, 'name' => 'Bus', 'module' => 'events', 'source_text' => '1. Check it (IT)', 'spec' => json_encode((new ProcedureParser())->parse('1. Check it (IT)')), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('g2g_process')->insert(['id' => 14, 'sub_institute_id' => $this->T, 'name' => 'Strange', 'module' => 'weather', 'source_text' => '1. Check it (IT)', 'spec' => json_encode((new ProcedureParser())->parse('1. Check it (IT)')), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);

        $report = $this->migrate(['--apply' => true]);

        $events = $this->process('g2g_process:13');
        $strange = $this->process('g2g_process:14');
        $this->assertSame(['organization', null, null], [$events->scope_type, $events->module_key, $events->module_label]);
        $this->assertSame(['organization', null], [$strange->scope_type, $strange->module_key]);
        $issues = collect($report['tenants'][0]['processes'])->keyBy('legacy_ref');
        $this->assertSame([], $issues['g2g_process:13']['issues'], '"events" was never a module of its own: nothing to say');
        $this->assertStringContainsString('"weather" is not one this organisation has', $issues['g2g_process:14']['issues'][0]);
    }

    public function test_each_migrated_process_leaves_an_event_by_nobody_and_a_rollback_one_each_too(): void
    {
        $this->migrate(['--apply' => true]);
        $created = DB::table('g2g_event')->where('type', 'process.definition.created')->get();
        $this->assertCount(3, $created);
        $this->assertSame([null], $created->pluck('actor_id')->unique()->values()->all(), 'the system moved them, not a person');
        $this->assertSame('legacy', json_decode($created[0]->payload, true)['from']);
        $first = json_decode($created[0]->payload, true);
        $this->assertSame([(int) $created[0]->entity_id, 'New Joiner Onboarding'], [$first['process_id'], $first['process_name']], 'the facts travel with the event');

        $this->migrate(['--rollback' => true]);
        $deleted = DB::table('g2g_event')->where('type', 'process.definition.deleted')->orderBy('id')->get();
        $this->assertCount(3, $deleted);
        $this->assertSame(['New Joiner Onboarding', 'Q4 Reporting Dashboard Kickoff', 'Department Lifecycle'], $deleted->map(fn ($e) => json_decode($e->payload, true)['process_name'])->all(), 'even though the row is gone by then');
    }

    // ─── read-back: what was written is read again and compared with the plan ─────────────────────────────────────────────────────────────────────────

    public function test_apply_reads_back_every_row_it_wrote_and_the_report_says_how_many(): void
    {
        $report = $this->migrate(['--apply' => true]);

        $written = $report['tenants'][0]['written'];
        foreach (['processes', 'steps', 'edges', 'versions', 'runs', 'run_steps', 'task_links'] as $kind) {
            $this->assertGreaterThan(0, $written[$kind], $kind . ' were written');
            $this->assertSame($written[$kind], $written['read_back_' . $kind], "{$kind}: what was read back is what was written");
        }
        $this->assertSame(0, $written['read_back_differences']);
        $this->assertSame($written['processes'], $report['totals']['written_read_back_processes']);
    }

    /** Mutant: "the read-back is not run" / "it compares nothing": a server that cuts a value as it stores it must be caught before the organisation is left half right. */
    public function test_a_value_the_server_cut_on_the_way_in_is_found_and_the_organisation_is_rolled_back(): void
    {
        $before = $this->state();
        DB::unprepared('CREATE TRIGGER pb_cut_titles AFTER INSERT ON department_process_steps BEGIN UPDATE department_process_steps SET title = substr(NEW.title, 1, 5) WHERE id = NEW.id; END');
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'B-legacy-' . uniqid() . '.json';
        $this->files[] = $path;

        try {
            $exit = Artisan::call('process:migrate-legacy', ['--apply' => true, '--report' => $path]);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS pb_cut_titles');
        }

        $this->assertSame(1, $exit);
        $report = json_decode((string) file_get_contents($path), true);
        $this->assertStringContainsString('Read-back found', $report['tenants'][0]['error']);
        $this->assertStringContainsString('title was written as', $report['tenants'][0]['error']);
        $this->assertSame($before, $this->state(), 'nothing of the organisation was left behind');
    }

    /** Mutant: "an insert the server skipped passes for 'already there'". */
    public function test_a_process_the_server_skipped_is_not_taken_for_one_that_was_already_there(): void
    {
        $before = $this->state();
        DB::unprepared("CREATE TRIGGER pb_skip_process BEFORE INSERT ON department_processes WHEN NEW.legacy_ref = 'g2g_process:1' BEGIN SELECT RAISE(IGNORE); END");
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'B-legacy-' . uniqid() . '.json';
        $this->files[] = $path;

        try {
            $exit = Artisan::call('process:migrate-legacy', ['--apply' => true, '--report' => $path]);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS pb_skip_process');
        }

        $this->assertSame(1, $exit);
        $report = json_decode((string) file_get_contents($path), true);
        $this->assertStringContainsString('g2g_process:1: the insert was skipped and the process is not there', $report['tenants'][0]['error']);
        $this->assertSame($before, $this->state());
    }

    /** One old process of another organisation (text 1, so the parser has something to read). */
    private function oldProcessIn(int $tenant, int $id, string $name, string $module): void
    {
        $spec = (new ProcedureParser())->parse(self::TEXTS[1], $name);
        DB::table('g2g_process')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'module' => $module, 'source_text' => self::TEXTS[1], 'spec' => json_encode($spec), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
    }
}
