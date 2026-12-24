<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\feedback\feedbackController;
use App\Http\Controllers\talent\InterviewController;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * Where an application may start and how it moves (T-C4, T-C17 and T-C26, 24 Dec 2026), through the controllers as the routes call them.
 *
 * Hired is earned by an accepted offer and Offered by an offer that exists: the model says so (`statusChangeRefusal`), and two of the three places that write the status asked it
 * (the board's PUT and the stage select's POST). The third, the interview's hiring decision, wrote Rejected / Under Review / Completed straight into the application, so "Under Review"
 * pulled an Offered candidate back; and creating an application accepted any status at all, so a brand-new application could be Hired with nobody behind it.
 */
class ClosureBe1ApplicationStatusTest extends TestCase
{
    use BuildsClosureBe1World;

    private const NOT_HIRED_YET = 'A candidate becomes Hired when their offer is accepted. Create the offer, then choose "Accept offer" on it.';

    private const NO_OFFER = 'Create the offer first - the candidate moves to Offered by itself once the offer exists.';

    private const FROZEN = 'This candidate was hired: their offer was accepted and an employee record exists, so the application can no longer be moved.';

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

    private function applications(): talent_jobapplicationcontroller
    {
        return app(talent_jobapplicationcontroller::class);
    }

    /** One application of this requisition in a stored status. */
    private function candidate(string $status, array $over = []): int
    {
        return $this->application($this->job, $status, $over);
    }

    /** The status of an application as the database holds it. */
    private function stored(int $application): string
    {
        return (string) $this->statusOf('talent_job_applications', $application);
    }

    /** @return array{0: int, 1: array<string, mixed>} the two places that move a candidate by hand: the board's PUT and the stage select's POST */
    private function move(string $site, int $application, string $status): array
    {
        return $site === 'PUT'
            ? $this->send($this->applications(), 'update', $this->hr, 'PUT', ['status' => $status], [], (string) $application)
            : $this->send($this->applications(), 'updateStatus', $this->hr, 'POST', ['status' => $status], [], (string) $application);
    }

