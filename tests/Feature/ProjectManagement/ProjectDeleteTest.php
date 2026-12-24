<?php

namespace Tests\Feature\ProjectManagement;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * DELETE /api/task-management/projects/{id}: the PERMANENT delete of a project (owner decision, 22 Dec 2026).
 *
 * What it must do, each proved by the stored rows and not by the answer alone:
 *   - delete the project and every record that belongs to it ALONE: team, departments, milestones, workstreams and what hangs under them, links between workstreams, backlog items, the
 *     dependencies between its tasks, the calendar events linked to it or to a workstream of it (the way the Calendar removes an event, with the repeat rule that made them);
 *   - NEVER delete a task: only the link rows between the project and its tasks go (a task filed in another project stays filed there);
 *   - touch nothing of any other project, of another organisation, or of the tasks;
 *   - be gated like archive (the privileged route AND creator/manager/sponsor), answer 404 for another organisation's or year's id before it asks about rights, and be all or nothing.
 * The audit event is proved in tests/Unit/Audit/AuditRouteDeclarationTest.
 */
class ProjectDeleteTest extends TestCase
{
    use SpliceWorld;

    private int $p;      // the project to delete
    private int $q;      // another project of the same organisation: must come out untouched

    /** @var array<string,int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        foreach (['2026_09_02_120000_create_task_management_backlog_items', '2026_10_14_090000_create_task_management_calendar_recurrence_tables'] as $file) {
            (include base_path("database/migrations/{$file}.php"))->up();
        }

        $this->p = $this->project(['name' => 'Delete me', 'code' => 'PRJ-DEL-01', 'created_by' => $this->admin, 'manager_id' => $this->pm, 'sponsor_id' => $this->sponsor]);
        $this->q = $this->project(['name' => 'Keep me', 'code' => 'PRJ-KEEP-01', 'created_by' => $this->admin, 'manager_id' => $this->pm]);
        $this->populate();
    }

    protected function tearDown(): void
    {
        foreach (['task_management_backlog_items', 'task_management_calendar_occurrences', 'task_management_calendar_recurrences'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    private function insert(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
    }

    /** One of everything the project can own, and a smaller copy for the other project. */
    private function populate(): void
    {
        // Tasks: t1 and t2 are the project's own, t3 is filed in BOTH projects, t5 is the project's, t6 is a deleted task of the project; t4 and t7 are the other project's.
        foreach (['t1', 't2', 't3', 't4', 't5', 't6', 't7'] as $name) {
            $this->id[$name] = $this->task(['task_title' => $name] + ($name === 't6' ? ['deleted_at' => now()] : []));
        }
        $w1 = $this->id['w1'] = $this->workstream($this->p, 'First stream');
        $w2 = $this->id['w2'] = $this->workstream($this->p, 'Second stream', ['parent_id' => $w1]);
        $wq = $this->id['wq'] = $this->workstream($this->q, 'Kept stream');
        foreach (['t1' => $w1, 't2' => $w2, 't3' => null, 't5' => null, 't6' => null] as $task => $stream) {
            $this->fileTask($this->p, $this->id[$task], $stream);
        }
        foreach (['t3' => null, 't4' => $wq, 't7' => null] as $task => $stream) {
            $this->fileTask($this->q, $this->id[$task], $stream);
        }

        // The team and the departments.
        $this->addMember($this->p, $this->member);
        $this->addMember($this->p, $this->ann);
        $this->addMember($this->q, $this->member);
        foreach ([[$this->p, 1], [$this->p, 2], [$this->q, 1]] as [$project, $department]) {
            $this->insert('task_management_project_departments', ['project_id' => $project, 'department_id' => $department, 'is_primary' => $department === 1]);
        }

        // Milestones.
        $this->milestoneRow($this->p, 'Go live', $this->admin);
        $this->milestoneRow($this->p, 'Hand over', $this->admin, '2027-02-15');
        $this->milestoneRow($this->q, 'Kept milestone', $this->admin);

        // What hangs under a workstream.
        $checkpoint = $this->checkpointRow($w1, 'Data loaded', $this->admin);
        $this->insert('task_management_workstream_members', ['workstream_id' => $w1, 'user_id' => $this->ann, 'created_by' => $this->admin]);
        $this->insert('task_management_workstream_statements', ['workstream_id' => $w1, 'kind' => 'SCOPE', 'body' => 'Everything', 'created_by' => $this->admin]);
        $this->insert('task_management_workstream_deliverables', ['workstream_id' => $w1, 'checkpoint_id' => $checkpoint, 'name' => 'Workbook', 'created_by' => $this->admin]);
        $this->insert('task_management_workstream_kpis', ['workstream_id' => $w1, 'name' => 'Accuracy', 'created_by' => $this->admin]);
        $this->insert('task_management_workstream_risks', ['workstream_id' => $w1, 'title' => 'Late data', 'created_by' => $this->admin]);
        $this->insert('task_management_workstream_risks', ['workstream_id' => $w2, 'title' => 'No sponsor', 'created_by' => $this->admin]);
        $this->insert('task_management_workstream_dependencies', ['workstream_id' => $w1, 'description' => 'Waits for the vendor', 'created_by' => $this->admin]);
        $this->insert('task_management_workstream_links', ['project_id' => $this->p, 'predecessor_workstream_id' => $w1, 'successor_workstream_id' => $w2, 'created_by' => $this->admin]);
        $this->checkpointRow($wq, 'Kept checkpoint', $this->admin);
        $this->insert('task_management_workstream_risks', ['workstream_id' => $wq, 'title' => 'Kept risk', 'created_by' => $this->admin]);

        // Dependencies: the project's own (stored project, or no stored project and both tasks filed here and nowhere else), and the ones that are not.
        $this->id['d1'] = $this->dependency($this->id['t1'], $this->id['t2'], 'FS', 0, $this->p);
        $this->id['d2'] = $this->dependency($this->id['t1'], $this->id['t5'], 'FS', 0, null);
        $this->id['d3'] = $this->dependency($this->id['t3'], $this->id['t4'], 'FS', 0, $this->q);
        $this->id['d4'] = $this->dependency($this->id['t5'], $this->id['t3'], 'FS', 0, null);   // t3 is also filed in the other project
        $this->id['d5'] = $this->dependency($this->id['t4'], $this->id['t7'], 'FS', 0, $this->q);

        // Calendar events: two linked to the project (one of them a series), one to a workstream, one to a task (stays with the task), one of the other project, one already deleted.
        $event = fn (string $title, ?string $type, ?int $linked, array $over = []) => $this->insert('task_management_calendar_events', $over + [
            'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'title' => $title, 'start_at' => '2026-12-20 10:00:00', 'end_at' => '2026-12-20 11:00:00', 'owner_id' => $this->admin,
            'linked_type' => $type, 'linked_id' => $linked, 'created_by' => $this->admin,
        ]);
        $this->id['e1'] = $event('Kick-off', 'PROJECT', $this->p);
        $this->id['e2'] = $event('Stream review', 'WORKSTREAM', $w1);
        $this->id['e3'] = $event('Task meeting', 'TASK', $this->id['t1']);
        $this->id['e4'] = $event('Kept series', 'PROJECT', $this->q);
        $this->id['e4b'] = $event('Kept series 2', 'PROJECT', $this->q);
        $this->id['e5'] = $event('Already gone', 'PROJECT', $this->p, ['deleted_at' => '2026-12-01 00:00:00']);
        $this->id['e6a'] = $event('Weekly status', 'PROJECT', $this->p);
        $this->id['e6b'] = $event('Weekly status 2', 'PROJECT', $this->p);
        $this->id['r1'] = $this->insert('task_management_calendar_recurrences', ['sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'entry_type' => 'EVENT', 'entry_id' => $this->id['e6a'], 'frequency' => 'weekly', 'created_by' => $this->admin]);
        $this->id['r2'] = $this->insert('task_management_calendar_recurrences', ['sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'entry_type' => 'EVENT', 'entry_id' => $this->id['e4'], 'frequency' => 'weekly', 'created_by' => $this->admin]);
        foreach ([[$this->id['r1'], $this->id['e6a'], 1], [$this->id['r1'], $this->id['e6b'], 2], [$this->id['r2'], $this->id['e4'], 1], [$this->id['r2'], $this->id['e4b'], 2]] as [$rule, $entry, $n]) {
            $this->insert('task_management_calendar_occurrences', ['recurrence_id' => $rule, 'entry_type' => 'EVENT', 'entry_id' => $entry, 'occurrence_date' => '2026-12-2' . $n, 'sequence_no' => $n]);
        }

        // Backlog: two items of the project (one became a task), one soft-deleted, one of the other project, one filed nowhere.
        $backlog = fn (string $title, ?int $project, array $over = []) => $this->insert('task_management_backlog_items', $over + [
            'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'project_id' => $project, 'title' => $title, 'created_by' => $this->admin,
        ]);
        $backlog('Became a task', $this->p, ['task_id' => $this->id['t1'], 'status' => 'ASSIGNED']);
        $backlog('Still an idea', $this->p, ['workstream_id' => $w1]);
        $backlog('Dropped long ago', $this->p, ['deleted_at' => '2026-11-01 00:00:00']);
        $backlog('Other project idea', $this->q);
        $backlog('Unfiled idea', null);
    }

    /** @return array<string,int> row counts of every table that can hold the project's id (and of `task`) */
    private function counts(): array
    {
        $out = [];
        foreach ([
            'task', 'task_management_projects', 'task_management_project_members', 'task_management_project_departments', 'task_management_project_tasks', 'task_management_workstreams',
            'task_management_milestones', 'task_management_dependencies', 'task_management_workstream_members', 'task_management_workstream_statements', 'task_management_workstream_checkpoints',
            'task_management_workstream_deliverables', 'task_management_workstream_kpis', 'task_management_workstream_risks', 'task_management_workstream_dependencies',
            'task_management_workstream_links', 'task_management_calendar_events', 'task_management_calendar_recurrences', 'task_management_calendar_occurrences', 'task_management_backlog_items',
        ] as $table) {
            if (Schema::hasTable($table)) {
                $out[$table] = DB::table($table)->count();
            }
        }

        return $out;
    }

    private function deleteProject(int $project, int $as, ?string $syear = null)
    {
        return $this->api('DELETE', "task-management/projects/{$project}", $as, [], $syear);
    }

    // ── what it deletes, and what it keeps ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_deletes_the_project_and_what_belongs_to_it_alone_and_keeps_every_task(): void
    {
        $before = $this->counts();
        $tasksBefore = DB::table('task')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $otherLinksBefore = DB::table('task_management_project_tasks')->where('project_id', $this->q)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $response = $this->deleteProject($this->p, $this->admin);

        $response->assertOk();
        $this->assertSame(1, $response->json('status'));
        $this->assertSame('Project deleted permanently.', $response->json('message'));
        $this->assertSame((string) $this->p, $response->json('data.id'));
        $deleted = [
            'dependencies' => 2, 'milestones' => 2, 'workstream_members' => 1, 'workstream_statements' => 1, 'workstream_deliverables' => 1, 'workstream_checkpoints' => 1,
            'workstream_kpis' => 1, 'workstream_risks' => 2, 'workstream_dependencies' => 1, 'workstream_links' => 1, 'calendar_events' => 4, 'backlog_items' => 3, 'task_links' => 5,
            'workstreams' => 2, 'members' => 2, 'departments' => 2, 'project' => 1,
        ];
        $this->assertSame($deleted, $response->json('data.deleted'), 'what was removed, by kind');
        $this->assertSame(4, $response->json('data.tasks_kept'), 'four live tasks were filed in it (a deleted one is not counted)');

        // The rows, table by table.
        $after = $this->counts();
        $this->assertSame($before['task'], $after['task'], 'NO task row was deleted');
        $this->assertSame($tasksBefore, DB::table('task')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'and none was changed');
        $this->assertSame($before['task_management_projects'] - 1, $after['task_management_projects']);
        $this->assertNull(DB::table('task_management_projects')->where('id', $this->p)->first());
        $this->assertNotNull(DB::table('task_management_projects')->where('id', $this->q)->first(), 'the other project');
        $minus = [
            'task_management_project_members' => 2, 'task_management_project_departments' => 2, 'task_management_project_tasks' => 5, 'task_management_workstreams' => 2, 'task_management_milestones' => 2,
            'task_management_dependencies' => 2, 'task_management_workstream_members' => 1, 'task_management_workstream_statements' => 1, 'task_management_workstream_checkpoints' => 1,
            'task_management_workstream_deliverables' => 1, 'task_management_workstream_kpis' => 1, 'task_management_workstream_risks' => 2, 'task_management_workstream_dependencies' => 1,
            'task_management_workstream_links' => 1, 'task_management_calendar_recurrences' => 1, 'task_management_calendar_occurrences' => 2, 'task_management_backlog_items' => 3,
            'task_management_calendar_events' => 0,   // soft-deleted, the way the Calendar deletes an event: the row stays, hidden everywhere
        ];
        foreach ($minus as $table => $gone) {
            $this->assertSame($before[$table] - $gone, $after[$table], $table);
        }

        // The project's tasks stay, filed nowhere; the one that was also in the other project stays filed there.
        foreach (['t1', 't2', 't3', 't5'] as $name) {
            $this->assertSame(0, DB::table('task_management_project_tasks')->where('project_id', $this->p)->where('task_id', $this->id[$name])->count(), "{$name}: no longer filed in the deleted project");
            $this->assertNull($this->taskRow($this->id[$name])->deleted_at, "{$name}: still a live task");
        }
        $this->assertSame([$this->q], DB::table('task_management_project_tasks')->where('task_id', $this->id['t3'])->pluck('project_id')->map(fn ($v) => (int) $v)->all(), 'the shared task is still in the other project');
        $this->assertSame($otherLinksBefore, DB::table('task_management_project_tasks')->where('project_id', $this->q)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'the other project\'s links are untouched');

        // Dependencies: the two of the project are gone, the three that are not are untouched.
        $this->assertEqualsCanonicalizing([$this->id['d3'], $this->id['d4'], $this->id['d5']], DB::table('task_management_dependencies')->pluck('id')->map(fn ($v) => (int) $v)->all());

        // Under a workstream: the other project's checkpoint and risk survive.
        $this->assertSame(['Kept checkpoint'], DB::table('task_management_workstream_checkpoints')->pluck('name')->all());
        $this->assertSame(['Kept risk'], DB::table('task_management_workstream_risks')->pluck('title')->all());
        $this->assertSame([$this->id['wq']], DB::table('task_management_workstreams')->pluck('id')->map(fn ($v) => (int) $v)->all());

        // Events: removed the Calendar's way (soft delete + the series), the others untouched.
        foreach (['e1', 'e2', 'e6a', 'e6b'] as $name) {
            $row = $this->row('task_management_calendar_events', $this->id[$name]);
            $this->assertNotNull($row->deleted_at, "{$name}: removed");
            $this->assertSame($this->admin, (int) $row->updated_by, "{$name}: by the person who deleted the project");
        }
        foreach (['e3', 'e4', 'e4b'] as $name) {
            $this->assertNull($this->row('task_management_calendar_events', $this->id[$name])->deleted_at, "{$name}: stays");
        }
        $this->assertSame('2026-12-01 00:00:00', (string) $this->row('task_management_calendar_events', $this->id['e5'])->deleted_at, 'an event that was already deleted is not touched again');
        $this->assertSame([$this->id['r2']], DB::table('task_management_calendar_recurrences')->pluck('id')->map(fn ($v) => (int) $v)->all(), 'the repeat rule of the removed series is gone, the other series keeps its own');
        $this->assertSame([$this->id['e4'], $this->id['e4b']], DB::table('task_management_calendar_occurrences')->orderBy('entry_id')->pluck('entry_id')->map(fn ($v) => (int) $v)->all());

        // Backlog: the project's three (one soft-deleted already) are gone; the other project's and the unfiled idea stay.
        $this->assertEqualsCanonicalizing(['Other project idea', 'Unfiled idea'], DB::table('task_management_backlog_items')->pluck('title')->all());

        // A second call is "not found": the project is gone.
        $this->deleteProject($this->p, $this->admin)->assertStatus(404)->assertJsonPath('message', 'Project not found.');
    }

    public function test_a_project_with_nothing_under_it_is_deleted_and_says_so_in_zeros(): void
    {
        $empty = $this->project(['name' => 'Empty', 'code' => 'PRJ-EMP-01', 'created_by' => $this->admin]);

        $response = $this->deleteProject($empty, $this->admin);

        $response->assertOk();
        $this->assertSame(0, $response->json('data.tasks_kept'));
        $this->assertSame(1, $response->json('data.deleted.project'));
        $this->assertSame(0, array_sum($response->json('data.deleted')) - 1, 'nothing else was there');
        $this->assertNull(DB::table('task_management_projects')->where('id', $empty)->first());
    }

    // ── who may, and which project ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_project_and_another_years_project_are_not_found_and_nothing_changes(): void
    {
        $before = $this->counts();

        // Olive is the privileged person of ANOTHER organisation: the project is not hers to know about.
        $this->deleteProject($this->p, $this->olive)->assertStatus(404)->assertJsonPath('message', 'Project not found.');
        // The same organisation, but the caller is looking at another school year.
        $this->deleteProject($this->p, $this->admin, '2024')->assertStatus(404);
        // An id that never existed.
        $this->deleteProject(987654, $this->admin)->assertStatus(404);

        $this->assertSame($before, $this->counts(), 'nothing was deleted');
    }

    public function test_only_the_creator_manager_or_sponsor_with_the_privileged_route_may_delete_as_for_archive(): void
    {
        $before = $this->counts();

        // Privileged, but not the creator, the manager or the sponsor of this project: canManage says no.
        $mine = $this->project(['name' => 'Not hana\'s', 'code' => 'PRJ-NOH-01', 'created_by' => $this->admin, 'manager_id' => $this->pm, 'sponsor_id' => $this->sponsor]);
        $this->deleteProject($mine, $this->hana)->assertStatus(403)->assertJsonPath('message', 'You cannot delete this project.');
        // The manager and the sponsor have a plain role: the route's own door (task.permission:project.manage) stops them, as it stops archive.
        foreach ([$this->pm, $this->sponsor, $this->bob, $this->plain] as $person) {
            $this->deleteProject($mine, $person)->assertStatus(403)->assertJsonPath('message', 'You do not have permission to perform this action.');
        }
        $this->assertNotNull(DB::table('task_management_projects')->where('id', $mine)->first());
        $this->assertSame($before['task_management_projects'] + 1, $this->counts()['task_management_projects']);
        $this->assertSame($before['task_management_project_tasks'], $this->counts()['task_management_project_tasks']);

        // The same rule as archive, on the same project: the answers are the same.
        $this->api('PATCH', "task-management/projects/{$mine}/archive", $this->hana)->assertStatus(403)->assertJsonPath('message', 'You cannot archive this project.');
        // And the one who passes both doors may.
        $this->deleteProject($mine, $this->admin)->assertOk();
        $this->assertNull(DB::table('task_management_projects')->where('id', $mine)->first());
    }

    // ── all or nothing ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_failure_half_way_takes_everything_back(): void
    {
        // The statement that deletes the risks of the workstreams fails (the table is gone): everything the request had already deleted before it must come back.
        $before = $this->counts();
        Schema::drop('task_management_workstream_risks');
        unset($before['task_management_workstream_risks']);

        $response = $this->deleteProject($this->p, $this->admin);

        $this->assertSame(500, $response->status());
        $after = $this->counts();
        unset($after['task_management_workstream_risks']);
        $this->assertSame($before, $after, 'one transaction: the dependencies and milestones that were deleted first are back, and so is every other row');
        $this->assertNotNull(DB::table('task_management_projects')->where('id', $this->p)->first());
        $this->assertSame(0, DB::table('task_management_calendar_events')->whereNotNull('deleted_at')->where('id', $this->id['e1'])->count());
    }
}
