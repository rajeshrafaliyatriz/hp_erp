<?php

namespace Tests\Feature\SupportProjects;

use App\Models\auth\tbluserModel;
use App\Services\TaskManagement\LinkedTaskService;
use App\Support\RoleKey;
use App\Support\SubjectAuthority;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory world of the Gantt, schedule and project tests (the folder keeps the name of the effort that built it; the Support Projects sub-module itself was removed on 22 Dec 2026).
 * Not a test itself.
 *
 * The tables are hand-built from the schema read on the dev database on 15 Dec 2026 (`_evidence/db/schema-mysql-20261215.sql`: the same columns, the same NOT NULLs, the same unique keys, no
 * foreign keys), so an INSERT that forgets a required column fails here the way it would on the host. The migrations of the episode are the REAL files: the world runs them (`schema`),
 * the last one taking out what the first three added, so a test of the Gantt feed is a test on the schema that ships. Every request goes through the real routes with real Sanctum tokens.
 *
 * Today is Wednesday 16 Dec 2026 and the school year is "2025" (the way tenant 6 really runs). Tenant 1 is under test and tenant 2 must never show through.
 *
 * People (profile ids 97101 and up are used by no other test: RoleKey caches a profile's role for the life of the process, so this trait also flushes that cache on both sides):
 *   admin   holds a TASK_PRIVILEGED role                          pm      manages the project, plain role              sponsor  sponsors it
 *   ann     assignee of most tasks, plain role                    bob     a colleague with no part in anything        member   on the project team only
 *   cat     Ann's direct manager (ann.employee_id = cat.id)       dan     the person who gave the work                plain    no relation, no rights at all
 *   rita    a plain person with nothing else (her profile once held the Support Projects right)    olive   the administrator of the OTHER tenant
 *
 * No role name and no department name is written here: the roles are read from the tiers `SubjectAuthority` and `RoleKey` publish.
 */
trait SupportProjectsWorld
{
    protected int $T = 1;

    protected int $OTHER_T = 2;

    protected string $YEAR = '2025';

    protected int $admin;

    protected int $ann;

    protected int $bob;

    protected int $cat;

    protected int $dan;

    protected int $pm;

    protected int $sponsor;

    protected int $member;

    protected int $plain;

    protected int $rita;

    protected int $olive;

    /** profile ids */
    protected int $P_PRIVILEGED = 97101;

    protected int $P_PLAIN = 97102;

    protected int $P_OTHER_PRIVILEGED = 97103;

    protected int $P_SUPPORT_VIEW = 97104;

    private int $nextSource = 500;

    private int $nextOrg = 1;

    private int $nextTicket = 1;

    private int $nextCode = 1;

    private const WORLD_TABLES = [
        'task_management_workstream_deliverables', 'task_management_workstream_checkpoints', 'task_management_workstream_members', 'task_management_workstream_statements',
        'task_management_workstream_kpis', 'task_management_workstream_risks', 'task_management_workstream_dependencies', 'task_management_workstream_links',
        'personal_access_tokens', 'tbluserprofilemaster', 'tbluser', 'hrms_departments', 'task', 'task_links', 'task_management_subtasks', 'g2g_event', 'tenant_setting',
        'task_management_projects', 'task_management_project_members', 'task_management_project_departments', 'task_management_project_tasks', 'task_management_workstreams',
        'task_management_dependencies', 'task_management_milestones', 'task_management_project_tickets', 'crm_organizations', 'crm_opportunities', 'crm_tickets', 'crm_ticket_status_history',
        'task_management_calendar_reminders', 'task_management_calendar_reminder_deliveries', 'tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'task_deadline_extensions',
        'task_management_calendar_events', 'task_management_comments', 'task_management_backlog_items',
    ];

    /**
     * @param  array{projects?:bool, crm?:bool, menus?:bool, schema?:bool, links?:bool}  $options
     *   projects  the project tables;  crm  organisations and tickets;  menus  the menu and rights tables with a Support branch (the Tickets and FAQ rows);
     *   schema    run the migrations of the episode, the one that removes its objects last (needs projects, crm and menus);  links  TASK_LINKS_ENABLED (default off, the way live runs)
     */
    protected function buildSupportWorld(array $options = []): void
    {
        $options += ['projects' => false, 'crm' => false, 'menus' => false, 'schema' => false, 'links' => false];

        Carbon::setTestNow('2026-12-16 09:00:00');
        config(['task_links.enabled' => (bool) $options['links'], 'app.timezone' => 'UTC']);
        LinkedTaskService::forgetTableCache();
        RoleKey::flushCache();
        Cache::flush();

        foreach (self::WORLD_TABLES as $table) {
            Schema::dropIfExists($table);
        }

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
        $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($p) => (string) $p, $parts)), -1);
        $pdo->sqliteCreateFunction('LOCATE', fn ($needle, $haystack) => ($at = strpos((string) $haystack, (string) $needle)) === false ? 0 : $at + 1, 2);
        // MySQL's FIND_IN_SET: 1-based position of the whole item in a comma list, 0 when absent, NULL for a NULL list (the sidebar's tenant rule uses it).
        $pdo->sqliteCreateFunction('FIND_IN_SET', fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1), 2);
        // MySQL's FIELD(x, a, b, c): the 1-based position of x in the list, 0 when absent (the workstream screens sort their risks and deliverables with it).
        $pdo->sqliteCreateFunction('FIELD', fn ($needle, ...$list) => ($i = array_search($needle, $list)) === false ? 0 : $i + 1, -1);
        $pdo->sqliteCreateFunction('DATEDIFF', fn ($a, $b) => (int) round((strtotime((string) $a) - strtotime((string) $b)) / 86400), 2);

        $this->createCoreTables();
        if ($options['projects']) {
            $this->createProjectTables();
        }
        if ($options['crm']) {
            $this->createCrmTables();
        }
        if ($options['menus']) {
            $this->createMenuTables();
        }

        // The people come BEFORE the migrations: the menu migration grants the administrators that exist when it runs.
        $this->createPeople();
        if ($options['schema']) {
            $this->runSupportMigrations();
        }

        $this->routesAreLoaded();
    }

    protected function tearDownSupportWorld(): void
    {
        Carbon::setTestNow();
        LinkedTaskService::forgetTableCache();
        RoleKey::flushCache();
        foreach (self::WORLD_TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    // ── schema ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function createCoreTables(): void
    {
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
            $t->unsignedBigInteger('sub_institute_id')->nullable();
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
            $t->string('department', 191);
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->integer('status')->default(1);
            $t->integer('is_calculated')->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('head_user_id')->nullable();
            $t->string('code', 50)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // The columns of `task` as dev has them (schema-mysql-20261215.sql), minus the ones nothing here reads.
        Schema::create('task', function (Blueprint $t) {
            $t->id();
            $t->string('task_title', 255);
            $t->text('task_description')->nullable();
            $t->text('task_attachment')->nullable();
            $t->string('file_size', 191)->nullable();
            $t->string('file_type', 191)->nullable();
            $t->date('task_date')->nullable();
            $t->string('time_start', 10)->nullable();
            $t->string('time_end', 10)->nullable();
            $t->text('kra')->nullable();
            $t->text('kpa')->nullable();
            $t->string('task_type', 50)->nullable();
            $t->string('status', 50)->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->text('required_skills')->nullable();
            $t->string('skill_id', 191)->nullable();
            $t->text('observation_point')->nullable();
            $t->string('SYEAR', 50)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_on')->nullable();
            $t->string('approve_status', 191)->nullable();
            $t->text('approve_remarks')->nullable();
            $t->text('reply')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->string('status_label', 100)->nullable();
            $t->unsignedBigInteger('recurrence_id')->nullable();
            $t->string('visibility', 10)->nullable();
            $t->date('planned_start_date')->nullable();
            $t->decimal('estimated_hours', 20, 6)->nullable();
            $t->decimal('actual_hours', 20, 6)->nullable();
            $t->decimal('remaining_hours', 20, 6)->nullable();
            $t->longText('acceptance_criteria')->nullable();
            $t->string('delay_category', 50)->nullable();
            $t->text('delay_reason')->nullable();
        });
        Schema::create('task_management_subtasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('task_id');
            $t->string('title');
            $t->boolean('is_done')->default(false);
            $t->unsignedInteger('sort_order')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        // A calendar event stands behind a task whose date the event owns (`task_links.source_type = calendar_event`).
        Schema::create('task_management_calendar_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50)->nullable();
            $t->string('title', 191)->nullable();
            $t->text('description')->nullable();
            $t->string('location', 191)->nullable();
            $t->dateTime('start_at')->nullable();
            $t->dateTime('end_at')->nullable();
            $t->tinyInteger('all_day')->default(0);
            $t->string('status', 20)->default('Planned');
            $t->string('visibility', 10)->default('PUBLIC');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('linked_type', 40)->nullable();
            $t->unsignedBigInteger('linked_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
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
        // The real files: the unique keys under test are the ones that ship.
        (include base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();
        (include base_path('database/migrations/2027_01_10_094100_add_source_completed_at_to_task_links.php'))->up();
        (include base_path('database/migrations/2026_10_20_090000_create_task_management_calendar_reminder_tables.php'))->up();
    }

    private function createProjectTables(): void
    {
        Schema::create('task_management_projects', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30);
            $t->string('name', 191);
            $t->string('category', 50)->nullable();
            $t->text('description')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('sponsor_id')->nullable();
            $t->unsignedBigInteger('manager_id')->nullable();
            $t->string('team_size', 20)->nullable();
            $t->string('priority', 20)->default('Medium');
            $t->string('status', 30)->default('PLANNING');
            $t->date('start_date')->nullable();
            $t->date('due_date')->nullable();
            $t->decimal('budget_estimate', 15, 2)->nullable();
            $t->string('client_name', 191)->nullable();
            $t->unsignedBigInteger('crm_organization_id')->nullable();
            $t->unsignedBigInteger('crm_opportunity_id')->nullable();
            $t->text('regulatory_flags')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->unsignedBigInteger('archived_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['sub_institute_id', 'code'], 'tm_projects_tenant_code_unique');
        });
        Schema::create('task_management_project_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('user_id');
            $t->string('role', 30)->default('MEMBER');
            $t->unsignedBigInteger('created_by');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['project_id', 'user_id'], 'tm_project_member_unique');
        });
        Schema::create('task_management_project_departments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('department_id');
            $t->boolean('is_primary')->default(false);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['project_id', 'department_id'], 'tm_project_department_unique');
        });
        Schema::create('task_management_workstreams', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->nullable();
            $t->string('kind', 20)->default('DELIVERY');
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name', 191);
            $t->text('purpose')->nullable();
            $t->string('core_question', 191)->nullable();
            $t->text('description')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('status', 30)->default('PLANNING');
            $t->date('start_date')->nullable();
            $t->date('due_date')->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['project_id', 'code'], 'tm_ws_project_code_unique');
        });
        // The eight child tables of a workstream, from the REAL file (the project's percentage and the workstream screens read them). That file asks MariaDB's information_schema whether a table
        // exists (Schema::hasTable throws on live), so sqlite is given one to answer from: attached, listing the tables that exist right now, with the DATABASE() function it filters on.
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATABASE', fn () => 'main', 0);
        if (! $pdo->query("SELECT 1 FROM pragma_database_list WHERE name = 'information_schema'")->fetchColumn()) {
            $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
            $pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
        }
        $pdo->exec('DELETE FROM information_schema.TABLES');
        $pdo->exec("INSERT INTO information_schema.TABLES SELECT 'main', name FROM main.sqlite_master WHERE type = 'table'");
        (include base_path('database/migrations/2026_09_01_101000_create_task_management_workstream_lifecycle_tables.php'))->up();
        Schema::create('task_management_project_tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('workstream_id')->nullable();
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('created_by');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['project_id', 'task_id'], 'tm_project_task_unique');
        });
        Schema::create('task_management_dependencies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('predecessor_task_id');
            $t->unsignedBigInteger('successor_task_id');
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('workstream_id')->nullable();
            $t->string('dependency_type', 10)->default('FS');
            $t->integer('lag_days')->default(0);
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['sub_institute_id', 'syear', 'predecessor_task_id', 'successor_task_id'], 'tm_dependency_pair_unique');
        });
        Schema::create('task_management_milestones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('workstream_id')->nullable();
            $t->string('name', 191);
            $t->text('description')->nullable();
            $t->date('target_date');
            $t->string('status', 30)->default('UPCOMING');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
    }

    private function createCrmTables(): void
    {
        Schema::create('crm_organizations', function (Blueprint $t) {
            $t->id();
            $t->string('account_no', 100);
            $t->string('name', 191);
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->unique(['sub_institute_id', 'name'], 'crm_orgs_tenant_name_unique');
            $t->unique('account_no', 'crm_organizations_account_no_unique');
        });
        Schema::create('crm_opportunities', function (Blueprint $t) {
            $t->id();
            $t->string('name', 191)->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('crm_tickets', function (Blueprint $t) {
            $t->id();
            $t->string('ticket_no', 100);
            $t->string('title', 191);
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('service_contract_id')->nullable();
            $t->string('status', 30)->default('Open');
            $t->string('priority', 20)->nullable();
            $t->string('severity', 20)->nullable();
            $t->string('category', 30)->nullable();
            $t->text('description')->nullable();
            $t->text('solution')->nullable();
            $t->timestamp('first_response_at')->nullable();
            $t->timestamp('sla_escalated_at')->nullable();
            $t->decimal('hours', 10, 2)->nullable();
            $t->decimal('days', 10, 2)->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->unique('ticket_no', 'crm_tickets_ticket_no_unique');
        });
        Schema::create('crm_ticket_status_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('ticket_id');
            $t->string('from_status')->nullable();
            $t->string('to_status')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    private function createMenuTables(): void
    {
        Schema::create('tblmenumaster_g2g', function (Blueprint $t) {
            $t->id();
            $t->string('menu_name', 191);
            $t->unsignedBigInteger('parent_id')->nullable()->default(0);
            $t->integer('level')->nullable()->default(1);
            $t->string('page_type', 10)->nullable();
            $t->string('access_link', 191)->nullable();
            $t->string('icon', 191)->nullable();
            $t->tinyInteger('status')->default(1);
            $t->integer('sort_order')->default(1);
            $t->text('sub_institute_id')->nullable();
            $t->string('menu_type', 191)->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->tinyInteger('dashboard_right')->default(0);
            $t->tinyInteger('is_mobile')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->string('right_view', 5)->nullable();
            $t->string('right_add', 5)->nullable();
            $t->string('right_edit', 5)->nullable();
            $t->string('right_delete', 5)->nullable();
            $t->string('right_dashboard', 5)->nullable();
        });

        // The Support branch as the two hosts have it (SP-20): the root, scoped to nobody in particular, and two leaves. The new leaf comes from the migration.
        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 456, 'menu_name' => 'Support', 'parent_id' => 199, 'level' => 2, 'page_type' => 'page', 'access_link' => '/module/crm/support', 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => ''],
            ['id' => 457, 'menu_name' => 'Tickets', 'parent_id' => 456, 'level' => 3, 'page_type' => 'page', 'access_link' => '/module/crm/support/tickets', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => ''],
            ['id' => 458, 'menu_name' => 'FAQ', 'parent_id' => 456, 'level' => 3, 'page_type' => 'page', 'access_link' => '/module/crm/support/faq', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => ''],
        ]);
    }

    /**
     * The migrations of the Support Projects episode, as the real files, in the order they ship: the three that added the columns, the ticket table and the menu row, and the one that took
     * them out again (2027_01_24). What is left is the schema every host ends with (a test of the Gantt feed is a test on the schema that ships).
     */
    protected function runSupportMigrations(): void
    {
        foreach ([
            '2027_01_20_090000_add_support_project_columns_to_task_management_projects',
            '2027_01_20_090100_create_task_management_project_tickets_table',
            '2027_01_20_090200_add_support_projects_menu_row',
            '2027_01_24_090000_drop_support_projects_objects',
        ] as $file) {
            (include base_path("database/migrations/{$file}.php"))->up();
        }
        Cache::flush();
    }

    /** Load routes/project_timeline.php the way routes/api.php will (under /api with the api group), unless the host's route table already has it. */
    private function routesAreLoaded(): void
    {
        $router = app('router');
        foreach ($router->getRoutes() as $route) {
            if ($route->uri() === 'api/task-management/gantt') {
                return;
            }
        }

        Route::middleware('api')->prefix('api')->group(base_path('routes/project_timeline.php'));
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    }

    // ── people and tokens ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The role key of the first role of the TASK_PRIVILEGED tier (read from the tier, not written here). */
    protected function privilegedRoleKey(): string
    {
        return SubjectAuthority::TASK_PRIVILEGED[0];
    }

    /** The role key of the ordinary employee, read from the route vocabulary. */
    protected function plainRoleKey(): string
    {
        return RoleKey::ALIASES['employee'][0];
    }

    private function createPeople(): void
    {
        $privileged = $this->privilegedRoleKey();
        $plain = $this->plainRoleKey();

        DB::table('tbluserprofilemaster')->insert([
            ['id' => $this->P_PRIVILEGED, 'name' => 'Privileged', 'role_key' => $privileged, 'sub_institute_id' => $this->T],
            ['id' => $this->P_PLAIN, 'name' => 'Plain', 'role_key' => $plain, 'sub_institute_id' => $this->T],
            ['id' => $this->P_OTHER_PRIVILEGED, 'name' => 'Privileged', 'role_key' => $privileged, 'sub_institute_id' => $this->OTHER_T],
            ['id' => $this->P_SUPPORT_VIEW, 'name' => 'Plain with view', 'role_key' => $plain, 'sub_institute_id' => $this->T],
        ]);

        $this->admin = $this->person('Ada', 'Admin', $this->P_PRIVILEGED, $this->T);
        $this->ann = $this->person('Ann', 'Assignee', $this->P_PLAIN, $this->T);
        $this->bob = $this->person('Bob', 'Colleague', $this->P_PLAIN, $this->T);
        $this->cat = $this->person('Cat', 'Manager', $this->P_PLAIN, $this->T);
        $this->dan = $this->person('Dan', 'Giver', $this->P_PLAIN, $this->T);
        $this->pm = $this->person('Pam', 'Lead', $this->P_PLAIN, $this->T);
        $this->sponsor = $this->person('Sam', 'Sponsor', $this->P_PLAIN, $this->T);
        $this->member = $this->person('Mia', 'Member', $this->P_PLAIN, $this->T);
        $this->plain = $this->person('Pat', 'Plain', $this->P_PLAIN, $this->T);
        $this->rita = $this->person('Rita', 'Viewer', $this->P_SUPPORT_VIEW, $this->T);
        $this->olive = $this->person('Olive', 'Outsider', $this->P_OTHER_PRIVILEGED, $this->OTHER_T);
        // Cat is Ann's direct manager: this is the chain every reader calls "my reports" (tbluser.employee_id).
        DB::table('tbluser')->where('id', $this->ann)->update(['employee_id' => $this->cat]);
    }

    protected function person(string $first, string $last, int $profile, int $tenant, array $extra = []): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($first), 'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile,
        ] + $extra);
    }

    /** @return array<string,string> */
    protected function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken];
    }

    /** A request through the real routes, with the school year the module always sends. A GET sends its parameters in the query string. */
    protected function api(string $method, string $uri, int $user, array $body = [], ?string $syear = null)
    {
        $uri = '/api/' . ltrim($uri, '/');
        $query = ['syear' => $syear ?? $this->YEAR];
        if (in_array(strtoupper($method), ['GET', 'DELETE'], true)) {
            $query += $body;
            $body = [];
        }

        return $this->withHeaders($this->as($user))->json($method, $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($query), $body);
    }

    // ── rows ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One ordinary task: Ann's, given by Dan, due 18 Dec, PENDING.
     *
     * @param  array<string,mixed>  $over
     */
    protected function task(array $over = []): int
    {
        return (int) DB::table('task')->insertGetId($over + [
            'task_title' => 'Task', 'task_date' => '2026-12-18', 'status' => 'PENDING', 'task_type' => 'Medium',
            'task_allocated' => $this->dan, 'task_allocated_to' => $this->ann, 'created_by' => $this->dan,
            'sub_institute_id' => $this->T, 'SYEAR' => $this->YEAR, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function row(string $table, int $id): ?object
    {
        return DB::table($table)->where('id', $id)->first();
    }

    protected function taskRow(int $id): object
    {
        return DB::table('task')->where('id', $id)->first();
    }

    /**
     * @param  array<string,mixed>  $over
     */
    protected function project(array $over = []): int
    {
        // The code the application itself would give (ProjectController::nextCode: the next id), so a project made here and one made by the API never collide.
        $code = 'PRJ-' . str_pad((string) ((int) DB::table('task_management_projects')->where('sub_institute_id', $over['sub_institute_id'] ?? $this->T)->max('id') + 1), 5, '0', STR_PAD_LEFT);

        return (int) DB::table('task_management_projects')->insertGetId($over + [
            'code' => $code, 'name' => 'Project ' . $code, 'status' => 'IN PROGRESS', 'priority' => 'Medium',
            'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin, 'manager_id' => $this->pm,
            'start_date' => '2026-12-01', 'due_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function fileTask(int $projectId, int $taskId, ?int $workstreamId = null): void
    {
        DB::table('task_management_project_tasks')->insert([
            'project_id' => $projectId, 'task_id' => $taskId, 'workstream_id' => $workstreamId, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function workstream(int $projectId, string $name = 'Stream', array $over = []): int
    {
        return (int) DB::table('task_management_workstreams')->insertGetId($over + [
            'project_id' => $projectId, 'name' => $name, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function addMember(int $projectId, int $userId): void
    {
        DB::table('task_management_project_members')->insert(['project_id' => $projectId, 'user_id' => $userId, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function org(?int $tenant = null, ?string $name = null): int
    {
        $n = $this->nextOrg++;

        return (int) DB::table('crm_organizations')->insertGetId([
            'account_no' => 'ACC-' . $n, 'name' => $name ?? "Org {$n}", 'sub_institute_id' => $tenant ?? $this->T, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string,mixed>  $over
     */
    protected function ticket(array $over = []): int
    {
        $n = $this->nextTicket++;

        return (int) DB::table('crm_tickets')->insertGetId($over + [
            'ticket_no' => 'TKT-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'title' => "Ticket {$n}", 'status' => 'Open', 'priority' => 'Normal',
            'description' => "Secret text of ticket {$n}", 'sub_institute_id' => $this->T, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function dependency(int $predecessor, int $successor, string $type = 'FS', int $lag = 0, ?int $projectId = null, ?int $tenant = null): int
    {
        return (int) DB::table('task_management_dependencies')->insertGetId([
            'predecessor_task_id' => $predecessor, 'successor_task_id' => $successor, 'project_id' => $projectId, 'dependency_type' => $type, 'lag_days' => $lag,
            'sub_institute_id' => $tenant ?? $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Join a task to the record it stands for (the unique keys of task_links apply). */
    protected function link(int $taskId, string $type, ?int $sourceId = null, ?int $tenant = null): int
    {
        $sourceId ??= $this->nextSource++;
        DB::table('task_links')->insert(['sub_institute_id' => $tenant ?? $this->T, 'task_id' => $taskId, 'source_type' => $type, 'source_id' => $sourceId, 'created_by' => $this->dan, 'created_at' => now(), 'updated_at' => now()]);

        return $sourceId;
    }

    // ── menu rights ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Give a profile rights on a menu row, found by its access_link (the way the middleware finds it).
     *
     * @param  list<string>  $verbs  view | add | edit | delete
     */
    protected function grantMenu(int $profileId, string $accessLink, array $verbs): void
    {
        $menuId = (int) DB::table('tblmenumaster_g2g')->where('access_link', $accessLink)->value('id');
        $this->assertGreaterThan(0, $menuId, "the menu row {$accessLink} must exist in the world");

        $row = ['menu_id' => $menuId, 'profile_id' => $profileId, 'sub_institute_id' => (string) $this->T, 'created_at' => now()];
        foreach (['view', 'add', 'edit', 'delete'] as $verb) {
            $row['can_' . $verb] = in_array($verb, $verbs, true) ? 1 : 0;
        }
        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', $profileId)->delete();
        DB::table('tblgroupwise_rights_g2g')->insert($row);
        Cache::flush();
    }

    // ── events ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> the events of one type for one task, oldest first, payload decoded */
    protected function eventsOf(int $taskId, string $type = 'task.schedule_updated'): array
    {
        return DB::table('g2g_event')->where('entity_type', 'task')->where('entity_id', $taskId)->where('type', $type)->orderBy('id')->get()
            ->map(fn ($e) => ['id' => (int) $e->id, 'actor_id' => $e->actor_id === null ? null : (int) $e->actor_id, 'sub_institute_id' => (int) $e->sub_institute_id, 'payload' => json_decode((string) $e->payload, true)])
            ->all();
    }
}
