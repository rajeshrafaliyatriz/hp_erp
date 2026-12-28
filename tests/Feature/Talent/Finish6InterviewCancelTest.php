<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\talent_interviewschedulescontroller;
use App\Http\Middleware\RequireProfile;
use App\Models\talent\talent_jobapplication;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * HR CANCELS AN INTERVIEW THAT HAS NOT STARTED (finish run of 24 Dec 2026, track BE-6, decision D2), through the controller as the route calls it, on the world of BE-1 (two organisations,
 * people with each role, real Sanctum tokens, in-memory sqlite, the clock frozen at 22 Dec 2026 10:00 UTC).
 *
 *   - Only a Scheduled interview whose date and time are still ahead can be cancelled, and only with a reason of 3 to 500 characters (after trimming). A Completed, a decided, an already
 *     Cancelled one and one that has started are a plain 422 that writes nothing.
 *   - The row is kept: status `Cancelled` with the reason, who and when. The candidate goes back to `Shortlisted` ONLY from `Interview Scheduled` and ONLY when no other live Scheduled
 *     interview of theirs remains: never a general backward move.
 *   - Another organisation's interview is a 404; the route carries the same gate as the other schedule writes (admin, HR, recruiter).
 *   - The generic edits neither set nor leave `Cancelled`; a cancelled interview counts nowhere as scheduled; a host that has not run the migration yet can still cancel.
 *
 * The audit line of the route (`recruitment.interview_cancelled`) is proved on the real floor in Finish6AuditTest.
 */
class Finish6InterviewCancelTest extends TestCase
{
    use BuildsClosureBe1World;

    private const MIGRATION = 'database/migrations/2027_01_29_110000_add_cancel_columns_and_cancelled_status_to_talent_interview_schedules.php';

    private const ALREADY_STARTED = 'This interview has already started or passed, so it cannot be cancelled.';

    private const ONLY_SCHEDULED = 'Only a scheduled interview can be cancelled.';

    private const NO_REASON = 'A reason is required to cancel an interview (3 to 500 characters).';

    private int $job;

    private int $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
        (require base_path(self::MIGRATION))->up();   // the three columns the cancel keeps (sqlite has no ENUM to widen)

        $this->job = $this->posting();
        $this->candidate = $this->application($this->job, 'Interview Scheduled');
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function schedules(): talent_interviewschedulescontroller
    {
        return app(talent_interviewschedulescontroller::class);
    }

    /** @return array{0: int, 1: array<string, mixed>} HR's press of "Cancel interview" (POST interview-schedules/{id}/cancel) */
    private function cancel(int $interview, mixed $reason = 'The candidate is no longer available', ?int $person = null): array
    {
        return $this->send($this->schedules(), 'cancel', $person ?? $this->hr, 'POST', ['reason' => $reason], [], (string) $interview);
    }

    /**
     * Now on the ORGANISATION's own clock (wave 2, slice S4, changed on purpose): the date and the time of an interview are typed by people in the organisation's timezone, and the cancel
     * compares them with that clock (App\Services\Talent\InterviewClock). They used to be compared with UTC `now()`, which put an Indian organisation's interview 5.5 hours out.
     */
    private function local(): \Illuminate\Support\Carbon
    {
        return now(\App\Domain\MasterSetup\TenantClock::timezone(self::ORG));
    }

    /** The date and time columns of an interview that starts `$minutes` from now (negative: that long ago), on the organisation's clock. @return array<string, string> */
    private function startingIn(int $minutes): array
    {
        $when = $this->local()->addMinutes($minutes);

        return ['interview_date' => $when->toDateString(), 'time' => $when->format('H:i:s')];
    }

    private function applicationStatus(?int $application = null): string
    {
        return (string) $this->statusOf('talent_job_applications', $application ?? $this->candidate);
    }

    /** @return array<string, mixed> the whole row of an interview, to prove that nothing was written */
    private function snapshot(int $interview): array
    {
        return (array) $this->row('talent_interview_schedules', $interview);
    }