    // ── a new application starts early ──────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: array<string, mixed>} */
    private function create(string $status): array
    {
        return $this->send($this->applications(), 'store', $this->hr, 'POST', [
            'job_id' => $this->job, 'first_name' => 'Nita', 'last_name' => 'Shah', 'email' => 'nita.shah@example.test', 'mobile' => '9898989898', 'status' => $status,
        ], ['resume_path' => UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf')]);
    }

    public function test_a_new_application_cannot_start_as_hired_offered_or_anything_past_the_early_stages(): void
    {
        Storage::fake('digitalocean');

        foreach (['Hired', 'Offered', 'Rejected', 'Completed', 'Interview Scheduled', 'Withdrawn'] as $status) {
            [$code, $json] = $this->create($status);

            $this->assertSame(422, $code, '"' . $status . '" ' . json_encode($json));
            $this->assertSame(0, $json['status']);
            $this->assertStringContainsString('can only start as Pending Review, Under Review, Shortlisted or Assessment', $json['message'], $status);
        }

        $this->assertSame(0, DB::table('talent_job_applications')->count(), 'nothing was saved');
    }

    public function test_a_new_application_can_start_in_each_of_the_four_early_stages(): void
    {
        Storage::fake('digitalocean');

        foreach (['Pending Review', 'Under Review', 'Shortlisted', 'Assessment'] as $status) {
            [$code, $json] = $this->create($status);

            $this->assertSame(200, $code, $status . ' ' . json_encode($json));
            $this->assertSame($status, $json['data']['status']);
            $this->assertSame($status, $this->stored((int) $json['data']['id']));
            $this->assertSame(self::ORG, (int) $this->row('talent_job_applications', (int) $json['data']['id'])->sub_institute_id);
        }
    }

    // ── the two ways a person moves a candidate (the board and the stage select) ─────────────────────────────────────────────

    public function test_hired_cannot_be_chosen_by_hand_on_either_screen(): void
    {
        foreach (['PUT', 'POST'] as $site) {
            $id = $this->candidate('Interview Scheduled');

            [$code, $json] = $this->move($site, $id, 'Hired');

            $this->assertSame(422, $code, $site . ' ' . json_encode($json));
            $this->assertSame(self::NOT_HIRED_YET, $json['message'], $site);
            $this->assertSame('Interview Scheduled', $this->stored($id), $site . ': the application was not touched');

            // an offer that is only out is not an acceptance
            $this->offer($this->job, $id, 'sent');
            $this->assertSame(422, $this->move($site, $id, 'Hired')[0], $site . ' with an offer that is only out');
            $this->assertSame('Interview Scheduled', $this->stored($id));
        }
    }

    public function test_offered_needs_an_offer_that_is_open_on_either_screen(): void
    {
        foreach (['PUT', 'POST'] as $site) {
            $id = $this->candidate('Shortlisted');

            [$code, $json] = $this->move($site, $id, 'Offered');
            $this->assertSame(422, $code, $site);
            $this->assertSame(self::NO_OFFER, $json['message'], $site);

            $this->offer($this->job, $id, 'expired');
            $this->assertSame(422, $this->move($site, $id, 'Offered')[0], $site . ' with an expired offer only');
            $this->assertSame('Shortlisted', $this->stored($id));

            $this->offer($this->job, $id, 'draft');
            $this->assertSame(200, $this->move($site, $id, 'Offered')[0], $site . ' with an open offer');
            $this->assertSame('Offered', $this->stored($id));
        }
    }

    public function test_a_hire_whose_offer_was_accepted_cannot_be_moved_on_either_screen_and_other_moves_still_work(): void
    {
        foreach (['PUT', 'POST'] as $site) {
            $hired = $this->candidate('Hired');
            $this->answer($this->offer($this->job, $hired, 'sent'), $hired);

            [$code, $json] = $this->move($site, $hired, 'Rejected');

            $this->assertSame(422, $code, $site);
            $this->assertSame(self::FROZEN, $json['message'], $site);
            $this->assertSame('Hired', $this->stored($hired), $site);

            $legacy = $this->candidate('Hired');   // dragged to Hired by hand once, nobody behind it: HR must be able to correct it
            $this->assertSame(200, $this->move($site, $legacy, 'Under Review')[0], $site . ' a legacy Hired label');
            $this->assertSame('Under Review', $this->stored($legacy));

            $ordinary = $this->candidate('Under Review');
            $this->assertSame(200, $this->move($site, $ordinary, 'Interview Scheduled')[0], $site . ' an ordinary move');
            $this->assertSame('Interview Scheduled', $this->stored($ordinary));
        }
    }

    // ── the interview's hiring decision ─────────────────────────────────────────────────────────────────────────────────────────

    /** An application with an interview and its feedback form. @return array{application: int, interview: int, evaluation: int} */
    private function interviewed(string $status): array
    {
        $application = $this->candidate($status);

        return ['application' => $application, 'interview' => $this->interview($this->job, $application), 'evaluation' => $this->evaluation($this->job, $application)];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function decide(array $w, string $decision, array $extra = []): array
    {
        return $this->send(app(InterviewController::class), 'recordDecision', $this->hr, 'POST', ['decision' => $decision] + $extra, [], (string) $w['interview']);
    }

    public function test_a_decision_never_pulls_a_candidate_back_but_is_still_recorded_on_the_evaluation(): void
    {
        // [stored status, decision] => the status afterwards
        $cases = [
            ['Offered', 'Under Review', 'Offered'], ['Offered', 'Completed', 'Offered'],
            ['Shortlisted', 'Under Review', 'Shortlisted'], ['Interview Scheduled', 'Under Review', 'Interview Scheduled'], ['Completed', 'Under Review', 'Completed'],
            ['Pending Review', 'Under Review', 'Under Review'], ['Interview Scheduled', 'Completed', 'Completed'], ['Shortlisted', 'Completed', 'Completed'],
        ];

        foreach ($cases as [$stored, $decision, $afterwards]) {
            $w = $this->interviewed($stored);
            if ($stored === 'Offered') {
                $this->offer($this->job, $w['application'], 'sent');
            }

            [$code, $json] = $this->decide($w, $decision, ['notes' => 'after the panel']);

            $this->assertSame(200, $code, "$stored + $decision " . json_encode($json));
            $this->assertSame($afterwards, $this->stored($w['application']), "a $stored candidate and the decision $decision");
            $this->assertSame($decision, $this->statusOf('talent_evaluation_form', $w['evaluation']), "$stored + $decision: the decision is recorded on the evaluation");
            $this->assertSame('after the panel', $this->row('talent_evaluation_form', $w['evaluation'])->notes);
        }
    }

    public function test_a_rejecting_decision_rejects_at_any_point_and_a_rejected_candidate_is_never_advanced(): void
    {
        foreach (['Shortlisted', 'Interview Scheduled', 'Offered'] as $stored) {
            $w = $this->interviewed($stored);

            $this->assertSame(200, $this->decide($w, 'Rejected')[0], $stored);
            $this->assertSame('Rejected', $this->stored($w['application']), $stored);
        }

        $rejected = $this->interviewed('Rejected');
        foreach (['Under Review', 'Completed'] as $decision) {
            $this->assertSame(200, $this->decide($rejected, $decision)[0], $decision);
            $this->assertSame('Rejected', $this->stored($rejected['application']), 'a decision of ' . $decision . ' does not bring a rejected candidate back');
        }
    }

    public function test_a_hiring_decision_is_recorded_but_does_not_make_anybody_hired(): void
    {
        $w = $this->interviewed('Interview Scheduled');

        [$code, $json] = $this->decide($w, 'hired');

        $this->assertSame(200, $code);
        $this->assertSame('Hiring decision recorded. Create the offer next: the candidate becomes Hired when the offer is accepted.', $json['message']);
        $this->assertSame('Interview Scheduled', $this->stored($w['application']));
        $this->assertSame('Hired', $this->statusOf('talent_evaluation_form', $w['evaluation']));
    }

    public function test_a_decision_for_a_hire_whose_offer_was_accepted_is_refused_and_changes_nothing(): void
    {
        foreach (['Rejected', 'Under Review', 'Completed', 'Hired'] as $decision) {
            $w = $this->interviewed('Hired');
            $this->answer($this->offer($this->job, $w['application'], 'sent'), $w['application']);
            $evaluationBefore = (array) $this->row('talent_evaluation_form', $w['evaluation']);

            [$code, $json] = $this->decide($w, $decision, ['notes' => 'too late']);

            $this->assertSame(422, $code, $decision);
            $this->assertFalse($json['status']);
            $this->assertSame($decision === 'Rejected' ? self::FROZEN : 'This candidate has already been hired, so the decision can no longer be changed.', $json['message'], $decision);
            $this->assertSame('Hired', $this->stored($w['application']), $decision);
            $this->assertSame($evaluationBefore, (array) $this->row('talent_evaluation_form', $w['evaluation']), $decision . ': the evaluation is untouched');
        }
    }

    // ── the candidate's own applications (T-C26) ────────────────────────────────────────────────────────────────────────────────

    public function test_a_candidates_applications_are_found_by_the_candidate_and_not_by_who_created_the_row(): void
    {
        $candidate = 77;
        $second = $this->posting(['title' => 'Clerk', 'location' => 'Pune']);
        $mine = $this->candidate('Shortlisted', ['candidate_id' => $candidate, 'created_by' => $this->hr, 'applied_date' => '2026-12-01']);
        $theirsToo = $this->application($second, 'Pending Review', ['candidate_id' => $candidate, 'created_by' => $this->recruiter, 'applied_date' => '2026-12-10']);
        $createdByTheCandidateId = $this->candidate('Pending Review', ['candidate_id' => 78, 'created_by' => $candidate]);   // the old filter would have found this one
        $deleted = $this->candidate('Pending Review', ['candidate_id' => $candidate, 'deleted_at' => '2026-12-05 09:00:00']);
        $otherOrganisation = $this->application($this->posting([], self::OTHER_ORG), 'Pending Review', ['candidate_id' => $candidate], self::OTHER_ORG);

        [$code, $json] = $this->send($this->applications(), 'getCandidateApplications', $this->hr, 'GET', [], [], (string) $candidate);

        $this->assertSame(200, $code);
        $this->assertSame([$theirsToo, $mine], array_map('intval', array_column($json['data'], 'application_id')), 'the candidate\'s own applications of this organisation, latest first');
        $this->assertSame(2, $json['count']);
        $this->assertNotContains($createdByTheCandidateId, array_column($json['data'], 'application_id'));
        $this->assertNotContains($deleted, array_column($json['data'], 'application_id'), 'an application that was deleted is not listed');
        $this->assertNotContains($otherOrganisation, array_column($json['data'], 'application_id'));

        [$code, $json] = $this->send($this->applications(), 'getCandidateApplications', $this->hr, 'GET', [], [], '4040');
        $this->assertSame(200, $code);
        $this->assertSame([], $json['data']);
    }

    // ── feedback completes the interview stage and never pulls anybody back (T-C17) ─────────────────────────────────────────────

    /** @return array{0: int, 1: array<string, mixed>} */
    private function giveFeedback(int $application, int $panel): array
    {
        return $this->send(app(feedbackController::class), 'storeFeedback', $this->hr, 'POST', [
            'job_id' => $this->job, 'candidate_id' => $application, 'panel_id' => $panel,
            'evaluation_criteria' => [['name' => 'Skills', 'score' => 8], ['name' => 'Attitude', 'score' => 7]], 'recommendation' => 'Hire',
        ]);
    }

    public function test_feedback_completes_the_interview_stage_but_never_pulls_an_offered_or_hired_or_rejected_candidate_back(): void
    {
        $panel = (int) DB::table('talent_interview_panel')->insertGetId(['sub_institute_id' => self::ORG, 'panel_name' => 'Finance panel']);

        // [stored status] => the status after feedback
        foreach (['Interview Scheduled' => 'Completed', 'Shortlisted' => 'Completed', 'Offered' => 'Offered', 'Hired' => 'Hired', 'Rejected' => 'Rejected', 'Completed' => 'Completed'] as $stored => $afterwards) {
            $application = $this->candidate($stored);
            $interview = $this->interview($this->job, $application, ['panel_id' => $panel]);

            [$code, $json] = $this->giveFeedback($application, $panel);

            $this->assertSame(200, $code, "$stored " . json_encode($json));
            $this->assertSame($afterwards, $this->stored($application), "a $stored candidate after feedback");
            $this->assertSame('Completed', $this->statusOf('talent_interview_schedules', $interview), "$stored: the interview itself is completed");
            $this->assertSame(1, DB::table('talent_evaluation_form')->where('candidate_id', $application)->count(), "$stored: the feedback is saved");
        }
    }
}
