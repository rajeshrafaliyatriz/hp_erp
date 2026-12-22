<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\MyCapabilityController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCompetencyEngineWorld;
use Tests\TestCase;

/**
 * The one extra key on the employee's own capability read (DA3, 5 Dec 2026): `GET /competency/my-capability?include=next_step` adds `data.next_step`, the ONE requirement to work on,
 * for the "Your next step" card of the My capability page.
 *
 * Runs the REAL MyCapabilityController (the caller chosen by the test, the way the module's other controller tests do) on in-memory tables, with the REAL gap comparison
 * (ResolvesCompetencyGap) behind it. Person 101 is built to employee 63's real shape on dev tenant 6 (SELECT on 5 Dec): role "Full Stack Developer" with three requirements of level 3 -
 * Back-End Design and Development at 3.6, Secure Software Engineering at 2.27 (weights 3, 3, 3, 2 rated 2, 2, 3, 2: three items at 2 of 3) and Software Configuration Management at 3 - all rated
 * by himself, no course mapped to any of them.
 *
 * What it pins: without the flag nothing changes; the choice (largest gap, then mandatory, then A-Z; an unrated requirement only when nothing is below a level); the readiness gate; and the
 * only three facts that may put a course on the page.
 */
class MyCapabilityNextStepTest extends TestCase
{
    use BuildsCompetencyEngineWorld;

    private const ME = 101;       // employee 63's shape
    private const NO_ROLE = 104;  // an employee with no job role
    private const BARE = 105;     // user 42's shape: a role with no requirements
    private const OTHER = 102;    // a colleague: nothing of theirs may reach ME

    private const BED = 1;
    private const SEC = 2;
    private const SCM = 3;

    private int $caller = self::ME;

