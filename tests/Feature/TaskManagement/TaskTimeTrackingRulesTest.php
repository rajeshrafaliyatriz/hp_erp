<?php

namespace Tests\Feature\TaskManagement;

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\TaskReadersWorld;
use Tests\TestCase;

/**
 * The time tracking button of a task (Chain C2 / W8, 25 Dec 2026): who may start and stop a timer, who may read the entries, and what a stop writes.
 *
 * Through the real routes with real Sanctum tokens, in the in-memory world the task reader tests share (tests/Feature/TaskReadersWorld.php). Ann is the assignee, Dan gave her the
 * work, Cat is her direct manager, Bob is a colleague who has nothing to do with it, Ada is an administrator and Olive works in another organisation. Today is 8 Dec 2026, 09:00.
 *
 *   start   the assignee or an administrator; not on a completed task; one timer per person per task
 *   stop    the same people, and whoever has a timer of their own running on the task; never somebody else's timer; never a task of another organisation
 *   list    only the people who may open the task; the total is of every entry
 */
class TaskTimeTrackingRulesTest extends TestCase
{
    use TaskReadersWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReadersWorld();

        // As database/migrations/2026_08_04_140000_create_task_management_support_tables.php shapes it.
        Schema::dropIfExists('task_management_time_entries');
        Schema::create('task_management_time_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('started_at');
            $t->timestamp('ended_at')->nullable();
            $t->unsignedInteger('minutes')->nullable();
            $t->timestamp('created_at');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('task_management_time_entries');
        $this->tearDownReadersWorld();
        parent::tearDown();
    }

    private function start(int $taskId, int $as)
    {
        return $this->api('POST', "workspace/{$taskId}/time-entries/start", $as);
    }

    private function stop(int $taskId, int $as)
    {
        return $this->api('POST', "workspace/{$taskId}/time-entries/stop", $as);
    }

    private function list(int $taskId, int $as)
    {
        return $this->api('GET', "workspace/{$taskId}/time-entries", $as);
    }

    /** @return list<object> */
    private function entries(int $taskId): array
    {
        return DB::table('task_management_time_entries')->where('task_id', $taskId)->orderBy('id')->get()->all();
    }

    private function entry(int $taskId, int $user, ?string $startedAt, ?string $endedAt = null, ?int $minutes = null, int $tenant = 1): int
    {
        return (int) DB::table('task_management_time_entries')->insertGetId([
            'sub_institute_id' => $tenant, 'task_id' => $taskId, 'user_id' => $user,
            'started_at' => $startedAt ?? '2026-12-08 08:00:00', 'ended_at' => $endedAt, 'minutes' => $minutes, 'created_at' => '2026-12-08 08:00:00',
        ]);
    }

    private function hours(int $taskId): ?float
    {
        $value = DB::table('task')->where('id', $taskId)->value('actual_hours');

        return $value === null ? null : (float) $value;
    }

    // ── the whole run ────────────────────────────────────────────────────────────

    public function test_the_assignee_starts_and_stops_a_timer_and_the_minutes_roll_up_into_the_tasks_actual_hours(): void
    {
        $task = $this->task();

        $started = $this->start($task, $this->ann);
        $started->assertStatus(201);
        $this->assertSame('2026-12-08T09:00:00+00:00', $started->json('data.started_at'), 'with its offset, so the browser reads the same moment');

        $running = $this->list($task, $this->ann);
        $running->assertOk();
        $this->assertSame((string) $started->json('data.id'), $running->json('data.running.id'), 'the person who started it is told it is running');
        $this->assertTrue($running->json('data.entries.0.running'));
        $this->assertSame(0, $running->json('data.total_minutes'));

        Carbon::setTestNow('2026-12-08 09:25:40');
        $stopped = $this->stop($task, $this->ann);
        $stopped->assertOk();
        $this->assertSame(26, $stopped->json('data.minutes'), '25 min 40 s is 26 whole minutes');

        $row = $this->entries($task)[0];
        $this->assertSame('2026-12-08 09:25:40', (string) $row->ended_at);
        $this->assertSame(26, (int) $row->minutes);
        $this->assertEqualsWithDelta(0.43, $this->hours($task), 0.0001, '26 minutes is 0.43 of an hour, added to the task');

        $after = $this->list($task, $this->ann);
        $this->assertSame(26, $after->json('data.total_minutes'));
        $this->assertNull($after->json('data.running'));

        $this->stop($task, $this->ann)->assertStatus(404);
        $this->assertEqualsWithDelta(0.43, $this->hours($task), 0.0001, 'a second Stop adds nothing');
    }

