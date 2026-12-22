<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\DevelopmentPlanController;
use App\Support\RoleKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Who may READ a development plan (QF22, 5 Dec 2026; gap GAP9; decision DEC22 spirit: the person, or the roles that read or maintain people records).
 *
 * Measured on the real backend before this was written (dev, tenant 6): employee 42, who has nothing to do with it, read employee 63's whole plan - the plan, its gaps, history, actions and narrative
 * all answered 200 - and the plans list and its KPI cards showed every plan of the organisation to every signed-in person. Now a plan can be read by: the person it is for, the person who approves
 * it, and the roles of SubjectAuthority::RECORD_READERS (administrator, HR, executive, auditor, reporting manager, department head - the tier the writes already use, plus the two roles that exist to read).
 * Everybody else gets a 403 that says so, and the list / KPI cards / owners filter show a person only their own plans.
 *
 * Runs the real controller on in-memory tables, calling the methods directly with the caller chosen by the test.
 */
class DevelopmentPlanReadGuardTest extends TestCase
{
    public const T = 6701;

    private const OTHER_T = 6702;

    // people
    private const OWNER = 11;        // employee, the plan is for them
    private const APPROVER = 12;     // employee who approves the plan
    private const STRANGER = 13;     // employee with no part in it
    private const HR = 14;
    private const ADMIN = 15;
    private const MANAGER = 16;      // reporting_manager
    private const HEAD = 17;         // department_head
    private const EXEC = 18;         // executive
    private const AUDITOR = 19;
    private const RECRUITER = 20;
    private const OUTSIDER = 21;     // admin of ANOTHER organisation

    private const PLAN = 501;
    private const PLAN_2 = 502;          // somebody else's plan, to prove the list and the KPIs are per person
    private const OTHER_ORG_PLAN = 503;

    private int $caller = self::OWNER;

