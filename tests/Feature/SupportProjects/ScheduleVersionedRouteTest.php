<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * WP-A5: the additions of CONTRACT D5 to `PUT /api/task-management/workspace/{id}/schedule`, one scenario of section 4 per test (DT-01 .. DT-13, DT-18, DT-23, DT-25, and the dependency
 * states DT-14 and DT-15 as the move answers them).
 *
 * A request with `via` or `expected` is a VERSIONED one (the Gantt). Every test reads the stored task row and the stored events, not only the status: what was written, what was NOT written
 * after a refusal (the dates, the other task, the event table), and what the event says about before and after. The Calendar's own requests (no `via`, no `expected`) are pinned by
 * ScheduleRouteCharacterisationTest and must not change; the last tests here prove the old route is still the old route next to the new one.
 */
class ScheduleVersionedRouteTest extends TestCase
{
    use SupportProjectsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function move(int $taskId, int $as, array $body)
    {
        return $this->api('PUT', "task-management/workspace/{$taskId}/schedule", $as, $body);
    }

    private function gantt(array $body): array
    {
        return $body + ['via' => 'gantt'];
    }

    /** @return array<string,mixed> */
    private function dates(int $taskId): array
    {
        $row = $this->taskRow($taskId);

        return ['start' => $row->planned_start_date, 'due' => $row->task_date, 'time_start' => $row->time_start, 'time_end' => $row->time_end];
    }

    // ── DT-01 .. DT-07: what a move writes ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_dt01_a_due_only_task_moved_by_some_days_changes_only_its_due_date_and_leaves_one_event_with_before_and_after(): void
    {
        $id = $this->task(['task_date' => '2026-12-18', 'planned_start_date' => null, 'time_start' => '10:00', 'time_end' => '11:00']);

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-22']))->assertOk()
            ->assertJsonPath('data.schedule.due_date', '2026-12-22')->assertJsonPath('data.schedule.planned_start_date', null);

        $this->assertSame(['start' => null, 'due' => '2026-12-22', 'time_start' => '10:00', 'time_end' => '11:00'], $this->dates($id), 'the start is not invented and the time of day is untouched');
        $this->assertSame($this->ann, (int) $this->taskRow($id)->updated_by);

        $events = $this->eventsOf($id);
        $this->assertCount(1, $events);
        $payload = $events[0]['payload'];
        $this->assertSame('2026-12-18', $payload['before']['task_date']);
        $this->assertNull($payload['before']['planned_start_date']);
        $this->assertSame('2026-12-22', $payload['after']['task_date'], 'the new value is in the event (SP-27)');
        $this->assertNull($payload['after']['planned_start_date']);
        $this->assertSame('gantt', $payload['via']);
        $this->assertSame('planned_start -, due 2026-12-18, estimated -h, via gantt', $payload['before']['detail']);
    }

    public function test_dt02_a_task_with_a_start_and_a_due_date_moved_by_the_same_days_keeps_its_length(): void
    {
        $id = $this->task(['planned_start_date' => '2026-12-16', 'task_date' => '2026-12-18']);

        $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-23', 'due_date' => '2026-12-25']))->assertOk();

        $this->assertSame(['start' => '2026-12-23', 'due' => '2026-12-25', 'time_start' => null, 'time_end' => null], $this->dates($id));
        $payload = $this->eventsOf($id)[0]['payload'];
        $this->assertSame(['2026-12-16', '2026-12-18'], [$payload['before']['planned_start_date'], $payload['before']['task_date']]);
        $this->assertSame(['2026-12-23', '2026-12-25'], [$payload['after']['planned_start_date'], $payload['after']['task_date']]);
    }

