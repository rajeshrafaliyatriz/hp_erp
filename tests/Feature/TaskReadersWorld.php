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
 * The in-memory world the task READER tests share (Docs/task-integration, Track B2A): My Tasks, the Dashboard (Workspace), the plain task list, search and the Task Calendar feed,
 * all called through the REAL routes with REAL Sanctum tokens. Not a test itself.
 *
 * Tenant 1 is the one under test and tenant 2 must never show through. Today is 8 Dec 2026 and the school year is "2025" (the way tenant 6 really runs). Linked tasks are ON and
 * the organisation owner is `ongoing` (the registry change itself belongs to Track C2; here it is set in config so a reader is tested against the kind, not against a file).
 *
 * People: admin (TASK_PRIVILEGED), ann (assignee, Employee), bob (a colleague who has nothing to do with Ann's work), cat (Ann's direct manager: ann.employee_id = cat.id), dan (the
 * person who gave the work: task_allocated), olive (another organisation).
 *
 * Profile ids 9651 and 9652 are used by no other test: RoleKey caches a profile's role for the life of the process.
 */
trait TaskReadersWorld
{
    protected int $T = 1;

    protected int $OTHER_T = 2;

    protected int $admin;

    protected int $ann;

    protected int $bob;

    protected int $cat;

    protected int $dan;

    protected int $olive;

    private int $nextSource = 100;

    private const WORLD_TABLES = [
        'personal_access_tokens', 'tbluserprofilemaster', 'tbluser', 'hrms_departments', 'task', 'task_links', 'crm_tickets', 'crm_ticket_status_history', 'crm_service_contracts',
        'g2g_event', 'task_management_projects', 'task_management_project_members', 'task_management_project_tasks', 'task_management_workstreams', 'task_management_milestones',
        'task_management_workstream_checkpoints', 'task_management_calendar_events', 'task_management_calendar_shares', 'task_management_comments', 'task_management_statuses',
        'task_management_priorities', 'task_deadline_extensions', 'task_management_backlog_items', 'task_management_attachment_versions', 'task_management_dependencies', 'tenant_setting',
    ];