    public function test_a_stop_adds_to_the_hours_the_task_already_has_and_a_timer_under_a_minute_counts_as_one(): void
    {
        $task = $this->task(['actual_hours' => 1.5]);

        $this->start($task, $this->ann)->assertStatus(201);
        Carbon::setTestNow('2026-12-08 09:00:05');
        $this->stop($task, $this->ann)->assertOk();

        $this->assertSame(1, (int) $this->entries($task)[0]->minutes);
        $this->assertEqualsWithDelta(1.52, $this->hours($task), 0.0001, '1.5 plus the 0.02 of one minute');
    }

    public function test_a_second_start_while_a_timer_runs_is_refused_and_opens_nothing(): void
    {
        $task = $this->task();

        $this->start($task, $this->ann)->assertStatus(201);
        $this->start($task, $this->ann)->assertStatus(409);

        $this->assertCount(1, $this->entries($task), 'one open timer per person per task');
    }

    // ── who may start ────────────────────────────────────────────────────────────

    public function test_only_the_assignee_or_an_administrator_starts_a_timer(): void
    {
        $task = $this->task(['task_allocated' => $this->dan, 'created_by' => $this->dan]);

        foreach (['Dan, who gave the work' => $this->dan, 'Cat, the assignee\'s manager' => $this->cat] as $who => $user) {
            $response = $this->start($task, $user);
            $this->assertSame(403, $response->status(), "{$who} may open the task and may not track time on it");
            $this->assertStringContainsString('assigned', (string) $response->json('message'));
        }
        $this->assertCount(0, $this->entries($task), 'a refusal writes nothing');

        $this->start($task, $this->ann)->assertStatus(201);
        $this->start($task, $this->admin)->assertStatus(201);
        $this->assertCount(2, $this->entries($task), 'the assignee and the administrator each have a timer of their own');
    }

    public function test_somebody_who_cannot_open_the_task_gets_the_answer_a_missing_task_gets(): void
    {
        $task = $this->task();

        $this->start($task, $this->bob)->assertStatus(404);
        $this->start($task, $this->olive)->assertStatus(404);
        $this->assertCount(0, $this->entries($task));
    }

    public function test_a_task_of_another_organisation_is_not_found_even_for_an_administrator_of_this_one(): void
    {
        $theirs = $this->task(['sub_institute_id' => $this->OTHER_T, 'task_allocated' => $this->olive, 'task_allocated_to' => $this->olive, 'created_by' => $this->olive]);

        $this->start($theirs, $this->admin)->assertStatus(404);
        $this->list($theirs, $this->admin)->assertStatus(404);
        $stop = $this->stop($theirs, $this->admin);
        $this->assertSame(404, $stop->status());
        $this->assertSame('Task not found.', $stop->json('message'), 'not "no running timer": the task is not in this organisation');
        $this->assertCount(0, $this->entries($theirs));
    }

    public function test_start_is_refused_on_a_completed_task_and_works_again_once_it_is_reopened(): void
    {
        $task = $this->task(['status' => 'COMPLETED']);

        $refused = $this->start($task, $this->ann);
        $this->assertSame(422, $refused->status());
        $this->assertStringContainsString('completed', (string) $refused->json('message'));
        $this->assertCount(0, $this->entries($task));

        DB::table('task')->where('id', $task)->update(['status' => 'IN-PROGRESS']);
        $this->start($task, $this->ann)->assertStatus(201);
    }

    public function test_a_timer_that_was_running_when_the_task_was_completed_can_still_be_stopped(): void
    {
        $task = $this->task();
        $this->start($task, $this->ann)->assertStatus(201);
        DB::table('task')->where('id', $task)->update(['status' => 'COMPLETED']);

        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->stop($task, $this->ann)->assertOk();

        $this->assertSame(60, (int) $this->entries($task)[0]->minutes);
        $this->assertEqualsWithDelta(1.0, $this->hours($task), 0.0001, 'the hour is not lost because the task was closed first');
    }

    // ── who may stop ─────────────────────────────────────────────────────────────

