<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\TalentDashboardController;
use App\Services\Talent\OffboardingCaseFactory;
use App\Support\OrgLocations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * THE TALENT DASHBOARD'S CENTER FILTER (UI rework of 25 Dec 2026, track T1).
 *
 * The page used to offer a "Location" select filled with the free text typed on job postings. It now offers the organisation's CENTERS and sends the center's id as `location_id`. A center
 * narrows every figure that is about PEOPLE (reviews, the review cycle, mobility moves, exits and their clearances, onboarding journeys and the activity of those people). It cannot narrow
 * hiring (a posting has only a typed location), so open positions, candidates, the pipeline, interviews and offers stay organisation-wide and `meta.center_scope` says so.
 *
 * The world: three people of one organisation (Asha and Kiran at Adajan, Ravi at Bopal, Meera at no center) and Omar of another organisation, with the same kinds of rows for each. Every test
 * asks the real endpoint (`index`, `filters`), and the private builders by reflection where the answer is a feed. The clock is frozen at Monday 2026-12-21 (BuildsMyTalentWorld).
 */
class TalentDashboardCenterTest extends TestCase
{
    use BuildsMyTalentWorld;

    private int $adajan;

    private int $bopal;

    private int $theirs;

    private int $hr;

    private int $asha;

    private int $kiran;

    private int $ravi;

    private int $meera;

    private int $omar;

    /** @var array<string, int> the rows the tests refer to by name */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        $this->buildCenters();
        $this->buildDashboardTables();

        $this->adajan = $this->center('Adajan', self::ORG, 2);
        $this->bopal = $this->center('Bopal', self::ORG, 1);
        $this->theirs = $this->center('Their branch', self::OTHER_ORG);

