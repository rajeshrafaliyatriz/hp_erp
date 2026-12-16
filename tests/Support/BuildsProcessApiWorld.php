<?php

namespace Tests\Support;

use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRunEngine;
use App\Domain\Process\Engine\RunResult;
use App\Domain\Process\Graph\GraphValidator;
use App\Domain\Process\Graph\Problem;
use App\Domain\Process\Library\GraphShape;
use App\Domain\Process\Library\Snapshot;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * What an API test of the Process builder needs, on top of `BuildsProcessWorld` (Docs/platform-services/process-builder/CONTRACT.md). Not a test itself.
 *
 *   - THE MENU. A realistic slice of the live `tblmenumaster_g2g` (measured on live 15 Dec 2026, `_evidence/db/pb_measure-live-20261215.json`): the dashboard, ten modules with their
 *     visible sub-modules, the odd links (`/gtm`, `/signal-review`, `/organization/setup`, an empty one), a tenant-specific module (Support, `sub_institute_id` as TEXT, the way
 *     live holds it), a disabled one (Reports), and the hidden Platform Services rows with the Process builder's own row among them. Tenant 1's Administrator profile has View on
 *     the modules (that is what "switched on" means); tenant 2's has it on two.
 *   - PEOPLE with exactly the rights a test names (`person()`): a profile of their own, rights rows, a real Sanctum token.
 *   - THE ROUTES. `routes/process.php` is required at the end of `routes/platform.php` by the lead; until it is, the world loads it itself (once: a second load changes nothing).
 *   - FAKES for what track A builds: the graph validator and the run engine. They record what they were asked and answer plainly; a test that needs the REAL ones says so and skips
 *     itself while the real ones still refuse (`realValidatorOrSkip()`).
 *   - helpers to put processes, versions and runs straight into the tables, so a test about the API does not have to go through the API to get its starting point.
 */
trait BuildsProcessApiWorld
{
    use BuildsProcessWorld;

    protected const LMS = '/platform-services/workflow?module=lms';

    protected const HRMS = '/platform-services/workflow?module=hrms';

    protected const CRM = '/platform-services/workflow?module=crm';

    protected const ORG = '/platform-services/workflow?module=organization';

    protected const ADD_PROCESS = '/platform-services/add-process';

    protected const DEPARTMENT_MANAGEMENT = '/module/organizational-management/organization-setup/department-management';

    protected const ALL = ['view', 'add', 'edit', 'delete'];

    protected const BASE = '/api/platform/process-builder';

    /** The tenant-2 Administrator profile (tenant 1's is 9652, from the readers world). */
    protected const OTHER_ADMIN_PROFILE = 9655;

    protected FakeProcessGraphValidator $validator;

    protected FakeProcessRunEngine $engine;

    private int $nextProfile = 9700;

