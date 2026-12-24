<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Onboarding\OnboardingJourneyController;
use App\Http\Controllers\Api\Onboarding\OnboardingTaskController;
use App\Models\auth\tbluserModel;
use App\Models\Onboarding\OnboardingJourney;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskStatusWriter;
use App\Services\Talent\OnboardingJourneyFactory;
use App\Services\Talent\OnboardingTaskLinker;
use App\Services\Tasks\TaskPublisher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * D1 (finish run of 24 Dec 2026, track BE-7): every onboarding task that has an owner is a TASK IN TASK MANAGEMENT for that person, and the two stay in step.
 *
 *   - the mirror: title with the new person's name, the due date of the onboarding task, the owner as assignee, the organisation's school year, a lean description; made ONCE (asking twice
 *     never makes a second task), through TaskPublisher while linked tasks are off (they are off on dev and live) and through LinkedTaskService::ensure (with a `task_links` row) while on;
 *   - completion goes both ways and only a CHANGE is written (no echo): HR completes -> the task completes; the owner finishes it in My Tasks -> the onboarding task completes;
 *   - re-assigning moves the task, taking the owner away or deleting the task releases an OPEN task (a finished one is kept as the record), deleting the journey releases its tasks;
 *   - a person who deleted the task in Task Management does not get it back;
 *   - NOTHING in Task Management can fail a journey: the task stays unowned and the back-fill heals it later; a host that has not got the `task_id` column is left exactly as it was.
 *
 * Real TaskStatusWriter, LinkedTaskService, TaskPublisher, factory and controllers on in-memory tables (Finish7World); the approval chain and the evidence recorder are mocked.
 */
