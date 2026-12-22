<?php

namespace Tests\Support;

use App\Http\Controllers\Api\Competency\DevelopmentPlanController;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The smallest in-memory world the plan closing step reads (PL2b): the capability engine's tables (BuildsEngineSwitchWorld - competencies, KASBA items, ratings, the role's
 * requirements and the settings store where BOTH the engine switches and the plan switch live), the plans table WITH the PL1 columns (the plan's own target level), the plan actions,
 * the audit log, the older skills table (a plan's saved number can be a skill), the guidance arm's two tables, and people with real role keys - because who may close a plan is a
 * question about roles.
 *
 * Tenant TENANT (6101), the other organisation OTHER_TENANT (6102), the role ROLE (900) - all from the engine world. People:
 *
 *   ADMIN 11     administrator of TENANT          (also a person plans can be for)
 *   HR 12        hr_manager of TENANT
 *   MANAGER 13   reporting_manager of TENANT      (a people manager who is NOT the named approver)
 *   APPROVER 14  employee of TENANT               (the named approver: a plain employee)
 *   PERSON 15    employee of TENANT               (the person plans are for; rated through the engine's own tables)
 *   COLLEAGUE 16 employee of TENANT               (no part in anything)
 *   OUTSIDER 21  administrator of OTHER_TENANT
 *
 * Helpers are not called `put`, `call`, `run`, `delete` or `seed` - TestCase owns those names.
 */
trait BuildsPlanClosingWorld
{
    use BuildsEngineSwitchWorld;

    protected const ADMIN = 11;

    protected const HR = 12;

    protected const MANAGER = 13;

    protected const APPROVER = 14;

    protected const PERSON = 15;

    protected const COLLEAGUE = 16;

    protected const OUTSIDER = 21;

    protected function buildPlanClosingWorld(): void
    {
        RoleKey::flushCache();
        $this->buildEngineSwitchWorld();

        // CompetencyNames reads these two columns of the competency table, which the engine world does not need
        Schema::table('competency', function ($t) {
            $t->string('competency_type')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->string('competency_type')->nullable();
            $t->softDeletes();
        });
        // the guidance arm of the plan's Gaps tab
        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('skill')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_skill_matrix', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->integer('skill_level')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('department')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_competency_career_paths', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status')->nullable();
            $t->softDeletes();
        });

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
            $t->string('user_name')->nullable();
            $t->string('employee_no')->nullable();
        });

        // the plans table as dev and live have it today: the 25 old columns, the three PL1 columns and the three PL2a decision columns
        Schema::create('s_competency_development_plans', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title');
            $t->text('objective')->nullable();
            $t->text('focus_areas')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('career_path_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('status')->default('active');
            $t->unsignedTinyInteger('progress')->default(0);
            $t->date('start_date')->nullable();
            $t->date('due_date')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->string('approval_status')->nullable();
            $t->unsignedBigInteger('mentor_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->decimal('starting_level', 4, 2)->nullable();
            $t->unsignedTinyInteger('target_level')->nullable();
            $t->string('source', 30)->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->string('decision_reason', 500)->nullable();
        });
        Schema::create('s_competency_plan_actions', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('plan_id');
            $t->string('title')->nullable();
            $t->text('description')->nullable();
            $t->string('action_type')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->date('due_date')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->integer('sequence')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('action');
            $t->text('description')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name')->nullable();
            $t->text('changes')->nullable();
            $t->timestamps();
        });

        $people = [
            [self::ADMIN, 'administrator', self::TENANT, 'Ada'],
            [self::HR, 'hr_manager', self::TENANT, 'Hari'],
            [self::MANAGER, 'reporting_manager', self::TENANT, 'Mona'],
            [self::APPROVER, 'employee', self::TENANT, 'Asha'],
            [self::PERSON, 'employee', self::TENANT, 'Priya'],
            [self::COLLEAGUE, 'employee', self::TENANT, 'Colin'],
            [self::OUTSIDER, 'administrator', self::OTHER_TENANT, 'Olga'],
        ];
        foreach ($people as [$id, $role, $tenant, $first]) {
            DB::table('tbluserprofilemaster')->insert(['id' => 800 + $id, 'sub_institute_id' => $tenant, 'name' => $role, 'role_key' => $role]);
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'user_profile_id' => 800 + $id, 'first_name' => $first, 'last_name' => 'Test']);
        }
    }

    /** Turn the plan switch on for one organisation, in the real store (the row `PlanClosingSettings::save` writes). */
    protected function closeOnlyWhenGapMet(bool $on = true, int $tenant = self::TENANT): void
    {
        DB::table('s_competency_settings')->insert([
            'sub_institute_id' => $tenant, 'scope' => 'plans', 'scope_id' => null, 'key' => 'close_needs_gap_met',
            'value' => $on ? '1' : '0', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The REAL controller, with only the login lookup replaced: it answers "this tenant, this caller". */
    protected function planController(int $caller, int $tenant = self::TENANT): DevelopmentPlanController
    {
        $controller = new class extends DevelopmentPlanController {
            public int $tenant = 0;

            public int $caller = 0;

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => $this->caller];
            }
        };
        $controller->tenant = $tenant;
        $controller->caller = $caller;

        return $controller;
    }

    protected function reply($response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    /** A plan row for the person, written straight into the table (the setup of a scenario, not the thing under test). The role's competency 1 is what it is about unless said otherwise. */
    protected function planFor(array $row = []): int
    {
        return (int) DB::table('s_competency_development_plans')->insertGetId($row + [
            'sub_institute_id' => self::TENANT,
            'title'            => 'Grow in negotiation',
            'user_id'          => self::PERSON,
            'competency_id'    => 1,
            'jobrole_id'       => self::ROLE,
            'approver_id'      => self::APPROVER,
            'approval_status'  => 'approved',
            'status'           => 'active',
            'progress'         => 0,
            'created_at'       => '2026-12-01 09:00:00',
            'updated_at'       => '2026-12-01 09:00:00',
        ]);
    }

    protected function actionOn(int $planId, string $status = 'pending'): int
    {
        return (int) DB::table('s_competency_plan_actions')->insertGetId([
            'sub_institute_id' => self::TENANT, 'plan_id' => $planId, 'title' => 'Shadow a negotiation', 'action_type' => 'mentoring', 'status' => $status,
            'sequence' => 0, 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
        ]);
    }

    protected function planRow(int $id): array
    {
        return (array) DB::table('s_competency_development_plans')->where('id', $id)->first();
    }

    /** Audit rows of one plan, oldest first. */
    protected function planAudit(int $planId): array
    {
        return DB::table('s_competency_activity_log')->where('subject_type', 'development_plan')->where('subject_id', $planId)->orderBy('id')->get()
            ->map(fn ($r) => (array) $r)->all();
    }
}
