<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\TaskReadersWorld;

/**
 * The in-memory world the Process Builder tests share (Docs/platform-services/process-builder/CONTRACT.md). Not a test itself.
 *
 * It starts from the Task Management world the task reader tests already use (`TaskReadersWorld`: tenant 1 under test and tenant 2 that must never show through;
 * people admin / ann / bob / cat / dan / olive with real Sanctum tokens; the real `task_links` migration; the real task status writer) and adds what a process needs:
 *
 *   - the eight `department_process*` tables, built BY HAND from the structure measured on dev and live on 15 Dec 2026 (the old migration that makes them uses
 *     `information_schema` and cannot run on sqlite), and then the three REAL Process Builder migrations on top, so the columns and keys under test are the ones that ship;
 *   - `task_management_idempotency_keys` and `task_management_notifications` (what `TaskPublisher` and the in-app bell write), `academic_year` and `school_setup`
 *     (the school year a task must carry), `tblmenumaster_g2g` and `tblgroupwise_rights_g2g` (the gates);
 *   - `head_user_id` on departments, so "the department head" resolves.
 *
 * The school year is "2025" (the way tenant 6 really runs) and today is 8 Dec 2026, both from `TaskReadersWorld`: a process step written with the calendar year
 * ("2026") is invisible to My Tasks in this world, so a calendar-year bug fails visibly.
 *
 * Profile ids 9651 (Employee) and 9652 (Admin) come from `TaskReadersWorld`; this trait adds 9653 (Department head) and 9654 (HR). RoleKey caches a profile's role for the
 * life of the process, so no other test may reuse these ids.
 */
trait BuildsProcessWorld
{
    use TaskReadersWorld;

    protected int $head;

    protected int $hr;

    /** The ids of the real Process Builder migrations, in the order they run. */
    private const PROCESS_BUILDER_MIGRATIONS = [
        '2027_01_16_100000_add_scope_columns_to_department_processes',
        '2027_01_16_100100_add_scope_columns_to_department_process_runs',
        '2027_01_16_100200_create_process_groups_table',
    ];

    private const PROCESS_TABLES = [
        'process_groups', 'department_process_task_drafts', 'department_process_run_events', 'department_process_run_steps', 'department_process_runs',
        'department_process_versions', 'department_process_edges', 'department_process_steps', 'department_processes',
        'task_management_idempotency_keys', 'task_management_notifications', 'academic_year', 'school_setup', 'tblmenumaster_g2g', 'tblgroupwise_rights_g2g',
    ];

