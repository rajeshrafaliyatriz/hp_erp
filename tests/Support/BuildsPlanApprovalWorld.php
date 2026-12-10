<?php

namespace Tests\Support;

use App\Http\Controllers\Api\Competency\DevelopmentPlanController;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The smallest in-memory world the plan approval step and the "person ticks their own action" rule read (PL2a): the plans table EXACTLY as dev and live have it before the decision
 * columns, the actions and the audit log, and eight people with real role keys - because who may decide, and who may tick, is a question about roles.
 *
 * The decision columns are added by the DRAFT migration itself (`withDecisionColumns()`), so the code and the migration cannot drift apart. Sentinel tenant ids 6901 / 6902.
 *
 *   ADMIN 11     administrator of T     (also a person plans can be for)
 *   HR 12        hr_manager of T
 *   MANAGER 13   reporting_manager of T (a manager who is NOT the named approver)
 *   APPROVER 14  employee of T          (the named approver: a plain employee, not a manager)
 *   PERSON 15    employee of T          (the person plans are for)
 *   COLLEAGUE 16 employee of T          (no part in anything)
 *   OUTSIDER 21  administrator of OTHER (another organisation)
 *   OTHER_PERSON 22 employee of OTHER
 */
trait BuildsPlanApprovalWorld
{
    protected const T = 6901;

    protected const OTHER = 6902;

    protected const ADMIN = 11;

    protected const HR = 12;

    protected const MANAGER = 13;

    protected const APPROVER = 14;

    protected const PERSON = 15;

    protected const COLLEAGUE = 16;

    protected const OUTSIDER = 21;

    protected const OTHER_PERSON = 22;

    protected const MIGRATION = '2027_01_10_090900_add_decision_columns_to_development_plans.php';

    protected function buildPlanApprovalWorld(): void
    {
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
            $t->string('user_name')->nullable();
            $t->string('employee_no')->nullable();
        });
        // the plans table exactly as it is before this step (the 25 old columns dev and live both have; the PL1 columns are not needed here)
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
        Schema::create('s_competency_career_paths', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status')->nullable();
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
            [self::ADMIN, 'administrator', self::T, 'Ada'],
            [self::HR, 'hr_manager', self::T, 'Hari'],
            [self::MANAGER, 'reporting_manager', self::T, 'Mona'],
            [self::APPROVER, 'employee', self::T, 'Asha'],
            [self::PERSON, 'employee', self::T, 'Priya'],
            [self::COLLEAGUE, 'employee', self::T, 'Colin'],
            [self::OUTSIDER, 'administrator', self::OTHER, 'Olga'],
            [self::OTHER_PERSON, 'employee', self::OTHER, 'Otto'],
        ];
        foreach ($people as [$id, $role, $tenant, $first]) {
            DB::table('tbluserprofilemaster')->insert(['id' => 800 + $id, 'sub_institute_id' => $tenant, 'name' => $role, 'role_key' => $role]);
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'user_profile_id' => 800 + $id, 'first_name' => $first, 'last_name' => 'Test']);
        }
    }

    /** Adds the three decision columns with the DRAFT migration - or, once the lead has moved it, the real one. */
    protected function withDecisionColumns(): void
    {
        $real = database_path('migrations/' . self::MIGRATION);
        $path = is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/M-pl2a/migration-draft/' . self::MIGRATION);
        (require $path)->up();
    }

    /** The REAL controller, with only the login lookup replaced: it answers "this tenant, this caller". */
    protected function planController(int $caller, int $tenant = self::T): DevelopmentPlanController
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

    /** A plan row, written straight into the table (the setup of a scenario, not the thing under test). */
    protected function seedPlan(array $row = []): int
    {
        return (int) DB::table('s_competency_development_plans')->insertGetId($row + [
            'sub_institute_id' => self::T,
            'title'            => 'Grow in negotiation',
            'user_id'          => self::PERSON,
            'approver_id'      => self::APPROVER,
            'approval_status'  => 'pending_approval',
            'status'           => 'active',
            'progress'         => 0,
            'created_at'       => '2026-12-01 09:00:00',
            'updated_at'       => '2026-12-01 09:00:00',
        ]);
    }

    protected function seedAction(int $planId, array $row = []): int
    {
        return (int) DB::table('s_competency_plan_actions')->insertGetId($row + [
            'sub_institute_id' => self::T,
            'plan_id'          => $planId,
            'title'            => 'Shadow a negotiation',
            'action_type'      => 'mentoring',
            'status'           => 'pending',
            'owner_id'         => null,
            'sequence'         => 0,
            'created_at'       => '2026-12-01 09:00:00',
            'updated_at'       => '2026-12-01 09:00:00',
        ]);
    }

    protected function planRow(int $id): array
    {
        return (array) DB::table('s_competency_development_plans')->where('id', $id)->first();
    }

    protected function actionRow(int $id): array
    {
        return (array) DB::table('s_competency_plan_actions')->where('id', $id)->first();
    }

    /** Audit rows of one plan, oldest first. */
    protected function planAudit(int $planId): array
    {
        return DB::table('s_competency_activity_log')->where('subject_type', 'development_plan')->where('subject_id', $planId)->orderBy('id')->get()
            ->map(fn ($r) => (array) $r)->all();
    }
}