    public function test_somebody_else_cannot_stop_a_timer_and_the_assignees_timer_keeps_running(): void
    {
        $task = $this->task(['task_allocated' => $this->dan, 'created_by' => $this->dan]);
        $this->start($task, $this->ann)->assertStatus(201);

        $giver = $this->stop($task, $this->dan);
        $this->assertSame(403, $giver->status(), 'the person who gave the work has no timer here and is not the assignee');
        $manager = $this->stop($task, $this->cat);
        $this->assertSame(403, $manager->status());
        $admin = $this->stop($task, $this->admin);
        $this->assertSame(404, $admin->status(), 'an administrator may track time, but has no timer of their own to stop: nobody stops somebody else\'s');

        $rows = $this->entries($task);
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]->ended_at, 'still running');
        $this->assertNull($this->hours($task));
    }

    public function test_the_person_who_was_the_assignee_can_still_stop_the_timer_they_started(): void
    {
        $task = $this->task();
        $this->start($task, $this->ann)->assertStatus(201);
        // The task is handed to Bob while Ann's timer runs (Edit / Reassign).
        DB::table('task')->where('id', $task)->update(['task_allocated_to' => $this->bob]);

        Carbon::setTestNow('2026-12-08 09:30:00');
        $this->stop($task, $this->ann)->assertOk();

        $this->assertSame(30, (int) $this->entries($task)[0]->minutes, 'otherwise the timer would run for good');
    }

    public function test_stop_never_touches_a_task_of_another_organisation(): void
    {
        $theirs = $this->task(['sub_institute_id' => $this->OTHER_T, 'task_allocated' => $this->olive, 'task_allocated_to' => $this->olive, 'created_by' => $this->olive]);
        // What a person who changed organisation could leave behind: their timer, in their own organisation's column, on a task that is somebody else's now.
        $stray = $this->entry($theirs, $this->ann, '2026-12-08 08:00:00');

        $response = $this->stop($theirs, $this->ann);

        $this->assertSame(404, $response->status());
        $this->assertSame('Task not found.', $response->json('message'));
        $this->assertNull(DB::table('task_management_time_entries')->where('id', $stray)->value('ended_at'), 'their timer is not closed');
        $this->assertNull(DB::table('task_management_time_entries')->where('id', $stray)->value('minutes'));
        $this->assertNull($this->hours($theirs), 'and the other organisation\'s task gets no hours');
    }

    // ── who reads the entries ────────────────────────────────────────────────────

    public function test_the_entries_are_for_the_people_who_may_open_the_task(): void
    {
        $task = $this->task(['task_allocated' => $this->dan, 'created_by' => $this->dan]);
        $this->entry($task, $this->ann, '2026-12-08 08:00:00', '2026-12-08 08:30:00', 30);

        foreach (['Ann the assignee' => $this->ann, 'Dan who gave it' => $this->dan, 'Cat the manager' => $this->cat, 'Ada the administrator' => $this->admin] as $who => $user) {
            $response = $this->list($task, $user);
            $this->assertSame(200, $response->status(), "{$who} reads the entries");
            $this->assertSame('Ann Assignee', $response->json('data.entries.0.user'), 'the list names who worked');
        }

        $this->assertSame(404, $this->list($task, $this->bob)->status(), 'a colleague with no part in the task');
        $this->assertSame(404, $this->list($task, $this->olive)->status(), 'another organisation');
    }

    public function test_everyone_may_read_the_entries_of_a_task_that_is_on_a_project_of_the_organisation(): void
    {
        $task = $this->task();
        $project = DB::table('task_management_projects')->insertGetId(['name' => 'Move the library', 'sub_institute_id' => $this->T, 'syear' => '2025']);
        DB::table('task_management_project_tasks')->insert(['project_id' => $project, 'task_id' => $task, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(200, $this->list($task, $this->bob)->status(), 'the project\'s Tasks tab already lists it for everybody, as My Tasks does');
    }

    public function test_a_private_task_that_stands_for_a_record_is_not_read_by_the_person_who_gave_it(): void
    {
        $task = $this->crmTask('lead', ['visibility' => 'PRIVATE']);

        $this->assertSame(200, $this->list($task, $this->ann)->status());
        $this->assertSame(200, $this->list($task, $this->admin)->status());
        $this->assertSame(404, $this->list($task, $this->dan)->status(), 'a linked private task is for its assignee and for an administrator only: the rule every task reader applies');
    }

    public function test_the_total_is_of_every_entry_and_not_of_the_hundred_that_are_listed(): void
    {
        $task = $this->task();
        for ($i = 0; $i < 101; $i++) {
            $this->entry($task, $this->ann, '2026-12-08 08:00:00', '2026-12-08 08:01:00', 1);
        }

        $response = $this->list($task, $this->ann);

        $this->assertCount(100, $response->json('data.entries'));
        $this->assertSame(101, $response->json('data.total_minutes'));
    }

    public function test_running_is_the_callers_own_timer_and_nobody_elses(): void
    {
        $task = $this->task();
        $this->start($task, $this->admin)->assertStatus(201);

        $annSees = $this->list($task, $this->ann);
        $this->assertNull($annSees->json('data.running'), 'the administrator\'s timer is not Ann\'s');
        $this->assertTrue($annSees->json('data.entries.0.running'), 'it is in the list, marked running, with the administrator\'s name');
        $this->assertSame('Ada Admin', $annSees->json('data.entries.0.user'));

        $this->assertNotNull($this->list($task, $this->admin)->json('data.running'));
    }

    public function test_no_token_is_a_401(): void
    {
        $task = $this->task();

        $this->json('POST', "/api/task-management/workspace/{$task}/time-entries/start?syear=2025")->assertStatus(401);
        $this->assertCount(0, $this->entries($task));
    }
}
