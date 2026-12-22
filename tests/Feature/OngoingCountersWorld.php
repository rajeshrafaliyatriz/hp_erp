<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Services\Competency\TaskEvidenceRecorder;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskExecutionApprovalWorkflow;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory world the COUNTING readers share (Docs/task-integration, Track B2B): dashboards, reports, capacity, projects, dependencies and the AI sources, all asked about an ongoing
 * responsibility and an ordinary task of the same organisation. Not a test itself.
 *
 * Tenant 1 is under test and tenant 2 must never show through. Today is 8 Dec 2026 and the school year is "2025" (the way tenant 6 really runs). Linked tasks are ON and the organisation owner
 * is `ongoing`; the registry itself belongs to another track, so the kind is set in config here and a reader is tested against the kind, not against a file.
 *
 * People: admin (TASK_PRIVILEGED), ann (assignee, Employee), bob (a colleague), dan (the person who gave the work). Profile ids 9661 and 9662 are used by no other test: RoleKey caches
 * a profile's role for the life of the process.
 */
trait OngoingCountersWorld
{
    protected int $T = 1;

    protected int $OTHER_T = 2;

    protected int $admin;

    protected int $ann;

    protected int $bob;

    protected int $dan;

    private int $nextSource = 500;

    private const COUNTER_TABLES = [
        'personal_access_tokens', 'tbluserprofilemaster', 'tbluser', 'hrms_departments', 'task', 'task_links', 'g2g_event', 'tenant_setting', 'user_preferences',
        'task_management_projects', 'task_management_project_departments', 'task_management_project_members', 'task_management_project_tasks', 'task_management_workstreams', 'task_management_workstream_deliverables',
        'task_management_milestones', 'task_management_dependencies', 'crm_organizations', 'crm_opportunities',
        'tblcustom_fields', 'hrms_attendances', 's_user_jobrole', 'lms_course_enroll', 'hrms_emp_leaves', 'hrms_holidays',
    ];