    /** @param array<string, mixed> $over @return array<string, mixed> a valid edit of an interview as the form sends it */
    private function form(array $over = []): array
    {
        return $over + ['status' => 'Scheduled', 'interviewer_id' => [$this->hr, $this->recruiter], 'interview_date' => '2030-02-01', 'time' => '11:00', 'location' => 'Room 2'];
    }

    // ── the happy path ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_scheduled_interview_is_cancelled_with_its_reason_who_and_when_and_nothing_is_deleted(): void
    {
        $interview = $this->interview($this->job, $this->candidate, $this->startingIn(30));
        $before = $this->snapshot($interview);

        [$code, $json] = $this->cancel($interview, '  The candidate is no longer available  ', $this->recruiter);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame(1, $json['status']);
        $this->assertSame('Interview cancelled.', $json['message']);

        $row = $this->snapshot($interview);
        $this->assertSame('Cancelled', $row['status']);
        $this->assertSame('The candidate is no longer available', $row['cancel_reason'], 'the reason is kept, trimmed');
        $this->assertSame($this->recruiter, (int) $row['cancelled_by'], 'by the token\'s owner');
        $this->assertSame(now()->toDateTimeString(), $row['cancelled_at']);
        $this->assertSame($this->recruiter, (int) $row['updated_by']);
        $this->assertNull($row['deleted_at'], 'cancelled, not deleted');
        $this->assertSame(1, DB::table('talent_interview_schedules')->count());

        foreach (['job_id', 'applicant_id', 'round_no', 'interview_date', 'time', 'interviewer_id', 'sub_institute_id', 'created_by'] as $untouched) {
            $this->assertSame($before[$untouched], $row[$untouched], "{$untouched} is not touched by a cancel");
        }

        $this->assertSame($interview, $json['data']['id']);
        $this->assertSame('Cancelled', $json['data']['status']);
        $this->assertSame('The candidate is no longer available', $json['data']['cancel_reason']);
        $this->assertSame($this->candidate, $json['data']['candidate_id']);
        $this->assertSame('Shortlisted', $json['data']['candidate_status']);
        $this->assertTrue($json['data']['candidate_moved_back']);
        $this->assertSame('Shortlisted', $this->applicationStatus(), 'the only interview on the calendar was cancelled: the candidate is back at Shortlisted');
    }

    public function test_who_cancelled_is_the_token_owner_whatever_the_body_says(): void
    {
        $interview = $this->interview($this->job, $this->candidate);

        [$code] = $this->send($this->schedules(), 'cancel', $this->hr, 'POST', ['reason' => 'Panel not available', 'user_id' => $this->admin, 'cancelled_by' => $this->admin, 'status' => 'Completed'], [], (string) $interview);

        $this->assertSame(200, $code);
        $this->assertSame($this->hr, (int) $this->row('talent_interview_schedules', $interview)->cancelled_by);
        $this->assertSame('Cancelled', $this->statusOf('talent_interview_schedules', $interview), 'the status is not taken from the request');
    }