    public function test_dt03_resizing_the_end_works_and_an_end_before_the_start_is_refused_with_nothing_written(): void
    {
        $id = $this->task(['planned_start_date' => '2026-12-16', 'task_date' => '2026-12-18']);

        $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-16', 'due_date' => '2026-12-27']))->assertOk();
        $this->assertSame(['start' => '2026-12-16', 'due' => '2026-12-27', 'time_start' => null, 'time_end' => null], $this->dates($id));

        // The end dragged to before the start, the start sent unchanged.
        $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-16', 'due_date' => '2026-12-10']))->assertStatus(422)
            ->assertJsonPath('message', 'The start date cannot be after the due date.');
        // The end alone dragged to before the STORED start.
        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-10']))->assertStatus(422)->assertJsonPath('message', 'The start date cannot be after the due date.');

        $this->assertSame(['start' => '2026-12-16', 'due' => '2026-12-27', 'time_start' => null, 'time_end' => null], $this->dates($id));
        $this->assertCount(1, $this->eventsOf($id), 'only the move that happened left an event');
    }

    public function test_dt04_resizing_the_start_works_and_a_start_after_the_stored_due_date_is_refused(): void
    {
        $id = $this->task(['planned_start_date' => '2026-12-16', 'task_date' => '2026-12-24']);

        $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-20']))->assertOk();
        $this->assertSame('2026-12-20', $this->taskRow($id)->planned_start_date);
        $this->assertSame('2026-12-24', $this->taskRow($id)->task_date, 'the due date did not move');

        $response = $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-30']));
        $response->assertStatus(422)->assertJsonPath('message', 'The start date cannot be after the due date.');
        $this->assertNotNull($response->json('errors.planned_start_date'));
        $this->assertSame('2026-12-20', $this->taskRow($id)->planned_start_date);
    }

    public function test_dt05_the_left_handle_of_a_due_only_task_adds_a_start_date_and_leaves_the_due_date(): void
    {
        $id = $this->task(['task_date' => '2026-12-24', 'planned_start_date' => null]);

        $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-21']))->assertOk();

        $this->assertSame(['start' => '2026-12-21', 'due' => '2026-12-24', 'time_start' => null, 'time_end' => null], $this->dates($id), 'a bar of four days appears; the deadline is where it was');
        $payload = $this->eventsOf($id)[0]['payload'];
        $this->assertNull($payload['before']['planned_start_date']);
        $this->assertSame('2026-12-21', $payload['after']['planned_start_date']);
    }

    public function test_a_one_day_task_whose_start_is_its_due_date_is_allowed_both_ways_because_the_real_data_is_full_of_them(): void
    {
        $id = $this->task(['planned_start_date' => null, 'task_date' => '2026-12-18']);

        $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-18']))->assertOk();   // the left handle dropped on the due day
        $this->assertSame(['start' => '2026-12-18', 'due' => '2026-12-18', 'time_start' => null, 'time_end' => null], $this->dates($id));
        $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-22', 'due_date' => '2026-12-22']))->assertOk();
        $this->assertSame(['start' => '2026-12-22', 'due' => '2026-12-22', 'time_start' => null, 'time_end' => null], $this->dates($id));
        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-21']))->assertStatus(422);   // one day before the stored start: refused
        $this->assertSame('2026-12-22', $this->taskRow($id)->task_date);
    }

    public function test_dt06_a_start_after_the_due_date_in_one_request_is_refused_and_nothing_is_written(): void
    {
        $id = $this->task(['planned_start_date' => '2026-12-16', 'task_date' => '2026-12-18']);

        $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-25', 'due_date' => '2026-12-20']))->assertStatus(422)
            ->assertJsonPath('message', 'The start date cannot be after the due date.');

        $this->assertSame(['start' => '2026-12-16', 'due' => '2026-12-18', 'time_start' => null, 'time_end' => null], $this->dates($id));
        $this->assertSame([], $this->eventsOf($id));
        $this->assertNull($this->taskRow($id)->updated_by);
    }

