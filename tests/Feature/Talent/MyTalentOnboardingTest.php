<?php

namespace Tests\Feature\Talent;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * "My Talent" onboarding endpoints (GET /api/me/talent/summary, GET /api/me/talent/onboarding, POST /api/me/talent/onboarding/tasks/{id}/complete): an Employee reads their OWN
 * journey and completes the tasks that are THEIRS. Every refusal is tested with data that makes it the ONLY thing standing in the way: a task that is the caller's in every respect
 * but one (another organisation, another person's journey, another owner), so a guard that is removed turns exactly one test red.
 */
class MyTalentOnboardingTest extends TestCase
{
    use BuildsMyTalentWorld;

    private int $asha;      // the caller: an employee with a journey

    private int $ravi;      // a colleague of the same organisation, with a journey of his own

    private int $hr;        // the HR person who owns the checklist's team tasks

    private int $outsider;  // a person of ANOTHER organisation

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();

        $this->hr = $this->mtUser(['first_name' => 'Hema', 'last_name' => 'Rao']);
        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'department_id' => 11]);
        $this->ravi = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Shah']);
        $this->outsider = $this->mtUser(['first_name' => 'Omar', 'last_name' => 'Khan'], self::OTHER_ORG);

        DB::table('hrms_departments')->insert(['id' => 11, 'sub_institute_id' => self::ORG, 'department' => 'Accounts']);
        DB::table('org_designation')->insert(['sub_institute_id' => self::ORG, 'user_id' => $this->asha, 'designation' => 'Senior Accountant']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    /** Asha's journey with a manager, a buddy and the three kinds of task the checklist holds: hers, a colleague's, and a team's. */
    private function ashasJourney(): array
    {
        $manager = $this->mtUser(['first_name' => 'Meera', 'last_name' => 'Joshi']);
        $buddy = $this->mtUser(['first_name' => 'Bhavin', 'last_name' => 'Desai']);

        $journey = $this->mtJourney($this->asha, [
            'position' => 'Senior Accountant', 'location' => 'Surat', 'joining_date' => '2027-01-05', 'probation_start' => '2027-01-05', 'probation_end' => '2027-07-05',
            'manager_id' => $manager, 'buddy_id' => $buddy, 'department_id' => 11, 'stage' => 'preboarding', 'status' => 'in-progress',
        ]);

        $mine = $this->mtTask($journey, $this->asha, ['title' => 'Sign the handbook', 'category' => 'compliance', 'due_date' => '2026-12-18', 'sort_order' => 1]);
        $team = $this->mtTask($journey, null, ['title' => 'Issue laptop', 'category' => 'it', 'owner_label' => 'IT', 'due_date' => '2026-12-30', 'sort_order' => 2]);
        $done = $this->mtTask($journey, $this->asha, ['title' => 'Bank details', 'category' => 'payroll', 'status' => 'completed', 'completed_at' => self::NOW, 'sort_order' => 3]);
        $colleague = $this->mtTask($journey, $this->hr, ['title' => 'Verify certificates', 'category' => 'documents', 'sort_order' => 4]);

        return compact('journey', 'manager', 'buddy', 'mine', 'team', 'done', 'colleague');
    }

    /* ------------------------------------------------------------------ *
     * Reading: summary and onboarding
     * ------------------------------------------------------------------ */

    public function test_a_person_with_no_journey_gets_null_not_an_error(): void
    {
        [$code, $body] = $this->mtCall('onboarding', $this->asha);

        $this->assertSame(200, $code);
        $this->assertTrue($body['status']);
        $this->assertNull($body['data']);

        [$code, $body] = $this->mtCall('summary', $this->asha);

        $this->assertSame(200, $code);
        $this->assertNull($body['data']['onboarding']);
        $this->assertNull($body['data']['exit']);
        $this->assertSame(0, $body['data']['internal_jobs_open']);
    }

    public function test_the_onboarding_page_carries_the_journey_the_stages_the_tasks_and_the_documents_of_the_caller(): void
    {
        $w = $this->ashasJourney();
        DB::table('document_type')->insert(['id' => 5, 'document_type' => 'Identity proof']);
        $this->mtStage($w['journey'], 'offer_accepted', 'Offer Accepted', ['status' => 'completed', 'completed_at' => '2026-12-10 09:30:00', 'end_date' => '2026-12-10', 'sort_order' => 1]);
        $this->mtStage($w['journey'], 'preboarding', 'Preboarding', ['status' => 'in_progress', 'end_date' => '2027-01-04', 'sort_order' => 2]);
        $this->mtStage($w['journey'], 'first_day', 'First Day', ['end_date' => '2027-01-05', 'sort_order' => 3]);
        $this->mtStage($w['journey'], 'orientation', 'Orientation', ['status' => 'skipped', 'sort_order' => 4]);
        $this->mtStage($w['journey'], 'probation', 'Probation Period', ['sort_order' => 5, 'deleted_at' => self::NOW]);
        $this->mtDocument($w['journey'], ['title' => 'Offer Letter', 'status' => 'verified', 'is_mandatory' => 0, 'submitted_at' => '2026-12-11 08:00:00', 'sort_order' => 1]);
        $this->mtDocument($w['journey'], ['title' => 'Aadhaar copy', 'document_type_id' => 5, 'sort_order' => 2]);
        $this->mtDocument($w['journey'], ['title' => 'Deleted one', 'deleted_at' => self::NOW]);

        [$code, $body] = $this->mtCall('onboarding', $this->asha);
        $data = $body['data'];

        $this->assertSame(200, $code);
        $this->assertSame(['journey', 'stages', 'tasks', 'documents'], array_keys($data));

        $this->assertSame([
            'id' => $w['journey'], 'status' => 'in-progress', 'status_label' => 'In Progress', 'stage' => 'preboarding', 'stage_label' => 'Preboarding',
            'joining_date' => '2027-01-05', 'probation_start' => '2027-01-05', 'probation_end' => '2027-07-05', 'confirmation_status' => 'pending',
            'confirmation_label' => 'Pending', 'progress_percent' => 25, 'position' => 'Senior Accountant', 'department' => 'Accounts', 'location' => 'Surat',
            'manager' => ['id' => $w['manager'], 'name' => 'Meera Joshi'], 'buddy' => ['id' => $w['buddy'], 'name' => 'Bhavin Desai'],
        ], $data['journey']);

        // skipped and deleted steps do not appear; the table's in_progress is the contract's in-progress
        $this->assertSame([
            ['key' => 'offer_accepted', 'label' => 'Offer Accepted', 'status' => 'completed', 'due_date' => '2026-12-10', 'completed_on' => '2026-12-10'],
            ['key' => 'preboarding', 'label' => 'Preboarding', 'status' => 'in-progress', 'due_date' => '2027-01-04', 'completed_on' => null],
            ['key' => 'first_day', 'label' => 'First Day', 'status' => 'pending', 'due_date' => '2027-01-05', 'completed_on' => null],
        ], array_map(fn ($s) => array_diff_key($s, ['id' => 0]), $data['stages']));

        $this->assertSame(
            ['Sign the handbook', 'Issue laptop', 'Bank details', 'Verify certificates'],
            array_column($data['tasks'], 'title')
        );
        $this->assertSame([
            'id' => $w['mine'], 'title' => 'Sign the handbook', 'workstream' => 'Compliance', 'due_date' => '2026-12-18', 'status' => 'pending', 'status_label' => 'Pending',
            'is_overdue' => true, 'mine' => true, 'can_complete' => true, 'owner' => 'Asha Patel',
        ], $data['tasks'][0]);
        $pick = fn (array $row, array $keys) => array_intersect_key($row, array_flip($keys));
        $this->assertEquals(['mine' => false, 'can_complete' => false, 'is_overdue' => false, 'owner' => 'IT', 'workstream' => 'IT'], $pick($data['tasks'][1], ['mine', 'can_complete', 'is_overdue', 'owner', 'workstream']));
        $this->assertEquals(['mine' => true, 'can_complete' => false, 'is_overdue' => false, 'status' => 'completed'], $pick($data['tasks'][2], ['mine', 'can_complete', 'is_overdue', 'status']));
        $this->assertEquals(['mine' => false, 'can_complete' => false, 'owner' => 'Hema Rao'], $pick($data['tasks'][3], ['mine', 'can_complete', 'owner']));

        $this->assertSame([
            ['name' => 'Offer Letter', 'type' => null, 'status' => 'verified', 'status_label' => 'Verified', 'required' => false, 'submitted_on' => '2026-12-11'],
            ['name' => 'Aadhaar copy', 'type' => 'Identity proof', 'status' => 'pending', 'status_label' => 'Pending', 'required' => true, 'submitted_on' => null],
        ], array_map(fn ($d) => array_diff_key($d, ['id' => 0]), $data['documents']));
    }

    public function test_the_summary_counts_the_same_tasks_the_page_lists(): void
    {
        $w = $this->ashasJourney();

        [, $body] = $this->mtCall('summary', $this->asha);

        $this->assertSame([
            'has_journey' => true, 'status' => 'in-progress', 'status_label' => 'In Progress', 'stage' => 'preboarding', 'stage_label' => 'Preboarding',
            'progress_percent' => 25, 'tasks_open' => 3, 'tasks_total' => 4, 'joining_date' => '2027-01-05',
        ], $body['data']['onboarding']);
        $this->assertSame($w['journey'], DB::table('talent_onboarding_journeys')->where('employee_id', $this->asha)->value('id'));
    }

    public function test_the_summary_counts_the_open_internal_jobs_of_the_organisation_only(): void
    {
        foreach ([
            ['sub_institute_id' => self::ORG, 'status' => 'Open'],
            ['sub_institute_id' => self::ORG, 'status' => 'Open'],
            ['sub_institute_id' => self::ORG, 'status' => 'Closed'],
            ['sub_institute_id' => self::ORG, 'status' => 'Open', 'deleted_at' => self::NOW],
            ['sub_institute_id' => self::OTHER_ORG, 'status' => 'Open'],
        ] as $job) {
            DB::table('s_mobility_jobs')->insert($job);
        }

        [, $body] = $this->mtCall('summary', $this->asha);

        $this->assertSame(2, $body['data']['internal_jobs_open']);
    }

    public function test_a_person_sees_only_their_own_journey_whatever_the_request_names(): void
    {
        $this->ashasJourney();
        $ravisJourney = $this->mtJourney($this->ravi, ['position' => 'Ravi only']);
        $this->mtTask($ravisJourney, $this->ravi, ['title' => 'Ravi task']);

        // Ravi's request names Asha in every way a client could: body, and the identity fields older screens used to send.
        [, $body] = $this->mtCall('onboarding', $this->ravi, 'GET', ['employee_id' => $this->asha, 'user_id' => $this->asha, 'journey_id' => 1, 'sub_institute_id' => self::ORG]);

        $this->assertSame($ravisJourney, $body['data']['journey']['id']);
        $this->assertSame(['Ravi task'], array_column($body['data']['tasks'], 'title'));

        // and the other way round: Asha's journey is the OLDER one in the organisation, so "the newest journey" is not hers and must not be what she is given
        [, $asha] = $this->mtCall('onboarding', $this->asha, 'GET', ['employee_id' => $this->ravi, 'user_id' => $this->ravi]);
        $this->assertNotSame($ravisJourney, $asha['data']['journey']['id']);
        $this->assertSame('Senior Accountant', $asha['data']['journey']['position']);
        $this->assertNotContains('Ravi task', array_column($asha['data']['tasks'], 'title'));
    }

    public function test_a_person_with_no_journey_sees_nothing_while_colleagues_have_journeys(): void
    {
        $this->ashasJourney();
        $ravisJourney = $this->mtJourney($this->ravi);
        $this->mtTask($ravisJourney, $this->ravi);
        $nobody = $this->mtUser(['first_name' => 'Nita', 'last_name' => 'Vora']);

        [, $page] = $this->mtCall('onboarding', $nobody);
        [, $summary] = $this->mtCall('summary', $nobody);

        $this->assertNull($page['data']);
        $this->assertNull($summary['data']['onboarding']);
    }

    public function test_a_journey_of_another_organisation_is_not_the_callers_even_when_it_names_the_caller(): void
    {
        // a stray row: the other organisation's journey carries Asha's user id
        $this->mtJourney($this->asha, ['position' => 'Stray'], self::OTHER_ORG);

        [, $body] = $this->mtCall('onboarding', $this->asha);

        $this->assertNull($body['data']);
    }

    public function test_a_deleted_journey_is_not_shown_and_the_newest_journey_wins(): void
    {
        $old = $this->mtJourney($this->asha, ['position' => 'Old']);
        $deleted = $this->mtJourney($this->asha, ['position' => 'Deleted', 'deleted_at' => self::NOW]);

        [, $body] = $this->mtCall('onboarding', $this->asha);
        $this->assertSame($old, $body['data']['journey']['id']);

        $newest = $this->mtJourney($this->asha, ['position' => 'Newest']);
        [, $body] = $this->mtCall('onboarding', $this->asha);
        $this->assertSame($newest, $body['data']['journey']['id']);
        $this->assertNotSame($deleted, $body['data']['journey']['id']);
    }

    public function test_deleted_tasks_are_not_listed_or_counted(): void
    {
        $journey = $this->mtJourney($this->asha);
        $this->mtTask($journey, $this->asha, ['title' => 'Kept']);
        $this->mtTask($journey, $this->asha, ['title' => 'Deleted', 'deleted_at' => self::NOW]);

        [, $body] = $this->mtCall('onboarding', $this->asha);
        $this->assertSame(['Kept'], array_column($body['data']['tasks'], 'title'));

        [, $summary] = $this->mtCall('summary', $this->asha);
        $this->assertSame(1, $summary['data']['onboarding']['tasks_total']);
    }

    public function test_a_manager_in_another_organisation_is_not_named(): void
    {
        $journey = $this->mtJourney($this->asha, ['manager_id' => $this->outsider]);

        [, $body] = $this->mtCall('onboarding', $this->asha);

        $this->assertSame($journey, $body['data']['journey']['id']);
        $this->assertNull($body['data']['journey']['manager']);
    }

    public function test_the_journeys_location_is_its_own_never_the_persons_home_city(): void
    {
        DB::table('tbluser')->where('id', $this->asha)->update(['city' => 'Home Town']);
        $this->mtJourney($this->asha, ['location' => null]);

        [, $body] = $this->mtCall('onboarding', $this->asha);

        $this->assertNull($body['data']['journey']['location']);
    }

    /* ------------------------------------------------------------------ *
     * Authentication
     * ------------------------------------------------------------------ */

    public function test_no_token_and_a_made_up_token_are_refused_in_the_contracts_envelope(): void
    {
        foreach (['summary', 'onboarding', 'exit'] as $method) {
            [$code, $body] = $this->mtCall($method, null);
            $this->assertSame(401, $code, $method);
            $this->assertFalse($body['status'], $method);
            $this->assertArrayHasKey('message', $body);
        }

        [$code, $body] = $this->mtCall('completeTask', null, 'POST', [], 1);
        $this->assertSame(401, $code);
        $this->assertFalse($body['status']);

        $request = \Illuminate\Http\Request::create('/api/me/talent/summary', 'GET');
        $request->headers->set('Authorization', 'Bearer 9999|notatoken');
        $response = app(\App\Http\Controllers\Api\Me\MyTalentController::class)->summary($request);
        $this->assertSame(401, $response->getStatusCode());
    }

    /* ------------------------------------------------------------------ *
     * Completing a task
     * ------------------------------------------------------------------ */

    public function test_the_owner_completes_their_own_task_and_the_progress_follows(): void
    {
        $w = $this->ashasJourney();

        [$code, $body] = $this->mtCall('completeTask', $this->asha, 'POST', [], $w['mine']);

        $this->assertSame(200, $code);
        $this->assertTrue($body['status']);
        $this->assertSame('completed', $body['data']['task']['status']);
        $this->assertFalse($body['data']['task']['can_complete']);
        $this->assertTrue($body['data']['task']['mine']);
        $this->assertSame(50, $body['data']['progress_percent']);
        $this->assertSame(2, $body['data']['tasks_open']);
        $this->assertSame(4, $body['data']['tasks_total']);

        $row = DB::table('talent_onboarding_tasks')->where('id', $w['mine'])->first();
        $this->assertSame('completed', $row->status);
        $this->assertNotNull($row->completed_at);
        $this->assertSame($this->asha, (int) $row->updated_by);

        // the same activity-feed row the HR screen writes for a completed task, attributed to the caller
        $feed = DB::table('talent_onboarding_activity_log')->get();
        $this->assertCount(1, $feed);
        $this->assertSame('completed_task', $feed[0]->action);
        $this->assertSame($this->asha, (int) $feed[0]->user_id);
        $this->assertSame('Asha Patel', $feed[0]->actor_name);
        $this->assertSame($w['journey'], (int) $feed[0]->journey_id);

        // and the page reads the new progress
        [, $page] = $this->mtCall('onboarding', $this->asha);
        $this->assertSame(50, $page['data']['journey']['progress_percent']);
    }

    public function test_completing_twice_is_answered_200_and_writes_nothing_the_second_time(): void
    {
        $w = $this->ashasJourney();
        $this->mtCall('completeTask', $this->asha, 'POST', [], $w['mine']);
        $before = DB::table('talent_onboarding_tasks')->where('id', $w['mine'])->first();

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addHours(5));
        [$code, $body] = $this->mtCall('completeTask', $this->asha, 'POST', [], $w['mine']);

        $this->assertSame(200, $code);
        $this->assertTrue($body['status']);
        $this->assertSame('completed', $body['data']['task']['status']);
        $this->assertEquals($before, DB::table('talent_onboarding_tasks')->where('id', $w['mine'])->first(), 'the row is exactly as the first call left it');
        $this->assertSame(1, DB::table('talent_onboarding_activity_log')->count(), 'no second activity row');
    }

    public function test_a_task_that_was_already_complete_before_the_call_is_not_touched(): void
    {
        $w = $this->ashasJourney();   // 'Bank details' is complete and Asha's
        $before = DB::table('talent_onboarding_tasks')->where('id', $w['done'])->first();

        [$code] = $this->mtCall('completeTask', $this->asha, 'POST', [], $w['done']);

        $this->assertSame(200, $code);
        $this->assertEquals($before, DB::table('talent_onboarding_tasks')->where('id', $w['done'])->first());
        $this->assertSame(0, DB::table('talent_onboarding_activity_log')->count());
    }

    public function test_a_colleagues_task_on_a_colleagues_journey_is_404_and_stays_open(): void
    {
        $this->ashasJourney();
        $ravisJourney = $this->mtJourney($this->ravi);
        $ravisTask = $this->mtTask($ravisJourney, $this->ravi);

        [$code, $body] = $this->mtCall('completeTask', $this->asha, 'POST', [], $ravisTask);

        $this->assertSame(404, $code);
        $this->assertFalse($body['status']);
        $this->assertSame('pending', DB::table('talent_onboarding_tasks')->where('id', $ravisTask)->value('status'));
        $this->assertSame(0, DB::table('talent_onboarding_activity_log')->count());
    }

    public function test_a_task_owned_by_the_caller_but_on_somebody_elses_journey_is_404(): void
    {
        // Asha is named owner of a task on RAVI's journey (a buddy's chore, say). This endpoint is for the person's own journey only.
        $this->ashasJourney();
        $ravisJourney = $this->mtJourney($this->ravi);
        $task = $this->mtTask($ravisJourney, $this->asha);

        [$code] = $this->mtCall('completeTask', $this->asha, 'POST', [], $task);

        $this->assertSame(404, $code);
        $this->assertSame('pending', DB::table('talent_onboarding_tasks')->where('id', $task)->value('status'));
    }

    public function test_an_hr_task_with_no_owner_and_a_colleagues_task_on_the_callers_own_journey_are_404(): void
    {
        $w = $this->ashasJourney();

        foreach (['team' => $w['team'], 'colleague' => $w['colleague']] as $label => $task) {
            [$code, $body] = $this->mtCall('completeTask', $this->asha, 'POST', [], $task);

            $this->assertSame(404, $code, $label);
            $this->assertFalse($body['status'], $label);
            $this->assertSame('pending', DB::table('talent_onboarding_tasks')->where('id', $task)->value('status'), $label);
        }

        $this->assertSame(0, DB::table('talent_onboarding_activity_log')->count());
    }

    public function test_a_task_of_another_organisation_is_404_even_when_it_names_the_caller_as_owner_and_journey_person(): void
    {
        // Everything but the organisation says "this is Asha's": her user id is the journey's employee and the task's owner.
        $journey = $this->mtJourney($this->asha, [], self::OTHER_ORG);
        $task = $this->mtTask($journey, $this->asha, [], self::OTHER_ORG);

        [$code] = $this->mtCall('completeTask', $this->asha, 'POST', [], $task);

        $this->assertSame(404, $code);
        $this->assertSame('pending', DB::table('talent_onboarding_tasks')->where('id', $task)->value('status'));
    }

    public function test_a_task_whose_row_says_one_organisation_and_whose_journey_says_another_is_404(): void
    {
        // the join must hold the journey to the caller's organisation as well
        $journey = $this->mtJourney($this->asha, [], self::OTHER_ORG);
        $task = $this->mtTask($journey, $this->asha, [], self::ORG);

        [$code] = $this->mtCall('completeTask', $this->asha, 'POST', [], $task);

        $this->assertSame(404, $code);
        $this->assertSame('pending', DB::table('talent_onboarding_tasks')->where('id', $task)->value('status'));
    }

    public function test_a_deleted_task_a_task_on_a_deleted_journey_and_a_task_that_does_not_exist_are_404(): void
    {
        $journey = $this->mtJourney($this->asha);
        $deletedTask = $this->mtTask($journey, $this->asha, ['deleted_at' => self::NOW]);
        $deletedJourney = $this->mtJourney($this->asha, ['deleted_at' => self::NOW]);
        $orphan = $this->mtTask($deletedJourney, $this->asha);

        foreach ([$deletedTask, $orphan, 99999] as $task) {
            [$code] = $this->mtCall('completeTask', $this->asha, 'POST', [], $task);
            $this->assertSame(404, $code, "task $task");
        }
    }

    public function test_a_person_with_no_journey_completing_anything_gets_404_not_a_server_error(): void
    {
        $ravisTask = $this->mtTask($this->mtJourney($this->ravi), $this->ravi);

        [$code, $body] = $this->mtCall('completeTask', $this->asha, 'POST', [], $ravisTask);

        $this->assertSame(404, $code);
        $this->assertFalse($body['status']);
    }

    public function test_the_reopen_switch_of_the_hr_endpoint_cannot_be_used_here(): void
    {
        $w = $this->ashasJourney();

        // the HR endpoint reads `reopen`; this one only completes, whatever is sent
        [$code] = $this->mtCall('completeTask', $this->asha, 'POST', ['reopen' => 1], $w['mine']);

        $this->assertSame(200, $code);
        $this->assertSame('completed', DB::table('talent_onboarding_tasks')->where('id', $w['mine'])->value('status'));
    }

    public function test_nothing_is_sent_to_anyone(): void
    {
        Mail::fake();
        Notification::fake();
        $w = $this->ashasJourney();

        $this->mtCall('summary', $this->asha);
        $this->mtCall('onboarding', $this->asha);
        $this->mtCall('completeTask', $this->asha, 'POST', [], $w['mine']);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }
}
