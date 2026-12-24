<?php

namespace Tests\Feature\Talent;

use App\Domain\Intelligence\Access\IntelligenceCaller;
use App\Domain\Intelligence\Access\RightsChecker;
use App\Domain\Intelligence\Detectors\Hr\RecruitmentFunnelDetector;
use App\Domain\Intelligence\Support\DetectionClock;
use App\Domain\Intelligence\Support\Thresholds;
use App\Domain\Intelligence\Taxonomy;
use App\Http\Controllers\Api\TalentDashboardController;
use App\Http\Controllers\talent\talent_jobpostingcontroller;
use App\Http\Controllers\talent\TalentAcquisition\CandidateDropoffController;
use App\Services\TalentAcquisitionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * A DELETED REQUISITION DISAPPEARS FROM EVERY READER (closure run of 24 Dec 2026, track BE-4, the cold review's finding CR1-2).
 *
 * BE-1 made the delete of a requisition work (it used to end in a 500) and marked the posting, its applications, its interviews and its feedback deleted. The lists the brief named were
 * fixed then; the readers below were not, and a deleted requisition stayed on the Requisitions tab (status Active) and in every figure of the Recruitment and Talent dashboards.
 *
 * Every test here runs the REAL delete (`talent_jobpostingcontroller::destroy`) on BE-1's world and asks the real reader before and after, or builds the half-deleted state the old failed
 * delete left on dev and live (an application deleted under a live posting) and the crafted one (a live application under a deleted posting). The readers are called the way their routes
 * call them (the three controllers and the service as they are; the dashboard's private builders by reflection, the way HiringStagesReadersTest does).
 */
class ClosureBe4RequisitionReadersTest extends TestCase
{
    use BuildsClosureBe1World;

    private const TODAY = '2026-12-22';

    private const DEADLINE = '2030-01-01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();

        // MySQL's own functions, which the readers' SQL uses (the same trick BE-1's world plays for CONCAT_WS)
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CURDATE', fn () => self::TODAY, 0);
        $pdo->sqliteCreateFunction('DATEDIFF', fn ($a, $b) => (int) floor((strtotime((string) $a) - strtotime(substr((string) $b, 0, 10))) / 86400), 2);
        $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)), -1);

        // what the Talent dashboard's builders read besides recruitment (the columns they read, nothing else)
        Schema::create('s_performance_reviews', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('cycle_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_performance_activity_log', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->text('description')->nullable();
            $t->string('action')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('subject_name')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        foreach (['s_mobility_transfers' => 'to_department', 's_mobility_promotions' => 'proposed_designation', 's_mobility_applications' => 'note'] as $table => $extra) {
            Schema::create($table, function ($t) use ($extra) {
                $t->id();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->unsignedBigInteger('sub_institute_id')->nullable();
                $t->string('status')->nullable();
                $t->string($extra)->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->timestamp('deleted_at')->nullable();
            });
        }
        Schema::create('talent_offboarding_cases', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('status')->nullable();
            $t->string('exit_type')->nullable();
            $t->text('clearance_tasks')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The real delete, as the Recruitment screen's "Delete job". */
    private function deleteRequisition(int $posting): void
    {
        [$status, $json] = $this->send(app(talent_jobpostingcontroller::class), 'destroy', $this->hr, 'DELETE', [], [], (string) $posting);
        $this->assertSame(200, $status, 'the delete: ' . json_encode($json));
    }

    private function deleted(string $table, int $id): void
    {
        DB::table($table)->where('id', $id)->update(['deleted_at' => '2026-12-20 09:00:00']);
    }

    /** @param array<string, mixed> $over */
    private function live(string $title, array $over = []): int
    {
        return $this->posting($over + ['title' => $title, 'status' => 'Active', 'deadline' => self::DEADLINE, 'department_id' => 40]);
    }

    // ── the Requisitions tab ────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> the answer of `POST /talent-acquisition/requisitions` */
    private function requisitionsTab(): array
    {
        [$status, $json] = $this->send(app(CandidateDropoffController::class), 'getRequisitions', $this->hr, 'POST', ['page' => 1, 'limit' => 50]);
        $this->assertSame(200, $status, json_encode($json));

        return $json;
    }

    /** @return list<string> */
    private function titles(array $tab): array
    {
        $titles = array_map(fn ($row) => $row['title'], $tab['data']);
        sort($titles);

        return $titles;
    }

    public function test_the_requisitions_tab_does_not_list_a_deleted_requisition(): void
    {
        $gone = $this->live('Accountant');
        $this->application($gone, 'Pending Review');
        $this->live('Analyst');

        $before = $this->requisitionsTab();
        $this->deleteRequisition($gone);
        $after = $this->requisitionsTab();

        $this->assertSame(['Accountant', 'Analyst'], $this->titles($before));
        $this->assertSame(2, $before['total']);
        $this->assertSame(['Analyst'], $this->titles($after), 'the deleted requisition is gone from the list');
        $this->assertSame(1, $after['total'], 'and from its count');
    }

    public function test_the_requisitions_tab_counts_only_what_is_still_there_under_a_live_requisition(): void
    {
        // the state the OLD failed delete left behind: the posting alive, some of its children marked deleted
        $job = $this->live('Accountant');
        $liveApplication = $this->application($job, 'Hired');
        $deletedApplication = $this->application($job, 'Hired');
        $this->deleted('talent_job_applications', $deletedApplication);
        $this->interview($job, $liveApplication);
        $this->deleted('talent_interview_schedules', $this->interview($job, $liveApplication));
        $this->offer($job, $liveApplication, 'draft');
        $this->offer($job, $liveApplication, 'draft');
        $this->offer($job, $deletedApplication, 'draft');   // an offer keeps its row (talent_offers has no deleted_at): it is its application that is gone

        $row = $this->requisitionsTab()['data'][0];

        $this->assertSame(1, (int) $row['interviewed'], 'the deleted interview is not counted');
        $this->assertSame(2, (int) $row['offers'], 'an offer made to an application that was deleted is not counted');
        $this->assertSame(1, (int) $row['hires'], 'a deleted application is not a hire');
    }

    // ── the drop-off analytics and the funnel ───────────────────────────────────────────────────────────────────────────────────

    private function dropOffTotal(): int
    {
        [$status, $json] = $this->send(app(CandidateDropoffController::class), 'getDropoff', $this->hr, 'POST');
        $this->assertSame(200, $status, json_encode($json));

        return array_sum(array_column($json['data'], 'involuntary'));
    }

    /** @return array<string, int> */
    private function funnel(): array
    {
        [$status, $json] = $this->send(app(CandidateDropoffController::class), 'getFunnelData', $this->hr, 'POST');
        $this->assertSame(200, $status, json_encode($json));

        return array_column($json['data'], 'value', 'name');
    }

    public function test_the_drop_off_figures_and_the_funnel_forget_a_deleted_requisition(): void
    {
        $gone = $this->live('Accountant');
        $this->application($gone, 'Shortlisted');
        $this->application($gone, 'Pending Review');
        $kept = $this->live('Analyst');
        $this->application($kept, 'Pending Review');
        $this->application($kept, 'Pending Review');
        $this->application($kept, 'Pending Review');

        $this->assertSame(5, $this->dropOffTotal());
        $this->assertSame(['Applications' => 5, 'Shortlisted' => 1, 'Interviewed' => 0, 'Offers' => 0, 'Hired' => 0], $this->funnel());

        $this->deleteRequisition($gone);

        $this->assertSame(3, $this->dropOffTotal());
        $this->assertSame(['Applications' => 3, 'Shortlisted' => 0, 'Interviewed' => 0, 'Offers' => 0, 'Hired' => 0], $this->funnel());
    }

    public function test_an_application_that_was_deleted_or_whose_requisition_was_deleted_is_in_neither_figure(): void
    {
        $live = $this->live('Analyst');
        $this->application($live, 'Shortlisted');
        $this->deleted('talent_job_applications', $this->application($live, 'Shortlisted'));          // deleted under a live posting
        $deletedPosting = $this->live('Accountant');
        $this->application($deletedPosting, 'Shortlisted');                                          // alive under a deleted posting (crafted)
        $this->deleted('talent_job_postings', $deletedPosting);

        $this->assertSame(1, $this->dropOffTotal());
        $this->assertSame(1, $this->funnel()['Applications']);
        $this->assertSame(1, $this->funnel()['Shortlisted']);
    }

    // ── the KPI service ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, int|float> */
    private function kpis(): array
    {
        return app(TalentAcquisitionService::class)->getKpiMetrics(self::ORG);
    }

    public function test_the_kpis_forget_a_deleted_requisition(): void
    {
        $gone = $this->live('Accountant', ['status' => 'active']);
        $this->application($gone, 'Shortlisted');
        $this->application($gone, 'Rejected');
        $kept = $this->live('Analyst', ['status' => 'active']);
        $this->application($kept, 'Hired');
        $this->application($kept, 'Pending Review');
        $this->application($kept, 'Pending Review');
        $this->application($kept, 'Rejected');

        $before = $this->kpis();
        $this->deleteRequisition($gone);
        $after = $this->kpis();

        $this->assertSame(2, $before['open_positions']);
        $this->assertSame(0.17, $before['interview_to_offer_ratio'], '1 hire in 6 applications');
        $this->assertSame(33, (int) $before['drop_off_rate'], '2 rejected in 6');
        $this->assertSame(1, $after['open_positions'], 'the deleted requisition is not an open position');
        $this->assertSame(0.25, $after['interview_to_offer_ratio'], '1 hire in 4 applications');
        $this->assertSame(25, (int) $after['drop_off_rate'], '1 rejected in 4: the rejected candidate of the deleted requisition is not counted, nor is it in the total');
    }

    public function test_an_application_deleted_under_a_live_requisition_is_in_no_kpi(): void
    {
        $job = $this->live('Analyst', ['status' => 'active']);
        $this->application($job, 'Pending Review');
        $this->deleted('talent_job_applications', $this->application($job, 'Hired'));
        $this->deleted('talent_job_applications', $this->application($job, 'Rejected'));

        $kpis = $this->kpis();

        $this->assertEquals(0, $kpis['interview_to_offer_ratio'], 'the deleted hire is not a hire, nor an application');
        $this->assertSame(0, (int) $kpis['drop_off_rate'], 'the deleted rejection is not counted');
    }

    // ── the Talent dashboard ────────────────────────────────────────────────────────────────────────────────────────────────────

    private function dashboard(string $method, mixed ...$arguments): mixed
    {
        $controller = new TalentDashboardController();
        $reflection = new \ReflectionMethod($controller, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($controller, ...$arguments);
    }

    /** @return array<string, int> the five funnel steps of the dashboard by key */
    private function pipeline(): array
    {
        $answer = $this->dashboard('pipeline', Request::create('/api/talent/dashboard', 'GET'), self::ORG);

        return array_column($answer['stages'], 'value', 'key');
    }

    /** @return array<string, mixed> */
    private function tiles(): array
    {
        return $this->dashboard('kpis', Request::create('/api/talent/dashboard', 'GET'), self::ORG, '2026-12-01', '2026-12-31');
    }

    public function test_the_dashboards_candidate_count_and_funnel_forget_a_deleted_requisition(): void
    {
        $gone = $this->live('Accountant', ['status' => 'active']);
        $this->application($gone, 'Pending Review');
        $this->application($gone, 'Interview Scheduled');
        $this->offer($gone, $this->application($gone, 'Pending Review'), 'draft');
        $kept = $this->live('Analyst', ['status' => 'active']);
        $this->application($kept, 'Pending Review');

        $before = $this->pipeline();
        $beforeTiles = $this->tiles();
        $this->deleteRequisition($gone);
        $after = $this->pipeline();
        $afterTiles = $this->tiles();

        $this->assertSame(['requisition' => 2, 'screening' => 3, 'interview' => 1, 'offer' => 1, 'hired' => 0], $before);
        $this->assertSame(4, $beforeTiles['candidates']);
        $this->assertSame(['requisition' => 1, 'screening' => 1, 'interview' => 0, 'offer' => 0, 'hired' => 0], $after, 'a deleted requisition has no candidates in the funnel and no offer');
        $this->assertSame(1, $afterTiles['candidates'], 'the Candidates tile');
    }

    public function test_the_dashboard_counts_nothing_of_a_deleted_application_or_of_an_offer_made_to_one_or_of_a_deleted_posting(): void
    {
        $job = $this->live('Analyst', ['status' => 'active']);
        $this->application($job, 'Pending Review');
        $gone = $this->application($job, 'Pending Review');
        $this->deleted('talent_job_applications', $gone);
        $this->offer($job, $gone, 'draft');                                                    // an offer whose application was deleted
        $liveApplication = $this->application($job, 'Pending Review');
        $this->offer($job, $liveApplication, 'draft');                                         // one that counts
        $deletedPosting = $this->live('Accountant', ['status' => 'active']);
        $this->offer($deletedPosting, $this->application($deletedPosting, 'Pending Review'), 'draft');   // alive application, offer of a posting that is deleted (crafted)
        $this->deleted('talent_job_postings', $deletedPosting);

        $steps = $this->pipeline();

        $this->assertSame(2, $steps['screening'], 'two live applications under a live posting');
        $this->assertSame(1, $steps['offer'], 'one offer: not the one made to a deleted application, not the one of a deleted posting');
        $this->assertSame(2, $this->tiles()['candidates']);
    }

    /** @return array<string, int> the six "My action items" by key */
    private function actionItems(): array
    {
        return array_column($this->dashboard('actionItems', self::ORG), 'count', 'key');
    }

    public function test_the_interviews_of_a_deleted_requisition_are_not_feedback_that_is_pending(): void
    {
        $gone = $this->live('Accountant', ['status' => 'active']);
        $this->interview($gone, $this->application($gone, 'Interview Scheduled'), ['interview_date' => '2026-12-20']);
        $kept = $this->live('Analyst', ['status' => 'active']);
        $this->interview($kept, $this->application($kept, 'Interview Scheduled'), ['interview_date' => '2026-12-20']);

        $before = $this->actionItems();
        $this->deleteRequisition($gone);
        $after = $this->actionItems();

        $this->assertSame(2, $before['interviews']);
        $this->assertSame(1, $after['interviews'], 'only the live requisition\'s interview still waits for feedback');
    }

    /** @return list<array<string, mixed>> the activity feed with names visible */
    private function feed(): array
    {
        return $this->dashboard('activity', self::ORG, 50, true);
    }

    public function test_the_activity_feed_does_not_announce_what_a_deleted_requisition_took_with_it(): void
    {
        $gone = $this->live('Accountant', ['status' => 'active']);
        $application = $this->application($gone, 'Pending Review', ['first_name' => 'Gita', 'last_name' => 'Rao']);
        $offer = $this->offer($gone, $application, 'draft');
        $kept = $this->live('Analyst', ['status' => 'active']);
        $kiran = $this->application($kept, 'Pending Review', ['first_name' => 'Kiran', 'last_name' => 'Das']);
        $half = $this->application($kept, 'Pending Review', ['first_name' => 'Hari', 'last_name' => 'Om']);
        $halfOffer = $this->offer($kept, $half, 'draft');
        $this->deleted('talent_job_applications', $half);

        $before = array_column($this->feed(), 'text', 'id');
        $this->deleteRequisition($gone);
        $after = array_column($this->feed(), 'text', 'id');

        $this->assertArrayHasKey('app-' . $application, $before);
        $this->assertArrayHasKey('offer-' . $offer, $before);
        $this->assertArrayNotHasKey('app-' . $application, $after, 'the candidate of the deleted requisition is no news');
        $this->assertArrayNotHasKey('offer-' . $offer, $after, 'nor is its offer');
        $this->assertArrayNotHasKey('app-' . $half, $after, 'an application deleted under a live requisition neither');
        $this->assertArrayNotHasKey('offer-' . $halfOffer, $after, 'nor the offer made to it');
        $this->assertSame(['app-' . $kiran], array_values(array_filter(array_keys($after), fn ($id) => str_starts_with((string) $id, 'app-'))), 'the live candidate is still there');
    }

    // ── the team overview (Hiring status) ───────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> the answer of `GET /api/hiring-status` */
    private function hiringStatus(): array
    {
        [$status, $json] = $this->send(app(talent_jobpostingcontroller::class), 'getHiringStatus', $this->hr, 'GET');
        $this->assertSame(200, $status, json_encode($json));

        return $json;
    }

    private function overviewWorld(): void
    {
        DB::table('hrms_departments')->insert(['id' => 40, 'sub_institute_id' => self::ORG, 'department' => 'Finance']);
    }

    public function test_the_team_overview_forgets_a_deleted_requisition(): void
    {
        $this->overviewWorld();
        $gone = $this->live('Accountant', ['status' => 'active']);
        $this->application($gone, 'Pending Review');
        $this->interview($gone, $this->application($gone, 'Interview Scheduled'), ['status' => 'scheduled', 'interview_date' => '2026-12-23']);
        $kept = $this->live('Analyst', ['status' => 'active']);
        $this->interview($kept, $this->application($kept, 'Pending Review'), ['status' => 'scheduled', 'interview_date' => '2026-12-23']);

        $before = $this->hiringStatus();
        $this->deleteRequisition($gone);
        $after = $this->hiringStatus();

        $this->assertSame(2, (int) $before['data'][0]['total_positions']);
        $this->assertContains('2 interview(s) scheduled', $before['recent_team_updates']);
        $this->assertContains('Accountant candidate tomorrow', $before['recent_team_updates']);
        $this->assertSame(1, (int) $after['data'][0]['total_positions'], 'one position left in the department');
        $this->assertContains('1 interview(s) scheduled', $after['recent_team_updates'], 'the deleted requisition\'s interview is not scheduled any more');
        $this->assertNotContains('Accountant candidate tomorrow', $after['recent_team_updates']);
        $this->assertContains('Analyst candidate tomorrow', $after['recent_team_updates']);
    }

    public function test_the_team_overview_counts_no_hire_that_was_deleted_and_announces_no_one_who_joined_through_a_deleted_requisition(): void
    {
        $this->overviewWorld();
        $job = $this->live('Analyst', ['status' => 'active']);
        $this->application($job, 'hired', ['first_name' => 'Live', 'last_name' => 'Hire']);
        $this->deleted('talent_job_applications', $this->application($job, 'hired', ['first_name' => 'Gone', 'last_name' => 'Hire']));
        $deletedPosting = $this->live('Accountant', ['status' => 'active']);
        $this->application($deletedPosting, 'hired', ['first_name' => 'Under', 'last_name' => 'Deleted']);   // alive, under a posting that is deleted (crafted)
        $this->deleted('talent_job_postings', $deletedPosting);

        $overview = $this->hiringStatus();

        $this->assertSame(1, (int) $overview['data'][0]['hired'], 'one real hire');
        $this->assertSame(1, (int) $overview['data'][0]['total_positions']);
        $joined = array_values(array_filter($overview['recent_team_updates'], fn ($line) => str_contains($line, 'joined')));
        $this->assertSame(['Live Hire joined Finance team'], $joined);
    }

    // ── the recruitment detector ────────────────────────────────────────────────────────────────────────────────────────────────

    /** The applications the detector looked at (its coverage), asked with a minimum it can never reach so that the answer is the count. */
    private function applicationsSeenByTheDetector(): int
    {
        $rights = new class implements RightsChecker {
            public function can(int $profileId, ?int $tenantId, string $accessLink, string $action = 'view'): bool
            {
                return false;
            }
        };
        $detector = new RecruitmentFunnelDetector(DB::connection(), Thresholds::with(['recruitment_min_applications' => 999]));
        $result = $detector->detect(new IntelligenceCaller(self::ORG, $this->hr, 19, 'hr_manager', null, $rights), DetectionClock::at('2026-12-22 10:00:00'));

        $this->assertSame(Taxonomy::STATE_INSUFFICIENT, $result->state);

        return $result->coverage->observed;
    }

    public function test_the_recruitment_detector_counts_no_application_of_a_deleted_requisition(): void
    {
        $gone = $this->live('Accountant');
        $this->application($gone, 'Pending Review', ['applied_date' => '2026-12-10']);
        $kept = $this->live('Analyst');
        $this->application($kept, 'Pending Review', ['applied_date' => '2026-12-10']);
        $this->application($kept, 'Pending Review', ['applied_date' => '2026-12-11']);
        // a live application under a posting that is deleted (crafted: the delete takes the applications with it)
        $orphan = $this->live('Clerk');
        $this->application($orphan, 'Pending Review', ['applied_date' => '2026-12-10']);
        $this->deleted('talent_job_postings', $orphan);

        $before = $this->applicationsSeenByTheDetector();
        $this->deleteRequisition($gone);
        $after = $this->applicationsSeenByTheDetector();

        $this->assertSame(3, $before, 'the orphan under the deleted posting is already out; the requisition about to be deleted is in');
        $this->assertSame(2, $after, 'the deleted requisition\'s application is not counted');
    }
}