    private MyCapabilityController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCompetencyEngineWorld();
        // the engine world's `competency` has no description column; this endpoint selects it
        Schema::table('competency', function ($t) {
            $t->text('description')->nullable();
        });

        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->string('allocated_standards')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('department')->nullable();
            $t->softDeletes();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('display_name')->nullable();
            $t->softDeletes();
        });
        Schema::create('course_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('competency_id');
            $t->boolean('is_primary')->default(false);
        });
        Schema::create('lms_assignments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->date('due_date')->nullable();
            $t->integer('progress')->default(0);
            $t->softDeletes();
        });
        Schema::create('tenant_readiness_gate', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('gate_key');
            $t->string('state')->nullable();
            $t->decimal('value', 8, 2)->nullable();
            $t->decimal('enable_threshold', 8, 2)->nullable();
            $t->string('unit')->nullable();
            $t->integer('sustained_periods')->default(0);
            $t->integer('consecutive_passes')->default(0);
            $t->text('remedy')->nullable();
        });

        foreach ([[self::ME, 900], [self::OTHER, 900], [self::BARE, 901]] as [$id, $role]) {
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::TENANT, 'jobtitle_id' => $role, 'allocated_standards' => (string) $role]);
        }
        DB::table('tbluser')->insert(['id' => self::NO_ROLE, 'sub_institute_id' => self::TENANT, 'jobtitle_id' => 0, 'allocated_standards' => '']);
        DB::table('s_user_jobrole')->insert([
            ['id' => 900, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Full Stack Developer', 'department' => 'Development'],
            ['id' => 901, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Project Manager / Scrum Master', 'department' => 'Development'],
        ]);

        // the three requirements, rated by the person themselves
        $bed = $this->competency(self::BED, 'Back-End Design and Development', [1, 1, 1, 1, 1]);
        $sec = $this->competency(self::SEC, 'Secure Software Engineering', [3, 3, 3, 2]);
        $scm = $this->competency(self::SCM, 'Software Configuration Management', [1, 1, 1, 1]);
        foreach ([[$bed, [4, 4, 3, 3, 4]], [$sec, [2, 2, 3, 2]], [$scm, [3, 3, 3, 3]]] as [$items, $ratings]) {
            foreach ($items as $i => $itemId) {
                $this->rate(self::ME, $itemId, $ratings[$i], 'self', self::ME);
            }
        }
        foreach ([self::BED, self::SEC, self::SCM] as $competency) {
            $this->needsLevel($competency, 3);
        }

        $test = $this;
        $this->controller = new class($test) extends MyCapabilityController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };
    }

    public function callerId(): int
    {
        return $this->caller;
    }

    public function tenantId(): int
    {
        return self::TENANT;
    }

    private function read(int $caller, array $query = ['include' => 'next_step']): array
    {
        $this->caller = $caller;
        $response = $this->controller->index(Request::create('/competency/my-capability', 'GET', $query));
        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true);
    }

    private function step(int $caller = self::ME): ?array
    {
        $body = $this->read($caller);
        $this->assertArrayHasKey('next_step', $body['data'], 'asked for, so the key is always there (null when there is nothing to point at)');

        return $body['data']['next_step'];
    }

    private function course(int $id, ?string $name, int $tenant = self::TENANT, bool $deleted = false): void
    {
        DB::table('sub_std_map')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'display_name' => $name, 'deleted_at' => $deleted ? '2026-12-01 10:00:00' : null]);
    }

    public function test_without_the_flag_the_response_is_exactly_what_it_always_was(): void
    {
        $data = $this->read(self::ME, [])['data'];

        $this->assertSame(
            ['user_id', 'jobrole_id', 'jobrole', 'department', 'competencies', 'items_total', 'items_rated', 'items_unrated'],
            array_keys($data),
            'the self-rating panel reads this endpoint without the flag and must get no new key and run no new code'
        );
        $this->assertSame('Full Stack Developer', $data['jobrole']);
    }

    public function test_employee_63s_next_step_is_secure_software_engineering_0_73_short_with_three_items_and_no_course(): void
    {
        $step = $this->step();

        $this->assertSame('gap', $step['kind']);
        $this->assertSame(self::SEC, $step['competency_id']);
        $this->assertSame('Secure Software Engineering', $step['competency_name']);
        $this->assertSame(3, $step['required_proficiency']);
        $this->assertTrue($step['is_mandatory']);
        $this->assertEqualsWithDelta(2.27, $step['measured_level'], 0.0001);
        $this->assertEqualsWithDelta(0.73, $step['gap'], 0.0001);
        $this->assertSame(3, $step['items_below'], 'three items inside it sit at 2 of 3');
        $this->assertNull($step['course'], 'no course is mapped to it, so the card must say there is none');
    }

    public function test_the_largest_gap_is_chosen_then_a_mandatory_requirement_then_a_to_z(): void
    {
        // a second requirement with a larger gap beats the 0.73 one
        $items = $this->competency(4, 'Cloud Operations', [1, 1]);
        $this->rate(self::ME, $items[0], 1, 'self', self::ME);
        $this->rate(self::ME, $items[1], 2, 'self', self::ME);   // 1.5 -> 1.5 short
        $this->needsLevel(4, 3, false);

        $this->assertSame(4, $this->step()['competency_id'], 'the largest gap wins even when it is not mandatory');

        // a tie: the mandatory one first, and between two mandatory ones the earlier name
        $tieA = $this->competency(5, 'Zeta Practice', [1]);
        $tieB = $this->competency(6, 'Alpha Practice', [1]);
        $this->rate(self::ME, $tieA[0], 1, 'self', self::ME);       // 1.0 -> 2 short, mandatory
        $this->rate(self::ME, $tieB[0], 1, 'self', self::ME);       // 1.0 -> 2 short, mandatory
        $this->needsLevel(5, 3, true);
        $this->needsLevel(6, 3, true);

        $this->assertSame(6, $this->step()['competency_id'], 'two equal gaps, both mandatory: Alpha before Zeta');
    }

    public function test_with_nothing_below_a_level_an_unrated_requirement_is_offered_as_something_to_rate_never_as_a_gap(): void
    {
        $this->competency(7, 'Release Engineering', [1, 1]);
        $this->needsLevel(7, 3);
        DB::table('competency_kasba_rating')->where('user_id', self::ME)->whereIn('kasba_item_id', function ($q) {
            $q->select('id')->from('competency_kasba_item')->where('competency_id', self::SEC);
        })->update(['rating' => 3]);   // Secure Software Engineering is now met

        $step = $this->step();

        $this->assertSame('rate', $step['kind']);
        $this->assertSame(7, $step['competency_id']);
        $this->assertNull($step['measured_level'], 'not rated is not zero');
        $this->assertNull($step['gap']);
        $this->assertSame(0, $step['items_below']);
        $this->assertNull($step['course']);
    }

    public function test_when_every_requirement_is_rated_and_met_there_is_no_next_step(): void
    {
        DB::table('competency_kasba_rating')->where('user_id', self::ME)->update(['rating' => 4]);

        $this->assertNull($this->step());
    }

    public function test_a_role_with_no_requirements_and_a_person_with_no_role_have_no_next_step(): void
    {
        $this->assertNull($this->step(self::BARE), 'user 42: his role has no requirement rows');
        $this->assertNull($this->step(self::NO_ROLE));
    }

    public function test_a_closed_readiness_gate_closes_the_card_the_gap_endpoint_refuses_too(): void
    {
        DB::table('tenant_readiness_gate')->insert(['sub_institute_id' => self::TENANT, 'gate_key' => 'capability_coverage', 'state' => 'blocked', 'value' => 10, 'enable_threshold' => 50, 'unit' => 'percent']);
        $this->assertNull($this->step());

        // a gate that passes does not close it (dev tenant 6: 76.19 against 50)
        DB::table('tenant_readiness_gate')->update(['state' => 'ready', 'value' => 76.19]);
        $this->assertSame(self::SEC, $this->step()['competency_id']);
    }

    public function test_a_course_is_assigned_linked_or_absent_and_only_a_course_that_really_exists_counts(): void
    {
        // nothing mapped
        $this->assertNull($this->step()['course']);

        // dev tenant 6 today: map rows that name courses which do not exist -> not a link
        DB::table('course_competency_map')->insert(['sub_institute_id' => self::TENANT, 'course_id' => 45, 'competency_id' => self::SEC, 'is_primary' => true]);
        $this->assertNull($this->step()['course'], 'a map row whose course does not resolve is not a link');

        // a deleted course, and another organisation's course with the same id, are not links either
        $this->course(46, 'Deleted course', self::TENANT, true);
        DB::table('course_competency_map')->insert(['sub_institute_id' => self::TENANT, 'course_id' => 46, 'competency_id' => self::SEC, 'is_primary' => false]);
        $this->course(47, 'Another organisation', self::OTHER_TENANT);
        DB::table('course_competency_map')->insert(['sub_institute_id' => self::TENANT, 'course_id' => 47, 'competency_id' => self::SEC, 'is_primary' => false]);
        $this->assertNull($this->step()['course']);

        // a live course linked, primary first
        $this->course(48, 'Secure Coding Basics');
        $this->course(49, 'Secure Coding Advanced');
        DB::table('course_competency_map')->insert(['sub_institute_id' => self::TENANT, 'course_id' => 49, 'competency_id' => self::SEC, 'is_primary' => false]);
        DB::table('course_competency_map')->insert(['sub_institute_id' => self::TENANT, 'course_id' => 48, 'competency_id' => self::SEC, 'is_primary' => true]);
        $linked = $this->step()['course'];
        $this->assertSame(['state' => 'linked', 'course_id' => 48, 'course_name' => 'Secure Coding Basics', 'due_date' => null, 'progress' => null], $linked);

        // a colleague's assignment is not mine; mine is
        DB::table('lms_assignments')->insert(['sub_institute_id' => self::TENANT, 'user_id' => self::OTHER, 'course_id' => 49, 'competency_id' => self::SEC, 'due_date' => '2027-01-01', 'progress' => 90]);
        $this->assertSame('linked', $this->step()['course']['state']);
        DB::table('lms_assignments')->insert(['sub_institute_id' => self::TENANT, 'user_id' => self::ME, 'course_id' => 49, 'competency_id' => self::SEC, 'due_date' => '2027-01-15', 'progress' => 40]);
        $this->assertSame(
            ['state' => 'assigned', 'course_id' => 49, 'course_name' => 'Secure Coding Advanced', 'due_date' => '2027-01-15', 'progress' => 40],
            $this->step()['course']
        );
    }

    public function test_a_user_id_in_the_request_cannot_point_the_card_at_somebody_else(): void
    {
        // a colleague with no ratings at all: for them the same requirements are unrated
        $other = $this->read(self::OTHER, ['include' => 'next_step', 'user_id' => self::ME]);
        $this->assertSame('rate', $other['data']['next_step']['kind'], 'their own rows, whatever user_id says');
        $this->assertSame(self::OTHER, $other['data']['user_id']);

        // and the other way round: asking as ME for the colleague changes nothing
        $mine = $this->read(self::ME, ['include' => 'next_step', 'user_id' => self::OTHER]);
        $this->assertSame(self::SEC, $mine['data']['next_step']['competency_id']);
        $this->assertSame(self::ME, $mine['data']['user_id']);
    }
}
