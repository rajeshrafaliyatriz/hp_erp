<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\OffboardingCaseFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * "My Talent" exit endpoints (GET /api/me/talent/exit, POST .../exit/resign, POST .../exit/withdraw): an Employee files, sees and withdraws their OWN resignation.
 *
 * The case table holds two status vocabularies (the model's 'initiated', 'notice-period' ... and the HR centre's 'Notice Period', 'Closed' ...), so most tests here seed a case the way
 * the HR centre writes one and check that the Employee's rules still hold for it.
 */
class MyTalentExitTest extends TestCase
{
    use BuildsMyTalentWorld;

    private int $asha;

    private int $ravi;

    private int $manager;

    private int $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();

        $this->manager = $this->mtUser(['first_name' => 'Meera', 'last_name' => 'Joshi']);
        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'department_id' => 11, 'reporting_manager_id' => $this->manager]);
        $this->ravi = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Shah', 'department_id' => 12]);
        $this->outsider = $this->mtUser(['first_name' => 'Omar', 'last_name' => 'Khan'], self::OTHER_ORG);
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    /** What an Employee posts to resign: a last working day inside the notice period and a reason. @param array<string, mixed> $over */
    private function resignation(array $over = []): array
    {
        return $over + ['last_working_day' => '2027-01-31', 'exit_reason' => 'Better Opportunity'];
    }

    /** Asha's own filed resignation, as /exit/resign writes it. */
    private function ashasResignation(array $over = []): int
    {
        return $this->mtCase($this->asha, $over + ['exit_type' => 'resignation', 'status' => 'initiated', 'created_by' => $this->asha, 'last_working_day' => '2027-01-31']);
    }

    private function caseRows(): array
    {
        return DB::table('talent_offboarding_cases')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /* ------------------------------------------------------------------ *
     * GET /exit
     * ------------------------------------------------------------------ */

    public function test_a_person_with_no_exit_gets_null(): void
    {
        [$code, $body] = $this->mtCall('exit', $this->asha);

        $this->assertSame(200, $code);
        $this->assertTrue($body['status']);
        $this->assertNull($body['data']);
    }

    public function test_the_exit_page_shape_for_an_own_unprocessed_resignation(): void
    {
        $case = $this->ashasResignation([
            'exit_reason' => 'Relocation', 'notice_date' => '2026-12-21',
            'clearance_tasks' => json_encode([
                ['id' => 'c1', 'department' => 'IT', 'item' => 'Laptop Return', 'status' => 'Cleared'],
                ['id' => 'c2', 'department' => 'IT', 'item' => 'Access Revocation', 'status' => 'Pending'],
                ['id' => 'c4', 'department' => 'HR', 'item' => 'ID Card Return', 'status' => 'Cleared'],
                ['id' => 'c5', 'department' => 'HR', 'item' => 'NDA Signoff', 'status' => 'N/A'],
                ['id' => 'c8', 'department' => 'Admin', 'item' => 'Desk Keys Return', 'status' => 'N/A'],
            ]),
        ]);

        [$code, $body] = $this->mtCall('exit', $this->asha);

        $this->assertSame(200, $code);
        $this->assertSame([
            'id' => $case, 'status' => 'initiated', 'status_label' => 'Resignation submitted', 'exit_type' => 'resignation', 'exit_type_label' => 'Resignation',
            'notice_date' => '2026-12-21', 'last_working_day' => '2027-01-31', 'exit_reason' => 'Relocation', 'can_withdraw' => true, 'exit_interview_done' => false,
            'clearances' => [
                ['department' => 'IT', 'status' => 'Pending', 'cleared' => 1, 'total' => 2],
                ['department' => 'HR', 'status' => 'Cleared', 'cleared' => 1, 'total' => 1],
                ['department' => 'Admin', 'status' => 'N/A', 'cleared' => 0, 'total' => 0],
            ],
        ], $body['data']);
    }

    public function test_an_empty_checklist_reads_as_the_hr_centres_own_starting_list(): void
    {
        $this->mtCase($this->asha, ['clearance_tasks' => null]);

        [, $body] = $this->mtCall('exit', $this->asha);

        $this->assertSame(['IT', 'HR', 'Finance', 'Admin'], array_column($body['data']['clearances'], 'department'));
        $this->assertSame(['Pending', 'Pending', 'Pending', 'Pending'], array_column($body['data']['clearances'], 'status'));
    }

    public function test_a_case_the_hr_centre_opened_can_not_be_withdrawn_and_reads_in_plain_words(): void
    {
        $this->mtCase($this->asha, ['exit_type' => 'voluntary', 'status' => 'Notice Period', 'exit_interview_done' => 1]);

        [, $body] = $this->mtCall('exit', $this->asha);

        $this->assertFalse($body['data']['can_withdraw']);
        $this->assertSame('Notice Period', $body['data']['status']);
        $this->assertSame('Notice period', $body['data']['status_label']);
        $this->assertSame('Voluntary exit', $body['data']['exit_type_label']);
        $this->assertTrue($body['data']['exit_interview_done']);
    }

    public function test_only_a_resignation_in_the_initiated_status_can_be_withdrawn(): void
    {
        // right status, wrong type: an exit the company started
        $this->mtCase($this->asha, ['exit_type' => 'involuntary', 'status' => 'initiated']);
        [, $body] = $this->mtCall('exit', $this->asha);
        $this->assertFalse($body['data']['can_withdraw'], 'initiated but not a resignation');

        DB::table('talent_offboarding_cases')->delete();
        $this->mtCase($this->asha, ['exit_type' => 'resignation', 'status' => 'notice-period']);
        [, $body] = $this->mtCall('exit', $this->asha);
        $this->assertFalse($body['data']['can_withdraw'], 'a resignation HR has moved on');
    }

    public function test_the_page_shows_only_the_callers_own_case(): void
    {
        $this->mtCase($this->ravi, ['exit_reason' => 'Ravi leaves']);
        $this->mtCase($this->outsider, ['exit_reason' => 'Omar leaves'], self::OTHER_ORG);
        // a stray row of the other organisation that carries Asha's id
        $this->mtCase($this->asha, ['exit_reason' => 'Stray'], self::OTHER_ORG);
        $this->mtCase($this->asha, ['exit_reason' => 'Deleted', 'deleted_at' => self::NOW]);

        [, $body] = $this->mtCall('exit', $this->asha, 'GET', ['employee_id' => $this->ravi, 'user_id' => $this->ravi, 'id' => 1]);

        $this->assertNull($body['data']);

        $own = $this->mtCase($this->asha, ['exit_reason' => 'Mine']);
        [, $body] = $this->mtCall('exit', $this->asha);
        $this->assertSame($own, $body['data']['id']);
        $this->assertSame('Mine', $body['data']['exit_reason']);
    }

    public function test_a_withdrawn_resignation_is_not_shown_and_a_closed_exit_is_shown_for_90_days(): void
    {
        $this->mtCase($this->asha, ['status' => 'cancelled', 'exit_type' => 'resignation']);
        [, $body] = $this->mtCall('exit', $this->asha);
        $this->assertNull($body['data'], 'withdrawn');

        $closed = $this->mtCase($this->asha, ['status' => 'Closed', 'updated_at' => '2026-11-01 10:00:00']);
        [, $body] = $this->mtCall('exit', $this->asha);
        $this->assertSame($closed, $body['data']['id'], 'closed 50 days ago');
        $this->assertSame('Closed', $body['data']['status_label']);

        DB::table('talent_offboarding_cases')->where('id', $closed)->update(['updated_at' => '2026-08-01 10:00:00']);
        [, $body] = $this->mtCall('exit', $this->asha);
        $this->assertNull($body['data'], 'closed 142 days ago');
    }

    public function test_the_summary_carries_the_exit_in_one_line(): void
    {
        $this->ashasResignation();

        [, $body] = $this->mtCall('summary', $this->asha);

        $this->assertSame(
            ['has_case' => true, 'status' => 'initiated', 'status_label' => 'Resignation submitted', 'last_working_day' => '2027-01-31'],
            $body['data']['exit']
        );
    }

    /* ------------------------------------------------------------------ *
     * POST /exit/resign
     * ------------------------------------------------------------------ */

    public function test_resigning_writes_the_callers_own_case_from_their_own_record(): void
    {
        [$code, $body] = $this->mtCall('resign', $this->asha, 'POST', $this->resignation(['notes' => '  Thank you for everything.  ']));

        $this->assertSame(201, $code);
        $this->assertTrue($body['status']);

        $rows = $this->caseRows();
        $this->assertCount(1, $rows);
        $row = $rows[0];

        $this->assertSame(self::ORG, (int) $row['sub_institute_id']);
        $this->assertSame($this->asha, (int) $row['employee_id']);
        $this->assertSame(11, (int) $row['department_id'], 'the person\'s own department');
        $this->assertSame($this->manager, (int) $row['manager_id'], 'the person\'s own reporting manager');
        $this->assertSame('resignation', $row['exit_type']);
        $this->assertSame('initiated', $row['status']);
        $this->assertSame('Better Opportunity', $row['exit_reason']);
        $this->assertSame('2026-12-21', substr($row['notice_date'], 0, 10), 'notice given today');
        $this->assertSame('2027-01-31', substr($row['last_working_day'], 0, 10));
        $this->assertSame($this->asha, (int) $row['created_by']);
        $this->assertSame($this->asha, (int) $row['updated_by']);
        $this->assertNull($row['deleted_at']);
        $this->assertNull($row['location'], 'no centre set, and never an invented one');
        $this->assertSame(0, (int) $row['exit_interview_done']);

        $this->assertSame(OffboardingCaseFactory::DEFAULT_CLEARANCE_TASKS, json_decode($row['clearance_tasks'], true));
        $this->assertNull($row['documents'], 'HR\'s own show() seeds its honest list when this is empty');

        $comments = json_decode($row['comments'], true);
        $this->assertCount(1, $comments);
        $this->assertSame('Thank you for everything.', $comments[0]['comment']);
        $this->assertSame('Asha Patel', $comments[0]['author']);
        $this->assertSame('AP', $comments[0]['initials']);

        $log = json_decode($row['activity_log'], true);
        $this->assertCount(1, $log);
        $this->assertSame('Resignation Submitted', $log[0]['action']);
        $this->assertSame('Asha Patel', $log[0]['actor']);

        // the answer is the exit page's own shape
        [, $page] = $this->mtCall('exit', $this->asha);
        $this->assertSame($page['data'], $body['data']);
        $this->assertTrue($body['data']['can_withdraw']);
        $this->assertSame('Your resignation has been submitted.', $body['message']);
    }

    public function test_resigning_with_no_notes_writes_no_comment_and_no_manager_is_invented(): void
    {
        $this->mtCall('resign', $this->ravi, 'POST', $this->resignation());

        $row = $this->caseRows()[0];
        $this->assertSame([], json_decode($row['comments'], true));
        $this->assertNull($row['manager_id']);
        $this->assertSame(12, (int) $row['department_id']);
    }

    public function test_the_request_cannot_pick_whose_exit_it_is(): void
    {
        $this->mtCall('resign', $this->asha, 'POST', $this->resignation([
            'employee_id' => $this->ravi, 'user_id' => $this->ravi, 'sub_institute_id' => self::OTHER_ORG, 'department_id' => 99, 'manager_id' => $this->outsider,
            'status' => 'Closed', 'exit_type' => 'termination', 'created_by' => $this->ravi,
        ]));

        $rows = $this->caseRows();
        $this->assertCount(1, $rows);
        $this->assertSame($this->asha, (int) $rows[0]['employee_id']);
        $this->assertSame(self::ORG, (int) $rows[0]['sub_institute_id']);
        $this->assertSame(11, (int) $rows[0]['department_id']);
        $this->assertSame($this->manager, (int) $rows[0]['manager_id']);
        $this->assertSame('initiated', $rows[0]['status']);
        $this->assertSame('resignation', $rows[0]['exit_type']);
        $this->assertSame($this->asha, (int) $rows[0]['created_by']);
        $this->assertSame(0, DB::table('talent_offboarding_cases')->where('employee_id', $this->ravi)->count());
    }

    public function test_resigning_is_refused_while_an_exit_is_in_flight_in_either_status_vocabulary(): void
    {
        foreach (['initiated', 'notice-period', 'clearance', 'exit-interview', 'awaiting-fnf', 'Resignation Submitted', 'Notice Period', 'Clearance', 'Exit Interview', 'Awaiting F&F'] as $status) {
            DB::table('talent_offboarding_cases')->delete();
            $this->mtCase($this->asha, ['status' => $status]);

            [$code, $body] = $this->mtCall('resign', $this->asha, 'POST', $this->resignation());

            $this->assertSame(422, $code, $status);
            $this->assertFalse($body['status'], $status);
            $this->assertCount(1, $this->caseRows(), "$status: no second case");
        }
    }

    public function test_a_second_resignation_straight_after_the_first_is_refused_and_leaves_one_row(): void
    {
        $this->mtCall('resign', $this->asha, 'POST', $this->resignation());

        [$code, $body] = $this->mtCall('resign', $this->asha, 'POST', $this->resignation(['exit_reason' => 'Different']));

        $this->assertSame(422, $code);
        $this->assertFalse($body['status']);
        $this->assertCount(1, $this->caseRows());
        $this->assertSame('Better Opportunity', $this->caseRows()[0]['exit_reason']);
    }

    public function test_a_closed_or_withdrawn_exit_does_not_stop_a_new_resignation_and_another_persons_case_never_does(): void
    {
        $this->mtCase($this->asha, ['status' => 'Closed']);
        $this->mtCase($this->asha, ['status' => 'cancelled', 'exit_type' => 'resignation']);
        $this->mtCase($this->asha, ['status' => 'Notice Period', 'deleted_at' => self::NOW]);
        $this->mtCase($this->ravi, ['status' => 'Notice Period']);
        $this->mtCase($this->asha, ['status' => 'Notice Period'], self::OTHER_ORG);

        [$code] = $this->mtCall('resign', $this->asha, 'POST', $this->resignation());

        $this->assertSame(201, $code);
        $this->assertSame(1, DB::table('talent_offboarding_cases')->where('employee_id', $this->asha)->where('status', 'initiated')->count());
    }

    public function test_resigning_with_a_bad_request_writes_nothing(): void
    {
        $bad = [
            'no last day'            => ['exit_reason' => 'Relocation'],
            'no reason'              => ['last_working_day' => '2027-01-31'],
            'yesterday'              => $this->resignation(['last_working_day' => '2026-12-20']),
            'not a date'             => $this->resignation(['last_working_day' => 'tomorrow']),
            'wrong date format'      => $this->resignation(['last_working_day' => '31/01/2027']),
            'reason of 192'          => $this->resignation(['exit_reason' => str_repeat('a', 192)]),
            'blank reason'           => $this->resignation(['exit_reason' => '   ']),
            'reason not text'        => $this->resignation(['exit_reason' => ['x']]),
            'notes of 2001'          => $this->resignation(['notes' => str_repeat('n', 2001)]),
        ];

        foreach ($bad as $label => $body) {
            [$code, $response] = $this->mtCall('resign', $this->asha, 'POST', $body);

            $this->assertSame(422, $code, $label);
            $this->assertFalse($response['status'], $label);
            $this->assertNotSame('', $response['message'], $label);
        }

        $this->assertSame(0, $this->mtCount('talent_offboarding_cases'));

        // the edges that ARE allowed: today, and the longest reason and notes
        [$code] = $this->mtCall('resign', $this->asha, 'POST', $this->resignation(['last_working_day' => '2026-12-21', 'exit_reason' => str_repeat('a', 191), 'notes' => str_repeat('n', 2000)]));
        $this->assertSame(201, $code);
    }

    public function test_a_persons_work_centre_is_recorded_as_the_place_they_work_and_another_organisations_centre_is_not(): void
    {
        $this->installCentres();
        DB::table('org_locations')->insert([
            ['id' => 1, 'sub_institute_id' => self::ORG, 'name' => 'Surat Centre'],
            ['id' => 2, 'sub_institute_id' => self::OTHER_ORG, 'name' => 'Pune Centre'],
        ]);
        DB::table('tbluser')->where('id', $this->asha)->update(['location_id' => 1]);
        DB::table('tbluser')->where('id', $this->ravi)->update(['location_id' => 2]);

        $this->mtCall('resign', $this->asha, 'POST', $this->resignation());
        $this->mtCall('resign', $this->ravi, 'POST', $this->resignation());

        $this->assertSame('Surat Centre', DB::table('talent_offboarding_cases')->where('employee_id', $this->asha)->value('location'));
        $this->assertNull(DB::table('talent_offboarding_cases')->where('employee_id', $this->ravi)->value('location'));
    }

    /* ------------------------------------------------------------------ *
     * POST /exit/withdraw
     * ------------------------------------------------------------------ */

    public function test_withdrawing_keeps_the_row_marks_it_cancelled_and_returns_the_page_to_empty(): void
    {
        $this->mtCall('resign', $this->asha, 'POST', $this->resignation());
        $case = (int) DB::table('talent_offboarding_cases')->value('id');

        [$code, $body] = $this->mtCall('withdraw', $this->asha, 'POST');

        $this->assertSame(200, $code);
        $this->assertTrue($body['status']);
        $this->assertNull($body['data']);

        $row = (array) DB::table('talent_offboarding_cases')->where('id', $case)->first();
        $this->assertSame('cancelled', $row['status']);
        $this->assertNull($row['deleted_at'], 'soft, never a delete');
        $this->assertSame($this->asha, (int) $row['updated_by']);
        $log = json_decode($row['activity_log'], true);
        $this->assertSame(['Resignation Submitted', 'Resignation Withdrawn'], array_column($log, 'action'));
        $this->assertSame('Asha Patel', $log[1]['actor']);

        [, $page] = $this->mtCall('exit', $this->asha);
        $this->assertNull($page['data']);

        // and the person may resign again
        [$code] = $this->mtCall('resign', $this->asha, 'POST', $this->resignation());
        $this->assertSame(201, $code);
        $this->assertSame(2, DB::table('talent_offboarding_cases')->where('employee_id', $this->asha)->count());
    }

    public function test_withdrawing_twice_the_second_time_is_422_and_writes_nothing(): void
    {
        $case = $this->ashasResignation();
        $this->mtCall('withdraw', $this->asha, 'POST');
        $after = (array) DB::table('talent_offboarding_cases')->where('id', $case)->first();

        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse(self::NOW, 'UTC')->addHours(3));
        [$code, $body] = $this->mtCall('withdraw', $this->asha, 'POST');

        $this->assertSame(422, $code);
        $this->assertFalse($body['status']);
        $this->assertSame($after, (array) DB::table('talent_offboarding_cases')->where('id', $case)->first());
    }

    public function test_a_person_with_nothing_to_withdraw_gets_422_not_a_server_error(): void
    {
        [$code, $body] = $this->mtCall('withdraw', $this->asha, 'POST');

        $this->assertSame(422, $code);
        $this->assertFalse($body['status']);
    }

    public function test_a_case_hr_has_moved_on_or_opened_can_not_be_withdrawn_and_is_left_as_it_was(): void
    {
        foreach ([
            'hr moved it on'           => ['exit_type' => 'resignation', 'status' => 'notice-period'],
            'hr opened it (title case)' => ['exit_type' => 'voluntary', 'status' => 'Notice Period'],
            'initiated but company-led' => ['exit_type' => 'involuntary', 'status' => 'initiated'],
            'closed'                   => ['exit_type' => 'resignation', 'status' => 'Closed'],
        ] as $label => $over) {
            DB::table('talent_offboarding_cases')->delete();
            $case = $this->mtCase($this->asha, $over);
            $before = (array) DB::table('talent_offboarding_cases')->where('id', $case)->first();

            [$code, $body] = $this->mtCall('withdraw', $this->asha, 'POST');

            $this->assertSame(422, $code, $label);
            $this->assertFalse($body['status'], $label);
            $this->assertSame($before, (array) DB::table('talent_offboarding_cases')->where('id', $case)->first(), $label);
        }
    }

    public function test_somebody_elses_resignation_is_never_withdrawn(): void
    {
        $ravisInOrg = $this->mtCase($this->ravi, ['exit_type' => 'resignation', 'status' => 'initiated']);
        $ravisInOther = $this->mtCase($this->asha, ['exit_type' => 'resignation', 'status' => 'initiated'], self::OTHER_ORG);   // names Asha's id, but is the other organisation's
        $deleted = $this->mtCase($this->asha, ['exit_type' => 'resignation', 'status' => 'initiated', 'deleted_at' => self::NOW]);
        $before = $this->caseRows();

        // Asha asks to withdraw, naming Ravi's case in every way a client could
        [$code, $body] = $this->mtCall('withdraw', $this->asha, 'POST', ['id' => $ravisInOrg, 'case_id' => $ravisInOrg, 'employee_id' => $this->ravi, 'user_id' => $this->ravi]);

        $this->assertSame(422, $code);
        $this->assertFalse($body['status']);
        $this->assertSame($before, $this->caseRows());
        $this->assertSame('initiated', DB::table('talent_offboarding_cases')->where('id', $ravisInOrg)->value('status'));
        $this->assertSame('initiated', DB::table('talent_offboarding_cases')->where('id', $ravisInOther)->value('status'));
        $this->assertSame('initiated', DB::table('talent_offboarding_cases')->where('id', $deleted)->value('status'));
    }

    public function test_no_token_is_refused_on_every_exit_endpoint_and_nothing_is_sent_to_anyone(): void
    {
        Mail::fake();
        Notification::fake();

        foreach (['exit' => 'GET', 'resign' => 'POST', 'withdraw' => 'POST'] as $method => $verb) {
            [$code, $body] = $this->mtCall($method, null, $verb, $this->resignation());
            $this->assertSame(401, $code, $method);
            $this->assertFalse($body['status'], $method);
        }
        $this->assertSame(0, $this->mtCount('talent_offboarding_cases'));

        $this->mtCall('resign', $this->asha, 'POST', $this->resignation());
        $this->mtCall('withdraw', $this->asha, 'POST');

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }
}
