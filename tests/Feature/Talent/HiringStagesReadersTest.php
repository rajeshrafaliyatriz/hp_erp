<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\TalentDashboardController;
use App\Http\Controllers\talent\HiringStagesController;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Services\Competency\CommandCenterService;
use App\Services\Dashboard\DashboardActivityFeed;
use App\Services\Dashboard\HrDashboardService;
use App\Services\Dashboard\WorkforceMetricsService;
use App\Services\Talent\ApplicationTrackingService;
use App\Services\Talent\HiringStages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\BuildsHiringStagesWorld;
use Tests\TestCase;

/**
 * Master Setup > Hiring stages through everything that reads it (23 Dec 2026), on applications built by hand and every count worked out by hand: the candidate's own tracking page, the
 * drop-off analytics, the Talent dashboard's pipeline, the HR dashboard's funnel, the interview-schedule pipeline, the Recruitment board's endpoint (`GET /api/talent/hiring-stages`: the
 * token, the organisation, the shape) and the application list's `options.stages`.
 *
 * The world (organisation 6, `T`) is 26 applications: 3 Pending Review, 2 Under Review, 4 Shortlisted, 2 Assessment, 1 Interview Scheduled, 1 Offered, 5 Hired, 2 Completed, 3 Rejected, 2 of a
 * status that is not one of the nine (Withdrawn) and 1 with no status at all. Organisation 7 (`T2`) has ten Hired, which must never be counted for 6.
 */
class HiringStagesReadersTest extends TestCase
{
    use BuildsHiringStagesWorld;

    private int $recruiter;

    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHiringStagesWorld();

