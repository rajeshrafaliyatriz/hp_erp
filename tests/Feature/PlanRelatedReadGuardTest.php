<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CareerPathController;
use App\Http\Controllers\Api\Competency\DevelopmentPlanReportController;
use App\Http\Controllers\Api\Competency\LearningAssignmentController;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The rest of QF22 (5 Dec 2026; gap GAP9): the learning-assignment list, the career explorer and the development-plan report follow the same rule as the plans themselves
 * (DevelopmentPlanReadGuardTest): a person reads their own (and, for a plan, the one they approve), the roles of SubjectAuthority::RECORD_READERS read everybody's.
 *
 * Measured before, on the real dev backend (tenant 6): employee 63 opened the career explorer of employee 42 and of the admin through `employee_id`, and employee 42 opened the explorer of
 * 63's plan through `plan_id`; every employee saw the whole organisation's learning assignments.
 */
class PlanRelatedReadGuardTest extends TestCase
{
    public const T = 6801;

    private const OWNER = 31;
    private const APPROVER = 32;
    private const STRANGER = 33;
    private const HR = 34;

    private int $caller = self::OWNER;

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });
        foreach ([[self::OWNER, 'employee'], [self::APPROVER, 'employee'], [self::STRANGER, 'employee'], [self::HR, 'hr_manager']] as [$id, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => 900 + $id, 'sub_institute_id' => self::T, 'name' => $role, 'role_key' => $role]);
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::T, 'user_profile_id' => 900 + $id, 'first_name' => 'P' . $id, 'last_name' => 'X']);
        }

        Schema::create('lms_assignments', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('source')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('assigned_by_id')->nullable();
            $t->unsignedBigInteger('course_id')->nullable();
            $t->string('assignment_type')->nullable();
            $t->string('status')->nullable();
            $t->integer('progress')->default(0);
            $t->string('approval_status')->nullable();
            $t->date('due_date')->nullable();
            $t->string('assigned_by')->nullable();
            $t->date('assigned_on')->nullable();
            $t->unsignedBigInteger('development_plan_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('display_name')->nullable();
            $t->string('subject_type')->nullable();
            $t->string('subject_category')->nullable();
        });
        Schema::create('s_competency_development_plans', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->softDeletes();
        });
        DB::table('lms_assignments')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'source' => 'competency', 'user_id' => self::OWNER, 'course_id' => 1, 'status' => 'assigned'],
            ['id' => 2, 'sub_institute_id' => self::T, 'source' => 'competency', 'user_id' => self::STRANGER, 'course_id' => 1, 'status' => 'assigned'],
            ['id' => 3, 'sub_institute_id' => self::T, 'source' => 'lms', 'user_id' => self::OWNER, 'course_id' => 1, 'status' => 'assigned'],   // not a competency assignment
        ]);
        DB::table('sub_std_map')->insert(['id' => 1, 'display_name' => 'Course', 'subject_type' => 't', 'subject_category' => 'c']);
    }

    public function callerId(): int
    {
        return $this->caller;
    }

    private function asUser(int $user): self
    {
        $this->caller = $user;

        return $this;
    }

    private function learning(): LearningAssignmentController
    {
        $test = $this;

        return new class($test) extends LearningAssignmentController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => PlanRelatedReadGuardTest::T, 'user_id' => $this->test->callerId()];
            }
        };
    }

    private function career(): CareerPathController
    {
        $test = $this;

        return new class($test) extends CareerPathController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => PlanRelatedReadGuardTest::T, 'user_id' => $this->test->callerId()];
            }
        };
    }

    private function report(): DevelopmentPlanReportController
    {
        $test = $this;

        return new class($test) extends DevelopmentPlanReportController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => PlanRelatedReadGuardTest::T, 'user_id' => $this->test->callerId()];
            }
        };
    }

    // ---- learning assignments ----

    /** @return list<int> */
    private function learningIds(Request $request): array
    {
        return array_map(fn ($r) => (int) $r['id'], json_decode((string) $this->learning()->index($request)->getContent(), true)['data'] ?? []);
    }

    public function test_a_person_sees_only_the_learning_assigned_to_them(): void
    {
        $this->assertSame([1], $this->asUser(self::OWNER)->learningIds(new Request()));
        $this->assertSame([2], $this->asUser(self::STRANGER)->learningIds(new Request()));
        $this->assertSame([], $this->asUser(self::APPROVER)->learningIds(new Request()));
    }

    public function test_the_employee_id_filter_cannot_widen_it(): void
    {
        $this->assertSame([], $this->asUser(self::STRANGER)->learningIds(new Request(['employee_id' => self::OWNER])));
        $this->assertSame([2], $this->asUser(self::STRANGER)->learningIds(new Request(['employee_id' => self::STRANGER])), 'asking for themselves still works');
    }

    public function test_the_readers_see_every_competency_assignment_of_the_organisation(): void
    {
        $ids = $this->asUser(self::HR)->learningIds(new Request());
        sort($ids);
        $this->assertSame([1, 2], $ids);
    }

    // ---- the career explorer's guard ----

    private function refusal($employeeId, $viaPlan = null): ?int
    {
        $career = $this->career();
        $method = new \ReflectionMethod($career, 'explorerRefusal');
        $r = $method->invoke($career, ['sub_institute_id' => self::T, 'user_id' => $this->caller], $employeeId, $viaPlan);

        return $r === null ? null : $r->getStatusCode();
    }

    public function test_the_generic_explorer_and_the_persons_own_are_open(): void
    {
        $this->assertNull($this->asUser(self::STRANGER)->refusal(null), 'no particular person');
        $this->assertNull($this->asUser(self::OWNER)->refusal(self::OWNER), 'their own');
        $this->assertNull($this->asUser(self::OWNER)->refusal((string) self::OWNER), 'an id arriving as text');
    }

    public function test_another_persons_explorer_is_refused_to_a_colleague(): void
    {
        $this->assertSame(403, $this->asUser(self::STRANGER)->refusal(self::OWNER));
        $this->assertSame(403, $this->asUser(self::OWNER)->refusal(self::HR));
    }

    public function test_it_is_open_to_the_readers(): void
    {
        $this->assertNull($this->asUser(self::HR)->refusal(self::OWNER));
    }

    public function test_the_approver_of_a_plan_may_open_the_explorer_of_that_plans_person_only(): void
    {
        $plan = (object) ['user_id' => self::OWNER, 'approver_id' => self::APPROVER];

        $this->assertNull($this->asUser(self::APPROVER)->refusal(self::OWNER, $plan), 'through the plan');
        $this->assertSame(403, $this->asUser(self::APPROVER)->refusal(self::STRANGER, $plan), 'employee_id may override the plan\'s person, and then the approval does not apply');
        $this->assertSame(403, $this->asUser(self::STRANGER)->refusal(self::OWNER, $plan), 'a stranger to the plan');
    }

    public function test_the_explorer_asks_the_guard_before_it_reads_anything(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Controllers/Api/Competency/CareerPathController.php'));
        $start = strpos($source, 'public function explorer(');
        $this->assertNotFalse($start);
        $body = substr($source, $start, 6000);

        $this->assertStringContainsString('$this->explorerRefusal($context, $employeeId, $viaPlan)', $body);
        $this->assertLessThan(strpos($body, 'roleForUser'), strpos($body, 'explorerRefusal'), 'the guard comes before the person\'s role is looked up');
    }

    // ---- the plan report ----

    public function test_the_plan_report_is_for_the_readers(): void
    {
        $r = $this->asUser(self::OWNER)->report()->index(new Request());

        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('The development-plan report is for HR and managers.', json_decode((string) $r->getContent(), true)['message']);
    }

    public function test_the_guard_comes_before_the_report_runs_any_query(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Controllers/Api/Competency/DevelopmentPlanReportController.php'));
        $this->assertLessThan(strpos($source, "DB::table('s_competency_development_plans')"), strpos($source, 'competencyReadsEveryone'));
    }
}
