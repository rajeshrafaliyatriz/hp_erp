<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\InterviewController;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * D2 (finish run of 24 Dec 2026, a follow-up of track BE-6): an interview that was CANCELLED did not take place, so the hiring decision (POST interviews/{id}/decision) refuses it
 * with a plain sentence and changes nothing: not the evaluation, not the application. Every other interview behaves as before.
 */
class Finish6bDecisionOnCancelledTest extends TestCase
{
    use BuildsClosureBe1World;

    private int $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
        $this->job = $this->posting();
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: array{application: int, interview: int, evaluation: int}} */
    private function decideOnInterviewOf(string $stored, string $interviewStatus, string $decision): array
    {
        $application = $this->application($this->job, $stored);
        $interview = $this->interview($this->job, $application);
        $evaluation = $this->evaluation($this->job, $application);
        DB::table('talent_interview_schedules')->where('id', $interview)->update(['status' => $interviewStatus]);

        [$code, $json] = $this->send(app(InterviewController::class), 'recordDecision', $this->hr, 'POST', ['decision' => $decision], [], (string) $interview);

        return [$code, $json, ['application' => $application, 'interview' => $interview, 'evaluation' => $evaluation]];
    }

    public function test_a_decision_on_a_cancelled_interview_is_refused_and_changes_nothing(): void
    {
        foreach (['Rejected', 'Under Review', 'Completed', 'Hired'] as $decision) {
            [$code, $json, $w] = $this->decideOnInterviewOf('Shortlisted', 'Cancelled', $decision);

            $this->assertSame(422, $code, $decision . ' ' . json_encode($json));
            $this->assertFalse($json['status'], $decision);
            $this->assertSame('This interview was cancelled, so a decision cannot be recorded on it.', $json['message'], $decision);
            $this->assertSame('Shortlisted', $this->statusOf('talent_job_applications', $w['application']), $decision . ': the application was not touched');
            $this->assertNotSame($decision, $this->statusOf('talent_evaluation_form', $w['evaluation']), $decision . ': nothing was recorded on the evaluation');
        }
    }

    public function test_the_word_is_read_without_regard_to_case(): void
    {
        [$code] = $this->decideOnInterviewOf('Shortlisted', 'cancelled', 'Rejected');

        $this->assertSame(422, $code);
    }

    public function test_a_decision_on_an_interview_that_is_not_cancelled_is_recorded_as_before(): void
    {
        foreach (['Scheduled', 'Completed'] as $interviewStatus) {
            [$code, $json, $w] = $this->decideOnInterviewOf('Interview Scheduled', $interviewStatus, 'Rejected');

            $this->assertSame(200, $code, $interviewStatus . ' ' . json_encode($json));
            $this->assertSame('Rejected', $this->statusOf('talent_job_applications', $w['application']), $interviewStatus);
            $this->assertSame('Rejected', $this->statusOf('talent_evaluation_form', $w['evaluation']), $interviewStatus);
        }
    }
}