    // ── the reason ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: string}> every way the reason can be wrong, and the sentence HR reads */
    public static function badReasons(): array
    {
        return [
            'nothing' => [null, self::NO_REASON],
            'an empty string' => ['', self::NO_REASON],
            'only spaces' => ['      ', self::NO_REASON],
            'a list' => [['a reason'], self::NO_REASON],
            'two characters' => ['ab', 'The reason must be at least 3 characters.'],
            'two characters between spaces' => ['   ab   ', 'The reason must be at least 3 characters.'],
            'five hundred and one characters' => [str_repeat('x', 501), 'The reason must not be longer than 500 characters.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badReasons')]
    public function test_a_reason_that_is_missing_or_not_3_to_500_characters_is_refused_and_nothing_is_written(mixed $reason, string $sentence): void
    {
        $interview = $this->interview($this->job, $this->candidate);
        $before = $this->snapshot($interview);

        [$code, $json] = $this->cancel($interview, $reason);

        $this->assertSame(422, $code);
        $this->assertSame(0, $json['status']);
        $this->assertSame($sentence, $json['message']);
        $this->assertSame($before, $this->snapshot($interview), 'nothing was written');
        $this->assertSame('Interview Scheduled', $this->applicationStatus());
    }

    public function test_the_edges_of_the_reason_are_accepted(): void
    {
        foreach (['abc', '  abc  ', str_repeat('x', 500), '  ' . str_repeat('é', 500) . '  '] as $reason) {
            $interview = $this->interview($this->job, $this->candidate);

            [$code, $json] = $this->cancel($interview, $reason);

            $this->assertSame(200, $code, mb_strlen($reason) . ' characters: ' . json_encode($json));
            $this->assertSame(trim($reason), $this->row('talent_interview_schedules', $interview)->cancel_reason);
        }
    }

    // ── what cannot be cancelled ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_interview_that_is_not_scheduled_or_has_started_is_a_plain_422_that_writes_nothing(): void
    {
        $cases = [
            'completed' => [['status' => 'Completed'], 'A completed interview cannot be cancelled.'],
            'already cancelled' => [['status' => 'Cancelled', 'cancel_reason' => 'First reason'], 'This interview is already cancelled.'],
            'decided: selected' => [['status' => 'Selected'], self::ONLY_SCHEDULED],
            'decided: rejected' => [['status' => 'Rejected'], self::ONLY_SCHEDULED],
            'under review' => [['status' => 'Under Review'], self::ONLY_SCHEDULED],
            'pending review' => [['status' => 'Pending Review'], self::ONLY_SCHEDULED],
            'no status at all' => [['status' => null], self::ONLY_SCHEDULED],
            'started half an hour ago' => [$this->startingIn(-30), self::ALREADY_STARTED],
            'yesterday' => [['interview_date' => '2026-12-21', 'time' => '15:00:00'], self::ALREADY_STARTED],
            'yesterday, no time given' => [['interview_date' => '2026-12-21', 'time' => null], self::ALREADY_STARTED],
            'last year' => [['interview_date' => '2025-06-01', 'time' => '09:00:00'], self::ALREADY_STARTED],
        ];

        foreach ($cases as $name => [$over, $sentence]) {
            $interview = $this->interview($this->job, $this->candidate, $over);
            $before = $this->snapshot($interview);

            [$code, $json] = $this->cancel($interview);

            $this->assertSame(422, $code, $name);
            $this->assertSame(0, $json['status'], $name);
            $this->assertSame($sentence, $json['message'], $name);
            $this->assertSame($before, $this->snapshot($interview), "{$name}: nothing was written");
            $this->assertSame('Interview Scheduled', $this->applicationStatus(), "{$name}: the candidate was not moved");
        }
    }

    public function test_the_first_reason_survives_a_second_cancel(): void
    {
        $interview = $this->interview($this->job, $this->candidate);

        $this->assertSame(200, $this->cancel($interview, 'First reason', $this->hr)[0]);
        [$code, $json] = $this->cancel($interview, 'Second reason', $this->recruiter);

        $this->assertSame(422, $code);
        $this->assertSame('This interview is already cancelled.', $json['message']);
        $row = $this->snapshot($interview);
        $this->assertSame('First reason', $row['cancel_reason']);
        $this->assertSame($this->hr, (int) $row['cancelled_by']);
    }

    public function test_the_start_is_the_date_and_the_time_together_read_on_the_organisations_clock(): void
    {
        $ahead = [
            'one minute ahead' => $this->startingIn(1),
            'later today, with a 12-hour time' => ['interview_date' => $this->local()->toDateString(), 'time' => '11:59 PM'],
            'today, no time given: the day is not over' => ['interview_date' => $this->local()->toDateString(), 'time' => null],
            'today, a time nobody can read: the day decides' => ['interview_date' => $this->local()->toDateString(), 'time' => 'soon'],
            'a date column that carries its own midnight, and a time ahead' => ['interview_date' => $this->local()->toDateString() . ' 00:00:00', 'time' => $this->local()->addHour()->format('H:i:s')],
            'tomorrow, no time given' => ['interview_date' => $this->local()->addDay()->toDateString(), 'time' => null],
            'no date at all' => ['interview_date' => null, 'time' => null],
        ];

        foreach ($ahead as $name => $over) {
            $interview = $this->interview($this->job, $this->candidate, $over);

            $this->assertSame(200, $this->cancel($interview)[0], "{$name}: can still be cancelled");
        }

        $started = [
            'exactly now' => $this->startingIn(0),
            'a minute ago' => $this->startingIn(-1),
            'earlier today, with a 12-hour time' => ['interview_date' => $this->local()->toDateString(), 'time' => '12:01 AM'],
            'a date column that carries its own midnight, and a time that has passed' => ['interview_date' => $this->local()->toDateString() . ' 00:00:00', 'time' => $this->local()->subHour()->format('H:i:s')],
        ];

        foreach ($started as $name => $over) {
            $interview = $this->interview($this->job, $this->candidate, $over);

            [$code, $json] = $this->cancel($interview);

            $this->assertSame(422, $code, "{$name}: has started");
            $this->assertSame(self::ALREADY_STARTED, $json['message'], $name);
        }
    }

    // ── the candidate ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_candidate_stays_where_they_are_while_another_interview_of_theirs_is_still_scheduled(): void
    {
        $first = $this->interview($this->job, $this->candidate, ['round_no' => 1]);
        $second = $this->interview($this->job, $this->candidate, ['round_no' => 2, 'interview_date' => '2030-03-01']);

        [, $json] = $this->cancel($first);

        $this->assertFalse($json['data']['candidate_moved_back']);
        $this->assertSame('Interview Scheduled', $this->applicationStatus(), 'round 2 is still on the calendar');

        [, $json] = $this->cancel($second);

        $this->assertTrue($json['data']['candidate_moved_back'], 'the last one on the calendar was cancelled');
        $this->assertSame('Shortlisted', $this->applicationStatus());
    }

    public function test_interviews_that_are_not_on_the_calendar_or_not_theirs_do_not_hold_the_candidate_back(): void
    {
        $other = $this->application($this->job, 'Interview Scheduled', ['first_name' => 'Other']);
        $outsiderJob = $this->posting([], self::OTHER_ORG);
        // an interview that is no longer a live Scheduled one, one that was deleted, one of another candidate and one of ANOTHER organisation whose candidate has the same number
        $this->interview($this->job, $this->candidate, ['status' => 'Completed', 'round_no' => 1]);
        $this->interview($this->job, $this->candidate, ['status' => 'Cancelled', 'round_no' => 2]);
        $this->interview($this->job, $this->candidate, ['status' => 'Scheduled', 'round_no' => 3, 'deleted_at' => '2026-12-01 09:00:00']);
        $this->interview($this->job, $other, ['status' => 'Scheduled', 'round_no' => 1]);
        $this->interview($outsiderJob, $this->candidate, ['status' => 'Scheduled', 'round_no' => 1], self::OTHER_ORG);
        $live = $this->interview($this->job, $this->candidate, ['round_no' => 4]);

        [, $json] = $this->cancel($live);

        $this->assertTrue($json['data']['candidate_moved_back']);
        $this->assertSame('Shortlisted', $this->applicationStatus());
        $this->assertSame('Interview Scheduled', $this->applicationStatus($other), 'somebody else\'s candidate is not touched');
    }

    public function test_only_a_candidate_at_interview_scheduled_goes_back_and_nobody_else_moves(): void
    {
        foreach (['Shortlisted', 'Pending Review', 'Under Review', 'Assessment', 'Completed', 'Offered', 'Hired', 'Rejected'] as $status) {
            $application = $this->application($this->job, $status);
            $interview = $this->interview($this->job, $application);

            [$code, $json] = $this->cancel($interview);

            $this->assertSame(200, $code, $status);
            $this->assertSame('Cancelled', $this->statusOf('talent_interview_schedules', $interview), $status);
            $this->assertFalse($json['data']['candidate_moved_back'], $status);
            $this->assertSame($status, $this->applicationStatus($application), "{$status}: not moved");
        }
    }

    public function test_the_backward_step_is_a_narrow_rule_and_the_forward_only_move_is_still_forward_only(): void
    {
        $application = talent_jobapplication::findOrFail($this->candidate);   // Interview Scheduled

        $this->assertFalse($application->advanceTo('Shortlisted'), 'advanceTo never goes back');
        $this->assertSame('Interview Scheduled', $this->applicationStatus());

        $this->assertTrue($application->fallBackToShortlisted(), 'with no interview on the calendar the narrow rule applies');
        $this->assertSame('Shortlisted', $application->status);
        $this->assertFalse($application->fallBackToShortlisted(), 'and it is not a loop: from Shortlisted it moves nothing');
        $this->assertTrue($application->advanceTo('Interview Scheduled'), 'scheduling again moves the candidate forward as before');
        $this->assertSame('Interview Scheduled', $this->applicationStatus());
    }

    public function test_a_candidate_who_was_moved_meanwhile_is_not_overwritten(): void
    {
        $application = talent_jobapplication::findOrFail($this->candidate);
        DB::table('talent_job_applications')->where('id', $this->candidate)->update(['status' => 'Rejected']);   // somebody rejected them after the model was read

        $this->assertFalse($application->fallBackToShortlisted());
        $this->assertSame('Rejected', $this->applicationStatus());
    }

    // ── whose interview ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_interview_and_a_deleted_one_are_a_404_and_stay_as_they_were(): void
    {
        $outsiderJob = $this->posting([], self::OTHER_ORG);
        $outsiderCandidate = $this->application($outsiderJob, 'Interview Scheduled', [], self::OTHER_ORG);
        $theirs = $this->interview($outsiderJob, $outsiderCandidate, [], self::OTHER_ORG);
        $deleted = $this->interview($this->job, $this->candidate, ['deleted_at' => '2026-12-01 09:00:00']);
        $before = [$this->snapshot($theirs), $this->snapshot($deleted)];

        [$code, $json] = $this->cancel($theirs);
        $this->assertSame(404, $code);
        $this->assertSame('Interview not found.', $json['message']);
        $this->assertSame(404, $this->cancel($deleted)[0]);
        $this->assertSame(404, $this->cancel(987654)[0], 'an id that is nobody\'s');

        $this->assertSame($before, [$this->snapshot($theirs), $this->snapshot($deleted)]);
        $this->assertSame('Interview Scheduled', $this->applicationStatus($outsiderCandidate));

        // the other organisation's own HR can cancel it, and their candidate goes back
        [$code, $json] = $this->cancel($theirs, 'Position put on hold', $this->outsider);
        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('Shortlisted', $this->applicationStatus($outsiderCandidate));
        $this->assertSame('Interview Scheduled', $this->applicationStatus(), 'and this organisation\'s candidate is not touched');
    }

    public function test_a_request_with_no_token_is_a_401_and_writes_nothing(): void
    {
        $interview = $this->interview($this->job, $this->candidate);
        $before = $this->snapshot($interview);

        [$code, $json] = $this->send($this->schedules(), 'cancel', null, 'POST', ['reason' => 'No token here'], [], (string) $interview);

        $this->assertSame(401, $code);
        $this->assertSame('Token not provided', $json['message']);
        $this->assertSame($before, $this->snapshot($interview));
    }

    public function test_the_route_carries_the_gate_of_the_other_schedule_writes_and_only_the_hiring_roles_pass_it(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/interview-schedules/12/cancel', 'POST'));
        $edit = app('router')->getRoutes()->match(Request::create('/api/interview-schedules/12', 'PUT'));

        $this->assertSame('api/interview-schedules/{id}/cancel', $route->uri());
        $this->assertSame('cancel', explode('@', $route->getActionName())[1]);
        $this->assertContains('profile:admin,hr,recruiter', $route->gatherMiddleware());
        $this->assertSame(
            array_values(preg_grep('/^profile:/', $edit->gatherMiddleware())),
            array_values(preg_grep('/^profile:/', $route->gatherMiddleware())),
            'the same gate as editing an interview'
        );
        $this->assertSame('[0-9]+', $route->wheres['id'] ?? null, 'the id must be a number');

        // the gate itself, run as the route runs it, with real tokens
        foreach ([[$this->employee, 403], [$this->hr, 200], [$this->recruiter, 200], [$this->admin, 200]] as [$person, $expected]) {
            $request = Request::create('/api/interview-schedules/12/cancel', 'POST', ['token' => $this->otToken($person)]);
            $response = (new RequireProfile())->handle($request, fn () => response()->json(['passed' => true]), 'admin', 'hr', 'recruiter');

            $this->assertSame($expected, $response->getStatusCode(), 'person ' . $person);
        }

        $response = (new RequireProfile())->handle(Request::create('/api/interview-schedules/12/cancel', 'POST'), fn () => response()->json(['passed' => true]), 'admin', 'hr', 'recruiter');
        $this->assertSame(401, $response->getStatusCode(), 'no token');
    }

    // ── a cancelled interview counts nowhere as scheduled ───────────────────────────────────────────────────────────────────────

    public function test_a_cancelled_interview_stays_in_the_list_with_its_status_and_is_not_a_scheduled_one(): void
    {
        $cancelled = $this->interview($this->job, $this->candidate, ['round_no' => 1]);
        $live = $this->interview($this->job, $this->candidate, ['round_no' => 2]);
        $this->assertSame(200, $this->cancel($cancelled, 'Panel not available')[0]);

        [$code, $all] = $this->send($this->schedules(), 'index', $this->hr, 'GET');
        $this->assertSame(200, $code);
        $byId = collect($all['data'])->keyBy('id');
        $this->assertSame('Cancelled', $byId[$cancelled]['status'], 'it stays in the list, with its status');
        $this->assertSame('Panel not available', $byId[$cancelled]['cancel_reason']);
        $this->assertSame('Scheduled', $byId[$live]['status']);

        [, $scheduled] = $this->send($this->schedules(), 'index', $this->hr, 'GET', ['status' => 'Scheduled']);
        $this->assertSame([$live], array_map('intval', array_column($scheduled['data'], 'id')), 'asked for the Scheduled ones, the cancelled one is not among them');

        $application = talent_jobapplication::findOrFail($this->candidate);
        $this->assertTrue($application->hasLiveScheduledInterview());
        $this->assertFalse($application->hasLiveScheduledInterview($live), 'leaving the live one out, the cancelled one does not count');
    }

    public function test_the_candidate_is_listed_with_their_latest_round_that_is_still_a_round(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts), -1);   // MySQL's CONCAT, which sqlite 3.39 does not have
        $roundOne = $this->interview($this->job, $this->candidate, ['round_no' => 1]);
        $roundTwo = $this->interview($this->job, $this->candidate, ['round_no' => 2]);
        $this->assertSame(200, $this->cancel($roundTwo)[0]);