    private DevelopmentPlanController $controller;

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
            $t->string('employee_no')->nullable();
        });
        Schema::create('s_competency_development_plans', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('status')->nullable();
            $t->integer('progress')->default(0);
            $t->date('start_date')->nullable();
            $t->date('due_date')->nullable();
            $t->string('approval_status')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('career_path_id')->nullable();
            $t->string('completed_at')->nullable();
            $t->text('objective')->nullable();
            $t->text('focus_areas')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('s_competency_plan_actions', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('plan_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->nullable();
            $t->date('due_date')->nullable();
            $t->integer('sequence')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('s_competency_career_paths', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_assignments', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('source')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('department')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_competency_activity_log', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('action')->nullable();
            $t->string('description')->nullable();
            $t->string('actor_name')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        $profiles = [
            [self::OWNER, 'employee'], [self::APPROVER, 'employee'], [self::STRANGER, 'employee'], [self::HR, 'hr_manager'], [self::ADMIN, 'administrator'],
            [self::MANAGER, 'reporting_manager'], [self::HEAD, 'department_head'], [self::EXEC, 'executive'], [self::AUDITOR, 'auditor'], [self::RECRUITER, 'recruiter'],
        ];
        foreach ($profiles as [$id, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => 800 + $id, 'sub_institute_id' => self::T, 'name' => $role, 'role_key' => $role]);
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::T, 'user_profile_id' => 800 + $id, 'first_name' => 'P' . $id, 'last_name' => 'X']);
        }
        DB::table('tbluserprofilemaster')->insert(['id' => 899, 'sub_institute_id' => self::OTHER_T, 'name' => 'administrator', 'role_key' => 'administrator']);
        DB::table('tbluser')->insert(['id' => self::OUTSIDER, 'sub_institute_id' => self::OTHER_T, 'user_profile_id' => 899, 'first_name' => 'Out', 'last_name' => 'Sider']);

        $this->plan(self::PLAN, self::T, self::OWNER, self::APPROVER, 'active');
        $this->plan(self::PLAN_2, self::T, self::STRANGER, null, 'completed');
        $this->plan(self::OTHER_ORG_PLAN, self::OTHER_T, self::OUTSIDER, null, 'active');
        DB::table('s_competency_plan_actions')->insert(['id' => 1, 'plan_id' => self::PLAN, 'sub_institute_id' => self::T, 'title' => 'Read a book', 'status' => 'pending']);
        DB::table('s_competency_activity_log')->insert(['id' => 1, 'sub_institute_id' => self::T, 'subject_type' => 'development_plan', 'subject_id' => self::PLAN, 'action' => 'created', 'description' => 'Plan created', 'actor_name' => 'P12']);
        DB::table('lms_assignments')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'source' => 'competency', 'user_id' => self::OWNER],
            ['id' => 2, 'sub_institute_id' => self::T, 'source' => 'competency', 'user_id' => self::STRANGER],
        ]);

        $test = $this;
        $this->controller = new class($test) extends DevelopmentPlanController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $request->attributes->get('tenant', DevelopmentPlanReadGuardTest::T), 'user_id' => $this->test->callerId()];
            }
        };
    }

    public function callerId(): int
    {
        return $this->caller;
    }

    private function plan(int $id, int $tenant, int $user, ?int $approver, string $status): void
    {
        DB::table('s_competency_development_plans')->insert([
            'id' => $id, 'sub_institute_id' => $tenant, 'title' => "Plan {$id}", 'user_id' => $user, 'approver_id' => $approver, 'jobrole' => 'Developer', 'status' => $status,
            'progress' => 10, 'approval_status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function asUser(int $user): self
    {
        $this->caller = $user;

        return $this;
    }

    private function body($response): array
    {
        return json_decode((string) $response->getContent(), true) ?? [];
    }

    /** @return list<int> the plan ids a list answer carries */
    private function ids($response): array
    {
        return array_map(fn ($r) => (int) $r['id'], $this->body($response)['data'] ?? []);
    }

    // ---- who may open one plan ----

    public function test_the_person_the_plan_is_for_can_open_it(): void
    {
        $this->assertSame(200, $this->asUser(self::OWNER)->controller->show(new Request(), self::PLAN)->getStatusCode());
    }

    public function test_the_person_who_approves_it_can_open_it(): void
    {
        $this->assertSame(200, $this->asUser(self::APPROVER)->controller->show(new Request(), self::PLAN)->getStatusCode());
    }

    public function test_every_role_that_reads_or_maintains_people_records_can_open_it(): void
    {
        foreach ([self::HR, self::ADMIN, self::MANAGER, self::HEAD, self::EXEC, self::AUDITOR] as $reader) {
            $this->assertSame(200, $this->asUser($reader)->controller->show(new Request(), self::PLAN)->getStatusCode(), "user {$reader}");
        }
    }

    public function test_a_colleague_with_no_part_in_it_cannot_open_it_in_any_of_its_five_views(): void
    {
        $request = new Request();

        foreach (['show', 'actions', 'history'] as $view) {
            $r = $this->asUser(self::STRANGER)->controller->{$view}($request, self::PLAN);
            $this->assertSame(403, $r->getStatusCode(), $view);
            $this->assertSame('You can only open your own development plans.', $this->body($r)['message'], $view);
        }
        $this->assertSame(403, $this->asUser(self::STRANGER)->controller->gaps($request, self::PLAN)->getStatusCode(), 'gaps');
        $this->assertSame(403, $this->asUser(self::STRANGER)->controller->narrative($request, self::PLAN, $this->createMock(\App\Services\DeepSeekService::class))->getStatusCode(), 'narrative');
    }

    public function test_a_recruiter_is_not_a_reader(): void
    {
        $this->assertSame(403, $this->asUser(self::RECRUITER)->controller->show(new Request(), self::PLAN)->getStatusCode());
    }

    public function test_another_organisations_plan_does_not_exist_for_anybody_even_its_admin_neighbour(): void
    {
        foreach ([self::ADMIN, self::HR, self::OWNER] as $caller) {
            $this->assertSame(404, $this->asUser($caller)->controller->show(new Request(), self::OTHER_ORG_PLAN)->getStatusCode(), "user {$caller}");
        }
    }

    // ---- the list, the KPI cards, the owners filter ----

    public function test_a_person_sees_only_their_own_plans_in_the_list(): void
    {
        $this->assertSame([self::PLAN], $this->ids($this->asUser(self::OWNER)->controller->index(new Request())));
        $this->assertSame([self::PLAN], $this->ids($this->asUser(self::APPROVER)->controller->index(new Request())), 'a plan they approve');
        $this->assertSame([self::PLAN_2], $this->ids($this->asUser(self::STRANGER)->controller->index(new Request())));
    }

    public function test_a_filter_cannot_widen_what_a_person_sees(): void
    {
        $r = $this->asUser(self::STRANGER)->controller->index(new Request(['user_id_filter' => self::OWNER, 'status' => 'active', 'approver_id' => self::APPROVER]));

        $this->assertSame([], $this->ids($r), 'asking for somebody else\'s plans through a filter returns nothing');
    }

    public function test_the_readers_see_every_plan_of_the_organisation_and_nothing_of_another(): void
    {
        foreach ([self::HR, self::ADMIN, self::MANAGER, self::AUDITOR] as $reader) {
            $ids = $this->ids($this->asUser($reader)->controller->index(new Request()));
            sort($ids);
            $this->assertSame([self::PLAN, self::PLAN_2], $ids, "user {$reader}");
        }
    }

    public function test_the_kpi_cards_count_a_persons_own_plans_and_own_learning_only(): void
    {
        $mine = $this->body($this->asUser(self::OWNER)->controller->metrics(new Request()))['data'];
        $this->assertSame(1, $mine['total_plans']);
        $this->assertSame(1, $mine['active_plans']);
        $this->assertSame(0, $mine['completed'], 'the stranger\'s completed plan is not counted for the owner');
        $this->assertSame(1, $mine['learning_assigned']);

        $all = $this->body($this->asUser(self::HR)->controller->metrics(new Request()))['data'];
        $this->assertSame(2, $all['total_plans']);
        $this->assertSame(1, $all['completed']);
        $this->assertSame(2, $all['learning_assigned']);
    }

    public function test_the_owners_filter_is_for_readers_and_is_empty_for_everybody_else(): void
    {
        $this->assertSame([], $this->body($this->asUser(self::OWNER)->controller->owners(new Request()))['data']);
        $this->assertNotSame([], $this->body($this->asUser(self::HR)->controller->owners(new Request()))['data'], 'the approver 12 owns a plan');
    }

    // ---- wiring ----

    public function test_every_per_plan_read_goes_through_the_one_guard(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Controllers/Api/Competency/DevelopmentPlanController.php'));

        foreach (['show', 'gaps', 'actions', 'history'] as $method) {
            $body = $this->methodBody($source, $method);
            $this->assertStringContainsString('$this->readablePlan(', $body, "{$method} must open the plan through readablePlan()");
            $this->assertStringNotContainsString('$this->findPlan(', $body, "{$method} must not look a plan up around the guard");
        }
        $this->assertStringContainsString('$this->show(', $this->methodBody($source, 'narrative'), 'narrative reads the plan through show(), which is guarded');
    }

    private function methodBody(string $source, string $method): string
    {
        $start = strpos($source, "public function {$method}(");
        $this->assertNotFalse($start, "no {$method}()");
        $next = strpos($source, "\n    public function ", $start + 10);
        $next2 = strpos($source, "\n    private function ", $start + 10);
        $end = min(array_filter([$next === false ? null : $next, $next2 === false ? null : $next2]) ?: [strlen($source)]);

        return substr($source, $start, $end - $start);
    }
}