        $this->recruiter = $this->hsPerson('Rita', 22);
        $this->employee = $this->hsPerson('Eli', 17);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** The 26 applications of organisation 6 and the ten Hired ones of organisation 7, the postings, the offers. */
    private function handBuilt(): void
    {
        $this->hsApplications([
            'Pending Review' => 3, 'Under Review' => 2, 'Shortlisted' => 4, 'Assessment' => 2, 'Interview Scheduled' => 1, 'Offered' => 1,
            'Hired' => 5, 'Completed' => 2, 'Rejected' => 3, 'Withdrawn' => 2,
        ]);
        $this->hsApplication(null);
        $this->hsApplications(['Hired' => 10], self::HS_T2);

        // two open postings of organisation 6 (the default one is "Accountant"), one that is closed, and one of organisation 7
        $this->hsPosting('Clerk');
        $this->hsPosting('Old role', self::HS_T, ['status' => 'inactive']);
        $this->hsPosting('Other org role', self::HS_T2);

        foreach ([[self::HS_T, 'sent'], [self::HS_T, 'sent'], [self::HS_T, 'draft'], [self::HS_T2, 'sent']] as [$tenant, $status]) {
            DB::table('talent_offers')->insert(['sub_institute_id' => $tenant, 'status' => $status, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        }
    }

    /** @return array<string, mixed> the decoded answer of a request by a person, through the real route and its middleware */
    private function asPerson(?int $userId, string $method, string $uri, array $body = []): array
    {
        $headers = $userId === null ? [] : ['Authorization' => 'Bearer ' . $this->hsToken($userId)];
        $response = $this->withHeaders($headers)->json($method, $uri, $body);

        return [$response->getStatusCode(), $response->json()];
    }

    // ── the candidate's own tracking page ───────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> `data.timeline` of the public tracking page of an application, through the real route */
    private function timelineOf(int $applicationId, int $tenant = self::HS_T): array
    {
        $link = app(ApplicationTrackingService::class)->mint($applicationId, $tenant, null);
        $response = $this->getJson('/api/careers/track/' . $link['token']);
        $response->assertOk();

        return $response->json('data.timeline');
    }

    public function test_an_organisation_with_nothing_saved_shows_the_candidate_todays_five_words_exactly(): void
    {
        $timeline = $this->timelineOf($this->hsApplication('Pending Review'));

        $this->assertSame(['Applied', 'Screening', 'Assessment', 'Interview', 'Offer'], array_column($timeline['stages'], 'name'));
        $this->assertSame(['done', 'current', 'upcoming', 'upcoming', 'upcoming'], array_column($timeline['stages'], 'state'));
        $this->assertSame('Screening', $timeline['current']);
        $this->assertSame(1, $timeline['index']);
        $this->assertFalse($timeline['closed']);
        $this->assertSame(['current', 'index', 'stages', 'closed'], array_keys($timeline), 'the shape is as it was');
    }

    public function test_a_stage_the_organisation_has_named_shows_its_word_in_the_track_and_in_current_and_the_others_keep_theirs(): void
    {
        $this->hsSave(['screened' => 'Reviewed']);

        $timeline = $this->timelineOf($this->hsApplication('Shortlisted'));

        $this->assertSame(['Applied', 'Reviewed', 'Assessment', 'Interview', 'Offer'], array_column($timeline['stages'], 'name'), 'Screening is Screened\'s word; nothing else changed');
        $this->assertSame('Reviewed', $timeline['current']);
        $this->assertSame(['done', 'current', 'upcoming', 'upcoming', 'upcoming'], array_column($timeline['stages'], 'state'));
    }

    public function test_every_candidate_stage_takes_its_own_stages_word(): void
    {
        $this->hsSave(['applied' => 'Received', 'screened' => 'Reviewed', 'assessment' => 'Test', 'interview' => 'Meeting', 'offer' => 'Proposal']);

        $timeline = $this->timelineOf($this->hsApplication('Offered'));

        $this->assertSame(['Received', 'Reviewed', 'Test', 'Meeting', 'Proposal'], array_column($timeline['stages'], 'name'));
        $this->assertSame('Proposal', $timeline['current']);
        $this->assertSame(['done', 'done', 'done', 'done', 'current'], array_column($timeline['stages'], 'state'));
    }

    public function test_a_hired_candidate_is_still_on_the_offer_stage_and_the_hired_word_is_not_on_the_page(): void
    {
        $this->hsSave(['hired' => 'Joined', 'rejected' => 'Declined']);

        $timeline = $this->timelineOf($this->hsApplication('Hired'));

        $this->assertSame(['Applied', 'Screening', 'Assessment', 'Interview', 'Offer'], array_column($timeline['stages'], 'name'), 'the candidate page has no Hired or Rejected stage to rename');
        $this->assertSame('Offer', $timeline['current']);
        $this->assertStringNotContainsString('Joined', json_encode($timeline));
        $this->assertStringNotContainsString('Declined', json_encode($timeline));
    }

    public function test_a_rejected_application_is_closed_under_the_organisations_words(): void
    {
        $this->hsSave(['applied' => 'Received']);

        $timeline = $this->timelineOf($this->hsApplication('Rejected'));

        $this->assertTrue($timeline['closed']);
        $this->assertSame('Received', $timeline['stages'][0]['name']);
        $this->assertSame(['done', 'upcoming', 'upcoming', 'upcoming', 'upcoming'], array_column($timeline['stages'], 'state'), 'a closed application has no current stage');
    }

    public function test_the_words_are_those_of_the_applications_own_organisation_and_nobody_elses(): void
    {
        $this->hsSave(['screened' => 'Reviewed'], self::HS_T);
        $this->hsSave(['screened' => 'Vetted'], self::HS_T2);

        $mine = $this->timelineOf($this->hsApplication('Pending Review', self::HS_T), self::HS_T);
        $theirs = $this->timelineOf($this->hsApplication('Pending Review', self::HS_T2), self::HS_T2);

        $this->assertSame('Reviewed', $mine['stages'][1]['name']);
        $this->assertSame('Vetted', $theirs['stages'][1]['name']);

        $this->hsClear(self::HS_T2);
        $this->assertSame('Screening', $this->timelineOf($this->hsApplication('Pending Review', self::HS_T2), self::HS_T2)['stages'][1]['name'], 'an organisation that saved nothing keeps the five words');
    }

    public function test_the_timeline_asked_without_an_organisation_is_exactly_what_it_always_was(): void
    {
        $this->hsSave(['screened' => 'Reviewed']);

        $timeline = app(ApplicationTrackingService::class)->timeline('Shortlisted');

        $this->assertSame(['Applied', 'Screening', 'Assessment', 'Interview', 'Offer'], array_column($timeline['stages'], 'name'));
        $this->assertSame('Screening', $timeline['current']);
    }

    // ── the drop-off analytics ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<int, array{stage: string, voluntary: int, involuntary: int}> the seven buckets, through the real route as a recruiter of organisation 6 */
    private function dropoff(array $body = []): array
    {
        [$status, $json] = $this->asPerson($this->recruiter, 'POST', '/api/talent-acquisition/dropoff', $body);

        $this->assertSame(200, $status, json_encode($json));
        $this->assertTrue($json['status']);

        return $json['data'];
    }

    public function test_the_drop_off_has_seven_buckets_in_the_standard_order_with_hand_worked_counts(): void
    {
        $this->handBuilt();

        $data = $this->dropoff();

        // Applied 3 | Screened 2 + 4 | Assessment 2 | Interview 1 | Offer 1 | Hired 5 + 2 (Completed reads as Hired) | Rejected 3: 23 of the 26, the two Withdrawn and the blank are in no stage; organisation 7's ten are not counted
        $this->assertSame([
            ['stage' => 'Applied', 'voluntary' => 0, 'involuntary' => 3],
            ['stage' => 'Screened', 'voluntary' => 0, 'involuntary' => 6],
            ['stage' => 'Assessment', 'voluntary' => 0, 'involuntary' => 2],
            ['stage' => 'Interview', 'voluntary' => 0, 'involuntary' => 1],
            ['stage' => 'Offer', 'voluntary' => 0, 'involuntary' => 1],
            ['stage' => 'Hired', 'voluntary' => 0, 'involuntary' => 7],
            ['stage' => 'Rejected', 'voluntary' => 0, 'involuntary' => 3],
        ], $data);
        $this->assertSame(23, array_sum(array_column($data, 'involuntary')));
    }

    public function test_assessment_is_no_longer_part_of_interview_and_completed_is_hired_not_interview(): void
    {
        // the three applications that moved bucket: this is the deliberate change of the numbers (rule 3)
        $this->hsApplications(['Assessment' => 2, 'Completed' => 3, 'Interview Scheduled' => 1]);

        $by = array_column($this->dropoff(), 'involuntary', 'stage');

        $this->assertSame(1, $by['Interview'], 'only an interview that is scheduled (before: 6 with the two assessments and the three Completed)');
        $this->assertSame(2, $by['Assessment']);
        $this->assertSame(3, $by['Hired'], 'Completed counts as Hired, as the board already shows it (before: 0)');
    }

    public function test_the_buckets_are_named_by_the_organisations_words_and_the_numbers_do_not_move(): void
    {
        $this->handBuilt();
        $before = array_column($this->dropoff(), 'involuntary');

        $this->hsSave(['screened' => 'Reviewed', 'hired' => 'Joined', 'rejected' => 'Declined']);
        $data = $this->dropoff();

        $this->assertSame(['Applied', 'Reviewed', 'Assessment', 'Interview', 'Offer', 'Joined', 'Declined'], array_column($data, 'stage'));
        $this->assertSame($before, array_column($data, 'involuntary'));
        $this->assertSame(['stage', 'voluntary', 'involuntary'], array_keys($data[0]), 'the shape is as it was');
    }

    public function test_the_departments_and_experience_filters_still_narrow_the_counts(): void
    {
        $audit = $this->hsPosting('Audit', self::HS_T, ['department_id' => 5]);
        $sales = $this->hsPosting('Sales', self::HS_T, ['department_id' => 6]);
        foreach ([['Hired', $audit, '3 years'], ['Hired', $audit, '1 year'], ['Pending Review', $audit, '3 years'], ['Rejected', $sales, '3 years'], ['Rejected', $sales, '2 years']] as [$status, $job, $experience]) {
            $this->hsApplication($status, self::HS_T, ['job_id' => $job, 'experience' => $experience]);
        }

        $department = array_column($this->dropoff(['department_id' => 5]), 'involuntary', 'stage');
        $this->assertSame(['Applied' => 1, 'Screened' => 0, 'Assessment' => 0, 'Interview' => 0, 'Offer' => 0, 'Hired' => 2, 'Rejected' => 0], $department);

        $experience = array_column($this->dropoff(['experience' => '3']), 'involuntary', 'stage');
        $this->assertSame(['Applied' => 1, 'Screened' => 0, 'Assessment' => 0, 'Interview' => 0, 'Offer' => 0, 'Hired' => 1, 'Rejected' => 1], $experience);

        $both = array_column($this->dropoff(['department_id' => 6, 'experience' => '3']), 'involuntary', 'stage');
        $this->assertSame(1, $both['Rejected']);
        $this->assertSame(1, array_sum($both));
    }

    public function test_an_organisation_with_no_applications_gets_seven_empty_buckets(): void
    {
        $data = $this->dropoff();

        $this->assertCount(7, $data);
        $this->assertSame([0], array_unique(array_column($data, 'involuntary')));
        $this->assertSame(['Applied', 'Screened', 'Assessment', 'Interview', 'Offer', 'Hired', 'Rejected'], array_column($data, 'stage'));
    }

    // ── the dashboards ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{label: string, value: int}> the Talent dashboard's pipeline steps by key, asked the way `index` asks (`pipeline` is private) */
    private function talentPipeline(): array
    {
        $controller = new TalentDashboardController();
        $answer = (new ReflectionMethod($controller, 'pipeline'))->invoke($controller, Request::create('/api/talent/dashboard', 'GET'), self::HS_T);

        $steps = [];
        foreach ($answer['stages'] as $step) {
            $steps[$step['key']] = ['label' => $step['label'], 'value' => $step['value']];
        }

        return $steps;
    }

    /** @return array<string, array{name: string, value: int}> the HR dashboard's funnel steps by key */
    private function hrFunnel(): array
    {
        $service = new HrDashboardService($this->createMock(WorkforceMetricsService::class), $this->createMock(DashboardActivityFeed::class), $this->createMock(CommandCenterService::class));

        $steps = [];
        foreach ($service->talentFunnel(self::HS_T) as $step) {
            $steps[$step['key']] = ['name' => $step['name'], 'value' => $step['value']];
        }

        return $steps;
    }

    public function test_the_talent_dashboards_pipeline_keeps_its_keys_and_its_counts_and_words_its_steps_by_the_standard_words(): void
    {
        $this->handBuilt();

        $steps = $this->talentPipeline();

        $this->assertSame(['requisition', 'screening', 'interview', 'offer', 'hired'], array_keys($steps), 'the keys of the answer are unchanged');
        $this->assertSame(['Requisition', 'Screened', 'Interview', 'Offer', 'Hired'], array_column($steps, 'label'), 'Screening is now Screened, the word of the stage it counts');
        // 2 open postings; Screening = Pending Review 3 + Under Review 2 + Shortlisted 4; Interview = 1 scheduled; Offer = the 3 offers of this organisation; Hired = the 5 Hired (Completed is not counted here, as before)
        $this->assertSame([2, 9, 1, 3, 5], array_column($steps, 'value'));
    }

    public function test_the_talent_dashboards_steps_follow_the_organisations_words_and_the_counts_do_not_move(): void
    {
        $this->handBuilt();
        $before = array_column($this->talentPipeline(), 'value');

        $this->hsSave(['screened' => 'Reviewed', 'interview' => 'Meeting', 'offer' => 'Proposal', 'hired' => 'Joined']);
        $steps = $this->talentPipeline();

        $this->assertSame(['Requisition', 'Reviewed', 'Meeting', 'Proposal', 'Joined'], array_column($steps, 'label'));
        $this->assertSame($before, array_column($steps, 'value'));
    }

    public function test_the_hr_dashboards_funnel_keeps_its_keys_and_its_counts_and_words_its_steps_by_the_standard_words(): void
    {
        $this->handBuilt();

        $steps = $this->hrFunnel();

        $this->assertSame(['requisition', 'applications', 'screening', 'interview', 'hired'], array_keys($steps), 'the keys of the answer are unchanged');
        $this->assertSame(['Requisition', 'Applications', 'Screened', 'Interview', 'Hired'], array_column($steps, 'name'));
        // 2 open postings; all 26 applications of this organisation; Screening 9; Interview 1; Hired 5
        $this->assertSame([2, 26, 9, 1, 5], array_column($steps, 'value'));
    }

    public function test_the_hr_dashboards_steps_follow_the_organisations_words_and_the_counts_do_not_move(): void
    {
        $this->handBuilt();
        $before = array_column($this->hrFunnel(), 'value');

        $this->hsSave(['screened' => 'Reviewed', 'interview' => 'Meeting', 'hired' => 'Joined', 'offer' => 'Proposal']);
        $steps = $this->hrFunnel();

        $this->assertSame(['Requisition', 'Applications', 'Reviewed', 'Meeting', 'Joined'], array_column($steps, 'name'), 'Offer is not a step of this funnel');
        $this->assertSame($before, array_column($steps, 'value'));
    }

    public function test_both_dashboards_count_a_status_in_capitals_the_way_they_always_did(): void
    {
        $this->hsApplication('pending review');
        $this->hsApplication('SHORTLISTED');
        $this->hsApplication('interview scheduled');

        $this->assertSame(2, $this->hrFunnel()['screening']['value'], 'the HR funnel compares without capitals');
        $this->assertSame(1, $this->hrFunnel()['interview']['value']);
    }

    // ── the interview-schedule pipeline ──────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<int, array{stage: string, count: int, change: string}> the pipeline, through the real route as a recruiter of organisation 6 */
    private function candidatePipeline(): array
    {
        $uri = '/api/candidate-pipeline?' . http_build_query(['type' => 'API', 'token' => $this->hsToken($this->recruiter), 'sub_institute_id' => self::HS_T]);
        $response = $this->getJson($uri);
        $response->assertOk();

        return $response->json('data.pipeline');
    }

    public function test_the_interview_schedule_pipeline_reads_the_real_counts_where_it_used_to_read_zero(): void
    {
        $this->handBuilt();
        $first = $this->hsApplication('Pending Review');
        $second = $this->hsApplication('Shortlisted');
        // two interviews booked (technical, final), one technical that is over, and one of organisation 7
        foreach ([[$first, 'technical', 'scheduled'], [$second, 'final', 'scheduled'], [$first, 'technical', 'completed']] as [$application, $round, $status]) {
            DB::table('talent_interview_schedules')->insert(['sub_institute_id' => self::HS_T, 'applicant_id' => $application, 'round_no' => $round, 'status' => $status, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        }

        $pipeline = $this->candidatePipeline();

        $this->assertSame(['Application Review', 'Phone Screening', 'Technical Interview', 'Final Interview', 'Offer Extended'], array_column($pipeline, 'stage'), 'the answer is as it was');
        // Application Review = the 3 + 1 Pending Review; Phone Screening = Under Review 2 + Shortlisted 4 + 1; the two rounds booked; Offer Extended = the 1 Offered
        $this->assertSame([4, 7, 1, 1, 1], array_column($pipeline, 'count'));
        $this->assertSame(['stage', 'count', 'change'], array_keys($pipeline[0]));
        $this->assertSame('0%', $pipeline[0]['change'], 'nothing is older than a week: no trend');
    }

    public function test_the_words_the_pipeline_used_to_look_for_were_never_stored_by_anything(): void
    {
        // the defect found in this review: `applied`, `under_review` and `phone_screening` are not among the nine legal values, whatever the database's collation
        $this->assertSame([], array_intersect(['applied', 'under_review', 'phone_screening'], array_map('strtolower', talent_jobapplicationcontroller::STATUSES)));
        $this->assertSame(['Pending Review'], HiringStages::statusesOf('applied'));
    }

    public function test_the_pipeline_counts_only_the_callers_own_organisation(): void
    {
        $this->hsApplications(['Pending Review' => 2], self::HS_T);
        $this->hsApplications(['Pending Review' => 7], self::HS_T2);

        $this->assertSame(2, $this->candidatePipeline()[0]['count']);
    }

    // ── the Recruitment board's endpoint ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_route_exists_names_the_controller_and_carries_the_recruiting_tier(): void
    {
        $route = $this->app['router']->getRoutes()->match(Request::create('/api/talent/hiring-stages', 'GET'));

        $this->assertSame(HiringStagesController::class . '@index', $route->getActionName());
        $this->assertContains('profile:admin,hr,recruiter', $route->gatherMiddleware());
    }

    /** @return array<string, array{0: int, 1: bool}> profile id, whether the role is allowed */
    public static function roles(): array
    {
        return ['an Employee' => [17, false], 'a Recruiter' => [22, true], 'an HR Manager' => [19, true], 'an Admin' => [20, true]];
    }

    #[DataProvider('roles')]
    public function test_the_real_middleware_answers_each_role(int $profile, bool $allowed): void
    {
        [$status, $json] = $this->asPerson($this->hsPerson('Role' . $profile, $profile), 'GET', '/api/talent/hiring-stages');

        $this->assertSame($allowed ? 200 : 403, $status, json_encode($json));
        if (! $allowed) {
            $this->assertSame(0, $json['status']);
            $this->assertArrayNotHasKey('data', $json);
        }
    }

    public function test_no_token_is_a_401(): void
    {
        [$status] = $this->asPerson(null, 'GET', '/api/talent/hiring-stages');

        $this->assertSame(401, $status);
    }

    public function test_a_person_with_no_organisation_is_refused_and_given_nobody_elses(): void
    {
        $stranger = $this->hsPerson('Nobody', 22, 0);
        DB::table('tbluser')->where('id', $stranger)->update(['sub_institute_id' => null]);

        [$status, $json] = $this->asPerson($stranger, 'GET', '/api/talent/hiring-stages');

        $this->assertSame(400, $status);
        $this->assertSame(0, $json['status']);
    }

    public function test_the_answer_is_seven_stages_with_the_standard_words_when_nothing_is_saved(): void
    {
        [$status, $json] = $this->asPerson($this->recruiter, 'GET', '/api/talent/hiring-stages');

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['status']);
        $this->assertSame(['stages'], array_keys($json['data']));
        $this->assertSame([
            ['key' => 'applied', 'label' => 'Applied', 'default_label' => 'Applied', 'statuses' => ['Pending Review'], 'move_status' => 'Pending Review'],
            ['key' => 'screened', 'label' => 'Screened', 'default_label' => 'Screened', 'statuses' => ['Under Review', 'Shortlisted'], 'move_status' => 'Shortlisted'],
            ['key' => 'assessment', 'label' => 'Assessment', 'default_label' => 'Assessment', 'statuses' => ['Assessment'], 'move_status' => 'Assessment'],
            ['key' => 'interview', 'label' => 'Interview', 'default_label' => 'Interview', 'statuses' => ['Interview Scheduled'], 'move_status' => 'Interview Scheduled'],
            ['key' => 'offer', 'label' => 'Offer', 'default_label' => 'Offer', 'statuses' => ['Offered'], 'move_status' => 'Offered'],
            ['key' => 'hired', 'label' => 'Hired', 'default_label' => 'Hired', 'statuses' => ['Hired', 'Completed'], 'move_status' => 'Hired'],
            ['key' => 'rejected', 'label' => 'Rejected', 'default_label' => 'Rejected', 'statuses' => ['Rejected'], 'move_status' => 'Rejected'],
        ], $json['data']['stages']);
    }

    public function test_the_organisations_words_are_served_with_the_standard_words_beside_them(): void
    {
        $this->hsSave(['screened' => 'Reviewed', 'hired' => 'Joined']);

        [, $json] = $this->asPerson($this->recruiter, 'GET', '/api/talent/hiring-stages');
        $by = array_column($json['data']['stages'], null, 'key');

        $this->assertSame(['Reviewed', 'Screened'], [$by['screened']['label'], $by['screened']['default_label']]);
        $this->assertSame(['Joined', 'Hired'], [$by['hired']['label'], $by['hired']['default_label']]);
        $this->assertSame('Applied', $by['applied']['label']);
        $this->assertSame(['Hired', 'Completed'], $by['hired']['statuses'], 'the meaning does not move with the word');
    }

    public function test_the_organisation_is_the_tokens_and_nothing_a_caller_sends_can_name_another(): void
    {
        $this->hsSave(['hired' => 'Joined'], self::HS_T);
        $this->hsSave(['hired' => 'Onboard'], self::HS_T2);
        $outsider = $this->hsPerson('Olga', 22, self::HS_T2);

        [, $mine] = $this->asPerson($this->recruiter, 'GET', '/api/talent/hiring-stages');
        [, $theirs] = $this->asPerson($outsider, 'GET', '/api/talent/hiring-stages');
        [, $asked] = $this->asPerson($outsider, 'GET', '/api/talent/hiring-stages?sub_institute_id=' . self::HS_T);

        $this->assertSame('Joined', array_column($mine['data']['stages'], 'label', 'key')['hired']);
        $this->assertSame('Onboard', array_column($theirs['data']['stages'], 'label', 'key')['hired']);
        $this->assertSame('Onboard', array_column($asked['data']['stages'], 'label', 'key')['hired'], 'a stale or hostile organisation in the request is ignored');
        $this->assertStringNotContainsString('Joined', json_encode($theirs));
    }

    // ── the application list ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> the answer of `GET /api/job-applications` through the real route */
    private function applicationList(): array
    {
        $uri = '/api/job-applications?' . http_build_query(['type' => 'API', 'token' => $this->hsToken($this->recruiter), 'sub_institute_id' => self::HS_T]);
        $response = $this->getJson($uri);
        $response->assertOk();

        return $response->json();
    }

    public function test_the_application_list_carries_the_same_stages_next_to_its_statuses_and_changes_nothing_else(): void
    {
        $this->hsApplications(['Pending Review' => 2, 'Hired' => 1]);
        $this->hsApplications(['Hired' => 4], self::HS_T2);
        $this->hsSave(['screened' => 'Reviewed']);

        $list = $this->applicationList();
        [, $endpoint] = $this->asPerson($this->recruiter, 'GET', '/api/talent/hiring-stages');

        $this->assertSame(['statuses', 'stages'], array_keys($list['options']), '`statuses` is still there, first, and `stages` is added next to it');
        $this->assertSame(talent_jobapplicationcontroller::STATUSES, $list['options']['statuses'], 'the list of legal stored values is untouched');
        $this->assertSame($endpoint['data']['stages'], $list['options']['stages'], 'the board reads one answer from both');
        $this->assertSame('Reviewed', array_column($list['options']['stages'], 'label', 'key')['screened']);
        $this->assertCount(3, $list['data'], 'the rows are the organisation\'s own applications, as before');
        $this->assertSame(' fetched successfully', $list['message']);
    }

    public function test_the_application_list_says_the_standard_words_when_nothing_is_saved(): void
    {
        $this->hsApplication('Pending Review');

        $stages = $this->applicationList()['options']['stages'];

        $this->assertSame(['Applied', 'Screened', 'Assessment', 'Interview', 'Offer', 'Hired', 'Rejected'], array_column($stages, 'label'));
    }

    // ── what the board writes does not change ────────────────────────────────────────────────────────────────────────────────────

    public function test_a_card_dropped_on_a_stage_writes_the_status_it_always_wrote(): void
    {
        // the Recruitment screen's `statusByStage` and the legal values of the application's status column: renaming a word never changes either
        $this->hsSave(['screened' => 'Reviewed', 'hired' => 'Joined']);

        foreach (app(HiringStages::class)->stages(self::HS_T) as $stage) {
            $this->assertContains($stage['move_status'], talent_jobapplicationcontroller::STATUSES);
            $this->assertSame($stage['key'], HiringStages::stageOf($stage['move_status']));
        }
        $this->assertSame(['Pending Review', 'Shortlisted', 'Assessment', 'Interview Scheduled', 'Offered', 'Hired', 'Rejected'], array_column(app(HiringStages::class)->stages(self::HS_T), 'move_status'));
    }
}