class Finish7OnboardingTaskMirrorTest extends TestCase
{
    use Finish7World;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFinish7World();
        $this->finish7Department('IT', self::IT_HEAD);
    }

    protected function tearDown(): void
    {
        $this->tearDownFinish7World();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $over */
    private function journey(array $over = [], ?int $actor = self::HR): OnboardingJourney
    {
        return app(OnboardingJourneyFactory::class)->create(self::ORG, $actor, $over + [
            'candidate_name' => 'Meera Joshi', 'employee_id' => self::EMPLOYEE, 'manager_id' => self::OFFER_MANAGER, 'position' => 'Senior Accountant', 'joining_date' => '2027-01-05',
        ]);
    }

    private function onboardingTask(int $journeyId, int $index): object
    {
        return $this->finish7Tasks($journeyId)[$index];
    }

    private function taskOf(object $onboardingTask): ?object
    {
        return $onboardingTask->task_id ? DB::table('task')->where('id', $onboardingTask->task_id)->first() : null;
    }

    private function fresh(int $onboardingTaskId): object
    {
        return DB::table('talent_onboarding_tasks')->where('id', $onboardingTaskId)->first();
    }

    private function asUser(string $method, array $body = [], int $as = self::HR): Request
    {
        $token = tbluserModel::findOrFail($as)->createToken('test')->plainTextToken;
        $request = Request::create('/api/onboarding/tasks', $method, $body);
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    private function linkedTasksOn(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
    }

    private function statusChanges(int $taskId): int
    {
        return DB::table('g2g_event')->where('type', 'task.status_changed')->where('entity_type', 'task')->where('entity_id', $taskId)->count();
    }

    // ── the mirror ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_owned_task_has_one_task_for_its_owner_with_the_date_the_school_year_and_a_lean_description(): void
    {
        $journey = $this->journey();
        $tasks = $this->finish7Tasks((int) $journey->id);

        $this->assertCount(15, $tasks);
        $this->assertSame(15, DB::table('task')->count(), 'one task per onboarding task, no more');
        $this->assertCount(15, array_unique(array_map(fn ($t) => (int) $t->task_id, $tasks)), 'every pair has a task of its own');
        $this->assertSame(0, DB::table('task_links')->count(), 'linked tasks are off: no link rows, the onboarding task keeps the id itself');

        $laptop = $tasks[4];
        $task = $this->taskOf($laptop);
        $this->assertSame('Issue laptop and peripherals (Meera Joshi)', $task->task_title);
        $this->assertSame(self::IT_HEAD, (int) $task->task_allocated_to);
        $this->assertSame(self::IT_HEAD, (int) $laptop->owner_id, 'the owner of the onboarding task is the assignee of the task');
        $this->assertSame(self::HR, (int) $task->task_allocated, 'whoever started the journey gives the task');
        $this->assertSame('2027-01-02', substr((string) $task->task_date, 0, 10), 'joining date 5 Jan minus the template offset of 3 days');
        $this->assertSame('2026', $task->SYEAR, 'the academic year of the organisation, never the calendar year');
        $this->assertSame('PENDING', $task->status);
        $this->assertStringContainsString('Onboarding of Meera Joshi (OHB-2026-0001).', $task->task_description);
        $this->assertStringContainsString('Position: Senior Accountant', $task->task_description);
        $this->assertStringContainsString('Joining date: 2027-01-05', $task->task_description);
        $this->assertStringContainsString('Workstream: IT', $task->task_description);
        $this->assertStringNotContainsString('@', $task->task_description, 'no e-mail address, phone number or note travels into a task');
    }

    public function test_with_linked_tasks_on_the_pair_has_a_link_row_and_the_task_screens_name_the_source(): void
    {
        $this->linkedTasksOn();

        $journey = $this->journey();
        $laptop = $this->onboardingTask((int) $journey->id, 4);

        $link = DB::table('task_links')->where('task_id', $laptop->task_id)->first();
        $this->assertSame(15, DB::table('task_links')->count());
        $this->assertSame(['onboarding_task', (int) $laptop->id, self::ORG], [$link->source_type, (int) $link->source_id, (int) $link->sub_institute_id]);

        $chip = app(LinkedTaskService::class)->describe(self::ORG, (int) $laptop->task_id);
        $this->assertSame(['onboarding_task', 'Onboarding task', '/module/talent-management/onboarding', 'action'], [$chip['type'], $chip['label'], $chip['url'], $chip['kind']]);
        $this->assertNotNull(app(LinkedTaskService::class)->assigneeChangeRefusal(self::ORG, (int) $laptop->task_id, self::HR), 'changing the assignee in Task Management is refused with a pointer to the onboarding task');
    }

    public function test_asking_twice_never_makes_a_second_task_with_linked_tasks_off_or_on(): void
    {
        foreach ([false, true] as $on) {
            if ($on) {
                $this->linkedTasksOn();
                DB::table('task')->delete();
                DB::table('talent_onboarding_tasks')->delete();
            }
            $journey = $this->journey(['employee_id' => null, 'candidate_name' => $on ? 'Second Person' : 'First Person']);
            $before = DB::table('task')->count();

            $again = app(OnboardingTaskLinker::class)->linkJourney($journey, self::HR);

            $this->assertSame(15, $again['unchanged'], 'every task already has its task');
            $this->assertSame(0, $again['mirrored']);
            $this->assertSame($before, DB::table('task')->count(), $on ? 'linked tasks on' : 'linked tasks off');
        }
    }

    public function test_the_task_of_a_task_with_no_due_date_gets_the_grace_period_and_leaves_the_onboarding_date_empty(): void
    {
        $journey = $this->journey(['joining_date' => null]);
        $laptop = $this->onboardingTask((int) $journey->id, 4);

        $this->assertNull($laptop->due_date, 'an invented date is worse than none on the onboarding screens');
        $this->assertSame('2026-12-17', substr((string) $this->taskOf($laptop)->task_date, 0, 10), 'the platform\'s three-day grace from today (14 Dec), the same as every other linked task');
    }

    // ── completion, both ways ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_completing_an_onboarding_task_completes_its_task_and_reopening_reopens_it_with_no_echo(): void
    {
        $journey = $this->journey();
        $laptop = $this->onboardingTask((int) $journey->id, 4);
        $tmId = (int) $laptop->task_id;

        $response = app(OnboardingTaskController::class)->complete($this->asUser('POST'), $laptop->id);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('completed', $this->fresh((int) $laptop->id)->status);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $tmId)->value('status'));
        $this->assertSame(1, $this->statusChanges($tmId), 'one change on the task side: the hook did not echo it back');
        $this->assertSame($tmId, (int) $response->getData(true)['data']['task_id'], 'the answer says which task stands for this one');

        app(OnboardingTaskController::class)->complete($this->asUser('POST', ['reopen' => 1]), $laptop->id);

        $this->assertSame('pending', $this->fresh((int) $laptop->id)->status);
        $this->assertNull($this->fresh((int) $laptop->id)->completed_at);
        $this->assertSame('PENDING', DB::table('task')->where('id', $tmId)->value('status'));
        $this->assertSame(2, $this->statusChanges($tmId));
    }

    public function test_finishing_the_task_in_my_tasks_completes_the_onboarding_task_and_reopening_it_reopens_it(): void
    {
        $journey = $this->journey();
        $laptop = $this->onboardingTask((int) $journey->id, 4);
        $tmId = (int) $laptop->task_id;
        $writer = app(TaskStatusWriter::class);

        $writer->moveTo($tmId, 'COMPLETED', self::ORG, self::IT_HEAD);

        $row = $this->fresh((int) $laptop->id);
        $this->assertSame('completed', $row->status);
        $this->assertNotNull($row->completed_at);
        $this->assertSame(self::IT_HEAD, (int) $row->updated_by, 'the person who finished the task');
        $activity = DB::table('talent_onboarding_activity_log')->where('action', 'completed_task')->first();
        $this->assertSame('completed task Issue laptop and peripherals in Task Management', $activity->description);
        $this->assertSame(self::IT_HEAD, (int) $activity->user_id);
        $this->assertSame(1, $this->statusChanges($tmId), 'the onboarding side did not write back to the task');

        // between two open states nothing is said to the onboarding side
        $writer->moveTo($tmId, 'IN-PROGRESS', self::ORG, self::IT_HEAD);   // finished -> in progress is a REOPEN
        $this->assertSame('pending', $this->fresh((int) $laptop->id)->status);
        $this->assertNull($this->fresh((int) $laptop->id)->completed_at);

        $other = $this->onboardingTask((int) $journey->id, 5);
        $writer->moveTo((int) $other->task_id, 'ON HOLD', self::ORG, self::IT_HEAD);
        $this->assertSame('pending', $this->fresh((int) $other->id)->status, 'on hold is not done: the onboarding task is untouched');
    }

    public function test_the_hook_works_with_linked_tasks_on_and_leaves_a_task_that_stands_for_nothing_alone(): void
    {
        $this->linkedTasksOn();
        $journey = $this->journey();
        $laptop = $this->onboardingTask((int) $journey->id, 4);
        $plain = DB::table('task')->insertGetId(['task_title' => 'a plain task', 'sub_institute_id' => self::ORG, 'status' => 'PENDING', 'task_allocated_to' => self::HR]);

        app(TaskStatusWriter::class)->moveTo((int) $laptop->task_id, 'COMPLETED', self::ORG, self::IT_HEAD);
        app(TaskStatusWriter::class)->moveTo($plain, 'COMPLETED', self::ORG, self::HR);

        $this->assertSame('completed', $this->fresh((int) $laptop->id)->status);
        $this->assertSame(1, DB::table('talent_onboarding_tasks')->where('status', 'completed')->count(), 'only the task that stands for an onboarding task moved one');
    }

    // ── HR changes a task ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_reassigning_moves_the_task_and_taking_the_owner_away_releases_it_and_a_new_owner_gets_a_new_task(): void
    {
        $journey = $this->journey();
        $laptop = $this->onboardingTask((int) $journey->id, 4);
        $tmId = (int) $laptop->task_id;

        app(OnboardingTaskController::class)->update($this->asUser('PUT', ['owner_id' => self::REPORTING, 'title' => 'Issue a laptop and a bag']), $laptop->id);

        $this->assertSame(self::REPORTING, (int) DB::table('task')->where('id', $tmId)->value('task_allocated_to'), 'the assignee follows the owner');
        $this->assertSame('Issue a laptop and a bag (Meera Joshi)', DB::table('task')->where('id', $tmId)->value('task_title'));
        $this->assertSame($tmId, (int) $this->fresh((int) $laptop->id)->task_id, 'the same task, not a second one');

        app(OnboardingTaskController::class)->update($this->asUser('PUT', ['owner_id' => null]), $laptop->id);

        $this->assertNull($this->fresh((int) $laptop->id)->task_id, 'an unowned task has no task');
        $this->assertNotNull(DB::table('task')->where('id', $tmId)->value('deleted_at'), 'the open task nobody has to do is deleted');

        app(OnboardingTaskController::class)->update($this->asUser('PUT', ['owner_id' => self::IT_HEAD]), $laptop->id);

        $new = (int) $this->fresh((int) $laptop->id)->task_id;
        $this->assertNotSame($tmId, $new);
        $this->assertSame(self::IT_HEAD, (int) DB::table('task')->where('id', $new)->value('task_allocated_to'));
    }

    public function test_an_hr_task_added_with_an_owner_gets_a_task_and_one_added_without_an_owner_does_not(): void
    {
        $journey = $this->journey();

        $owned = app(OnboardingTaskController::class)->store($this->asUser('POST', ['journey_id' => $journey->id, 'title' => 'Order business cards', 'owner_id' => self::REPORTING, 'due_date' => '2027-01-10']));
        $unowned = app(OnboardingTaskController::class)->store($this->asUser('POST', ['journey_id' => $journey->id, 'title' => 'Plan the welcome lunch']));

        $this->assertSame(201, $owned->getStatusCode(), (string) $owned->getContent());
        $tmId = $owned->getData(true)['data']['task_id'];
        $this->assertNotNull($tmId);
        $this->assertSame(['Order business cards (Meera Joshi)', self::REPORTING, '2027-01-10'], [
            DB::table('task')->where('id', $tmId)->value('task_title'),
            (int) DB::table('task')->where('id', $tmId)->value('task_allocated_to'),
            substr((string) DB::table('task')->where('id', $tmId)->value('task_date'), 0, 10),
        ]);
        $this->assertNull($unowned->getData(true)['data']['task_id']);
        $this->assertSame(16, DB::table('task')->count(), '15 of the template and the one HR gave an owner');
    }

    public function test_deleting_an_onboarding_task_deletes_its_open_task_and_keeps_a_finished_one_as_the_record(): void
    {
        $journey = $this->journey();
        $open = $this->onboardingTask((int) $journey->id, 4);
        $done = $this->onboardingTask((int) $journey->id, 5);
        app(OnboardingTaskController::class)->complete($this->asUser('POST'), $done->id);

        app(OnboardingTaskController::class)->destroy($this->asUser('DELETE'), $open->id);
        app(OnboardingTaskController::class)->destroy($this->asUser('DELETE'), $done->id);

        $this->assertNotNull(DB::table('task')->where('id', $open->task_id)->value('deleted_at'), 'work nobody has to do any more is gone');
        $this->assertNull(DB::table('task')->where('id', $done->task_id)->value('deleted_at'), 'work that was done stays on record');
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $done->task_id)->value('status'));
    }

    public function test_a_task_a_person_deleted_in_task_management_is_not_brought_back(): void
    {
        $journey = $this->journey();
        $laptop = $this->onboardingTask((int) $journey->id, 4);
        DB::table('task')->where('id', $laptop->task_id)->update(['deleted_at' => self::NOW]);
        $before = DB::table('task')->count();

        app(OnboardingTaskController::class)->update($this->asUser('PUT', ['title' => 'Issue laptop, charger and mouse']), $laptop->id);

        $this->assertSame($before, DB::table('task')->count(), 'no new row');
        $this->assertSame((int) $laptop->task_id, (int) $this->fresh((int) $laptop->id)->task_id);
        $this->assertSame('Issue laptop, charger and mouse', $this->fresh((int) $laptop->id)->title, 'the onboarding task itself was saved');
    }

    public function test_bulk_complete_reaches_every_selected_task_in_task_management(): void
    {
        $journey = $this->journey();
        $a = $this->onboardingTask((int) $journey->id, 4);
        $b = $this->onboardingTask((int) $journey->id, 13);

        app(OnboardingTaskController::class)->bulk($this->asUser('POST', ['action' => 'complete', 'task_ids' => [$a->id, $b->id]]));

        $this->assertSame(['COMPLETED', 'COMPLETED'], [DB::table('task')->where('id', $a->task_id)->value('status'), DB::table('task')->where('id', $b->task_id)->value('status')]);
        $this->assertSame(2, DB::table('task')->where('status', 'COMPLETED')->count());
    }

    public function test_deleting_the_journey_releases_the_open_tasks_of_all_its_tasks(): void
    {
        $journey = $this->journey();
        app(OnboardingTaskController::class)->complete($this->asUser('POST'), $this->onboardingTask((int) $journey->id, 4)->id);

        app(OnboardingJourneyController::class)->destroy($this->asUser('DELETE'), $journey->id);

        $this->assertSame(1, DB::table('task')->whereNull('deleted_at')->count(), 'only the finished one stays');
        $this->assertSame(14, DB::table('task')->whereNotNull('deleted_at')->count());
    }

    // ── nothing in Task Management can fail a journey ────────────────────────────────────────────────────────────────────────────────

    public function test_a_fault_in_task_management_never_fails_the_journey_and_the_tasks_stay_unowned_until_the_back_fill(): void
    {
        $this->mock(TaskPublisher::class, fn ($m) => $m->shouldReceive('publish')->andThrow(new \RuntimeException('Task Management is down')));

        $journey = $this->journey();

        $this->assertNotNull($journey->id, 'the journey was made');
        $this->assertCount(15, $this->finish7Tasks((int) $journey->id));
        $this->assertSame(0, DB::table('talent_onboarding_tasks')->whereNotNull('owner_id')->count(), 'every task stays unowned');
        $this->assertSame(0, DB::table('talent_onboarding_tasks')->whereNotNull('task_id')->count());
        $this->assertSame(0, DB::table('task')->count());
        $this->assertCount(1, $this->onbEvents('onboarding.journey_started'), 'the journey told the rest of the system as usual');

        // Task Management comes back: the back-fill gives the tasks their owners and their tasks
        $this->app->instance(TaskPublisher::class, new TaskPublisher());
        $result = app(OnboardingTaskLinker::class)->backfill(self::ORG);

        $this->assertSame(15, $result['mirrored']);
        $this->assertSame(15, DB::table('task')->count());
    }

    public function test_an_organisation_with_no_academic_year_is_never_given_a_task_with_a_guessed_one(): void
    {
        DB::table('academic_year')->delete();

        $journey = $this->journey();

        $this->assertCount(15, $this->finish7Tasks((int) $journey->id));
        $this->assertSame(0, DB::table('task')->count());
        $this->assertSame(0, DB::table('talent_onboarding_tasks')->whereNotNull('owner_id')->count(), 'no task, so no owner either: all or nothing');
    }

    public function test_a_host_that_has_not_run_the_migration_is_left_exactly_as_it_was(): void
    {
        (include base_path('database/migrations/2027_01_29_121000_add_task_id_to_talent_onboarding_tasks.php'))->down();
        $this->assertFalse(Schema::hasColumn('talent_onboarding_tasks', 'task_id'));

        $journey = $this->journey();

        $this->assertCount(15, $this->finish7Tasks((int) $journey->id));
        $this->assertSame(0, DB::table('talent_onboarding_tasks')->whereNotNull('owner_id')->count(), 'owner_id stays NULL, as every task was');
        $this->assertSame(0, DB::table('task')->count());
        $this->assertSame(['journeys' => 0, 'applied' => true, 'examined' => 0, 'mirrored' => 0, 'unchanged' => 0, 'unowned' => 0, 'failed' => 0], app(OnboardingTaskLinker::class)->backfill(self::ORG));

        // the status hook is silent on such a host
        $id = DB::table('task')->insertGetId(['task_title' => 'x', 'sub_institute_id' => self::ORG, 'status' => 'PENDING', 'task_allocated_to' => self::HR]);
        app(OnboardingTaskLinker::class)->onTaskStatusChanged(self::ORG, $id, 'COMPLETED', self::HR);
        $this->addToAssertionCount(1);
    }

    public function test_the_migration_can_run_twice_and_its_down_removes_only_what_it_added(): void
    {
        $migration = include base_path('database/migrations/2027_01_29_121000_add_task_id_to_talent_onboarding_tasks.php');

        $migration->up();   // already applied by the world: a repeat changes nothing
        $this->assertTrue(Schema::hasColumn('talent_onboarding_tasks', 'task_id'));
        $this->assertTrue(Schema::hasColumns('talent_onboarding_tasks', ['owner_id', 'owner_label', 'status', 'journey_id']), 'nothing else was touched');

        $migration->down();
        $migration->down();   // and down twice is fine too
        $this->assertFalse(Schema::hasColumn('talent_onboarding_tasks', 'task_id'));
        $this->assertTrue(Schema::hasColumns('talent_onboarding_tasks', ['owner_id', 'owner_label', 'status', 'journey_id']));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('talent_onboarding_tasks', 'task_id'));
    }

    // ── the back-fill ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_back_fill_previews_first_keeps_what_hr_typed_skips_finished_work_and_a_second_run_changes_nothing(): void
    {
        // An old journey, made before this feature: nobody had an owner and there were no tasks. (No manager and no employee, so the manager tasks have nobody either.)
        DB::table('hrms_departments')->delete();
        $journey = $this->journey(['employee_id' => null, 'manager_id' => null], null);
        DB::table('talent_onboarding_journeys')->where('id', $journey->id)->update(['created_by' => self::HR]);
        $this->assertSame(0, DB::table('talent_onboarding_tasks')->whereNotNull('owner_id')->count());
        $this->finish7Department('IT', self::IT_HEAD);

        $hrTyped = $this->onboardingTask((int) $journey->id, 8);   // HR had typed an owner on this one
        $finished = $this->onboardingTask((int) $journey->id, 9);
        DB::table('talent_onboarding_tasks')->where('id', $hrTyped->id)->update(['owner_id' => self::REPORTING]);
        DB::table('talent_onboarding_tasks')->where('id', $finished->id)->update(['status' => 'completed']);

        $preview = app(OnboardingTaskLinker::class)->backfill(self::ORG, null, false);
        $this->assertSame(0, DB::table('task')->count(), 'a preview writes nothing');
        $this->assertSame(1, DB::table('talent_onboarding_tasks')->whereNotNull('owner_id')->count());
        $this->assertSame(['journeys' => 1, 'applied' => false, 'examined' => 14, 'mirrored' => 12, 'unchanged' => 0, 'unowned' => 2, 'failed' => 0], $preview);

        $applied = app(OnboardingTaskLinker::class)->backfill(self::ORG);
        $this->assertSame(['journeys' => 1, 'applied' => true, 'examined' => 14, 'mirrored' => 12, 'unchanged' => 0, 'unowned' => 2, 'failed' => 0], $applied);
        $this->assertSame(12, DB::table('task')->count());
        $this->assertSame(self::REPORTING, (int) $this->fresh((int) $hrTyped->id)->owner_id, 'an owner HR typed is kept');
        $this->assertSame(self::REPORTING, (int) DB::table('task')->where('id', $this->fresh((int) $hrTyped->id)->task_id)->value('task_allocated_to'), 'and the task goes to that person');
        $this->assertNull($this->fresh((int) $finished->id)->owner_id, 'finished work is not given to anybody');
        $this->assertNull($this->fresh((int) $finished->id)->task_id);
        $this->assertSame(4, DB::table('talent_onboarding_tasks')->where('owner_id', self::IT_HEAD)->count());

        $second = app(OnboardingTaskLinker::class)->backfill(self::ORG);
        $this->assertSame(12, $second['unchanged'], 'a second run finds every pair made');
        $this->assertSame(0, $second['mirrored']);
        $this->assertSame(12, DB::table('task')->count());
    }

    public function test_the_back_fill_leaves_a_finished_or_cancelled_journey_alone_and_can_be_pointed_at_one_journey(): void
    {
        DB::table('hrms_departments')->delete();
        $done = $this->journey(['employee_id' => null, 'manager_id' => null, 'status' => 'completed', 'candidate_name' => 'Finished Person'], null);
        $open = $this->journey(['employee_id' => null, 'manager_id' => null, 'candidate_name' => 'Open Person'], null);
        DB::table('talent_onboarding_journeys')->update(['created_by' => self::HR]);

        $this->assertSame(0, app(OnboardingTaskLinker::class)->backfill(self::ORG, (int) $done->id)['journeys'], 'a completed journey is not looked at');

        $result = app(OnboardingTaskLinker::class)->backfill(self::ORG, (int) $open->id);
        $this->assertSame(1, $result['journeys']);
        $this->assertSame(9, $result['mirrored'], 'the nine HR tasks (no IT department, no manager)');
        $this->assertSame(0, DB::table('talent_onboarding_tasks')->where('journey_id', $done->id)->whereNotNull('owner_id')->count());
    }
}