    protected function buildProcessWorld(bool $withProcessBuilderSchema = true): void
    {
        $this->buildReadersWorld();

        foreach (self::PROCESS_TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('hrms_departments', function (Blueprint $t) {
            $t->unsignedBigInteger('head_user_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('task_management_idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('idempotency_key', 100);
            $t->unsignedBigInteger('task_id');
            $t->timestamp('created_at')->nullable();
            $t->unique(['sub_institute_id', 'idempotency_key'], 'tm_idem_unique');
        });
        Schema::create('task_management_notifications', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('task_id')->nullable();
            $t->string('type', 60);
            $t->string('title', 255);
            $t->text('body')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('academic_year', function (Blueprint $t) {
            $t->id();
            $t->string('syear', 10);
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('school_setup', function (Blueprint $t) {
            $t->unsignedBigInteger('Id')->primary();
            $t->string('SchoolName')->nullable();
            $t->string('syear', 10)->nullable();
        });
        Schema::create('tblmenumaster_g2g', function (Blueprint $t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->tinyInteger('dashboard_right')->default(0);
            $t->tinyInteger('is_mobile')->default(0);
            $t->timestamp('created_at')->nullable();
        });

        // Both organisations run on school year 2025 (tenant 6's real year); a calendar-year write ("2026") would not be seen.
        foreach ([$this->T, $this->OTHER_T] as $tenant) {
            DB::table('academic_year')->insert(['syear' => '2025', 'sub_institute_id' => $tenant, 'title' => 'AY 25-26', 'start_date' => '2025-04-01', 'end_date' => '2027-03-31']);
            DB::table('school_setup')->insert(['Id' => $tenant, 'SchoolName' => 'Org ' . $tenant, 'syear' => '2025']);
        }

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 9653, 'name' => 'Department head', 'role_key' => 'department_head'],
            ['id' => 9654, 'name' => 'HR', 'role_key' => 'hr'],
        ]);
        $this->head = $this->person('Hana', 'Head', 9653, $this->T);
        $this->hr = $this->person('Hari', 'HR', 9654, $this->T);

        $this->createLegacyProcessTables();

        if ($withProcessBuilderSchema) {
            $this->migrateProcessBuilderSchema();
        }
    }

    protected function tearDownProcessWorld(): void
    {
        foreach (self::PROCESS_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        $this->tearDownReadersWorld();
    }

    /** The three real Process Builder migrations (the columns, keys and `process_groups` that ship). */
    protected function migrateProcessBuilderSchema(): void
    {
        foreach (self::PROCESS_BUILDER_MIGRATIONS as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
    }

    /**
     * The eight tables as they were on dev and live before the Process Builder (`SHOW COLUMNS` diffed on both hosts, 15 Dec 2026). Enums are plain strings here.
     */
    protected function createLegacyProcessTables(): void
    {
        Schema::create('department_processes', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('department_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name', 191);
            $t->string('code', 50)->nullable();
            $t->string('category', 100)->nullable();
            $t->text('description')->nullable();
            $t->string('status', 20)->default('draft');
            $t->unsignedInteger('current_version')->default(0);
            $t->string('trigger_type', 20)->default('manual');
            $t->longText('trigger_config')->nullable();
            $t->longText('canvas_meta')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->index(['sub_institute_id', 'department_id', 'deleted_at'], 'department_processes_tenant_dept_index');
        });
        Schema::create('department_process_steps', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('process_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('node_key', 36);
            $t->string('step_type', 30);
            $t->string('title', 191);
            $t->text('description')->nullable();
            $t->string('assignee_type', 30)->nullable();
            $t->string('assignee_value', 191)->nullable();
            $t->unsignedInteger('sla_value')->nullable();
            $t->string('sla_unit', 10)->nullable();
            $t->unsignedBigInteger('linked_sop_id')->nullable();
            $t->unsignedBigInteger('linked_policy_id')->nullable();
            $t->unsignedBigInteger('linked_rule_id')->nullable();
            $t->longText('config')->nullable();
            $t->decimal('position_x', 10, 2)->default(0);
            $t->decimal('position_y', 10, 2)->default(0);
            $t->boolean('is_required')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['process_id', 'node_key'], 'department_process_steps_process_node_unique');
        });
        Schema::create('department_process_edges', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('process_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('source_node_key', 36);
            $t->string('target_node_key', 36);
            $t->string('label', 100)->nullable();
            $t->longText('condition')->nullable();
            $t->unsignedInteger('order')->default(0);
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('department_process_versions', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('process_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedInteger('version_number');
            $t->longText('snapshot');
            $t->longText('diff_summary')->nullable();
            $t->unsignedBigInteger('published_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['process_id', 'version_number'], 'department_process_versions_process_version_unique');
        });
        Schema::create('department_process_runs', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('process_id');
            $t->unsignedInteger('process_version');
            $t->unsignedBigInteger('department_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('subject_type', 60)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('name', 191)->nullable();
            $t->string('status', 20)->default('running');
            $t->longText('current_step_node_keys')->nullable();
            $t->longText('context')->nullable();
            $t->unsignedBigInteger('started_by')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->index(['sub_institute_id', 'department_id', 'status'], 'department_process_runs_tenant_dept_status_index');
        });
        Schema::create('department_process_run_steps', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('run_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('step_node_key', 36);
            $t->string('step_title_snapshot', 191);
            $t->string('step_type_snapshot', 30);
            $t->unsignedBigInteger('assignee_user_id')->nullable();
            $t->string('status', 20)->default('pending');
            $t->unsignedBigInteger('task_id')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->unsignedBigInteger('completed_by')->nullable();
            $t->string('outcome', 100)->nullable();
            $t->text('notes')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['run_id', 'step_node_key'], 'department_process_run_steps_run_node_unique');
        });
        Schema::create('department_process_run_events', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('run_id');
            $t->unsignedBigInteger('run_step_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('event_type', 60);
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->longText('payload')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('department_process_task_drafts', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('process_id');
            $t->unsignedBigInteger('department_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('task_id');
            $t->string('task_ref', 64);
            $t->string('category', 30);
            $t->string('title', 255);
            $t->unsignedBigInteger('assignee_id')->nullable();
            $t->string('idempotency_key', 100);
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['process_id', 'task_ref'], 'department_process_task_drafts_process_ref_unique');
        });
    }
}
