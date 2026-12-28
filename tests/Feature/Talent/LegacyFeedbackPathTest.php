<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\feedback\feedbackController;
use App\Http\Controllers\talent\InterviewController;
use App\Services\Talent\InterviewRoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * THE OLD FEEDBACK ROUTES AFTER WAVE 2 (Talent interviewer programme, 26 Dec 2026, slice S4; plan "Fix on the way" items 3, 4 and 7):
 *
 *   POST /evaluation WITHOUT an interview_id is the legacy path with its bug fixed: it used to mark EVERY interview of the candidate for the role Completed (an earlier round, and one still to
 *     come) and move the card to Completed, which the board maps to the Hired column. It settles ONLY the interview the feedback is about, and moves the card only when no interview of the
 *     candidate is still on the calendar. The status words and HiringStages are unchanged.
 *   POST interviews/{id}/decision no longer writes onto a scorecard: on a host that keeps scorecards with an author it writes its OWN row (no participant, words the status column has).
 *   GET pending-feedback is the one definition on a host that can say who owes a scorecard, and keeps its old answer on a host that cannot.
 *
 * The world is the closure test world (BuildsClosureBe1World: the hiring tables with their real controllers and Sanctum tokens); the wave 2 migrations are the REAL files, run on top where a
 * test wants a host that has them.
 */
class LegacyFeedbackPathTest extends TestCase
{
    use BuildsClosureBe1World;

    private int $job;

    private int $panelA;