    protected function buildCountersWorld(): void
    {
        Carbon::setTestNow('2026-12-08 09:00:00');
        config(['task_links.enabled' => true, 'task_link_sources.organization.nature' => 'ongoing']);
        LinkedTaskService::forgetTableCache();

        foreach (self::COUNTER_TABLES as $table) {
            Schema::dropIfExists($table);
        }

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
        $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($p) => (string) $p, $parts)), -1);

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('image')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('allocated_standards')->nullable();
            $t->integer('status')->default(1);
            $t->date('terminated_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_departments', function (Blueprint $t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task', function (Blueprint $t) {
            $t->id();
            $t->string('task_title', 255)->nullable();
            $t->text('task_description')->nullable();
            $t->date('task_date')->nullable();
            $t->date('planned_start_date')->nullable();
            $t->string('time_start', 10)->nullable();
            $t->string('time_end', 10)->nullable();
            $t->string('task_type', 50)->nullable();
            $t->string('status', 50)->nullable();
            $t->string('status_label', 100)->nullable();
            $t->text('reply')->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('SYEAR', 10)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->string('approve_status')->nullable();
            $t->decimal('estimated_hours', 8, 2)->nullable();
            $t->decimal('actual_hours', 8, 2)->nullable();
            $t->decimal('remaining_hours', 8, 2)->nullable();
            $t->string('visibility', 10)->nullable();
            $t->string('kra', 50)->nullable();
            $t->string('kpa', 50)->nullable();
            $t->string('delay_category')->nullable();
            $t->string('delay_reason')->nullable();
            $t->text('observation_point')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('g2g_event', function (Blueprint $t) {
            $t->id();
            $t->string('event_uuid', 36);
            $t->string('type', 96);
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type', 64);
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->longText('payload');
            $t->longText('metadata')->nullable();
            $t->string('correlation_id', 36)->nullable();
            $t->string('causation_id', 36)->nullable();
            $t->string('idempotency_key', 191)->nullable();
            $t->string('occurred_at', 30);
            $t->string('recorded_at', 30);
        });
        // Read by the two-factor gate on every request.
        Schema::create('tenant_setting', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
        });
        Schema::create('user_preferences', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->string('pref_key');
            $t->string('device_id')->default('');
            $t->string('pref_value')->nullable();
        });
        // The report engine folds a tenant's custom fields into every module's field list.
        Schema::create('tblcustom_fields', function (Blueprint $t) {
            $t->id();
            $t->string('table_name')->nullable();
            $t->integer('status')->default(1);
            $t->string('is_deleted', 1)->default('N');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('common_to_all')->default(0);
            $t->string('field_name')->nullable();
            $t->string('field_label')->nullable();
            $t->string('column_header')->nullable();
        });
        Schema::create('crm_organizations', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
        });
        Schema::create('crm_opportunities', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
        });
        Schema::create('task_management_projects', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code', 50)->nullable();
            $t->string('category', 50)->nullable();
            $t->text('description')->nullable();
            $t->string('status', 30)->default('PLANNING');
            $t->string('priority', 20)->nullable();
            $t->string('team_size', 20)->nullable();
            $t->date('start_date')->nullable();
            $t->date('due_date')->nullable();
            $t->decimal('budget_estimate', 12, 2)->nullable();
            $t->string('client_name')->nullable();
            $t->text('regulatory_flags')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('manager_id')->nullable();
            $t->unsignedBigInteger('sponsor_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('crm_organization_id')->nullable();
            $t->unsignedBigInteger('crm_opportunity_id')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('task_management_project_departments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('department_id');
            $t->boolean('is_primary')->default(false);
        });
        Schema::create('task_management_project_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('user_id');
            $t->string('role', 20)->default('MEMBER');
        });
        Schema::create('task_management_project_tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('workstream_id')->nullable();
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['project_id', 'task_id']);
        });
        Schema::create('task_management_workstreams', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->string('name')->nullable();
            $t->string('kind', 20)->default('DELIVERY');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->integer('sort_order')->default(0);
        });
        Schema::create('task_management_workstream_deliverables', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('workstream_id');
            $t->string('status', 20)->nullable();
        });
        Schema::create('task_management_milestones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('workstream_id')->nullable();
            $t->string('name');
            $t->date('target_date')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 10);
        });
        Schema::create('task_management_dependencies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 10)->nullable();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('workstream_id')->nullable();
            $t->unsignedBigInteger('predecessor_task_id');
            $t->unsignedBigInteger('successor_task_id');
            $t->string('dependency_type', 5)->default('FS');
            $t->integer('lag_days')->default(0);
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        // What the HR "module summary" reads besides the tasks; every one is a plain count.
        Schema::create('hrms_attendances', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->date('day')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function (Blueprint $t) {
            $t->id();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_course_enroll', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status', 20)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_emp_leaves', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status', 20)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_holidays', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->date('from_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        // The real migration files build task_links, so the unique keys under test are the ones that ship.
        (include base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();
        (include base_path('database/migrations/2027_01_10_094100_add_source_completed_at_to_task_links.php'))->up();

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 9661, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 9662, 'name' => 'Admin', 'role_key' => 'administrator'],
        ]);
        $this->admin = $this->person('Ada', 'Admin', 9662, $this->T);
        $this->ann = $this->person('Ann', 'Assignee', 9661, $this->T);
        $this->bob = $this->person('Bob', 'Colleague', 9661, $this->T);
        $this->dan = $this->person('Dan', 'Giver', 9661, $this->T);

        $this->mock(TaskExecutionApprovalWorkflow::class, function ($m) {
            $m->shouldReceive('openFor')->andReturn([]);
            $m->shouldReceive('stepsFor')->andReturn([]);
            $m->shouldReceive('currentStep')->andReturnNull();
        });
        $this->mock(TaskEvidenceRecorder::class, function ($m) {
            $m->shouldReceive('afterCompleted')->andReturnNull();
            $m->shouldReceive('afterWithdrawn')->andReturnNull();
            $m->shouldReceive('afterApproved')->andReturnNull();
        });
    }

    protected function tearDownCountersWorld(): void
    {
        Carbon::setTestNow();
        LinkedTaskService::forgetTableCache();
        foreach (self::COUNTER_TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    protected function person(string $first, string $last, int $profile, int $tenant, array $over = []): int
    {
        return (int) DB::table('tbluser')->insertGetId($over + ['user_name' => strtolower($first), 'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
    }

    /** @return array<string,string> */
    protected function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken];
    }

    protected function api(string $method, string $uri, int $user, array $body = [])
    {
        return $this->withHeaders($this->as($user))->json($method, '/api/task-management/' . $uri . (str_contains($uri, '?') ? '&' : '?') . 'syear=2025', $body);
    }

    /**
     * One ordinary task: made by Ann for herself, due 10 Dec, PENDING.
     *
     * @param  array<string,mixed>  $over
     */
    protected function task(array $over = []): int
    {
        return (int) DB::table('task')->insertGetId($over + [
            'task_title' => 'Task', 'task_date' => '2026-12-10', 'status' => 'PENDING', 'task_type' => 'Medium',
            'task_allocated' => $this->ann, 'task_allocated_to' => $this->ann, 'created_by' => $this->ann,
            'sub_institute_id' => $this->T, 'SYEAR' => '2025', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Join a task to the record it stands for (the unique keys of task_links apply). */
    protected function link(int $taskId, string $type, ?int $sourceId = null, ?int $tenant = null): int
    {
        $sourceId ??= $this->nextSource++;
        DB::table('task_links')->insert(['sub_institute_id' => $tenant ?? $this->T, 'task_id' => $taskId, 'source_type' => $type, 'source_id' => $sourceId, 'created_by' => $this->dan, 'created_at' => now(), 'updated_at' => now()]);

        return $sourceId;
    }

    /**
     * The responsibility an organization's owner holds: no date, never completed by the person.
     *
     * @param  array<string,mixed>  $over
     */
    protected function ongoingTask(array $over = []): int
    {
        $id = $this->task($over + ['task_title' => 'Manage account: ABC Industries', 'task_date' => null, 'task_allocated' => $this->dan, 'created_by' => $this->dan]);
        $this->link($id, 'organization');

        return $id;
    }

    /** A task for a CRM record that is an action (a lead), linked, with a real due date. */
    protected function leadTask(array $over = []): int
    {
        $id = $this->task($over + ['task_title' => 'Follow up lead: Maria', 'task_allocated' => $this->dan, 'created_by' => $this->dan]);
        $this->link($id, 'lead');

        return $id;
    }

    /** A project of tenant 1, school year 2025. */
    protected function project(array $over = []): int
    {
        return (int) DB::table('task_management_projects')->insertGetId($over + ['name' => 'G2G', 'status' => 'IN PROGRESS', 'sub_institute_id' => $this->T, 'syear' => '2025', 'created_by' => $this->admin, 'manager_id' => $this->admin]);
    }

    protected function inProject(int $project, int $task, ?int $workstream = null): void
    {
        DB::table('task_management_project_tasks')->insert(['project_id' => $project, 'task_id' => $task, 'workstream_id' => $workstream, 'created_at' => now(), 'updated_at' => now()]);
    }
}