    protected function buildProcessApiWorld(): void
    {
        $this->buildProcessWorld();

        Cache::flush();
        RoleKey::flushCache();
        // one test calls many routes as one person: the Platform Services bucket (60 a minute) is not what is under test
        config(['ai.rate_limit.per_minute' => 100000]);

        Schema::table('tbluserprofilemaster', function (Blueprint $t) {
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('tbluserprofilemaster')->whereIn('id', [9651, 9652, 9653, 9654])->update(['sub_institute_id' => $this->T]);
        DB::table('tbluserprofilemaster')->insert(['id' => self::OTHER_ADMIN_PROFILE, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => $this->OTHER_T]);

        Schema::dropIfExists('department_rules');
        Schema::create('department_rules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('department_id');
            $t->string('code', 20);
            $t->string('title', 191)->nullable();
            $t->text('rule_definition')->nullable();
            $t->text('validation')->nullable();
            $t->string('applies_at', 50)->nullable();
            $t->string('on_failure', 50)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        // The menu table the way live has it: `sub_institute_id` is a TEXT list (NULL, '', '6' or '5,99401,7'), and the sidebar's visibleToTenant() asks MySQL's FIND_IN_SET of it.
        // SQLite has no FIND_IN_SET: the function is given to the connection with MySQL's meaning (1-based place of the WHOLE item, 0 when absent, NULL for a NULL list), the way
        // OpenSupportMenuForTenant6Test does.
        DB::connection()->getPdo()->sqliteCreateFunction(
            'FIND_IN_SET',
            fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1),
            2
        );
        Schema::dropIfExists('tblmenumaster_g2g');
        Schema::create('tblmenumaster_g2g', function (Blueprint $t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->text('sub_institute_id')->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        $this->seedMenu();
        $this->loadProcessRoutes();
        $this->useFakeValidator();
        $this->useFakeEngine();
    }

    protected function tearDownProcessApiWorld(): void
    {
        Schema::dropIfExists('department_rules');
        $this->tearDownProcessWorld();
    }

    // ─── the menu ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * id => [menu_name, parent_id, level, access_link, status, sub_institute_id (text, as on live)]. The ids and links are the live ones.
     *
     * @return array<int, array{0: string, 1: int, 2: int, 3: string, 4: int, 5: ?string}>
     */
    protected function menuRows(): array
    {
        $om = '/module/organizational-management';
        $crm = '/module/crm';

        return [
            // level 1
            300 => ['Main Dashboard', 0, 1, '/dashboard', 1, null],
            1 => ['Organizational Management', 0, 1, $om, 1, null],
            199 => ['Sales & Marketing Intelligence', 0, 1, $crm, 1, null],
            2 => ['Capability Intelligence', 0, 1, '/module/capability-intelligence', 1, null],
            3 => ['Talent Management', 0, 1, '/module/talent-management', 1, null],
            4 => ['LMS', 0, 1, '/module/lms', 1, null],
            5 => ['HRIT Management', 0, 1, '/module/hrit-solutions', 1, null],
            6 => ['Reports', 0, 1, '/module/reports', 0, null],
            204 => ['Task Management', 0, 1, '/module/task-management', 1, null],
            186 => ['Agentic AI', 0, 1, '/module/agentic-ai', 1, null],
            456 => ['Support', 0, 1, '/module/crm/support', 1, (string) $this->T],

            // Organizational Management: the odd link first (`/organization/setup` is not under /module/)
            306 => ['Guided Setup', 1, 2, '/organization/setup', 1, null],
            7 => ['Organization Setup', 1, 2, $om . '/organization-setup', 1, null],
            8 => ['User Management', 1, 2, $om . '/user-management', 1, null],
            205 => ['Compliance & Discipline', 1, 2, $om . '/compliance-and-discipline', 1, null],
            304 => ['Readiness Gates', 1, 2, $om . '/readiness-gates', 1, null],
            9001 => ['Retired screen', 1, 2, $om . '/retired', 0, null],                       // status 0: never offered
            13 => ['Department Management', 7, 3, self::DEPARTMENT_MANAGEMENT, 1, null],          // level 3: a screen, not a place

            // Sales & Marketing: three links that never lived under /module/; and five children whose tenant column is '' (everybody's), as measured on live tenant 6
            439 => ['Command Center', 199, 2, '/gtm/command-center', 1, null],
            488 => ['Signal Review', 199, 2, '/signal-review', 1, null],
            438 => ['GTM', 199, 2, '/gtm', 1, null],
            435 => ['Contacts', 199, 2, $crm . '/marketing/contacts', 1, ''],
            200 => ['Marketing', 199, 2, $crm . '/marketing', 1, null],
            446 => ['Sales', 199, 2, $crm . '/sales', 1, ''],
            449 => ['Products', 199, 2, $crm . '/sales/products', 1, ''],
            450 => ['Services', 199, 2, $crm . '/sales/services', 1, ''],
            472 => ['Price Books', 199, 2, $crm . '/sales/price-books', 1, ''],

            93 => ['Attendance Management', 5, 2, '/module/hrit-solutions/attendance-management', 1, null],
            94 => ['Leave management', 5, 2, '/module/hrit-solutions/leave-management', 1, null],
            490 => ['Expense Management', 5, 2, '/module/hrit-solutions/expense-management', 1, null],
            47 => ['Recruitment', 3, 2, '/module/talent-management/recruitment', 1, null],
            48 => ['Onboarding', 3, 2, '/module/talent-management/onboarding', 1, null],
            74 => ['Learn', 4, 2, '/module/lms/learning', 1, null],
            76 => ['Administration', 4, 2, '/module/lms/administration', 1, null],
            504 => ['Capability Model', 2, 2, '/module/capability-intelligence/capability-model', 1, null],
            210 => ['Task Management Dashboard', 204, 2, '/module/task-management/task-management-dashboard', 1, null],
            211 => ['My Tasks', 204, 2, '/module/task-management/my-tasks', 1, null],
            222 => ['Administration', 204, 2, '', 1, null],                                       // an empty link
            194 => ['Agentic Library', 186, 2, '/module/agentic-ai/agentic-library', 1, null],
            // Support is ONE organisation's own module (its row says that organisation's id), and its nine children say '' (everybody's): the shape that the
            // "NULL or my id" rule lost, taking Support out of the list altogether.
            457 => ['Tickets', 456, 2, '/module/crm/support/tickets', 1, ''],
            458 => ['FAQ', 456, 2, '/module/crm/support/faq', 1, ''],
            459 => ['Service Contracts', 456, 2, '/module/crm/support/service-contracts', 1, ''],
            460 => ['Assets', 456, 2, '/module/crm/support/assets', 1, ''],
            461 => ['SMS Notifier', 456, 2, '/module/crm/support/sms-notifier', 1, ''],
            462 => ['Contacts', 456, 2, '/module/crm/support/contacts', 1, ''],
            463 => ['Organizations', 456, 2, '/module/crm/support/organizations', 1, ''],
            470 => ['Email Templates', 456, 2, '/module/crm/support/email-templates', 1, ''],
            471 => ['Reports', 456, 2, '/module/crm/support/reports', 1, ''],

            // hidden plumbing: the module rows of rights, Event Bus, Platform Administration, and the Process builder's own row. Never places.
            312 => ['Platform Services', 1, 2, self::ORG, 0, null],
            317 => ['Platform Services', 5, 2, self::HRMS, 0, null],
            327 => ['Platform Services', 4, 2, self::LMS, 0, null],
            441 => ['Platform Services', 199, 2, self::CRM, 0, null],
            402 => ['Event Bus', 1, 2, '/platform-services/event-bus', 0, null],
            405 => ['Platform Administration', 1, 2, '/platform-services', 0, null],
            514 => ['Process builder', 1, 2, self::ADD_PROCESS, 0, null],
            // a status-1 row under /platform-services: the plumbing rule keeps it out even when somebody makes it visible
            9002 => ['Stray platform row', 1, 2, '/platform-services/stray', 1, null],
        ];
    }

    private function seedMenu(): void
    {
        foreach ($this->menuRows() as $id => [$name, $parent, $level, $link, $status, $tenant]) {
            DB::table('tblmenumaster_g2g')->insert([
                'id' => $id, 'menu_name' => $name, 'parent_id' => $parent, 'level' => $level, 'access_link' => $link, 'status' => $status,
                'sub_institute_id' => $tenant, 'sort_order' => $id === 300 ? 0 : $id,
            ]);
        }

        // "Switched on" = the organisation's Administrator profile holds View on the module row.
        foreach ([1, 199, 2, 3, 4, 5, 204, 186, 456] as $menuId) {
            DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => $this->T, 'menu_id' => $menuId, 'profile_id' => 9652, 'can_view' => 1]);
        }
        foreach ([1, 4] as $menuId) {
            DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => $this->OTHER_T, 'menu_id' => $menuId, 'profile_id' => self::OTHER_ADMIN_PROFILE, 'can_view' => 1]);
        }
    }