    private int $panelB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
        // the old lists name the candidate with MySQL's CONCAT, which sqlite does not have
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($part) => (string) $part, $parts)), -1);
        $this->job = $this->posting();
        $this->panelA = (int) DB::table('talent_interview_panel')->insertGetId(['sub_institute_id' => self::ORG, 'panel_name' => 'Panel A']);
        $this->panelB = (int) DB::table('talent_interview_panel')->insertGetId(['sub_institute_id' => self::ORG, 'panel_name' => 'Panel B']);
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    private function migrate(): void
    {
        foreach (['2027_02_04_110000_create_talent_interview_interviewers', '2027_02_04_120000_add_scorecard_and_meeting_columns'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    /** @param array<string, mixed> $over @return array{0: int, 1: array<string, mixed>} */
    private function feedback(int $application, int $panel, array $over = [], ?int $as = null): array
    {
        return $this->send(app(feedbackController::class), 'storeFeedback', $as ?? $this->hr, 'POST', $over + [
            'job_id' => $this->job, 'candidate_id' => $application, 'panel_id' => $panel,
            'evaluation_criteria' => [['name' => 'Skills', 'score' => 7]], 'recommendation' => 'hire', 'status' => 'submitted',
        ]);
    }

    private function stored(int $interview): ?string
    {
        return DB::table('talent_interview_schedules')->where('id', $interview)->value('status');
    }

    public function test_feedback_settles_only_the_interview_it_is_about_and_the_card_stays_while_another_is_still_scheduled(): void
    {
        $application = $this->application($this->job, 'Interview Scheduled');
        $first = $this->interview($this->job, $application, ['panel_id' => $this->panelA, 'round_no' => 1, 'interview_date' => '2030-02-01']);
        $second = $this->interview($this->job, $application, ['panel_id' => $this->panelB, 'round_no' => 2, 'interview_date' => '2030-03-01']);
        $cancelled = $this->interview($this->job, $application, ['panel_id' => $this->panelA, 'round_no' => 3, 'status' => 'Cancelled']);

        [$code, $json] = $this->feedback($application, $this->panelA);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('Completed', $this->stored($first), 'the interview the feedback is about');
        $this->assertSame('Scheduled', $this->stored($second), 'the second round, still to come, is NOT marked Completed');
        $this->assertSame('Cancelled', $this->stored($cancelled), 'a cancelled interview stays cancelled');
        $this->assertSame('Interview Scheduled', $this->statusOf('talent_job_applications', $application), 'a second interview is still on the calendar: the card does not move');

        [$code] = $this->feedback($application, $this->panelB);

        $this->assertSame(200, $code);
        $this->assertSame('Completed', $this->stored($second));
        $this->assertSame('Completed', $this->statusOf('talent_job_applications', $application), 'no interview is left on the calendar: the card moves, exactly as it always did');
    }

    public function test_it_never_pulls_a_candidate_back_who_is_already_further_on(): void
    {
        $application = $this->application($this->job, 'Offered');
        $this->interview($this->job, $application, ['panel_id' => $this->panelA]);

        $this->assertSame(200, $this->feedback($application, $this->panelA)[0]);
        $this->assertSame('Offered', $this->statusOf('talent_job_applications', $application));
    }

    public function test_the_old_checks_still_stand(): void
    {
        $application = $this->application($this->job, 'Interview Scheduled');
        $this->interview($this->job, $application, ['panel_id' => $this->panelA]);

        $this->assertSame(403, $this->feedback($application, $this->panelA, [], $this->employee)[0], 'an employee who is not on the panel');
        $this->assertSame(404, $this->feedback($application, 999999)[0], 'a panel that is nobody\'s');
        $this->assertSame(422, $this->feedback($application, $this->panelB)[0], 'no interview of this candidate with this panel');
        $this->assertSame(0, DB::table('talent_evaluation_form')->count());
    }

    public function test_on_a_host_with_the_wave_two_columns_the_old_row_says_which_interview_it_was_about_and_who_typed_it_but_has_no_author(): void
    {
        $this->migrate();
        $application = $this->application($this->job, 'Interview Scheduled');
        $interview = $this->interview($this->job, $application, ['panel_id' => $this->panelA]);

        $this->assertSame(200, $this->feedback($application, $this->panelA)[0]);

        $row = DB::table('talent_evaluation_form')->first();
        $this->assertSame([$interview, $this->hr], [(int) $row->interview_id, (int) $row->entered_by]);
        $this->assertNull($row->participant_id, 'author not recorded: it can never count as a submitted scorecard');
        $this->assertNull($row->submitted_at);
    }

    public function test_the_roster_is_told_when_the_interview_is_settled_by_a_query(): void
    {
        $this->migrate();
        $application = $this->application($this->job, 'Interview Scheduled');
        $interview = $this->interview($this->job, $application, ['panel_id' => $this->panelA, 'interviewer_id' => json_encode([$this->employee])]);
        $this->assertSame(0, DB::table('talent_interview_interviewers')->count(), 'made with a raw insert: no model, no row');

        $this->feedback($application, $this->panelA);

        $this->assertSame(['active'], DB::table('talent_interview_interviewers')->where('interview_id', $interview)->pluck('state')->all(), 'the explicit call of the status flip gave the interview its rows');
    }

    // ---- the hiring decision ---------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_hiring_decision_on_a_host_that_keeps_scorecards_writes_its_own_row_and_leaves_every_scorecard_alone(): void
    {
        $this->migrate();
        $application = $this->application($this->job, 'Interview Scheduled');
        $interview = $this->interview($this->job, $application, ['panel_id' => $this->panelA, 'interviewer_id' => json_encode([$this->employee])]);
        InterviewRoster::sync($interview);
        $participant = (int) DB::table('talent_interview_interviewers')->where('interview_id', $interview)->value('id');
        $card = (int) DB::table('talent_evaluation_form')->insertGetId([
            'job_id' => $this->job, 'candidate_id' => $application, 'panel_id' => $this->panelA, 'interview_id' => $interview, 'participant_id' => $participant, 'status' => 'submitted',
            'evaluation_criteria' => '[]', 'recommendation' => 'yes', 'notes' => 'THE INTERVIEWER\'S OWN NOTE', 'submitted_at' => now(), 'sub_institute_id' => self::ORG, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $legacy = $this->evaluation($this->job, $application);
        $before = [(array) DB::table('talent_evaluation_form')->where('id', $card)->first(), (array) DB::table('talent_evaluation_form')->where('id', $legacy)->first()];

        [$code, $json] = $this->send(app(InterviewController::class), 'recordDecision', $this->hr, 'POST', ['decision' => 'Under Review', 'notes' => 'after the panel'], [], (string) $interview);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame($before, [(array) DB::table('talent_evaluation_form')->where('id', $card)->first(), (array) DB::table('talent_evaluation_form')->where('id', $legacy)->first()], 'no scorecard and no old feedback row was written on');

        $decision = DB::table('talent_evaluation_form')->whereNull('participant_id')->where('recommendation', 'like', 'decision:%')->get();
        $this->assertCount(1, $decision);
        $this->assertSame(['decision:under_review', 'draft', 'after the panel', $interview, $this->hr], [$decision[0]->recommendation, $decision[0]->status, $decision[0]->notes, (int) $decision[0]->interview_id, (int) $decision[0]->entered_by]);

        // a second decision on the same interview changes that row; every word it ever writes is one the status column has
        foreach (['Completed' => 'submitted', 'Rejected' => 'rejected', 'Hired' => 'Hired'] as $word => $stored) {
            if ($word === 'Hired') {
                $this->assertSame(200, $this->send(app(InterviewController::class), 'recordDecision', $this->hr, 'POST', ['decision' => $word], [], (string) $interview)[0]);
            } else {
                $this->send(app(InterviewController::class), 'recordDecision', $this->hr, 'POST', ['decision' => $word], [], (string) $interview);
            }
            $row = DB::table('talent_evaluation_form')->whereNull('participant_id')->where('recommendation', 'like', 'decision:%')->get();
            $this->assertCount(1, $row, $word);
            $this->assertSame($stored, $row[0]->status, $word);
            $this->assertContains($row[0]->status, ['draft', 'submitted', 'approved', 'rejected', 'Hired']);
            $this->assertSame('decision:' . strtolower(str_replace(' ', '_', $word)), $row[0]->recommendation);
            if ($word === 'Rejected') {
                break;   // a rejection ends it: the application is Rejected and cannot be hired in the same breath
            }
        }
    }

    public function test_the_decision_rows_are_not_feedback_and_not_counted(): void
    {
        $this->migrate();
        $application = $this->application($this->job, 'Interview Scheduled');
        $interview = $this->interview($this->job, $application, ['panel_id' => $this->panelA]);

        $this->send(app(InterviewController::class), 'recordDecision', $this->hr, 'POST', ['decision' => 'Completed'], [], (string) $interview);

        $this->assertSame(0, DB::table('talent_evaluation_form')->whereNotNull('participant_id')->count());
        $this->assertFalse(\App\Services\Talent\InterviewFeedbackState::submittedParticipantIds([1, 2, 3]) !== []);
    }

    // ---- the pending list ------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_pending_list_is_one_row_per_interview_with_the_people_who_owe_a_scorecard_on_a_host_that_can_say(): void
    {
        $this->migrate();
        $application = $this->application($this->job, 'Interview Scheduled', ['first_name' => 'Aarav', 'last_name' => 'Shah']);
        $past = $this->interview($this->job, $application, ['panel_id' => $this->panelA, 'interview_date' => '2020-01-10', 'time' => '09:00', 'duration' => 30, 'interviewer_id' => json_encode([$this->employee, $this->recruiter])]);
        $future = $this->interview($this->job, $application, ['panel_id' => $this->panelB, 'interview_date' => '2031-01-10', 'time' => '09:00', 'interviewer_id' => json_encode([$this->employee])]);
        InterviewRoster::sync($past, null, 'active');   // an interview from long ago would be waived by the backfill rule; this test wants it asked for
        InterviewRoster::sync($future);
        DB::table('talent_interview_interviewers')->where('interview_id', $past)->where('user_id', $this->recruiter)->update(['state' => 'waived']);

        [$code, $json] = $this->send(app(feedbackController::class), 'getPendingFeedback', $this->hr, 'GET');

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame([true, 'Pending feedback found', 1, true], [$json['status'], $json['message'], $json['count'], $json['tracks_scorecards']]);
        $row = $json['data'][0];
        $this->assertSame($past, (int) $row['id'], 'the interview that is over; the one still to come is not pending');
        $this->assertSame(['Aarav Shah', 'Accountant', 'Panel A'], [$row['candidate_name'], $row['job_title'], $row['panel_name']]);
        $this->assertSame([$this->employee], array_column($row['pending_interviewers'], 'user_id'), 'the excused one is not listed');
        $this->assertTrue($row['overdue']);
        $this->assertArrayHasKey('interviewer_id', $row, 'the old shape: the schedule\'s own columns are all still there');

        DB::table('talent_interview_interviewers')->where('interview_id', $past)->update(['state' => 'waived']);
        [$code, $json] = $this->send(app(feedbackController::class), 'getPendingFeedback', $this->hr, 'GET');
        $this->assertSame([200, true, 0, [], true], [$code, $json['status'], $json['count'], $json['data'], $json['tracks_scorecards']], 'nobody owes anything: an empty list that says this server can tell (an older server answers 404 and never says so)');
    }

    public function test_a_host_that_cannot_say_keeps_the_old_pending_list_every_interview_that_is_not_completed(): void
    {
        $application = $this->application($this->job, 'Interview Scheduled');
        $scheduled = $this->interview($this->job, $application, ['panel_id' => $this->panelA, 'status' => 'Scheduled']);
        $this->interview($this->job, $application, ['panel_id' => $this->panelB, 'status' => 'Completed']);

        [$code, $json] = $this->send(app(feedbackController::class), 'getPendingFeedback', $this->hr, 'GET');

        $this->assertSame(200, $code);
        $this->assertSame([$scheduled], array_map(fn (array $row): int => (int) $row['id'], $json['data']));
        $this->assertArrayNotHasKey('pending_interviewers', $json['data'][0]);
        $this->assertArrayNotHasKey('tracks_scorecards', $json, 'the old answer does not say it can tell who owes a scorecard');
    }

    public function test_the_other_routes_of_the_old_pending_family_still_answer_without_the_new_table(): void
    {
        $this->assertFalse(Schema::hasTable('talent_interview_interviewers'));
        $application = $this->application($this->job, 'Interview Scheduled');
        $this->interview($this->job, $application, ['panel_id' => $this->panelA]);

        [$code, $json] = $this->send(app(feedbackController::class), 'getAllFeedback', $this->hr, 'GET');

        $this->assertSame(404, $code, 'no feedback yet: the same 404 the screen has always handled');
        $this->assertSame('No feedback found', $json['message']);
    }
}