        $this->hr = $this->mtUser(['first_name' => 'Hema', 'last_name' => 'Rao']);
        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'location_id' => $this->adajan]);
        $this->kiran = $this->mtUser(['first_name' => 'Kiran', 'last_name' => 'Das', 'location_id' => $this->adajan]);
        $this->ravi = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Shah', 'location_id' => $this->bopal]);
        $this->meera = $this->mtUser(['first_name' => 'Meera', 'last_name' => 'Joshi']);   // no center at all
        $this->omar = $this->mtUser(['first_name' => 'Omar', 'last_name' => 'Khan', 'location_id' => $this->theirs], self::OTHER_ORG);

        $this->hiring();
        $this->performance();
        $this->mobility();
        $this->exits();
        $this->onboarding();
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    // ── the world ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function buildCenters(): void
    {
        Schema::create('org_locations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name', 191);
            $t->unsignedTinyInteger('status')->default(1);
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::table('tbluser', fn ($t) => $t->unsignedBigInteger('location_id')->nullable());
        Schema::table('hrms_departments', fn ($t) => $t->unsignedBigInteger('location_id')->nullable());
    }

    /** The tables the dashboard's builders read besides the Talent world's own, with the columns they read. MySQL's own functions are registered for sqlite. */
    private function buildDashboardTables(): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
        $pdo->sqliteCreateFunction('DATEDIFF', fn ($a, $b) => (int) floor((strtotime(substr((string) $a, 0, 10)) - strtotime(substr((string) $b, 0, 10))) / 86400), 2);
        $pdo->sqliteCreateFunction('FIELD', function (...$parts) {
            $needle = array_shift($parts);
            $at = array_search($needle, $parts, true);

            return $at === false ? 0 : $at + 1;
        }, -1);

        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('location')->nullable();
            $t->string('status')->nullable();
            $t->string('priority_level')->nullable();
            $t->date('deadline')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_offers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('position')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('talent_offer_acceptances', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('offer_id')->nullable();
            $t->string('decision')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_interview_schedules', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('applicant_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->date('interview_date')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_evaluation_form', function ($t) {
            $t->id();
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
        });
        Schema::create('s_performance_cycles', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->date('period_start')->nullable();
            $t->date('period_end')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_performance_reviews', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('cycle_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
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
            $t->unsignedBigInteger('review_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('s_mobility_transfers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('status')->nullable();
            $t->string('to_department')->nullable();
            $t->unsignedBigInteger('to_location_id')->nullable();   // OrgLocations::ready() asks for it
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_mobility_promotions', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('status')->nullable();
            $t->string('proposed_designation')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_mobility_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        OrgLocations::forget();
    }

    private function center(string $name, int $tenant, int $sort = 0, int $status = 1, ?string $deleted = null): int
    {
        return (int) DB::table('org_locations')->insertGetId(['sub_institute_id' => $tenant, 'name' => $name, 'status' => $status, 'sort_order' => $sort, 'deleted_at' => $deleted]);
    }

    /** The hiring side: it has NO center, so every figure of it must be the same with and without one. */
    private function hiring(): void
    {
        $one = DB::table('talent_job_postings')->insertGetId(['sub_institute_id' => self::ORG, 'title' => 'Accountant', 'department_id' => 40, 'location' => 'Surat', 'status' => 'active', 'priority_level' => 'High', 'deadline' => '2027-03-01']);
        $two = DB::table('talent_job_postings')->insertGetId(['sub_institute_id' => self::ORG, 'title' => 'Teacher', 'department_id' => 41, 'location' => 'Bopal', 'status' => 'active', 'priority_level' => 'Medium', 'deadline' => '2026-12-24']);   // closes this week
        DB::table('talent_job_postings')->insert(['sub_institute_id' => self::ORG, 'title' => 'Old', 'status' => 'inactive', 'deadline' => '2026-01-01']);

        foreach ([[$one, 'Pending Review', 'Ina'], [$one, 'Interview Scheduled', 'Jai'], [$two, 'Hired', 'Kavya']] as $i => [$job, $status, $first]) {
            $id = DB::table('talent_job_applications')->insertGetId(['sub_institute_id' => self::ORG, 'job_id' => $job, 'first_name' => $first, 'status' => $status, 'created_at' => '2026-12-' . (10 + $i) . ' 09:00:00', 'updated_at' => '2026-12-' . (10 + $i) . ' 09:00:00']);
            $this->rows['application' . $i] = $id;
        }

        DB::table('talent_offers')->insert(['sub_institute_id' => self::ORG, 'application_id' => $this->rows['application0'], 'job_id' => $one, 'position' => 'Accountant', 'status' => 'sent', 'updated_at' => '2026-12-12 09:00:00']);
        // an interview whose day has passed and nobody wrote feedback for
        DB::table('talent_interview_schedules')->insert(['sub_institute_id' => self::ORG, 'applicant_id' => $this->rows['application1'], 'job_id' => $one, 'interview_date' => '2026-12-18', 'status' => 'Scheduled']);
    }

    private function performance(): void
    {
        $cycle = DB::table('s_performance_cycles')->insertGetId(['sub_institute_id' => self::ORG, 'name' => 'FY 2026', 'period_start' => '2026-04-01', 'period_end' => '2027-03-31', 'status' => 'active']);
        foreach (['asha' => 'pending', 'kiran' => 'completed', 'ravi' => 'in_progress', 'meera' => 'pending'] as $who => $status) {
            $this->rows['review_' . $who] = DB::table('s_performance_reviews')->insertGetId(['sub_institute_id' => self::ORG, 'cycle_id' => $cycle, 'user_id' => $this->{$who}, 'status' => $status]);
        }
        // another organisation's review: never counted, in no case
        DB::table('s_performance_reviews')->insert(['sub_institute_id' => self::OTHER_ORG, 'cycle_id' => 99, 'user_id' => $this->omar, 'status' => 'pending']);

        $line = fn (string $subject, ?int $review, string $at) => DB::table('s_performance_activity_log')->insertGetId(['sub_institute_id' => self::ORG, 'description' => 'updated the review for ' . $subject, 'action' => 'review.update', 'actor_name' => 'Hema Rao', 'subject_name' => $subject, 'review_id' => $review, 'created_at' => $at]);
        $this->rows['log_asha'] = $line('Asha Patel', $this->rows['review_asha'], '2026-12-15 09:00:00');
        $this->rows['log_ravi'] = $line('Ravi Shah', $this->rows['review_ravi'], '2026-12-15 10:00:00');
        $this->rows['log_cycle'] = $line('FY 2026', null, '2026-12-15 11:00:00');   // a line about the cycle itself: it belongs to nobody
    }

    private function mobility(): void
    {
        $transfer = fn (int $who, string $status, int $tenant = self::ORG) => DB::table('s_mobility_transfers')->insertGetId(['sub_institute_id' => $tenant, 'user_id' => $who, 'status' => $status, 'to_department' => 'Finance', 'updated_at' => '2026-12-16 09:00:00']);
        $this->rows['transfer_asha'] = $transfer($this->asha, 'Pending');
        $this->rows['transfer_ravi'] = $transfer($this->ravi, 'Approved');
        $this->rows['transfer_meera'] = $transfer($this->meera, 'Pending');
        $this->rows['transfer_kiran'] = $transfer($this->kiran, 'Completed');   // finished: not "in flight"
        $this->rows['transfer_omar'] = $transfer($this->omar, 'Pending', self::OTHER_ORG);

        $promotion = fn (int $who, string $status) => DB::table('s_mobility_promotions')->insertGetId(['sub_institute_id' => self::ORG, 'user_id' => $who, 'status' => $status, 'proposed_designation' => 'Senior', 'updated_at' => '2026-12-17 09:00:00']);
        $this->rows['promotion_ravi'] = $promotion($this->ravi, 'Pending');
        $this->rows['promotion_asha'] = $promotion($this->asha, 'Completed');

        foreach ([$this->asha, $this->meera, $this->meera] as $who) {
            DB::table('s_mobility_applications')->insert(['sub_institute_id' => self::ORG, 'user_id' => $who, 'status' => 'Applied']);
        }
    }

    private function exits(): void
    {
        $tasks = json_encode(OffboardingCaseFactory::DEFAULT_CLEARANCE_TASKS);
        $this->rows['exit_asha'] = $this->mtCase($this->asha, ['status' => 'Notice Period', 'clearance_tasks' => $tasks]);
        $this->rows['exit_ravi'] = $this->mtCase($this->ravi, ['status' => 'Clearance', 'clearance_tasks' => $tasks]);
        $this->rows['exit_meera'] = $this->mtCase($this->meera, ['status' => 'Notice Period', 'clearance_tasks' => $tasks]);
        $this->rows['exit_kiran'] = $this->mtCase($this->kiran, ['status' => 'Closed', 'clearance_tasks' => $tasks]);   // over: in no figure
        $this->rows['exit_omar'] = $this->mtCase($this->omar, ['status' => 'Notice Period', 'clearance_tasks' => $tasks], self::OTHER_ORG);
    }

    private function onboarding(): void
    {
        $this->rows['j_asha'] = $this->mtJourney($this->asha, ['status' => 'in-progress', 'stage' => 'preboarding', 'location' => 'Surat']);
        $this->rows['j_ravi'] = $this->mtJourney($this->ravi, ['status' => 'not-started', 'stage' => 'first_day']);
        // a hire with no account yet: only the typed location says where they will work
        $this->rows['j_text_adajan'] = $this->mtJourney(null, ['status' => 'in-progress', 'stage' => 'preboarding', 'location' => 'Adajan']);
        $this->rows['j_text_bopal'] = $this->mtJourney(null, ['status' => 'completed', 'stage' => 'first_day', 'location' => 'Bopal']);
        // has an account at NO center, with a typed location that names one: the account wins, so they are at neither
        $this->rows['j_meera'] = $this->mtJourney($this->meera, ['status' => 'in-progress', 'stage' => 'first_day', 'location' => 'Adajan']);
        // another organisation's journey that says "Adajan": never ours
        $this->rows['j_other'] = $this->mtJourney(null, ['status' => 'in-progress', 'stage' => 'preboarding', 'location' => 'Adajan'], self::OTHER_ORG);

        $this->mtTask($this->rows['j_asha'], $this->asha, ['status' => 'pending']);
        $this->mtTask($this->rows['j_asha'], $this->asha, ['status' => 'completed']);
        $this->mtTask($this->rows['j_text_adajan'], null, ['status' => 'in-progress']);
        $this->mtTask($this->rows['j_ravi'], $this->ravi, ['status' => 'pending']);
        $this->mtTask($this->rows['j_meera'], $this->meera, ['status' => 'pending']);
        $this->mtTask($this->rows['j_other'], null, ['status' => 'pending'], self::OTHER_ORG);
    }

    // ── asking ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $query @return array<string, mixed> the whole answer of `GET /api/talent/dashboard`, after checking it is a 200 */
    private function dashboard(array $query = []): array
    {
        $request = Request::create('/api/talent/dashboard', 'GET', $query);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . $this->mtToken($this->hr));

        $response = app(TalentDashboardController::class)->index($request);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        return json_decode($response->getContent(), true);
    }

    /** @return array<string, mixed> `data` of the dashboard at one center (or the whole organisation when null) */
    private function at(?int $center): array
    {
        return $this->dashboard($center === null ? [] : ['location_id' => $center])['data'];
    }

    /** @return array<string, mixed> `data` of `GET /api/talent/dashboard/filters` */
    private function filterOptions(): array
    {
        $request = Request::create('/api/talent/dashboard/filters', 'GET');
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . $this->mtToken($this->hr));

        $response = app(TalentDashboardController::class)->filters($request);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        return json_decode($response->getContent(), true)['data'];
    }

    /** @param list<array<string, mixed>> $items @return array<string, int> */
    private function counts(array $items): array
    {
        return array_column($items, 'count', 'key');
    }

    /** @return list<string> the ids of the feed rows, as the dashboard builds the feed (names hidden, a long limit so nothing is cut) */
    private function feedIds(?int $center, bool $namesVisible = false): array
    {
        $controller = app(TalentDashboardController::class);
        $feed = (new \ReflectionMethod($controller, 'activity'))->invoke($controller, self::ORG, 100, $namesVisible, $center);
        $ids = array_column($feed, 'id');
        sort($ids);

        return $ids;
    }

    // ── the whole organisation ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_without_a_center_every_figure_is_the_whole_organisations_and_the_meta_says_no_center(): void
    {
        $answer = $this->dashboard();
        $data = $answer['data'];

        $this->assertSame(1, $answer['status']);
        $this->assertNull($answer['meta']['center']);
        $this->assertSame(['applied' => [], 'not_applied' => []], $answer['meta']['center_scope']);
        $this->assertSame([], $data['section_errors'], 'nothing failed');

        $k = $data['kpis'];
        $this->assertSame(2, $k['open_positions']);
        $this->assertSame(1, $k['critical_positions']);
        $this->assertSame(3, $k['candidates']);
        $this->assertSame(4, $k['onboarding'], 'four journeys are not completed');
        $this->assertSame(2, $k['preboarding']);
        $this->assertSame(4, $k['performance']);
        $this->assertSame(2, $k['pending_reviews']);
        $this->assertSame(4, $k['mobility'], 'three transfers in flight and one promotion');
        $this->assertSame(3, $k['mobility_applications']);
        $this->assertSame(3, $k['offboarding'], 'a closed exit is over');
        $this->assertSame(24, $k['clearances_pending']);

        $this->assertSame(['completed' => 1, 'in_progress' => 1, 'not_started' => 2, 'total' => 4], array_intersect_key($data['performance_cycle'], array_flip(['completed', 'in_progress', 'not_started', 'total'])));
        $this->assertSame(['completed' => 1, 'in_progress' => 3, 'not_started' => 1, 'total' => 5], array_intersect_key($data['onboarding_progress'], array_flip(['completed', 'in_progress', 'not_started', 'total'])));
        $this->assertSame(['requisitions' => 1, 'interviews' => 1, 'offers' => 1, 'reviews' => 2, 'onboarding' => 4, 'clearances' => 24], $this->counts($data['action_items']));
    }

    // ── one center ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_center_keeps_the_people_who_work_there_in_every_people_figure(): void
    {
        $answer = $this->dashboard(['location_id' => $this->adajan]);
        $data = $answer['data'];

        $this->assertSame(['id' => $this->adajan, 'name' => 'Adajan'], $answer['meta']['center']);

        $k = $data['kpis'];
        $this->assertSame(2, $k['performance'], 'Asha and Kiran; not Ravi (Bopal), not Meera (no center)');
        $this->assertSame(1, $k['pending_reviews']);
        $this->assertSame(1, $k['mobility'], 'Asha\'s transfer; her promotion is completed; Ravi\'s and Meera\'s moves are not here');
        $this->assertSame(1, $k['mobility_applications']);
        $this->assertSame(1, $k['offboarding'], 'Asha; Kiran\'s exit is closed');
        $this->assertSame(8, $k['clearances_pending']);
        $this->assertSame(2, $k['onboarding'], 'Asha\'s journey and the hire with no account whose typed location is Adajan');
        $this->assertSame(2, $k['preboarding']);

        $this->assertSame(['completed' => 1, 'in_progress' => 0, 'not_started' => 1, 'total' => 2, 'completed_pct' => 50], array_intersect_key($data['performance_cycle'], array_flip(['completed', 'in_progress', 'not_started', 'total', 'completed_pct'])));
        $this->assertSame('FY 2026', $data['performance_cycle']['cycle_name'], 'the cycle is the organisation\'s');
        $this->assertSame(['completed' => 0, 'in_progress' => 2, 'not_started' => 0, 'total' => 2], array_intersect_key($data['onboarding_progress'], array_flip(['completed', 'in_progress', 'not_started', 'total'])));

        $items = $this->counts($data['action_items']);
        $this->assertSame(1, $items['reviews']);
        $this->assertSame(2, $items['onboarding'], 'the tasks of those two journeys that are still open');
        $this->assertSame(8, $items['clearances']);
    }

    public function test_another_center_gets_its_own_people_and_a_hire_with_no_account_by_the_typed_location(): void
    {
        $data = $this->at($this->bopal);
        $k = $data['kpis'];

        $this->assertSame(1, $k['performance'], 'Ravi');
        $this->assertSame(0, $k['pending_reviews']);
        $this->assertSame(2, $k['mobility'], 'Ravi\'s approved transfer and his pending promotion');
        $this->assertSame(0, $k['mobility_applications']);
        $this->assertSame(1, $k['offboarding']);
        $this->assertSame(8, $k['clearances_pending']);
        $this->assertSame(1, $k['onboarding'], 'Ravi\'s journey; the hire with no account at Bopal is completed');
        $this->assertSame(['completed' => 1, 'in_progress' => 0, 'not_started' => 1, 'total' => 2], array_intersect_key($data['onboarding_progress'], array_flip(['completed', 'in_progress', 'not_started', 'total'])));
        $this->assertSame(['completed' => 0, 'in_progress' => 1, 'not_started' => 0, 'total' => 1], array_intersect_key($data['performance_cycle'], array_flip(['completed', 'in_progress', 'not_started', 'total'])));
    }

    public function test_a_person_with_no_center_is_in_no_center_and_a_typed_location_never_overrides_an_account(): void
    {
        $whole = $this->at(null)['kpis'];
        $adajan = $this->at($this->adajan)['kpis'];
        $bopal = $this->at($this->bopal)['kpis'];

        // Meera has a pending review, a pending transfer, two mobility applications, an exit and a journey that says "Adajan": none of it is at either center
        $this->assertSame(4, $whole['performance']);
        $this->assertSame(3, $adajan['performance'] + $bopal['performance'], 'three of the four reviews belong to a center; Meera\'s does not');
        $this->assertSame(3, $whole['mobility_applications']);
        $this->assertSame(1, $adajan['mobility_applications'] + $bopal['mobility_applications'], 'Meera\'s two applications are at no center');
        $this->assertSame(3, $whole['offboarding']);
        $this->assertSame(2, $adajan['offboarding'] + $bopal['offboarding'], 'Meera\'s exit is at no center');
        $this->assertSame(24, $whole['clearances_pending']);
        $this->assertSame(16, $adajan['clearances_pending'] + $bopal['clearances_pending'], 'her eight clearances are at no center either');
        $this->assertSame(2, $adajan['onboarding'], 'Meera\'s journey says Adajan in text, but she has an account at no center, and the account wins');
    }

    // ── what a center cannot narrow ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_hiring_figures_are_the_same_with_and_without_a_center_and_the_meta_says_so(): void
    {
        $whole = $this->dashboard();
        $at = $this->dashboard(['location_id' => $this->adajan]);

        foreach (['open_positions', 'critical_positions', 'candidates', 'candidate_trend_pct'] as $key) {
            $this->assertSame($whole['data']['kpis'][$key], $at['data']['kpis'][$key], $key . ' is organisation-wide');
        }
        $this->assertSame($whole['data']['pipeline'], $at['data']['pipeline'], 'the hiring pipeline is organisation-wide');

        $counts = $this->counts($at['data']['action_items']);
        $this->assertSame(1, $counts['requisitions'], 'jobs closing this week');
        $this->assertSame(1, $counts['interviews']);
        $this->assertSame(1, $counts['offers']);

        $scope = $at['meta']['center_scope'];
        foreach (['open_positions', 'critical_positions', 'candidates', 'pipeline', 'closing_this_week', 'interview_feedback', 'offer_approvals', 'recruitment_activity'] as $notNarrowed) {
            $this->assertContains($notNarrowed, $scope['not_applied']);
            $this->assertNotContains($notNarrowed, $scope['applied']);
        }
        foreach (['performance', 'pending_reviews', 'mobility', 'offboarding', 'clearances_pending', 'onboarding', 'people_activity'] as $narrowed) {
            $this->assertContains($narrowed, $scope['applied']);
        }
    }

    public function test_the_feed_drops_recruitment_rows_and_keeps_only_the_people_of_the_center(): void
    {
        $whole = $this->feedIds(null);
        $this->assertContains('app-' . $this->rows['application0'], $whole);
        $this->assertTrue(count(array_filter($whole, fn ($id) => str_starts_with($id, 'offer-'))) === 1);

        $adajan = $this->feedIds($this->adajan);
        $this->assertEqualsCanonicalizing([
            'exit-' . $this->rows['exit_asha'],
            'mob-promotion-' . $this->rows['promotion_asha'],
            'mob-transfer-' . $this->rows['transfer_asha'],
            'mob-transfer-' . $this->rows['transfer_kiran'],
            'onb-' . $this->rows['j_asha'],
            'onb-' . $this->rows['j_text_adajan'],
            'perf-' . $this->rows['log_asha'],
        ], $adajan, 'no candidate, no offer, nobody from another center, no line about the cycle itself, and a closed exit is not news');

        $bopal = $this->feedIds($this->bopal);
        $this->assertEqualsCanonicalizing([
            'exit-' . $this->rows['exit_ravi'],
            'mob-promotion-' . $this->rows['promotion_ravi'],
            'mob-transfer-' . $this->rows['transfer_ravi'],
            'onb-' . $this->rows['j_ravi'],
            'onb-' . $this->rows['j_text_bopal'],
            'perf-' . $this->rows['log_ravi'],
        ], $bopal);
    }

    // ── a center that is not one ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_location_id_that_is_not_a_center_of_this_organisation_is_ignored(): void
    {
        $whole = $this->dashboard();
        $deleted = $this->center('Gone', self::ORG, 0, 1, '2026-12-01 10:00:00');

        foreach ([$this->theirs, $deleted, 99999, 'abc', '0', 'all', '', '1,2', '-3', '1 OR 1=1', '9999999999999999999999'] as $given) {
            $answer = $this->dashboard(['location_id' => $given]);
            $this->assertNull($answer['meta']['center'], 'location_id=' . $given . ' is no center of this organisation');
            $this->assertSame(['applied' => [], 'not_applied' => []], $answer['meta']['center_scope']);
            $this->assertSame($whole['data']['kpis'], $answer['data']['kpis'], 'the whole organisation answers: location_id=' . $given);
        }

        $this->assertSame(['id' => $this->adajan, 'name' => 'Adajan'], $this->dashboard(['location_id' => (string) $this->adajan])['meta']['center'], 'the id as text, as a query string carries it');
    }

    public function test_a_database_without_centers_ignores_the_filter_instead_of_failing(): void
    {
        $whole = $this->dashboard();
        Schema::drop('org_locations');
        OrgLocations::forget();

        $answer = $this->dashboard(['location_id' => $this->adajan]);

        $this->assertNull($answer['meta']['center']);
        $this->assertSame($whole['data']['kpis'], $answer['data']['kpis']);
    }

    public function test_the_older_free_text_location_still_narrows_the_hiring_postings_it_always_did(): void
    {
        $data = $this->dashboard(['location' => 'Surat'])['data'];

        $this->assertSame(1, $data['kpis']['open_positions'], 'only the posting typed with Surat');
        $this->assertSame(2, $data['kpis']['candidates']);
    }

    // ── the filter options ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_filter_options_offer_the_centers_of_the_organisation_in_the_hr_dashboards_order(): void
    {
        $this->center('Switched off', self::ORG, 0, 0);
        $options = $this->filterOptions();

        $this->assertSame([
            ['value' => (string) $this->bopal, 'label' => 'Bopal'],       // sort_order 1
            ['value' => (string) $this->adajan, 'label' => 'Adajan'],     // sort_order 2
        ], $options['centers']);
        $this->assertTrue($options['centers_available']);
        $this->assertNull($options['centers_reason']);
        $this->assertArrayHasKey('locations', $options, 'the older key stays for older readers');
        $this->assertArrayHasKey('departments', $options);
    }

    public function test_an_organisation_with_no_centers_is_told_where_to_add_them(): void
    {
        DB::table('org_locations')->where('sub_institute_id', self::ORG)->delete();
        $options = $this->filterOptions();

        $this->assertSame([], $options['centers']);
        $this->assertFalse($options['centers_available']);
        $this->assertSame('No centers are set up for this organisation yet. Add them under Organization Setup > Centers.', $options['centers_reason']);
    }

    public function test_a_database_without_the_center_tables_still_answers_the_filter_options(): void
    {
        Schema::drop('org_locations');
        OrgLocations::forget();
        $options = $this->filterOptions();

        $this->assertSame([], $options['centers']);
        $this->assertFalse($options['centers_available']);
    }

    // ── one section failing alone ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_failing_action_list_answers_its_own_error_and_the_rest_of_the_page_still_loads(): void
    {
        Schema::drop('talent_interview_schedules');   // the action list reads it, nothing else does

        $answer = $this->dashboard();
        $data = $answer['data'];

        $this->assertSame(1, $answer['status']);
        $this->assertSame(['action_items' => 'This could not be loaded right now.'], $data['section_errors']);
        $this->assertSame([], $data['action_items']);
        $this->assertSame(2, $data['kpis']['open_positions'], 'the figures load');
        $this->assertNotSame([], $data['activity'], 'so does the feed');
        $this->assertSame(4, $data['performance_cycle']['total']);
    }

    public function test_a_failing_feed_answers_its_own_error_and_the_rest_of_the_page_still_loads(): void
    {
        Schema::drop('s_performance_activity_log');

        $data = $this->dashboard(['location_id' => $this->adajan])['data'];

        $this->assertSame(['activity' => 'This could not be loaded right now.'], $data['section_errors']);
        $this->assertSame([], $data['activity']);
        $this->assertSame(1, $data['kpis']['pending_reviews']);
        $this->assertSame(1, $this->counts($data['action_items'])['reviews']);
    }

    public function test_the_message_of_a_failed_section_names_no_table_and_no_query(): void
    {
        Schema::drop('talent_interview_schedules');
        Schema::drop('s_performance_activity_log');

        $errors = $this->dashboard()['data']['section_errors'];

        $this->assertSame(['action_items', 'activity'], array_keys($errors));
        foreach ($errors as $sentence) {
            $this->assertStringNotContainsString('talent_', $sentence);
            $this->assertStringNotContainsString('SQL', $sentence);
        }
    }

    // ── the reflection contract the other tests rely on ────────────────────────────────────────────────────────────────────────

    public function test_the_builders_other_tests_call_by_reflection_still_take_their_old_arguments(): void
    {
        $controller = app(TalentDashboardController::class);

        $clearances = (new \ReflectionMethod($controller, 'pendingClearances'))->invoke($controller, self::ORG);
        $feed = (new \ReflectionMethod($controller, 'activity'))->invoke($controller, self::ORG, 100, false);
        $pipeline = (new \ReflectionMethod($controller, 'pipeline'))->invoke($controller, Request::create('/api/talent/dashboard', 'GET'), self::ORG);
        $kpis = (new \ReflectionMethod($controller, 'kpis'))->invoke($controller, Request::create('/api/talent/dashboard', 'GET'), self::ORG, '2026-12-01', '2026-12-31');

        $this->assertSame(24, $clearances);
        $this->assertSame($this->feedIds(null), (function () use ($feed) { $ids = array_column($feed, 'id'); sort($ids); return $ids; })());
        $this->assertSame(5, count($pipeline['stages']));
        $this->assertSame(4, $kpis['performance']);
    }
}
