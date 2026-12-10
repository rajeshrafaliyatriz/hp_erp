<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CommandCenterController;
use App\Http\Middleware\RequireSubjectAuthority;
use App\Models\auth\tbluserModel;
use App\Services\Competency\CommandCenterService;
use App\Support\Competency\TeamScope;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * "MY DIRECT REPORTS" ON THE DASHBOARD (DA4 - Track Q, 7 Dec 2026; owner decision DEC9 = look only).
 *
 * `GET /competency/command-center?scope=my_reports` answers with the SAME engine over the caller's direct reports only (active people of the caller's organisation whose
 * `reporting_manager_id` is the caller). It is a view: it grants nothing, so the route gate is the one QF24 left. This file runs the REAL controller behind the REAL middleware with real
 * Sanctum tokens, and the REAL service, over one in-memory world worked out by hand.
 *
 * THE WORLD (organisation 6101; today 2026-12-07; every rating is by assessor 999, so nothing is a self-rating)
 *   roles         900 Engineer needs C1 "Secure Software Engineering" at 3 (mandatory) and C2 "Negotiation" at 2
 *   callers       500 administrator | 501 reporting manager (the one under test) | 502 reporting manager | 503 HR manager, no reports | 504 employee - none of them holds a role
 *   501's reports 101 C1=2 (below) | 102 C1=4 C2=2 (meets everything) | 103 no ratings | 104 no role - FOUR people
 *   not 501's     105 (reports to 502) C1=1 | 106 (reports to nobody) C1=3 C2=1
 *   NOT counted   107 disabled (status 0) | 108 soft-deleted | 109 terminated - all three name 501 as manager and would meet everything | 201 in ANOTHER organisation (6102) also names 501
 *   records       assessments open: 101, 105, 107, and 201 (other organisation) | certifications valid: 102, 106 | one plan of 105 waiting for 501's approval
 *
 * Counted by hand
 *   organisation: 11 active people (the five callers, 101-106), 5 hold the role, measured 4 (101, 102, 105, 106), with a gap 3 (101, 105, 106), meeting all 1 (102);
 *                 requirements 5 x 2 = 10: met 3 (102 twice, 106's C1), gap 3 (101 C1, 105 C1, 106 C2), not rated 4
 *   501's team:   4 people, 3 hold the role, measured 2 (101, 102), with a gap 1 (101), meeting all 1 (102); requirements 3 x 2 = 6: met 2, gap 1 (101 C1), not rated 3
 */
class CommandCenterMyReportsTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const ADMIN = 500;

    private const MANAGER = 501;

    private const OTHER_MANAGER = 502;

    private const HR = 503;

    private const EMPLOYEE = 504;

    /** The capability block for the whole organisation - today's answer, with no scope asked. */
    private const ORGANISATION = [
        'people' => ['in_scope' => 11, 'with_role' => 5, 'assessable' => 5, 'measured' => 4, 'with_gap' => 3, 'meeting_all' => 1],
        'requirements' => ['total' => 10, 'met' => 3, 'gap' => 3, 'unmeasured' => 4, 'no_target' => 0],
        'roles' => ['in_use' => 1, 'with_requirements' => 1],
        'by_center' => [],
        'top_gaps' => [
            ['competency_id' => 1, 'name' => 'Secure Software Engineering', 'required' => 3, 'mandatory' => true, 'people_below' => 2, 'people_unmeasured' => 1, 'worst_gap' => 2.0, 'has_course' => false],
            ['competency_id' => 2, 'name' => 'Negotiation', 'required' => 2, 'mandatory' => false, 'people_below' => 1, 'people_unmeasured' => 3, 'worst_gap' => 1.0, 'has_course' => false],
        ],
        'top_gaps_total' => 2,
        'evidence' => ['ratings' => 6, 'self_reported' => 0, 'assessor_rated' => 6, 'last_rated_at' => '2026-12-04 10:00:00'],
        'diagnostics' => ['people_without_role' => 6, 'people_without_center' => null, 'roles_in_use_without_requirements' => 0, 'requirements_without_level' => 0],
    ];

    /** The same block for 501's four direct reports. */
    private const TEAM = [
        'people' => ['in_scope' => 4, 'with_role' => 3, 'assessable' => 3, 'measured' => 2, 'with_gap' => 1, 'meeting_all' => 1],
        'requirements' => ['total' => 6, 'met' => 2, 'gap' => 1, 'unmeasured' => 3, 'no_target' => 0],
        'roles' => ['in_use' => 1, 'with_requirements' => 1],
        'by_center' => [],
        'top_gaps' => [
            ['competency_id' => 1, 'name' => 'Secure Software Engineering', 'required' => 3, 'mandatory' => true, 'people_below' => 1, 'people_unmeasured' => 1, 'worst_gap' => 1.0, 'has_course' => false],
        ],
        'top_gaps_total' => 1,
        'evidence' => ['ratings' => 3, 'self_reported' => 0, 'assessor_rated' => 3, 'last_rated_at' => '2026-12-02 10:00:00'],
        'diagnostics' => ['people_without_role' => 1, 'people_without_center' => null, 'roles_in_use_without_requirements' => 0, 'requirements_without_level' => 0],
    ];

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
        Carbon::setTestNow('2026-12-07 12:00:00');

        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->string('user_name')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::table('competency', fn ($t) => $t->dateTime('deleted_at')->nullable());

        foreach (['s_competency_frameworks' => ['status'], 's_competency_assessments' => ['status', 'review_status'], 's_competency_certifications' => ['status'],
            's_competency_development_plans' => ['status', 'approval_status']] as $table => $texts) {
            Schema::create($table, function ($t) use ($texts, $table) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('jobrole')->nullable();
                foreach ($texts as $column) {
                    $t->string($column)->nullable();
                }
                if ($table === 's_competency_certifications') {
                    $t->date('expiry_date')->nullable();
                }
                if ($table === 's_competency_assessments' || $table === 's_competency_development_plans') {
                    $t->date('due_date')->nullable();
                }
                if ($table === 's_competency_development_plans') {
                    $t->unsignedBigInteger('approver_id')->nullable();
                }
                $t->dateTime('deleted_at')->nullable();
            });
        }
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('actor_name')->nullable();
            $t->string('description')->nullable();
            $t->string('action')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('s_competency_assessment_cycles', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name')->nullable();
            $t->string('status')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('course_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedBigInteger('course_id');
        });
        Schema::create('sub_std_map', function ($t) {
            $t->bigIncrements('id');
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('school_setup', function ($t) {
            $t->increments('id');
        });
        DB::table('school_setup')->insert(['id' => 1]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });

        // The Dashboard asks information_schema whether capability_course_requests exists; sqlite has none, so give it an empty one (the table is then "not there": 0 requests).
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATABASE', static fn () => 'main', 0);
        $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $pdo->exec('CREATE TABLE information_schema.tables (table_schema TEXT, table_name TEXT)');

        $this->theWorld();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ the world

    private function theWorld(): void
    {
        $this->role(900, 'Engineer');
        [$c1] = $this->competency(1, 'Secure Software Engineering', [1]);
        [$c2] = $this->competency(2, 'Negotiation', [1]);
        $this->needsLevel(1, 3, true, 900);
        $this->needsLevel(2, 2, false, 900);

        foreach ([800 => 'administrator', 801 => 'reporting_manager', 802 => 'hr_manager', 803 => 'employee'] as $profile => $key) {
            DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'sub_institute_id' => self::TENANT, 'name' => $key, 'role_key' => $key]);
        }
        foreach ([self::ADMIN => 800, self::MANAGER => 801, self::OTHER_MANAGER => 801, self::HR => 802, self::EMPLOYEE => 803] as $id => $profile) {
            $this->person($id, null, self::TENANT, 1, 'Caller');
            DB::table('tbluser')->where('id', $id)->update(['user_profile_id' => $profile, 'user_name' => 'caller' . $id]);
            $this->tokens[$id] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }

        // 501's team, and the people who must not be in it
        $this->reportsTo(101, 900, self::MANAGER);
        $this->reportsTo(102, 900, self::MANAGER);
        $this->reportsTo(103, 900, self::MANAGER);
        $this->reportsTo(104, null, self::MANAGER);
        $this->reportsTo(105, 900, self::OTHER_MANAGER);
        $this->reportsTo(106, 900, null);
        $this->reportsTo(107, 900, self::MANAGER, ['status' => 0]);
        $this->reportsTo(108, 900, self::MANAGER, ['deleted_at' => '2026-11-01 00:00:00']);
        $this->reportsTo(109, 900, self::MANAGER, ['terminated_date' => '2026-10-01 00:00:00']);

        // another organisation: a person there names 501 as manager (live organisation 18 has exactly this shape: its two people name an active user of organisation 15)
        $this->role(910, 'Other engineer', self::OTHER_TENANT);
        $this->person(201, 910, self::OTHER_TENANT);
        DB::table('tbluser')->where('id', 201)->update(['reporting_manager_id' => self::MANAGER]);
        [$other] = $this->competency(3, 'Other organisation competency', [1], self::OTHER_TENANT);
        $this->needsLevel(3, 2, true, 910, self::OTHER_TENANT);
        $this->rate(201, $other, 4, 'manual', 999, '2026-12-06 10:00:00', self::OTHER_TENANT);

        $this->rate(101, $c1, 2, 'manual', 999, '2026-12-01 10:00:00');
        $this->rate(102, $c1, 4, 'manual', 999, '2026-12-02 10:00:00');
        $this->rate(102, $c2, 2, 'manual', 999, '2026-12-02 10:00:00');
        $this->rate(105, $c1, 1, 'manual', 999, '2026-12-03 10:00:00');
        $this->rate(106, $c1, 3, 'manual', 999, '2026-12-04 10:00:00');
        $this->rate(106, $c2, 1, 'manual', 999, '2026-12-04 10:00:00');
        foreach ([107, 108, 109] as $id) {
            $this->rate($id, $c1, 4, 'manual', 999, '2026-12-05 10:00:00');
            $this->rate($id, $c2, 3, 'manual', 999, '2026-12-05 10:00:00');
        }

        foreach ([[101, self::TENANT], [105, self::TENANT], [107, self::TENANT], [201, self::OTHER_TENANT]] as [$user, $tenant]) {
            DB::table('s_competency_assessments')->insert(['sub_institute_id' => $tenant, 'user_id' => $user, 'status' => 'open']);
        }
        foreach ([102, 106] as $user) {
            DB::table('s_competency_certifications')->insert(['sub_institute_id' => self::TENANT, 'user_id' => $user, 'status' => 'valid', 'expiry_date' => '2027-06-01']);
        }
        DB::table('s_competency_development_plans')->insert([
            'sub_institute_id' => self::TENANT, 'user_id' => 105, 'status' => 'active', 'approval_status' => 'pending_approval', 'approver_id' => self::MANAGER,
        ]);
    }

    private function reportsTo(int $id, ?int $role, ?int $manager, array $extra = []): void
    {
        $this->person($id, $role);
        DB::table('tbluser')->where('id', $id)->update(['reporting_manager_id' => $manager] + $extra);
    }

    // ------------------------------------------------------------------ the two ways in

    /** The REAL service, built by the container, asked the way the controller asks it. */
    private function dashboard(?int $caller, ?string $scope = null, array $filters = []): array
    {
        $none = ['department_id' => null, 'jobrole' => null, 'location' => null, 'business_unit' => null, 'job_family' => null, 'location_id' => null];

        return app(CommandCenterService::class)->dashboard(self::TENANT, $caller, $filters + $none + ['scope' => TeamScope::requested($scope)]);
    }

    /** The REAL controller behind the REAL gate (`subject:record_readers`), with a real token. */
    private function through(?int $caller, array $query = []): Response
    {
        $request = Request::create('/api/competency/command-center', 'GET', $query);
        if ($caller !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$caller]);
        }

        return (new RequireSubjectAuthority())->handle($request, fn ($r) => app(CommandCenterController::class)->index($r), 'record_readers');
    }

    private function data(Response $response): array
    {
        return json_decode((string) $response->getContent(), true)['data'];
    }

    private function same(array $expected, array $actual, string $why): void
    {
        $this->assertSame(json_encode($expected), json_encode($actual), $why);
    }

    // ------------------------------------------------------------------ without the scope: today

    public function test_without_the_scope_the_answer_is_the_organisations_exactly_as_today(): void
    {
        $answer = $this->dashboard(self::MANAGER);

        $this->same(self::ORGANISATION, $answer['capability'], 'the capability block of the whole organisation must be today\'s answer, key order included');

        // the old keys of `scope`, in order, then the two DA4 adds
        $this->assertSame(
            ['centers_ready' => false, 'location_id' => null, 'center' => null, 'people_in_scope' => 11, 'filter_applied' => false, 'view' => 'organisation', 'my_reports_count' => 4],
            $answer['scope']
        );

        // the people-owned tiles count everything in the organisation; the personal queue is the caller's
        $tiles = array_column($answer['summary'], 'value', 'key');
        $this->assertSame(['competencies' => 2, 'frameworks' => 0, 'roles_mapped' => 1, 'assessments' => 3, 'certifications' => 2, 'development_plans' => 1], $tiles);
        $queues = array_column($answer['work_queues'], 'count', 'key');
        $this->assertSame(1, $queues['my_approvals']);
        $this->assertSame(3, $queues['open_assessments']);
    }

    // ------------------------------------------------------------------ with the scope: the team

    public function test_with_the_scope_every_people_figure_is_the_engines_answer_over_the_four_direct_reports(): void
    {
        $answer = $this->dashboard(self::MANAGER, 'my_reports');

        $this->same(self::TEAM, $answer['capability'], 'the capability block must be the same engine over the four direct reports');

        // an independent count, straight from the table: the active people of this organisation whose manager is 501
        $independent = DB::table('tbluser')->where('sub_institute_id', self::TENANT)->where('reporting_manager_id', self::MANAGER)
            ->where('status', 1)->whereNull('deleted_at')->whereNull('terminated_date')->count();
        $this->assertSame(4, $independent);
        $this->assertSame($independent, $answer['capability']['people']['in_scope']);
        $this->assertSame($independent, $answer['scope']['people_in_scope']);
        $this->assertSame($independent, $answer['scope']['my_reports_count']);
        $this->assertSame('my_reports', $answer['scope']['view']);
        $this->assertFalse($answer['scope']['filter_applied'], '`filter_applied` still means "a Center is chosen"');

        // the people-owned tiles follow the team (101's open assessment and 102's certification; 105's plan is not a report's); definitions and the personal queue do not move
        $tiles = array_column($answer['summary'], 'value', 'key');
        $this->assertSame(['competencies' => 2, 'frameworks' => 0, 'roles_mapped' => 1, 'assessments' => 1, 'certifications' => 1, 'development_plans' => 0], $tiles);
        $queues = array_column($answer['work_queues'], 'count', 'key');
        $this->assertSame(1, $queues['my_approvals'], 'the approval waiting for 501 is theirs whichever view is on');
        $this->assertSame(1, $queues['open_assessments']);
    }

    public function test_top_gaps_total_is_every_gap_before_the_cut_of_five_and_the_dashboards_other_keys_are_unchanged(): void
    {
        // six more competencies the role needs at 3, and 101 (a report of 501) rated 1 on each: six more gaps, one person below on each
        foreach (range(11, 16) as $id) {
            [$item] = $this->competency($id, 'Extra competency ' . $id, [1]);
            $this->needsLevel($id, 3, false, 900);
            $this->rate(101, $item, 1, 'manual', 999, '2026-12-05 10:00:00');
        }

        // the organisation: C1 and C2 from the world plus the six = eight gaps; the block still LISTS five
        $all = $this->dashboard(self::MANAGER);
        $this->assertCount(5, $all['capability']['top_gaps']);
        $this->assertSame(8, $all['capability']['top_gaps_total']);

        // the team of 501: C1 (101) plus the six = seven (C2 is met by 102); five listed
        $team = $this->dashboard(self::MANAGER, 'my_reports');
        $this->assertCount(5, $team['capability']['top_gaps']);
        $this->assertSame(7, $team['capability']['top_gaps_total']);

        // the count sits right beside the list, and every key the block and the payload always had is still there, in order (the old screen still reads `assessment_calendar`)
        $this->assertSame(['people', 'requirements', 'roles', 'by_center', 'top_gaps', 'top_gaps_total', 'evidence', 'diagnostics'], array_keys($all['capability']));
        $this->assertSame(['scope', 'summary', 'progress', 'capability', 'work_queues', 'recent_activity', 'assessment_calendar'], array_keys($all));

        // a population with nothing below target has no gaps at all: zero, not a missing key
        $this->assertSame(0, $this->dashboard(self::HR, 'my_reports')['capability']['top_gaps_total']);
    }

    public function test_a_disabled_deleted_or_terminated_report_and_a_person_of_another_organisation_are_left_out(): void
    {
        // the data holds EIGHT rows that name 501 as manager; the answer counts the four who are active people of 501's organisation
        $named = DB::table('tbluser')->where('reporting_manager_id', self::MANAGER)->count();
        $this->assertSame(8, $named, '101-104, the disabled 107, the deleted 108, the terminated 109 and the other organisation\'s 201');

        $answer = $this->dashboard(self::MANAGER, 'my_reports');
        $this->assertSame(4, $answer['scope']['my_reports_count']);
        $this->assertSame(4, $answer['capability']['people']['in_scope']);
        // had 107-109 been counted, meeting_all would be 4 and 9 ratings would be on record; had 201 been counted there would be 5 people and a second role in use
        $this->assertSame(1, $answer['capability']['people']['meeting_all']);
        $this->assertSame(3, $answer['capability']['evidence']['ratings']);
        $this->assertSame(1, $answer['capability']['roles']['in_use']);
    }

    public function test_a_person_is_never_their_own_report_and_a_caller_nobody_can_identify_has_no_team(): void
    {
        $this->reportsTo(110, null, 0);               // "no manager" stored as 0
        $this->reportsTo(111, null, 111);             // names itself

        $this->assertSame(0, $this->dashboard(111, 'my_reports')['scope']['my_reports_count']);
        $this->assertSame(0, $this->dashboard(111, 'my_reports')['capability']['people']['in_scope']);

        foreach ([null, 0] as $nobody) {
            $answer = $this->dashboard($nobody, 'my_reports');
            $this->assertSame(0, $answer['capability']['people']['in_scope'], 'user id ' . var_export($nobody, true) . ' must not match the people whose manager is 0 or NULL');
            $this->assertSame(0, $answer['scope']['my_reports_count']);
        }
    }

    public function test_one_managers_team_is_not_anothers(): void
    {
        $answer = $this->dashboard(self::OTHER_MANAGER, 'my_reports');

        $this->assertSame(1, $answer['capability']['people']['in_scope']);
        $this->assertSame(1, $answer['scope']['my_reports_count']);
        $this->assertSame(['in_scope' => 1, 'with_role' => 1, 'assessable' => 1, 'measured' => 1, 'with_gap' => 1, 'meeting_all' => 0], $answer['capability']['people']);
        $this->assertSame(1, array_column($answer['summary'], 'value', 'key')['development_plans'], '105 is 502\'s report and has the active plan');
    }

    public function test_a_reader_with_no_reports_gets_an_empty_honest_answer_not_an_error(): void
    {
        $answer = $this->dashboard(self::HR, 'my_reports');

        $this->assertSame(['in_scope' => 0, 'with_role' => 0, 'assessable' => 0, 'measured' => 0, 'with_gap' => 0, 'meeting_all' => 0], $answer['capability']['people']);
        $this->assertSame(0, $answer['scope']['my_reports_count']);
        $this->assertSame('my_reports', $answer['scope']['view']);
        $this->assertSame(['competencies' => 2, 'frameworks' => 0, 'roles_mapped' => 0, 'assessments' => 0, 'certifications' => 0, 'development_plans' => 0], array_column($answer['summary'], 'value', 'key'));
        $this->assertSame([], $answer['capability']['top_gaps']);
    }

    public function test_the_center_filter_and_the_team_compose_and_the_by_center_table_describes_the_team(): void
    {
        $this->app->instance('org.locations.ready', true);   // OrgLocations::ready() reads this key; the test world has no movement-history table
        Schema::create('org_locations', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
            $t->dateTime('deleted_at')->nullable();
        });
        DB::table('org_locations')->insert([['id' => 1, 'sub_institute_id' => self::TENANT, 'name' => 'North'], ['id' => 2, 'sub_institute_id' => self::TENANT, 'name' => 'South']]);
        foreach ([101 => 1, 102 => 1, 105 => 1, 103 => 2] as $person => $center) {
            DB::table('tbluser')->where('id', $person)->update(['location_id' => $center]);
        }

        $teamInNorth = $this->dashboard(self::MANAGER, 'my_reports', ['location_id' => 1]);
        // 501's reports who work in North: 101 and 102 (105 works there too, but reports to 502)
        $this->assertSame(['in_scope' => 2, 'with_role' => 2, 'assessable' => 2, 'measured' => 2, 'with_gap' => 1, 'meeting_all' => 1], $teamInNorth['capability']['people']);
        $this->assertSame(['total' => 4, 'met' => 2, 'gap' => 1, 'unmeasured' => 1, 'no_target' => 0], $teamInNorth['capability']['requirements']);
        $this->assertTrue($teamInNorth['scope']['filter_applied']);
        $this->assertSame('my_reports', $teamInNorth['scope']['view']);
        $this->assertSame(4, $teamInNorth['scope']['my_reports_count'], 'the count of reports does not move with the Center');
        $this->assertSame(1, array_column($teamInNorth['summary'], 'value', 'key')['assessments'], '101 only');

        // the by-Center table describes the TEAM over every Center (North 2, South 1, nobody's Center 1), so it does not shrink when a Center is chosen
        $rows = array_column($teamInNorth['capability']['by_center'], 'people', 'center');
        $this->assertSame(['North' => 2, 'South' => 1, 'No center' => 1], $rows);

        // and the Center alone, with no team, is today's: North holds 101, 102 and 105
        $northOnly = $this->dashboard(self::MANAGER, null, ['location_id' => 1]);
        $this->assertSame(3, $northOnly['capability']['people']['in_scope']);
        $this->assertSame('organisation', $northOnly['scope']['view']);
    }

    // ------------------------------------------------------------------ the real controller behind the real gate

    public function test_the_controller_reads_the_scope_and_a_manager_gets_the_team(): void
    {
        $response = $this->through(self::MANAGER, ['scope' => 'my_reports']);
        $this->assertSame(200, $response->getStatusCode());
        $data = $this->data($response);

        $this->same(self::TEAM, $data['capability'], 'the HTTP answer for scope=my_reports is the team');
        $this->assertSame('my_reports', $data['scope']['view']);
        $this->assertSame(4, $data['scope']['my_reports_count']);

        // post it, then read it back the other way: with no scope the same manager sees the organisation, and the count that decides the toggle is still there
        $whole = $this->data($this->through(self::MANAGER));
        $this->same(self::ORGANISATION, $whole['capability'], 'with no scope the same caller sees the organisation');
        $this->assertSame('organisation', $whole['scope']['view']);
        $this->assertSame(4, $whole['scope']['my_reports_count']);

        // a word the server does not know is the whole organisation, not an error and not the team
        $odd = $this->data($this->through(self::MANAGER, ['scope' => 'everyone']));
        $this->same(self::ORGANISATION, $odd['capability'], 'an unknown scope word is ignored');
    }

    public function test_the_scope_grants_nothing_the_gate_is_unchanged(): void
    {
        foreach ([[], ['scope' => 'my_reports']] as $query) {
            $employee = $this->through(self::EMPLOYEE, $query);
            $this->assertSame(403, $employee->getStatusCode(), 'an employee is refused with or without the scope: ' . json_encode($query));
            $this->assertSame(401, $this->through(null, $query)->getStatusCode());
        }

        // readers who have no team still work, with and without it
        $this->assertSame(200, $this->through(self::HR)->getStatusCode());
        $hr = $this->through(self::HR, ['scope' => 'my_reports']);
        $this->assertSame(200, $hr->getStatusCode());
        $this->assertSame(0, $this->data($hr)['scope']['my_reports_count']);
        $this->assertSame(0, $this->data($hr)['capability']['people']['in_scope']);
        $this->same(self::ORGANISATION, $this->data($this->through(self::ADMIN))['capability'], 'an administrator without the scope sees the organisation');
        $this->assertSame(0, $this->data($this->through(self::ADMIN))['scope']['my_reports_count']);

        $doc = json_decode((string) file_get_contents(base_path('tests/Fixtures/competency-route-gates.json')), true);
        $this->assertSame('subject:record_readers', $doc['routes']['GET api/competency/command-center'], 'the frozen route gate is the one QF24 set');
    }
}