    public function test_dt07_a_timed_task_moved_by_date_keys_only_keeps_its_time_of_day(): void
    {
        $id = $this->task(['task_date' => '2026-12-18', 'time_start' => '10:00', 'time_end' => '11:00']);

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-21']))->assertOk()
            ->assertJsonPath('data.schedule.time_start', '10:00')->assertJsonPath('data.schedule.time_end', '11:00');

        $this->assertSame(['start' => null, 'due' => '2026-12-21', 'time_start' => '10:00', 'time_end' => '11:00'], $this->dates($id));
    }

    // ── DT-08 .. DT-13: who may, and what is never moved ─────────────────────────────────────────────────────────────────────────────────

    public function test_dt08_a_person_who_is_neither_assignee_giver_creator_privileged_nor_a_project_authority_is_refused(): void
    {
        $project = $this->project(['manager_id' => $this->pm]);
        $id = $this->task();
        $this->fileTask($project, $id);

        foreach ([$this->bob => 'a colleague', $this->member => 'a member of the project', $this->cat => 'the assignee\'s manager'] as $user => $who) {
            $this->addMemberOnce($project, $user);
            $this->move($id, $user, $this->gantt(['due_date' => '2026-12-30']))->assertStatus(403)
                ->assertExactJson(['status' => 0, 'message' => 'You can change a task only if it is yours, you gave it, or you created it.']);
        }

        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date, 'nothing moved');
        $this->assertSame([], $this->eventsOf($id));
    }

    public function test_dt09_the_creator_manager_or_sponsor_of_a_live_project_that_holds_the_task_may_move_it_and_nobody_else_on_the_project(): void
    {
        $project = $this->project(['created_by' => $this->plain, 'manager_id' => $this->pm, 'sponsor_id' => $this->sponsor]);
        $this->addMember($project, $this->member);
        $id = $this->task();
        $this->fileTask($project, $id);

        $day = 18;
        foreach (['creator' => $this->plain, 'manager' => $this->pm, 'sponsor' => $this->sponsor] as $role => $user) {
            $to = '2026-12-' . ++$day;
            $this->move($id, $user, $this->gantt(['due_date' => $to]))->assertOk();
            $this->assertSame($to, $this->taskRow($id)->task_date, "the project's {$role} moved it");
            $this->assertSame($user, (int) $this->taskRow($id)->updated_by);
        }

        $this->move($id, $this->member, $this->gantt(['due_date' => '2026-12-30']))->assertStatus(403);
        $this->assertSame('2026-12-21', $this->taskRow($id)->task_date, 'a plain member of the team may not');

        // The Edit modal's own route asks the same question (one rule): the manager may save the task there too.
        $this->api('PUT', "task-management/legacy-tasks/{$id}", $this->pm, ['title' => 'Renamed by the manager', 'due_date' => '2026-12-22', 'assignee_id' => $this->ann])->assertOk();
        $this->assertSame('Renamed by the manager', $this->taskRow($id)->task_title);
        $this->api('PUT', "task-management/legacy-tasks/{$id}", $this->member, ['title' => 'Renamed by a member', 'due_date' => '2026-12-22', 'assignee_id' => $this->ann])->assertStatus(403);
        $this->assertSame('Renamed by the manager', $this->taskRow($id)->task_title);
    }

    public function test_dt09_the_authority_is_only_over_a_project_that_is_live_of_this_year_and_holds_this_task(): void
    {
        $archived = $this->project(['manager_id' => $this->pm, 'status' => 'ARCHIVED', 'archived_at' => now()]);
        $lastYear = $this->project(['manager_id' => $this->pm, 'syear' => '2024']);
        $other = $this->project(['manager_id' => $this->pm]);   // live, this year, but does not hold the task
        // The archive route sets BOTH markers (status and archived_at), but an older row or another writer can set one: each must stop the authority on its own (found by the
        // mutation proof of 16 Dec 2026: removing either check alone was not caught while every fixture set both).
        $archivedByDateOnly = $this->project(['manager_id' => $this->pm, 'status' => 'IN PROGRESS', 'archived_at' => now()]);
        $archivedByStatusOnly = $this->project(['manager_id' => $this->pm, 'status' => 'ARCHIVED', 'archived_at' => null]);
        $archivedOnly = $this->task();
        $lastYearOnly = $this->task();
        $unfiled = $this->task();
        $byDate = $this->task();
        $byStatus = $this->task();
        $this->fileTask($archived, $archivedOnly);
        $this->fileTask($lastYear, $lastYearOnly);
        $this->fileTask($other, $this->task());
        $this->fileTask($archivedByDateOnly, $byDate);
        $this->fileTask($archivedByStatusOnly, $byStatus);

        foreach ([
            $archivedOnly => 'an archived project', $lastYearOnly => 'a project of another school year', $unfiled => 'no project at all',
            $byDate => 'a project archived by its date only', $byStatus => 'a project archived by its status only',
        ] as $task => $why) {
            $this->move($task, $this->pm, $this->gantt(['due_date' => '2026-12-30']))->assertStatus(403);
            $this->assertSame('2026-12-18', $this->taskRow($task)->task_date, $why);
        }
    }

    public function test_dt09_a_project_of_another_organisation_gives_no_authority(): void
    {
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T, 'manager_id' => $this->bob]);
        $id = $this->task();
        $this->fileTask($theirs, $id);   // a link that points across the boundary

        $this->move($id, $this->bob, $this->gantt(['due_date' => '2026-12-30']))->assertStatus(403);
        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date);
    }

    public function test_dt09_a_projects_table_without_a_column_the_authority_check_reads_gives_no_authority_and_no_error(): void
    {
        // Found by the neighbouring suite SupportQueueAndProjectLinkTest (28 Sept fixture: a projects table with no `archived_at`): the check answered 500 there. It must answer "no project grants anything".
        $project = $this->project(['manager_id' => $this->pm]);
        $held = $this->task();
        $this->fileTask($project, $held);
        $this->move($held, $this->pm, $this->gantt(['due_date' => '2026-12-22']))->assertOk();   // the control: with every column present the manager may
        $this->assertSame('2026-12-22', $this->taskRow($held)->task_date);

        Schema::table('task_management_projects', fn ($table) => $table->dropColumn('archived_at'));
        SupportProjects::forget();

        $this->move($held, $this->pm, $this->gantt(['due_date' => '2026-12-30']))->assertStatus(403);
        $this->assertSame('2026-12-22', $this->taskRow($held)->task_date, 'nothing moved');
        $this->move($held, $this->ann, $this->gantt(['due_date' => '2026-12-30']))->assertOk();
        $this->assertSame('2026-12-30', $this->taskRow($held)->task_date, 'the assignee still may');
    }

    public function test_dt10_an_ongoing_responsibility_is_refused_before_anything_is_written(): void
    {
        config(['task_links.enabled' => true, 'task_link_sources.organization.nature' => 'ongoing']);
        LinkedTaskService::forgetTableCache();
        $id = $this->task(['task_date' => null]);
        $this->link($id, 'organization');

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-30']))->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'This is an ongoing responsibility, so it has no due date.']);

        $this->assertNull($this->taskRow($id)->task_date);
        $this->assertSame([], $this->eventsOf($id));
    }

    public function test_dt11_a_date_that_belongs_to_a_calendar_event_is_refused_with_the_existing_sentence(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $id = $this->task(['task_date' => '2026-12-18']);
        $this->link($id, 'calendar_event', 4001);

        $response = $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-30']));

        $response->assertStatus(422);
        $this->assertStringContainsString('Change it there, and the task follows.', (string) $response->json('message'));
        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date);
        $this->assertSame([], $this->eventsOf($id));
    }

    public function test_dt12_a_ticket_task_can_be_moved_because_the_task_owns_the_date_but_not_re_titled(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $id = $this->task(['task_date' => '2026-12-18', 'task_title' => '[TKT-0001] Cannot log in']);
        $this->link($id, 'ticket', 9001);

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-24']))->assertOk();

        $this->assertSame('2026-12-24', $this->taskRow($id)->task_date);
        $this->assertSame('[TKT-0001] Cannot log in', $this->taskRow($id)->task_title);
        $this->assertNotNull(app(LinkedTaskService::class)->sourceOwnedRefusal($this->T, $id, ['task_title' => 'Something else']), 'the title stays locked to the ticket');
    }

    public function test_dt13_a_completed_task_is_refused_from_the_gantt_but_the_calendar_still_moves_it_as_it_always_did(): void
    {
        $id = $this->task(['status' => 'COMPLETED', 'task_date' => '2026-12-18']);

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-30']))->assertStatus(422)->assertJsonPath('message', 'This task is completed. Reopen it first.');
        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date);
        $this->assertSame([], $this->eventsOf($id));

        $this->move($id, $this->ann, ['due_date' => '2026-12-30'])->assertOk();   // no via: the old route
        $this->assertSame('2026-12-30', $this->taskRow($id)->task_date);

        // A versioned request that carries no date at all is not a re-plan: hours on a completed task are not refused here.
        $this->move($id, $this->ann, $this->gantt(['remaining_hours' => 0]))->assertOk();
    }

    // ── DT-14 / DT-15: a move shows the damage and writes nothing else ───────────────────────────────────────────────────────────────────

    public function test_dt14_moving_a_predecessor_past_its_successors_start_makes_the_edge_violated_and_writes_no_other_task(): void
    {
        $pred = $this->task(['task_title' => 'Predecessor', 'planned_start_date' => '2026-12-14', 'task_date' => '2026-12-16']);
        $succ = $this->task(['task_title' => 'Successor', 'planned_start_date' => '2026-12-17', 'task_date' => '2026-12-22', 'updated_by' => null]);
        $edge = $this->dependency($pred, $succ, 'FS', 0);
        $successorBefore = (array) $this->taskRow($succ);

        $response = $this->move($pred, $this->ann, $this->gantt(['planned_start_date' => '2026-12-14', 'due_date' => '2026-12-19', 'include' => 'dependencies']));

        $response->assertOk();
        $this->assertSame([[
            'id' => (string) $edge, 'type' => 'FS', 'lag_days' => 0, 'predecessor' => (string) $pred, 'successor' => (string) $succ, 'state' => 'violated', 'implied_date' => '2026-12-20',
        ]], $response->json('data.dependencies'));
        $this->assertSame($successorBefore, (array) $this->taskRow($succ), 'the successor was not touched: a date is never rewritten silently');
        $this->assertSame([], $this->eventsOf($succ));
    }

    public function test_dt15_an_edge_between_due_only_tasks_is_incomplete_unless_the_successor_is_due_before_the_predecessor(): void
    {
        $pred = $this->task(['planned_start_date' => null, 'task_date' => '2026-12-16']);
        $same = $this->task(['planned_start_date' => null, 'task_date' => '2026-12-18']);
        $earlier = $this->task(['planned_start_date' => null, 'task_date' => '2026-12-10']);
        $this->dependency($pred, $same, 'FS', 0);
        $this->dependency($pred, $earlier, 'FS', 0);

        $none = $this->move($pred, $this->ann, $this->gantt(['due_date' => '2026-12-18', 'include' => 'dependencies']))->assertOk()->json('data.dependencies');

        $this->assertSame(['incomplete', 'violated'], array_column($none, 'state'), 'same day = incomplete; the successor due before the predecessor = violated');
        $this->assertSame(['2026-12-19', '2026-12-19'], array_column($none, 'implied_date'));
    }

    // ── DT-18, DT-23: a stale write ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_dt18_a_stale_version_is_refused_with_409_the_current_dates_and_who_changed_them_and_nothing_is_written(): void
    {
        $id = $this->task(['planned_start_date' => '2026-12-20', 'task_date' => '2026-12-24', 'updated_by' => $this->bob, 'updated_at' => '2026-12-16 08:59:30']);

        $response = $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-21', 'due_date' => '2026-12-25', 'expected' => ['planned_start_date' => '2026-12-16', 'due_date' => '2026-12-18']]));

        $response->assertStatus(409)->assertJsonPath('status', 0)->assertJsonPath('code', 'schedule_changed');
        $this->assertSame('Bob Colleague changed the dates of this task while you were working on it.', $response->json('message'));
        $this->assertSame([
            'planned_start_date' => '2026-12-20', 'due_date' => '2026-12-24', 'updated_by_name' => 'Bob Colleague', 'updated_at' => '2026-12-16T08:59:30+00:00',
        ], $response->json('current'));
        $this->assertSame(['start' => '2026-12-20', 'due' => '2026-12-24', 'time_start' => null, 'time_end' => null], $this->dates($id));
        $this->assertSame($this->bob, (int) $this->taskRow($id)->updated_by, 'not even updated_by moved');
        $this->assertSame([], $this->eventsOf($id));
    }

    public function test_the_version_of_a_due_only_task_matches_on_null_and_a_wrong_null_does_not(): void
    {
        $id = $this->task(['planned_start_date' => null, 'task_date' => '2026-12-18']);

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-19', 'expected' => ['planned_start_date' => '2026-12-17', 'due_date' => '2026-12-18']]))->assertStatus(409);
        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date);

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-19', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-18']]))->assertOk();
        $this->assertSame('2026-12-19', $this->taskRow($id)->task_date, 'null equals null');

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-20', 'expected' => ['planned_start_date' => null, 'due_date' => null]]))->assertStatus(409);
        $this->assertSame('2026-12-19', $this->taskRow($id)->task_date, 'a date is not null');
    }

    public function test_dt23_two_people_who_read_the_same_version_in_the_same_second_get_one_success_and_one_409(): void
    {
        $id = $this->task(['planned_start_date' => null, 'task_date' => '2026-12-18']);
        $version = ['planned_start_date' => null, 'due_date' => '2026-12-18'];

        $first = $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-22', 'expected' => $version]));
        $second = $this->move($id, $this->dan, $this->gantt(['due_date' => '2026-12-25', 'expected' => $version]));   // the same frozen clock: the same second

        $first->assertOk();
        $second->assertStatus(409)->assertJsonPath('code', 'schedule_changed');
        $this->assertSame('2026-12-22', $this->taskRow($id)->task_date, 'the first writer stands');
        $this->assertSame($this->ann, (int) $this->taskRow($id)->updated_by);
        $this->assertSame('Ann Assignee', $second->json('current.updated_by_name'), 'the second is told who got there first');
        $this->assertCount(1, $this->eventsOf($id), 'exactly one move was recorded');
    }

    public function test_a_second_move_with_the_new_version_goes_through(): void
    {
        $id = $this->task(['planned_start_date' => null, 'task_date' => '2026-12-18']);
        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-22', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-18']]))->assertOk();

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-26', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-22']]))->assertOk();

        $this->assertSame('2026-12-26', $this->taskRow($id)->task_date);
        $this->assertCount(2, $this->eventsOf($id));
    }

    public function test_a_version_is_checked_without_via_too_and_must_name_both_dates(): void
    {
        $id = $this->task(['planned_start_date' => null, 'task_date' => '2026-12-18']);

        $this->move($id, $this->ann, ['due_date' => '2026-12-22', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-01']])->assertStatus(409);
        $this->move($id, $this->ann, ['due_date' => '2026-12-22', 'expected' => ['due_date' => '2026-12-18']])->assertStatus(422)
            ->assertJsonPath('message', 'The version must carry both planned_start_date and due_date.');
        $this->move($id, $this->ann, ['due_date' => '2026-12-22', 'expected' => 'yesterday'])->assertStatus(422);
        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date);

        // `expected` alone is versioned: the event carries the new value even without a via.
        $this->move($id, $this->ann, ['due_date' => '2026-12-22', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-18']])->assertOk();
        $payload = $this->eventsOf($id)[0]['payload'];
        $this->assertSame('2026-12-22', $payload['after']['task_date']);
        $this->assertArrayNotHasKey('via', $payload);
    }

    // ── DT-25: date-only ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_dt25_a_gantt_request_with_a_datetime_is_refused_and_the_old_route_is_as_permissive_as_ever(): void
    {
        $id = $this->task(['task_date' => '2026-12-18']);

        foreach (['2026-12-18T18:30:00.000Z', '2026-12-19 10:00:00', '19/12/2026', 'tomorrow'] as $bad) {
            $this->move($id, $this->ann, $this->gantt(['due_date' => $bad]))->assertStatus(422);
        }
        $this->move($id, $this->ann, $this->gantt(['planned_start_date' => '2026-12-17T18:30:00.000Z']))->assertStatus(422);
        $this->assertSame(['start' => null, 'due' => '2026-12-18', 'time_start' => null, 'time_end' => null], $this->dates($id));
        $this->assertSame([], $this->eventsOf($id));

        // A request without via keeps today's validator (the characterisation test pins its sentences): it accepts a date string the way it always did.
        $this->move($id, $this->ann, ['due_date' => '2026-12-19 10:00:00'])->assertOk();
    }

    public function test_via_is_a_word_and_is_recorded_as_given(): void
    {
        $id = $this->task();

        $this->move($id, $this->ann, ['due_date' => '2026-12-19', 'via' => 'Gantt UI!'])->assertStatus(422);
        $this->move($id, $this->ann, ['due_date' => '2026-12-19', 'via' => str_repeat('a', 21)])->assertStatus(422);
        $this->assertSame([], $this->eventsOf($id));

        $this->move($id, $this->ann, ['due_date' => '2026-12-19', 'via' => 'calendar'])->assertOk();
        $this->assertSame('calendar', $this->eventsOf($id)[0]['payload']['via']);
    }

    public function test_a_versioned_move_carries_the_reminder_to_the_new_day_like_the_old_route(): void
    {
        $id = $this->task(['task_date' => '2026-12-18']);
        $reminder = DB::table('task_management_calendar_reminders')->insertGetId([
            'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'entry_type' => 'TASK', 'entry_id' => $id, 'user_id' => $this->ann, 'minutes_before' => 60, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('task_management_calendar_reminder_deliveries')->insert(['reminder_id' => $reminder, 'fire_at' => '2026-12-17 22:59:59', 'status' => 'pending', 'created_at' => now()]);

        $this->move($id, $this->ann, $this->gantt(['due_date' => '2026-12-22']))->assertOk();

        $this->assertSame('2026-12-22 22:59:59', DB::table('task_management_calendar_reminder_deliveries')->where('reminder_id', $reminder)->value('fire_at'));
    }

    public function test_the_old_route_next_to_the_new_one_still_records_a_before_only_event(): void
    {
        $id = $this->task(['task_date' => '2026-12-18']);

        $this->move($id, $this->ann, ['due_date' => '2026-12-19'])->assertOk();

        $payload = $this->eventsOf($id)[0]['payload'];
        $this->assertSame(['event', 'before'], array_keys($payload), 'no after, no via: the Calendar path is untouched');
        $this->assertSame(['status', 'task_allocated_to', 'task_date', 'approve_status', 'detail'], array_keys($payload['before']));
    }

    private function addMemberOnce(int $project, int $user): void
    {
        if (! DB::table('task_management_project_members')->where('project_id', $project)->where('user_id', $user)->exists()) {
            $this->addMember($project, $user);
        }
    }
}