        [$code, $json] = $this->send($this->schedules(), 'getInterviewDetails', $this->hr, 'GET');

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame([$roundOne], array_map('intval', array_column($json['data'], 'scheduled_id')), 'round 2 was cancelled, so the candidate is still shown with round 1, which is Scheduled');
    }

    // ── the generic edits and the creation ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_edits_accept_the_word_but_neither_set_it_nor_leave_it(): void
    {
        $scheduled = $this->interview($this->job, $this->candidate);

        foreach (['PUT /interview-schedules/{id}' => fn () => $this->send($this->schedules(), 'update', $this->hr, 'PUT', $this->form(['status' => 'Cancelled']), [], (string) $scheduled),
            'PUT /interview-schedules' => fn () => $this->send($this->schedules(), 'customUpdate', $this->hr, 'PUT', $this->form(['status' => 'Cancelled', 'id' => $scheduled]))] as $site => $call) {
            [$code, $json] = $call();

            $this->assertSame(422, $code, $site);
            $this->assertSame('To cancel an interview use "Cancel interview": it asks for a reason.', $json['message'], $site);
            $this->assertSame('Scheduled', $this->statusOf('talent_interview_schedules', $scheduled), $site);
        }

        $this->assertSame(200, $this->cancel($scheduled)[0]);

        foreach (['PUT /interview-schedules/{id}' => fn (string $status) => $this->send($this->schedules(), 'update', $this->hr, 'PUT', $this->form(['status' => $status]), [], (string) $scheduled),
            'PUT /interview-schedules' => fn (string $status) => $this->send($this->schedules(), 'customUpdate', $this->hr, 'PUT', $this->form(['status' => $status, 'id' => $scheduled]))] as $site => $call) {
            foreach (['Scheduled', 'Completed', 'active'] as $status) {
                [$code, $json] = $call($status);

                $this->assertSame(422, $code, "{$site} to {$status}");
                $this->assertSame('This interview was cancelled and cannot be scheduled again. Schedule a new interview instead.', $json['message'], "{$site} to {$status}");
                $this->assertSame('Cancelled', $this->statusOf('talent_interview_schedules', $scheduled), "{$site} to {$status}");
            }

            // the word is accepted (not "invalid"), and another field of a cancelled interview can still be corrected while its status stays
            [$code, $json] = $call('Cancelled');
            $this->assertSame(200, $code, "{$site}: " . json_encode($json));
            $this->assertSame('Cancelled', $this->statusOf('talent_interview_schedules', $scheduled));
        }

        // an interview that was not cancelled edits as before
        $other = $this->interview($this->job, $this->candidate, ['round_no' => 2]);
        $this->assertSame(200, $this->send($this->schedules(), 'update', $this->hr, 'PUT', $this->form(['status' => 'Completed']), [], (string) $other)[0]);
        $this->assertSame('Completed', $this->statusOf('talent_interview_schedules', $other));
    }

    public function test_a_new_interview_cannot_be_created_as_cancelled(): void
    {
        [$code] = $this->send($this->schedules(), 'store', $this->hr, 'POST', $this->form(['status' => 'Cancelled', 'job_id' => $this->job, 'applicant_id' => (string) $this->candidate]));

        $this->assertSame(422, $code);
        $this->assertSame(0, DB::table('talent_interview_schedules')->count());
    }

    public function test_scheduling_again_after_a_cancel_moves_the_candidate_forward_again(): void
    {
        $interview = $this->interview($this->job, $this->candidate);
        $this->assertSame(200, $this->cancel($interview)[0]);
        $this->assertSame('Shortlisted', $this->applicationStatus());

        [$code, $json] = $this->send($this->schedules(), 'store', $this->hr, 'POST', $this->form(['job_id' => $this->job, 'applicant_id' => (string) $this->candidate]));

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('Interview Scheduled', $this->applicationStatus());
        $this->assertSame(2, (int) $this->row('talent_interview_schedules', (int) $json['data']['id'])->round_no, 'a new round: the cancelled one keeps its number');
    }

    // ── a host that has not run the migration yet ───────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_three_columns_can_still_cancel_and_the_migration_comes_and_goes_cleanly(): void
    {
        $migration = require base_path(self::MIGRATION);
        $this->assertTrue(Schema::hasColumn('talent_interview_schedules', 'cancel_reason'));
        $migration->up();   // repeatable: a second run changes nothing
        $this->assertTrue(Schema::hasColumn('talent_interview_schedules', 'cancelled_at'));

        $migration->down();
        foreach (['cancel_reason', 'cancelled_by', 'cancelled_at'] as $column) {
            $this->assertFalse(Schema::hasColumn('talent_interview_schedules', $column), "down() removes {$column}");
        }
        foreach (['status', 'interviewer_id', 'updated_by', 'deleted_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('talent_interview_schedules', $column), "and only those: {$column} is still there");
        }

        $interview = $this->interview($this->job, $this->candidate);
        [$code, $json] = $this->cancel($interview, 'The code is deployed before the migration');

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('Cancelled', $this->statusOf('talent_interview_schedules', $interview), 'the interview is cancelled all the same');
        $this->assertNull($json['data']['cancel_reason'], 'but there is nowhere to keep the reason yet');
        $this->assertSame('Shortlisted', $this->applicationStatus());

        $migration->up();
        $this->assertTrue(Schema::hasColumn('talent_interview_schedules', 'cancel_reason'), 'and the migration can run again');
    }
}