    // ─── routes, people, calls ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Load routes/process.php unless the application already has it (the lead adds the `require` to routes/platform.php: after that this does nothing). */
    protected function loadProcessRoutes(): void
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if ($route->uri() === 'api/platform/process-builder/catalog') {
                return;
            }
        }
        require base_path('routes/process.php');
        app('router')->getRoutes()->refreshNameLookups();
        app('router')->getRoutes()->refreshActionLookups();
    }

    /**
     * A person of an organisation with a role and EXACTLY the rights named (menu access_link => verbs). Returns their ids and a bearer header.
     *
     * @param  array<string, list<string>>  $rights
     * @param  array<string, mixed>  $over  columns of tbluser
     * @return array{id: int, profile: int, h: array<string, string>}
     */
    protected function makePerson(string $first, string $roleKey = 'employee', array $rights = [], ?int $tenant = null, array $over = []): array
    {
        $tenant ??= $this->T;
        $profile = $this->nextProfile++;
        DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'name' => 'Profile ' . $profile, 'role_key' => $roleKey, 'sub_institute_id' => $tenant]);
        foreach ($rights as $link => $verbs) {
            DB::table('tblgroupwise_rights_g2g')->insert(
                ['sub_institute_id' => $tenant, 'menu_id' => (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id'), 'profile_id' => $profile]
                + array_combine(array_map(fn ($v) => "can_{$v}", $verbs), array_fill(0, count($verbs), 1))
            );
        }
        $id = (int) DB::table('tbluser')->insertGetId($over + ['user_name' => strtolower($first) . $profile, 'first_name' => $first, 'last_name' => 'Tester', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1]);

        return ['id' => $id, 'profile' => $profile, 'h' => ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken]];
    }

    /** An administrator who holds every right on every kind of row. */
    protected function makeAdmin(?int $tenant = null): array
    {
        $rights = [self::ADD_PROCESS => self::ALL, self::DEPARTMENT_MANAGEMENT => self::ALL, self::LMS => self::ALL, self::HRMS => self::ALL, self::CRM => self::ALL, self::ORG => self::ALL];

        return $this->makePerson('Admin', 'administrator', $rights, $tenant);
    }

    /** @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    protected function callApi(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, self::BASE . $path, $body);
    }

    // ─── fakes for track A ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    protected function useFakeValidator(): FakeProcessGraphValidator
    {
        $this->validator = new FakeProcessGraphValidator();
        $this->app->instance(GraphValidator::class, $this->validator);

        return $this->validator;
    }

    protected function useFakeEngine(): FakeProcessRunEngine
    {
        $this->engine = new FakeProcessRunEngine();
        $this->app->instance(ProcessRunEngine::class, $this->engine);

        return $this->engine;
    }

    /** Take the fake validator away: the container makes the real one (track A's GraphValidator) when asked. */
    protected function useRealValidator(): void
    {
        $this->app->forgetInstance(GraphValidator::class);
    }

    /** Take the fake engine away: the container makes the real one (track A's ProcessRunEngine) when asked. */
    protected function useRealEngine(): void
    {
        $this->app->forgetInstance(ProcessRunEngine::class);
    }

    /** Skip the calling test while track A's validator is still the lead's skeleton (it refuses to guess). Otherwise bind the real one. */
    protected function realValidatorOrSkip(): GraphValidator
    {
        $real = new GraphValidator();
        try {
            $real->validate([], [], 'department');
        } catch (\LogicException $e) {
            $this->markTestSkipped('Needs track A: GraphValidator is still the skeleton (' . $e->getMessage() . ')');
        }
        $this->app->instance(GraphValidator::class, $real);

        return $real;
    }

    // ─── rows straight into the tables ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A department.
     *
     * @return int the id
     */
    protected function makeDepartment(string $name = 'Operations', ?int $head = null, ?int $tenant = null): int
    {
        return (int) DB::table('hrms_departments')->insertGetId(['department' => $name, 'sub_institute_id' => $tenant ?? $this->T, 'head_user_id' => $head]);
    }

    /**
     * A process with a small graph (Start, one task given to `$assignee`, End), as a draft unless told otherwise. `$over` sets columns of the process row.
     *
     * @param  array<string, mixed>  $over
     */
    protected function makeProcess(array $over = [], ?int $assignee = null, bool $withGraph = true): int
    {
        $tenant = (int) ($over['sub_institute_id'] ?? $this->T);
        $id = (int) DB::table('department_processes')->insertGetId($over + [
            'department_id' => 0, 'sub_institute_id' => $tenant, 'name' => 'Process ' . Str::random(4), 'code' => null, 'category' => null, 'description' => null,
            'status' => 'draft', 'current_version' => 0, 'trigger_type' => 'manual', 'scope_type' => 'organization', 'module_key' => null, 'submodule_key' => null,
            'module_label' => null, 'submodule_label' => null, 'start_policy' => 'builders', 'is_template' => 0, 'legacy_ref' => null,
            'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($withGraph) {
            $this->makeGraph($id, $tenant, $assignee ?? $this->ann);
        }

        return $id;
    }

    /**
     * Start -> "Do the work" (a task for `$assignee`) -> End. Returns the three node keys.
     *
     * @return array{start: string, work: string, end: string}
     */
    protected function makeGraph(int $processId, int $tenant, int $assignee): array
    {
        $keys = ['start' => (string) Str::uuid(), 'work' => (string) Str::uuid(), 'end' => (string) Str::uuid()];
        $rows = [
            ['start', 'start', 'Start', null, null],
            ['work', 'task', 'Do the work', 'specific_user', (string) $assignee],
            ['end', 'end', 'Done', null, null],
        ];
        foreach ($rows as $y => [$k, $type, $title, $aType, $aValue]) {
            DB::table('department_process_steps')->insert([
                'process_id' => $processId, 'sub_institute_id' => $tenant, 'node_key' => $keys[$k], 'step_type' => $type, 'title' => $title,
                'assignee_type' => $aType, 'assignee_value' => $aValue, 'sla_value' => $type === 'task' ? 2 : null, 'sla_unit' => $type === 'task' ? 'days' : null,
                'is_required' => 1, 'position_x' => 0, 'position_y' => $y * 120, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach ([['start', 'work'], ['work', 'end']] as $i => [$a, $b]) {
            DB::table('department_process_edges')->insert([
                'process_id' => $processId, 'sub_institute_id' => $tenant, 'source_node_key' => $keys[$a], 'target_node_key' => $keys[$b], 'order' => $i,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $keys;
    }

    /** Publish a process the way the old code did, so it is at version `$version` with a real snapshot. */
    protected function makePublished(int $processId, int $version = 1): void
    {
        $process = DB::table('department_processes')->where('id', $processId)->first();
        [$json] = Snapshot::encode($process);
        DB::table('department_process_versions')->insert([
            'process_id' => $processId, 'sub_institute_id' => $process->sub_institute_id, 'version_number' => $version, 'snapshot' => $json,
            'published_by' => $this->admin, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('department_processes')->where('id', $processId)->update(['status' => 'active', 'current_version' => $version]);
    }

    /**
     * A running run of a published process, with the run step of `$openNode` open (in progress, with `$assignee`) and every step before it completed.
     *
     * @param  array<string, mixed>  $over  columns of the run
     * @return array{run: int, steps: array<string, int>}  the run id and the run-step ids by node key
     */
    protected function makeRun(int $processId, ?string $openNode = null, ?int $assignee = null, array $over = []): array
    {
        $process = DB::table('department_processes')->where('id', $processId)->first();
        $version = DB::table('department_process_versions')->where('process_id', $processId)->where('version_number', $process->current_version)->first();
        $snapshot = Snapshot::decode($version->snapshot);

        $run = (int) DB::table('department_process_runs')->insertGetId($over + [
            'process_id' => $processId, 'process_version' => (int) $process->current_version, 'department_id' => (int) $process->department_id,
            'sub_institute_id' => $process->sub_institute_id, 'scope_type' => $process->scope_type, 'module_key' => $process->module_key, 'submodule_key' => $process->submodule_key,
            'name' => $process->name, 'status' => 'running', 'current_step_node_keys' => json_encode([]), 'context' => json_encode([]),
            'started_by' => $this->dan, 'started_at' => now(), 'created_by' => $this->dan, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $steps = [];
        foreach ($snapshot['steps'] as $step) {
            $isOpen = $openNode !== null && $step['node_key'] === $openNode;
            if ($openNode === null && $step['step_type'] !== 'start') {
                break;
            }
            $steps[$step['node_key']] = (int) DB::table('department_process_run_steps')->insertGetId([
                'run_id' => $run, 'sub_institute_id' => $process->sub_institute_id, 'step_node_key' => $step['node_key'], 'step_title_snapshot' => $step['title'],
                'step_type_snapshot' => $step['step_type'], 'assignee_user_id' => $isOpen ? $assignee : null, 'status' => $isOpen ? 'in_progress' : 'completed',
                'started_at' => now(), 'completed_at' => $isOpen ? null : now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($isOpen) {
                break;
            }
        }

        return ['run' => $run, 'steps' => $steps];
    }

    /** @param  array<string, mixed>  $over */
    protected function makeStep(int $processId, string $type, string $title, array $over = []): string
    {
        $key = (string) Str::uuid();
        DB::table('department_process_steps')->insert($over + [
            'process_id' => $processId, 'sub_institute_id' => $this->T, 'node_key' => $key, 'step_type' => $type, 'title' => $title, 'is_required' => 1,
            'position_x' => 0, 'position_y' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $key;
    }

    /** A step in the wire shape the API takes. @param array<string, mixed> $over */
    protected function wireStep(string $key, string $type, string $title, array $over = []): array
    {
        return GraphShape::step(['node_key' => $key, 'step_type' => $type, 'title' => $title] + $over);
    }
}

/**
 * Stands in for track A's GraphValidator while it is a skeleton. Knows a SMALL subset of the real rules (a start, an end, a person for a task or an approval), enough for the
 * API's tests to see a graph with and without problems; the real rules are track A's to prove. Records what it was asked.
 */
final class FakeProcessGraphValidator extends GraphValidator
{
    /** @var list<array{steps: int, edges: int, scope: string}> */
    public array $calls = [];

    /** @var list<Problem> problems to add whatever the graph says */
    public array $extra = [];

    public function validate(array $steps, array $edges, string $scope = 'department'): array
    {
        $this->calls[] = ['steps' => count($steps), 'edges' => count($edges), 'scope' => $scope];
        $rows = array_map(fn ($s) => (array) $s, $steps);

        $problems = [];
        if ($rows === []) {
            return array_merge([new Problem('empty', null, 'Add at least a Start and an End step before publishing.')], $this->extra);
        }
        $starts = array_filter($rows, fn (array $s) => $s['step_type'] === 'start');
        if (count($starts) === 0) {
            $problems[] = new Problem('no_start', null, 'A process needs a Start.');
        } elseif (count($starts) > 1) {
            $problems[] = new Problem('many_starts', null, 'A process can have only one Start.');
        }
        if (count(array_filter($rows, fn (array $s) => $s['step_type'] === 'end')) === 0) {
            $problems[] = new Problem('no_end', null, 'A process needs an End.');
        }
        foreach ($rows as $s) {
            if (in_array($s['step_type'], ['task', 'approval'], true) && empty($s['assignee_type'])) {
                $problems[] = new Problem('no_assignee', $s['node_key'], '"' . $s['title'] . '" needs somebody to do it.');
            }
        }

        return array_merge($problems, $this->extra);
    }
}

/**
 * Stands in for track A's ProcessRunEngine while it is a skeleton. Every action records its arguments and answers with a `RunResult`; `after` (if set) runs once the call is
 * recorded, so a test can make the world look as the real engine would have left it. `start` writes a bare run row (the real one also activates the first step) and honours
 * `start_key`, so the idempotency the API relies on is observable.
 */
final class FakeProcessRunEngine extends ProcessRunEngine
{
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $calls = [];

    public ?\Closure $after = null;

    /** @return array<string, mixed>|null the arguments of the last call to `$method` */
    public function last(string $method): ?array
    {
        foreach (array_reverse($this->calls) as [$name, $args]) {
            if ($name === $method) {
                return $args;
            }
        }

        return null;
    }

    public function start(object $process, ProcessCaller $by, array $input, ?string $syearHint = null): int
    {
        $this->calls[] = ['start', ['process' => (int) $process->id, 'by' => $by, 'input' => $input, 'syear' => $syearHint]];

        if (($input['start_key'] ?? null) !== null) {
            $existing = DB::table('department_process_runs')->where('sub_institute_id', $process->sub_institute_id)->where('start_key', $input['start_key'])->value('id');
            if ($existing !== null) {
                return (int) $existing;
            }
        }

        $run = (int) DB::table('department_process_runs')->insertGetId([
            'process_id' => $process->id, 'process_version' => (int) $process->current_version, 'department_id' => (int) $process->department_id,
            'sub_institute_id' => $process->sub_institute_id, 'scope_type' => $process->scope_type, 'module_key' => $process->module_key, 'submodule_key' => $process->submodule_key,
            'subject_type' => $input['subject_type'] ?? null, 'subject_id' => $input['subject_id'] ?? null, 'subject_label' => $input['subject_label'] ?? null,
            'name' => $input['name'] ?? $process->name, 'status' => 'running', 'current_step_node_keys' => json_encode([]), 'context' => json_encode($input['context'] ?? []),
            'syear' => $syearHint, 'start_key' => $input['start_key'] ?? null, 'started_by' => $by->userId, 'started_at' => now(), 'created_by' => $by->userId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->afterCall();

        return $run;
    }

    public function completeStep(int $tenant, int $run, string $node, ProcessCaller $by, ?string $outcome = null, ?string $notes = null, ?string $overrideReason = null): RunResult
    {
        return $this->record('completeStep', compact('tenant', 'run', 'node', 'by', 'outcome', 'notes', 'overrideReason'), $run);
    }

    public function skipStep(int $tenant, int $run, string $node, ProcessCaller $by): RunResult
    {
        return $this->record('skipStep', compact('tenant', 'run', 'node', 'by'), $run);
    }

    public function claimStep(int $tenant, int $run, string $node, ProcessCaller $by): RunResult
    {
        return $this->record('claimStep', compact('tenant', 'run', 'node', 'by'), $run);
    }

    public function reassignStep(int $tenant, int $run, string $node, ProcessCaller $by, int $userId, ?string $reason = null): RunResult
    {
        return $this->record('reassignStep', compact('tenant', 'run', 'node', 'by', 'userId', 'reason'), $run);
    }

    public function cancelRun(int $tenant, int $run, ProcessCaller $by, ?string $reason = null): RunResult
    {
        return $this->record('cancelRun', compact('tenant', 'run', 'by', 'reason'), $run);
    }

    /** @param  array<string, mixed>  $args */
    private function record(string $method, array $args, int $run): RunResult
    {
        $this->calls[] = [$method, $args];
        $this->afterCall();

        return new RunResult($run, 'running');
    }

    private function afterCall(): void
    {
        if ($this->after !== null) {
            ($this->after)();
        }
    }
}