    protected function buildReadersWorld(): void
    {
        Carbon::setTestNow('2026-12-08 09:00:00');
        config(['task_links.enabled' => true, 'task_link_sources.organization.nature' => 'ongoing']);
        LinkedTaskService::forgetTableCache();

        foreach (self::WORLD_TABLES as $table) {
            Schema::dropIfExists($table);
        }

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
        $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($p) => (string) $p, $parts)), -1);
        $pdo->sqliteCreateFunction('LOCATE', fn ($needle, $haystack) => ($at = strpos((string) $haystack, (string) $needle)) === false ? 0 : $at + 1, 2);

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
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_departments', function (Blueprint $t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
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
            $t->unsignedBigInteger('sub_institute_id')->default($this->T);
            $t->string('SYEAR', 10)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->string('approve_status')->nullable();
            $t->string('task_attachment')->nullable();
            $t->string('file_size')->nullable();
            $t->string('file_type')->nullable();
            $t->decimal('estimated_hours', 8, 2)->nullable();
            $t->decimal('actual_hours', 8, 2)->nullable();
            $t->decimal('remaining_hours', 8, 2)->nullable();
            $t->text('acceptance_criteria')->nullable();
            $t->text('observation_point')->nullable();
            $t->unsignedBigInteger('recurrence_id')->nullable();
            $t->string('visibility', 10)->nullable();
            $t->string('kra', 50)->nullable();
            $t->string('kpa', 50)->nullable();
            $t->text('required_skills')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->timestamp('approved_on')->nullable();
            $t->text('approve_remarks')->nullable();
            $t->string('delay_category')->nullable();
            $t->string('delay_reason')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('crm_tickets', function (Blueprint $t) {
            $t->id();
            $t->string('ticket_no', 100)->nullable();
            $t->string('title', 191)->nullable();
            $t->unsignedBigInteger('service_contract_id')->nullable();
            $t->string('status', 30)->default('Open');
            $t->decimal('hours', 10, 2)->nullable();
            $t->decimal('days', 10, 2)->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('crm_ticket_status_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('ticket_id');
            $t->string('from_status')->nullable();
            $t->string('to_status')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('crm_service_contracts', function (Blueprint $t) {
            $t->id();
            $t->string('tracking_unit', 20)->nullable();
            $t->decimal('used_units', 12, 2)->default(0);
            $t->decimal('total_units', 12, 2)->nullable();
            $t->decimal('progress', 6, 2)->default(0);
            $t->string('contract_status', 30)->nullable();
            $t->date('end_date')->nullable();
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
        Schema::create('task_management_projects', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code', 50)->nullable();
            $t->string('status', 30)->default('PLANNING');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('manager_id')->nullable();
            $t->unsignedBigInteger('sponsor_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
        });
        Schema::create('task_management_project_tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('workstream_id')->nullable();
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('task_management_workstreams', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('owner_id')->nullable();
        });
        Schema::create('task_management_milestones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->string('name');
            $t->date('target_date');
            $t->string('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 10);
        });
        Schema::create('task_management_workstream_checkpoints', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('workstream_id');
            $t->string('name');
            $t->date('target_date')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
        });
        Schema::create('task_management_calendar_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 10)->nullable();
            $t->string('title')->nullable();
            $t->text('description')->nullable();
            $t->string('location')->nullable();
            $t->timestamp('start_at')->nullable();
            $t->timestamp('end_at')->nullable();
            $t->integer('all_day')->default(0);
            $t->string('status', 20)->default('Planned');
            $t->string('visibility', 10)->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('linked_type', 40)->nullable();
            $t->unsignedBigInteger('linked_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task_management_calendar_shares', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_user_id');
            $t->unsignedBigInteger('viewer_user_id');
            $t->boolean('can_edit')->default(false);
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
        Schema::create('task_management_comments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('author_id')->nullable();
            $t->text('content');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('task_deadline_extensions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->date('requested_date')->nullable();
            $t->string('status', 20)->default('pending');
            $t->timestamps();
        });
        Schema::create('task_management_statuses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('category');
            $t->string('color')->nullable();
            $t->integer('sort_order')->default(100);
            $t->boolean('active')->default(true);
        });
        Schema::create('task_management_priorities', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('color')->nullable();
            $t->integer('sort_order')->default(100);
            $t->integer('sla_hours')->nullable();
            $t->boolean('active')->default(true);
        });
        Schema::create('task_management_backlog_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status', 20)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        // Read by the two-factor gate on every request (it waves a request through when this table is missing, but reports the error).
        Schema::create('tenant_setting', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
        });
        Schema::create('task_management_dependencies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 10)->nullable();
            $t->unsignedBigInteger('predecessor_task_id');
            $t->unsignedBigInteger('successor_task_id');
        });
        Schema::create('task_management_attachment_versions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id');
            $t->integer('version')->default(1);
        });

        // The real migration files build task_links, so the unique keys under test are the ones that ship.
        (include base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();
        (include base_path('database/migrations/2027_01_10_094100_add_source_completed_at_to_task_links.php'))->up();

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 9651, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 9652, 'name' => 'Admin', 'role_key' => 'administrator'],
        ]);
        $this->admin = $this->person('Ada', 'Admin', 9652, $this->T);
        $this->ann = $this->person('Ann', 'Assignee', 9651, $this->T);
        $this->bob = $this->person('Bob', 'Colleague', 9651, $this->T);
        $this->cat = $this->person('Cat', 'Manager', 9651, $this->T);
        $this->dan = $this->person('Dan', 'Giver', 9651, $this->T);
        $this->olive = $this->person('Olive', 'Outsider', 9651, $this->OTHER_T);
        // Cat is Ann's direct manager: this is the chain every reader calls "my reports" (tbluser.employee_id).
        DB::table('tbluser')->where('id', $this->ann)->update(['employee_id' => $this->cat]);

        // The approval chain and the evidence recorder have their own tests; here the tenant has neither.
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

    protected function tearDownReadersWorld(): void
    {
        Carbon::setTestNow();
        LinkedTaskService::forgetTableCache();
        foreach (self::WORLD_TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    protected function person(string $first, string $last, int $profile, int $tenant): int
    {
        return (int) DB::table('tbluser')->insertGetId(['user_name' => strtolower($first), 'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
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
     * A task for a CRM record somebody was given: the person who gave it is Dan, the text is the record's.
     *
     * @param  array<string,mixed>  $over
     */
    protected function crmTask(string $type, array $over = []): int
    {
        $id = $this->task($over + ['task_title' => 'Follow up lead: Maria', 'task_description' => 'Email: maria@secret.test', 'task_allocated' => $this->dan, 'created_by' => $this->dan]);
        $this->link($id, $type);

        return $id;
    }

    /**
     * The responsibility an organization's owner holds: no date, never completed by the person.
     *
     * @param  array<string,mixed>  $over
     */
    protected function ongoingTask(array $over = []): int
    {
        return $this->crmTask('organization', $over + ['task_title' => 'Manage account: ABC Industries', 'task_date' => null, 'task_allocated' => $this->dan, 'created_by' => $this->dan]);
    }

    /** @return list<string> ids of the tasks in a listing, in the order sent */
    protected function ids($response, string $path = 'data.tasks'): array
    {
        return array_map('strval', array_column($response->json($path) ?? [], 'id'));
    }

    protected function sorted(array $ids): array
    {
        $ids = array_map('strval', $ids);
        sort($ids);

        return $ids;
    }
}
