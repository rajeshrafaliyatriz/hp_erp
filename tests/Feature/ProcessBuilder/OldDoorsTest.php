<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Authority\Actor;
use App\Domain\Process\Authority\OldDoors;
use App\Domain\Process\Authority\ProcessScopeAuthority;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The OLD Department process routes answer to the Process builder's rights (finding PB-35, CONTRACT.md sections 3, 5 and 6; the brief is `briefs/D-old-doors.md`).
 *
 * `/api/department-processes*` and `/api/department-process-runs*` used to check a token and an organisation and nothing else, so anybody signed in could make, change, publish
 * and delete a department's processes, and cancel or skip the steps of any department's run, by calling the old addresses directly. The new rights were decoration while that
 * door stood open. Here every verb of the old routes is walked by every kind of person, the same way `RouteGateTest` walks the new API:
 *
 *   the definition routes   one right per verb, from the Process builder's own row OR the Department Management row (a view-only holder never writes)
 *   starting a run          token only, but a process that only builders may start is refused to everybody else
 *   a run                   what a person has no part in is "not found"; cancel is for those who manage it; skip is for the step's own person; claim is for the role; completing
 *                           a step that is somebody else's needs a reason
 *
 * Every refusal keeps the old routes' `{status: 0, message}`; the gate's own refusal is the middleware's `{status: false, message}`.
 */
class OldDoorsTest extends TestCase
{
    use ProcessEngineScenarios;

    private const ADD_PROCESS = '/platform-services/add-process';

    private const DEPARTMENT = '/module/organizational-management/organization-setup/department-management';

    private const ALL = ['view', 'add', 'edit', 'delete'];

    /** What the `platformright` middleware says when the first door is shut. */
    private const GATE_REFUSAL = 'Your role does not have access to this screen.';

    private const GATE = 'platformright:/platform-services/add-process|/module/organizational-management/organization-setup/department-management,';

    /** "METHOD uri" (below `api/`) => the verb of its gate, or 'token' for a route with none. */
    private const ROUTES = [
        'GET department-processes/templates' => 'view',
        'POST department-processes/convert-source' => 'edit',
        'GET department-processes' => 'view',
        'POST department-processes' => 'add',
        'GET department-processes/{id}' => 'view',
        'PUT department-processes/{id}' => 'edit',
        'DELETE department-processes/{id}' => 'delete',
        'POST department-processes/{id}/duplicate' => 'add',
        'PUT department-processes/{id}/canvas' => 'edit',
        'POST department-processes/{id}/publish' => 'edit',
        'GET department-processes/{id}/history' => 'view',
        'POST department-processes/{id}/history/{version}/restore' => 'edit',
        'POST department-processes/{id}/tasks/publish' => 'edit',
        'GET department-processes/{id}/runs' => 'view',
        'POST department-processes/{id}/runs' => 'token',
        'GET department-process-runs' => 'token',
        'GET department-process-runs/{id}' => 'token',
        'POST department-process-runs/{id}/cancel' => 'token',
        'POST department-process-runs/{id}/steps/{nodeKey}/claim' => 'token',
        'POST department-process-runs/{id}/steps/{nodeKey}/complete' => 'token',
        'POST department-process-runs/{id}/steps/{nodeKey}/skip' => 'token',
    ];

    /** Profile ids no other test uses: RoleKey remembers a profile's role for the life of the process. */
    private int $nextProfile = 9910;

    protected int $deptHolder;      // holds Department Management, every verb

    protected int $builder;         // holds the Process builder's own row, every verb

    protected int $viewerDept;      // View on Department Management and nothing else

    protected int $viewerBuilder;   // View on the Process builder's row and nothing else

    protected int $adder;           // Add on Department Management (and View, to be seen)

    protected int $editor;          // Edit on Department Management (and View)

    protected int $stranger;        // an administrator of ANOTHER organisation, holding every verb on both rows there

    protected int $financeDept;     // a department of this organisation whose head holds no right at all

    protected int $hector;          // that head

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessScenarios();
        RoleKey::flushCache();

        $this->deptHolder = $this->holder('Dee', [self::DEPARTMENT => self::ALL]);
        $this->builder = $this->holder('Bea', [self::ADD_PROCESS => self::ALL]);
        $this->viewerDept = $this->holder('Vera', [self::DEPARTMENT => ['view']]);
        $this->viewerBuilder = $this->holder('Vic', [self::ADD_PROCESS => ['view']]);
        $this->adder = $this->holder('Adam', [self::DEPARTMENT => ['view', 'add']]);
        $this->editor = $this->holder('Edna', [self::DEPARTMENT => ['view', 'edit']]);
        $this->stranger = $this->holder('Oscar', [self::ADD_PROCESS => self::ALL, self::DEPARTMENT => self::ALL], 'administrator', $this->OTHER_T);

        $this->hector = $this->holder('Hector');
        $this->financeDept = (int) DB::table('hrms_departments')->insertGetId(['department' => 'Finance', 'sub_institute_id' => $this->T, 'head_user_id' => $this->hector]);
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessScenarios();
        parent::tearDown();
    }

    // ─── the people and what they are given ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A person of an organisation with a profile of their own and EXACTLY the rights named (menu access_link => verbs). The rows themselves are the world's (ProcessEngineScenarios).
     *
     * @param  array<string, list<string>>  $rights
     */
    private function holder(string $first, array $rights = [], string $roleKey = 'employee', ?int $tenant = null): int
    {
        $tenant ??= $this->T;
        $profile = $this->nextProfile++;
        DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'name' => 'Profile ' . $profile, 'role_key' => $roleKey]);
        foreach ($rights as $link => $verbs) {
            DB::table('tblgroupwise_rights_g2g')->insert(
                ['sub_institute_id' => $tenant, 'menu_id' => (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id'), 'profile_id' => $profile]
                + array_combine(array_map(fn ($v) => "can_{$v}", $verbs), array_fill(0, count($verbs), 1))
            );
        }

        return $this->person($first, 'Tester', $profile, $tenant);
    }

    // ─── the route table ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, \Illuminate\Routing\Route> */
    private function routes(): array
    {
        $found = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#^api/department-process(es|-runs)(/|$)#', $uri)) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $found[$method . ' ' . substr($uri, strlen('api/'))] = $route;
                }
            }
        }
        ksort($found);

        return $found;
    }

    private function gateOf(\Illuminate\Routing\Route $route): ?string
    {
        return collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'platformright:'));
    }

    public function test_every_old_route_exists_and_none_more(): void
    {
        $expected = array_keys(self::ROUTES);
        sort($expected);

        $this->assertSame($expected, array_keys($this->routes()), 'a route nobody listed is a route nobody gated');
    }

    public function test_every_definition_route_asks_for_the_right_of_its_own_verb_and_a_run_route_asks_for_none(): void
    {
        foreach ($this->routes() as $name => $route) {
            $gate = $this->gateOf($route);
            $expected = self::ROUTES[$name];

            if ($expected === 'token') {
                $this->assertNull($gate, "{$name} is for the people who do the work: no menu right gates it (what a person may do is decided inside the controller)");

                continue;
            }
            $this->assertSame(self::GATE . $expected, $gate, "{$name}: one verb, and the two rows that cover a department's processes");
        }
    }

    public function test_the_gate_is_the_one_the_brief_gives_two_rows_and_never_a_module_row(): void
    {
        foreach (self::ALL as $verb) {
            $this->assertSame(self::GATE . $verb, OldDoors::gate($verb));
        }
        $this->assertStringNotContainsString('workflow', OldDoors::gate('view'), 'these routes reach a department only: no module row opens them');
        $this->assertStringNotContainsString('{module}', OldDoors::gate('view'));

        // and it names the same rows the authority names
        $this->assertSame(ProcessScopeAuthority::ADD_PROCESS_LINK, self::ADD_PROCESS);
        $this->assertSame(ProcessScopeAuthority::DEPARTMENT_LINK, self::DEPARTMENT);
    }

    public function test_no_old_route_is_open_to_somebody_with_no_token(): void
    {
        foreach (array_keys(self::ROUTES) as $name) {
            [$method, $uri] = explode(' ', $name, 2);
            $this->flushHeaders();

            $this->json($method, '/api/' . str_replace(['{id}', '{version}', '{nodeKey}'], ['1', '1', 'n-a'], $uri))->assertStatus(401);
        }
    }

    // ─── the definition routes: one right per verb ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The calls of the definition routes, one per route (the names `definitionCall` knows). */
    private const CALLS = [
        'templates', 'convert-source', 'list', 'make', 'show', 'rename', 'delete', 'duplicate', 'canvas', 'publish', 'history', 'restore', 'publish tasks', 'runs of a process',
    ];

    /**
     * One call, against FRESH processes made for it (so one call's effect cannot hide or fake the next one's): [verb, method, uri, body, status when allowed].
     *
     * @return array{0: string, 1: string, 2: string, 3: array<string, mixed>, 4: int}
     */
    private function definitionCall(string $name): array
    {
        $dept = $this->deptId;

        return match ($name) {
            'templates' => ['view', 'GET', 'department-processes/templates', [], 200],
            'convert-source' => ['edit', 'POST', 'department-processes/convert-source', ['department_id' => $dept, 'source_text' => "1. Collect the form (HR)\n2. Check it (Finance)"], 200],
            'list' => ['view', 'GET', "department-processes?department_id={$dept}", [], 200],
            'make' => ['add', 'POST', 'department-processes', ['department_id' => $dept, 'name' => 'Made through the old door'], 201],
            'show' => ['view', 'GET', 'department-processes/' . $this->publishedOne(), [], 200],
            'rename' => ['edit', 'PUT', 'department-processes/' . $this->oneStepProcess(), ['name' => 'Renamed through the old door'], 200],
            'delete' => ['delete', 'DELETE', 'department-processes/' . $this->oneStepProcess(), [], 200],
            'duplicate' => ['add', 'POST', 'department-processes/' . $this->publishedOne() . '/duplicate', [], 201],
            'canvas' => ['edit', 'PUT', 'department-processes/' . $this->oneStepProcess() . '/canvas', ['steps' => [], 'edges' => []], 200],
            'publish' => ['edit', 'POST', 'department-processes/' . $this->oneStepProcess() . '/publish', [], 200],
            'history' => ['view', 'GET', 'department-processes/' . $this->publishedOne() . '/history', [], 200],
            'restore' => ['edit', 'POST', 'department-processes/' . $this->publishedOne() . '/history/1/restore', [], 200],
            'publish tasks' => ['edit', 'POST', 'department-processes/' . $this->publishedOne() . '/tasks/publish', ['assignments' => ['no-such-task' => $this->ann]], 200],
            'runs of a process' => $this->runsOfAProcessCall(),
        };
    }

    /** @return array{0: string, 1: string, 2: string, 3: array<string, mixed>, 4: int} */
    private function runsOfAProcessCall(): array
    {
        $id = $this->publishedOne();

        return ['view', 'GET', "department-processes/{$id}/runs?process_id={$id}", [], 200];
    }

    private function publishedOne(): int
    {
        return $this->publishedDirectly($this->oneStepProcess(['name' => 'Published one']));
    }

    /** @return array<string, mixed> everything a definition call could change, as it stands */
    private function definitionState(): array
    {
        return [
            'processes' => DB::table('department_processes')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'steps' => DB::table('department_process_steps')->count(),
            'edges' => DB::table('department_process_edges')->count(),
            'versions' => DB::table('department_process_versions')->count(),
            'tasks' => DB::table('task')->count(),
            'drafts' => DB::table('department_process_task_drafts')->count(),
        ];
    }

    private function gateRefused(TestResponse $response): bool
    {
        return $response->status() === 403 && $response->json('message') === self::GATE_REFUSAL;
    }

    /**
     * Every definition route as `$person`: the verbs they hold get the answer the route has always given; every other verb is refused at the gate, with nothing read or written.
     *
     * @param  list<string>  $holds
     */
    private function walk(string $who, int $person, array $holds): void
    {
        foreach (self::CALLS as $name) {
            [$verb, $method, $uri, $body, $ok] = $this->definitionCall($name);
            $before = $this->definitionState();

            $response = $this->req($method, $uri, $person, $body);

            if (in_array($verb, $holds, true)) {
                $this->assertSame($ok, $response->status(), "{$who}, {$name} ({$verb}): let through, and answered as it always did");
                $this->assertFalse($this->gateRefused($response), "{$who}, {$name}");
            } else {
                $this->assertTrue($this->gateRefused($response), "{$who}, {$name} ({$verb}): must be refused at the gate, not by what the controller finds (status {$response->status()})");
                $this->assertFalse((bool) $response->json('status'), "{$who}, {$name}: the refusal says it did not work");
                $this->assertSame($before, $this->definitionState(), "{$who}, {$name}: nothing was read into a change");
            }
        }
    }

    public function test_an_administrator_walks_through_every_definition_route(): void
    {
        $this->walk('an administrator', $this->admin, self::ALL);
    }

    public function test_the_holder_of_department_management_walks_through_every_definition_route(): void
    {
        $this->walk('the holder of Department Management', $this->deptHolder, self::ALL);
    }

    public function test_the_holder_of_the_process_builder_row_walks_through_every_definition_route(): void
    {
        $this->walk('the holder of the Process builder row', $this->builder, self::ALL);
    }

    public function test_a_view_only_holder_reads_and_never_writes_on_either_row(): void
    {
        $this->walk('view only on Department Management', $this->viewerDept, ['view']);
        $this->walk('view only on the Process builder row', $this->viewerBuilder, ['view']);
    }

    public function test_a_holder_of_one_write_verb_is_let_through_for_that_verb_only(): void
    {
        $this->walk('add (and view) on Department Management', $this->adder, ['view', 'add']);
        $this->walk('edit (and view) on Department Management', $this->editor, ['view', 'edit']);
    }

    public function test_a_plain_employee_the_head_of_a_department_and_a_person_of_another_organisation_with_no_right_are_refused_everywhere(): void
    {
        $this->walk('a plain employee', $this->bob, []);
        $this->walk('the head of a department, holding no right', $this->hector, []);
        $this->walk('a person of another organisation, holding no right', $this->olive, []);
    }

    public function test_a_person_of_another_organisation_with_every_right_still_finds_this_organisations_processes_not_found(): void
    {
        foreach (self::CALLS as $name) {
            [, $method, $uri, $body] = $this->definitionCall($name);
            $before = $this->definitionState();

            $response = $this->req($method, $uri, $this->stranger, $body);

            // the gate lets them through (they hold the rows in THEIR organisation); the lookup, which is by the token's own organisation, finds nothing of ours
            $this->assertFalse($this->gateRefused($response), $name);
            if ($name === 'templates') {
                $response->assertOk();   // a fixture of the product, the same for everybody
            } elseif ($name === 'runs of a process') {
                $this->assertSame([], $response->assertOk()->json('data'), $name);   // a list: theirs is empty
            } else {
                $response->assertNotFound();
            }
            $this->assertSame($before, $this->definitionState(), "{$name}: not one thing of ours was changed");
        }
    }

    // ─── starting a run ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function startsAs(int $person, int $process): TestResponse
    {
        return $this->req('POST', "department-processes/{$process}/runs", $person);
    }

    public function test_a_process_that_anybody_may_start_is_started_by_a_plain_employee_as_always(): void
    {
        $p = $this->publishedDirectly($this->oneStepProcess(['start_policy' => 'everyone']));

        $this->startsAs($this->bob, $p)->assertCreated()->assertJsonPath('status', 1)->assertJsonPath('message', 'Process run started.');
        $this->startsAs($this->hector, $p)->assertCreated();
        $this->assertSame(2, DB::table('department_process_runs')->count());
    }

    public function test_a_process_only_builders_may_start_is_refused_to_everybody_else_and_starts_nothing(): void
    {
        $p = $this->publishedDirectly($this->oneStepProcess(['start_policy' => 'builders']));
        $sentence = 'Only the people who build processes can start this one.';

        foreach (['a plain employee' => $this->bob, 'the step\'s own person' => $this->ann, 'view only on Department Management' => $this->viewerDept,
            'view only on the Process builder row' => $this->viewerBuilder, 'the head of ANOTHER department' => $this->hector] as $who => $person) {
            $this->startsAs($person, $p)->assertForbidden()->assertExactJson(['status' => 0, 'message' => $sentence]);
        }
        $this->assertSame(0, DB::table('department_process_runs')->count(), 'nothing was started');
        $this->assertSame([], $this->tasks(), 'and no task was raised');

        // the people who build, or run the department, start it
        $head = $this->holder('Harriet');
        DB::table('hrms_departments')->where('id', $this->deptId)->update(['head_user_id' => $head]);
        foreach (['an administrator' => $this->admin, 'the holder of Department Management' => $this->deptHolder, 'the holder of the Process builder row' => $this->builder,
            'add on Department Management' => $this->adder, 'edit on Department Management' => $this->editor, 'the head of its department' => $head] as $who => $person) {
            $this->startsAs($person, $p)->assertCreated();
        }
        $this->assertSame(6, DB::table('department_process_runs')->count());
    }

    public function test_the_state_of_a_process_is_told_before_the_right_to_start_it(): void
    {
        $draft = $this->oneStepProcess(['start_policy' => 'builders']);
        $archived = $this->publishedDirectly($this->oneStepProcess(['start_policy' => 'builders']));
        DB::table('department_processes')->where('id', $archived)->update(['status' => 'archived']);

        // the old sentence for a process that is not published: nobody could start it, so a person who may not is told what everybody is told
        $this->startsAs($this->bob, $draft)->assertStatus(422)->assertJsonPath('message', 'Publish the process before starting a run.');
        $this->startsAs($this->bob, $archived)->assertStatus(422)->assertJsonPath('message', 'Publish the process before starting a run.');
        $this->startsAs($this->olive, $draft)->assertNotFound()->assertJsonPath('message', 'Process not found');
    }

    // ─── what a person may see of a run ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Two runs: People's (started by Dan, the step is Ann's) and Finance's (started by Cat, the step is Cat's own; its head holds no right).
     *
     * @return array{people: int, finance: int}
     */
    private function twoRuns(): array
    {
        return [
            'people' => $this->aRun($this->dan, $this->ann, $this->deptId)['run'],
            'finance' => $this->aRun($this->cat, $this->cat, $this->financeDept)['run'],
        ];
    }

    /**
     * A published process of a department with one person step, and a run of it.
     *
     * @param  array<string, mixed>  $stepExtra
     * @param  array<string, mixed>  $processOver
     * @return array{process: int, run: int}
     */
    private function aRun(int $starter, int $assignee, int $department, array $stepExtra = [], array $processOver = [], array $assigned = []): array
    {
        $assigned = $assigned ?: ['specific_user', $assignee];
        $p = $this->publishedDirectly($this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Do the work', $assigned, $stepExtra), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end']],
            ['department_id' => $department] + $processOver
        ));

        return ['process' => $p, 'run' => $this->startRun($p, $starter)];
    }

    /** @return array<string, array{0: int, 1: bool, 2: bool}> who => [person, sees People's run, sees Finance's run] */
    private function whoSees(): array
    {
        return [
            'the person who started it (Dan, People)' => [$this->dan, true, false],
            'the person who started the other (Cat, Finance)' => [$this->cat, false, true],
            'the person whose step it is (Ann, People)' => [$this->ann, true, false],
            'the head of Finance, holding no right' => [$this->hector, false, true],
            'an administrator' => [$this->admin, true, true],
            'the holder of Department Management' => [$this->deptHolder, true, true],
            'the holder of the Process builder row' => [$this->builder, true, true],
            'view only on Department Management' => [$this->viewerDept, true, true],
            'view only on the Process builder row' => [$this->viewerBuilder, true, true],
            'a plain employee with no part in either' => [$this->bob, false, false],
            'a person of another organisation' => [$this->olive, false, false],
            'an administrator of another organisation' => [$this->stranger, false, false],
        ];
    }

    public function test_a_person_opens_a_run_only_when_they_have_a_part_in_it_and_otherwise_it_is_not_found(): void
    {
        $runs = $this->twoRuns();

        foreach ($this->whoSees() as $who => [$person, $people, $finance]) {
            foreach (['people' => $people, 'finance' => $finance] as $which => $sees) {
                $response = $this->req('GET', "department-process-runs/{$runs[$which]}", $person);

                if ($sees) {
                    $response->assertOk()->assertJsonPath('data.id', $runs[$which]);
                } else {
                    $response->assertNotFound()->assertExactJson(['status' => 0, 'message' => 'Run not found']);
                }
            }
        }
    }

    public function test_the_run_list_shows_the_runs_a_person_may_open_and_no_others(): void
    {
        $runs = $this->twoRuns();

        foreach ($this->whoSees() as $who => [$person, $people, $finance]) {
            $seen = [];
            foreach (['people' => $this->deptId, 'finance' => $this->financeDept] as $which => $department) {
                $data = $this->req('GET', "department-process-runs?department_id={$department}", $person)->assertOk()->json('data');
                $seen[$which] = array_map('intval', array_column($data, 'id'));
            }

            $this->assertSame($people ? [$runs['people']] : [], $seen['people'], "{$who}: People's runs");
            $this->assertSame($finance ? [$runs['finance']] : [], $seen['finance'], "{$who}: Finance's runs");
        }
    }

    public function test_the_list_and_the_authority_agree_on_who_sees_what(): void
    {
        // The list is SQL and the authority is PHP: written twice, so they are compared on every person and run rather than trusted to agree.
        $runs = $this->twoRuns();
        $authority = new ProcessScopeAuthority();

        foreach ($this->whoSees() as $who => [$person, $people, $finance]) {
            $user = DB::table('tbluser')->where('id', $person)->first();
            $actor = new Actor($person, (int) $user->sub_institute_id, (int) $user->user_profile_id, RoleKey::forUserId($person));

            foreach ($runs as $which => $run) {
                $row = DB::table('department_process_runs')->where('id', $run)->first();
                $listed = in_array($run, array_map('intval', array_column(
                    $this->req('GET', 'department-process-runs?department_id=' . $row->department_id, $person)->json('data') ?? [],
                    'id'
                )), true);

                // `canViewRun` is a question about rights and takes the run to be in the person's own organisation (both doors look a run up there first), so another organisation's
                // run is "not theirs" before it is asked
                $may = (int) $row->sub_institute_id === $actor->tenantId && $authority->canViewRun($actor, $row);

                $this->assertSame($may, $listed, "{$who} / {$which}: the list and canViewRun disagree");
            }
        }
    }

    public function test_the_list_counts_the_runs_a_person_may_see_before_it_cuts_it_at_200(): void
    {
        // Bob started ONE run, long ago; 210 newer runs are Dan's. The list shows 200 newest first, so a filter applied AFTER the cut would show Bob none of his own.
        $p = $this->publishedDirectly($this->oneStepProcess());
        $base = ['process_id' => $p, 'process_version' => 1, 'department_id' => $this->deptId, 'sub_institute_id' => $this->T, 'name' => 'Run', 'status' => 'running', 'created_at' => now(), 'updated_at' => now()];
        $mine = (int) DB::table('department_process_runs')->insertGetId($base + ['started_by' => $this->bob]);
        for ($i = 0; $i < 210; $i++) {
            DB::table('department_process_runs')->insert($base + ['started_by' => $this->dan]);
        }

        $bob = array_column($this->req('GET', "department-process-runs?process_id={$p}", $this->bob)->assertOk()->json('data'), 'id');
        $this->assertSame([$mine], array_map('intval', $bob));

        $dan = $this->req('GET', "department-process-runs?process_id={$p}", $this->dan)->assertOk()->json('data');
        $this->assertCount(200, $dan, 'and the cut itself is as it was');
        $this->assertCount(200, $this->req('GET', "department-process-runs?process_id={$p}", $this->admin)->json('data'));
    }

    public function test_the_holder_of_a_role_opens_a_run_that_waits_for_it_and_only_while_it_does(): void
    {
        $role = $this->aRun($this->dan, $this->ann, $this->deptId, [], [], ['role', 'hr']);
        $run = $role['run'];

        $this->req('GET', "department-process-runs/{$run}", $this->hr)->assertOk();                  // the queue links here
        $this->req('GET', "department-process-runs/{$run}", $this->bob)->assertNotFound();           // a plain employee, not of that role

        $this->req('POST', "department-process-runs/{$run}/steps/a/claim", $this->hr)->assertOk();   // taken: the run now has a person in it
        $this->req('GET', "department-process-runs/{$run}", $this->hr)->assertOk();

        $other = $this->aRun($this->dan, $this->ann, $this->deptId, [], [], ['role', 'hr'])['run'];
        $this->req('POST', "department-process-runs/{$other}/cancel", $this->dan)->assertOk();
        $this->req('GET', "department-process-runs/{$other}", $this->hr)->assertNotFound();           // over: nothing is waiting for the role any more

        // The "is the run still going" guard is a layer of its own. The engine closes every open step when a run ends, so a cancelled run never has a step left waiting for the role;
        // but a bad migration or a bug could leave one, and the role must not open a finished run because of it.
        $stuck = $this->aRun($this->dan, $this->ann, $this->deptId, [], [], ['role', 'hr'])['run'];
        DB::table('department_process_runs')->where('id', $stuck)->update(['status' => 'cancelled']);   // the run is over, its step was left open
        $this->assertSame(1, DB::table('department_process_run_steps')->where('run_id', $stuck)->whereIn('status', ['pending', 'in_progress'])->whereNull('assignee_user_id')->count(), 'the step is still open');
        $this->req('GET', "department-process-runs/{$stuck}", $this->hr)->assertNotFound();
    }

    // ─── cancel ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_run_is_cancelled_by_those_who_manage_it_and_refused_to_those_who_only_see_it(): void
    {
        $sentence = 'You are not allowed to cancel this run.';

        // may: the starter, an administrator, the head of the department (holding no right), a holder of Edit
        foreach ([
            'the starter' => [$this->dan, $this->deptId],
            'an administrator' => [$this->admin, $this->deptId],
            'the head of its department, holding no right' => [$this->hector, $this->financeDept],
            'a holder of Edit (Department Management)' => [$this->editor, $this->deptId],
            'a holder of Edit (the Process builder row)' => [$this->builder, $this->deptId],
        ] as $who => [$person, $department]) {
            $run = $this->aRun($this->dan, $this->ann, $department)['run'];
            $this->req('POST', "department-process-runs/{$run}/cancel", $person)->assertOk()->assertJsonPath('status', 1);
            $this->assertSame('cancelled', $this->runRow($run)->status, $who);
        }

        // may not, though they can open it: the person whose step it is, and every holder of View without Edit
        foreach (['the person whose step it is' => $this->ann, 'view only on Department Management' => $this->viewerDept, 'view only on the Process builder row' => $this->viewerBuilder,
            'add and view' => $this->adder] as $who => $person) {
            $run = $this->aRun($this->dan, $this->ann, $this->deptId)['run'];
            $this->req('GET', "department-process-runs/{$run}", $person)->assertOk();
            $this->req('POST', "department-process-runs/{$run}/cancel", $person)->assertForbidden()->assertExactJson(['status' => 0, 'message' => $sentence]);
            $this->assertSame('running', $this->runRow($run)->status, $who);
            $this->assertSame('in_progress', $this->runStep($run, 'a')->status, "{$who}: nothing of the run was touched");
        }

        // and a person with no part in it does not learn that it exists
        $run = $this->aRun($this->dan, $this->ann, $this->deptId)['run'];
        $this->req('POST', "department-process-runs/{$run}/cancel", $this->bob)->assertNotFound()->assertExactJson(['status' => 0, 'message' => 'Run not found']);
        $this->assertSame('running', $this->runRow($run)->status);
    }

    // ─── skip ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_step_is_skipped_by_the_person_it_is_for_or_somebody_who_may_act_in_their_place(): void
    {
        $sentence = 'This step is not yours to skip.';
        $optional = ['is_required' => 0];

        foreach ([
            'the person it is for' => [$this->ann, $this->deptId],
            'an administrator' => [$this->admin, $this->deptId],
            'the head of its department, holding no right' => [$this->hector, $this->financeDept],
            'a holder of Edit' => [$this->editor, $this->deptId],
        ] as $who => [$person, $department]) {
            $run = $this->aRun($this->dan, $this->ann, $department, $optional)['run'];
            $this->req('POST', "department-process-runs/{$run}/steps/a/skip", $person)->assertOk()->assertJsonPath('message', 'Step skipped.');
            $this->assertSame('skipped', $this->runStep($run, 'a')->status, $who);
            $this->assertSame($person, (int) $this->runStep($run, 'a')->completed_by, $who);
        }

        foreach (['the person who started the run' => $this->dan, 'view only on Department Management' => $this->viewerDept, 'add and view' => $this->adder] as $who => $person) {
            $run = $this->aRun($this->dan, $this->ann, $this->deptId, $optional)['run'];
            $this->req('POST', "department-process-runs/{$run}/steps/a/skip", $person)->assertForbidden()->assertExactJson(['status' => 0, 'message' => $sentence]);
            $this->assertSame('in_progress', $this->runStep($run, 'a')->status, $who);
        }

        $run = $this->aRun($this->dan, $this->ann, $this->deptId, $optional)['run'];
        $this->req('POST', "department-process-runs/{$run}/steps/a/skip", $this->bob)->assertNotFound()->assertExactJson(['status' => 0, 'message' => 'Run not found']);
    }

    public function test_what_the_engine_always_said_about_a_skip_is_still_what_it_says_to_a_person_who_may(): void
    {
        $required = $this->aRun($this->dan, $this->ann, $this->deptId)['run'];

        $this->req('POST', "department-process-runs/{$required}/steps/a/skip", $this->ann)->assertStatus(422)->assertJsonPath('message', 'This step is required and cannot be skipped.');
        $this->req('POST', "department-process-runs/{$required}/steps/end/skip", $this->ann)->assertStatus(422)->assertJsonPath('message', 'Step is not awaiting action');
        $this->req('POST', "department-process-runs/{$required}/steps/nope/skip", $this->dan)->assertStatus(422)->assertJsonPath('message', 'Step is not awaiting action');
    }

    // ─── claim ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_step_for_a_role_is_taken_by_a_holder_of_the_role_and_refused_to_everybody_else_who_can_see_the_run(): void
    {
        $run = $this->aRun($this->dan, $this->ann, $this->deptId, [], [], ['role', 'hr'])['run'];
        $mismatch = 'Your role does not match who this step is for.';

        $this->req('POST', "department-process-runs/{$run}/steps/a/claim", $this->dan)->assertForbidden()->assertExactJson(['status' => 0, 'message' => $mismatch]);   // can see it, is not HR
        $this->req('POST', "department-process-runs/{$run}/steps/a/claim", $this->admin)->assertForbidden()->assertExactJson(['status' => 0, 'message' => $mismatch]);
        $this->req('POST', "department-process-runs/{$run}/steps/a/claim", $this->bob)->assertNotFound()->assertExactJson(['status' => 0, 'message' => 'Run not found']);
        $this->assertNull($this->runStep($run, 'a')->assignee_user_id);

        $this->req('POST', "department-process-runs/{$run}/steps/a/claim", $this->hr)->assertOk()->assertJsonPath('message', 'Step claimed.');
        $this->assertSame($this->hr, (int) $this->runStep($run, 'a')->assignee_user_id);

        // a step that has somebody is the engine's to refuse, in the words this route has always used
        $this->req('POST', "department-process-runs/{$run}/steps/a/claim", $this->dan)->assertStatus(422)->assertJsonPath('message', 'This step is already assigned.');
        $this->req('POST', "department-process-runs/{$run}/steps/nope/claim", $this->dan)->assertNotFound()->assertJsonPath('message', 'Step not found on this run');
    }

    public function test_a_step_that_names_no_role_is_taken_by_nobody_who_has_no_part_in_the_run(): void
    {
        $run = $this->aRun($this->dan, $this->ann, $this->deptId, [], [], ['dynamic_field', 'nobody'])['run'];

        $this->assertNull($this->runStep($run, 'a')->assignee_user_id, 'it waits for somebody');
        $this->req('POST', "department-process-runs/{$run}/steps/a/claim", $this->bob)->assertNotFound();
        $this->req('POST', "department-process-runs/{$run}/steps/a/claim", $this->dan)->assertOk();   // the starter may take a step that waits for anybody
    }

    // ─── complete ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<string> the reasons the run's history holds for steps completed by somebody else */
    private function overrideReasons(int $run): array
    {
        return DB::table('department_process_run_events')->where('run_id', $run)->where('event_type', 'process.step.overridden')->orderBy('id')->get()
            ->map(fn ($e) => json_decode($e->payload, true)['reason'] ?? null)->all();
    }

    public function test_the_person_a_step_is_for_completes_it_as_before_with_no_reason(): void
    {
        $run = $this->aRun($this->dan, $this->ann, $this->deptId)['run'];

        $this->complete($run, 'a', $this->ann, ['notes' => 'Done'])->assertOk()->assertJsonPath('message', 'Step completed.');

        $this->assertSame($this->ann, (int) $this->runStep($run, 'a')->completed_by);
        $this->assertSame([], $this->overrideReasons($run), 'nobody acted in her place');
    }

    public function test_a_reason_given_by_the_person_a_step_is_for_is_not_an_override(): void
    {
        $run = $this->aRun($this->dan, $this->ann, $this->deptId)['run'];

        $this->complete($run, 'a', $this->ann, ['override_reason' => 'I only wanted to say'])->assertOk();

        $this->assertSame([], $this->overrideReasons($run));
    }

    public function test_those_who_may_act_in_somebodys_place_complete_their_step_only_with_a_reason_and_it_is_kept(): void
    {
        $sentence = 'Say why you are completing this step for somebody else.';

        foreach ([
            'an administrator' => [$this->admin, $this->deptId],
            'the head of its department, holding no right' => [$this->hector, $this->financeDept],
            'a holder of Edit on Department Management' => [$this->editor, $this->deptId],
            'a holder of Edit on the Process builder row' => [$this->builder, $this->deptId],
        ] as $who => [$person, $department]) {
            $run = $this->aRun($this->dan, $this->ann, $department)['run'];

            $this->complete($run, 'a', $person)->assertStatus(422)->assertExactJson(['status' => 0, 'message' => $sentence]);
            $this->complete($run, 'a', $person, ['override_reason' => "  \n  "])->assertStatus(422)->assertJsonPath('message', $sentence);
            $this->assertSame('in_progress', $this->runStep($run, 'a')->status, "{$who}: refused means nothing was written");
            $this->assertSame([], $this->overrideReasons($run));

            $this->complete($run, 'a', $person, ['override_reason' => 'Ann is on leave'])->assertOk()->assertJsonPath('message', 'Step completed.');
            $step = $this->runStep($run, 'a');
            $this->assertSame('completed', $step->status, $who);
            $this->assertSame($person, (int) $step->completed_by, "{$who}: the person who did it, not the person it was for");
            $this->assertSame(['Ann is on leave'], $this->overrideReasons($run), "{$who}: the run's history keeps why");
            $this->assertSame('COMPLETED', DB::table('task')->where('id', $step->task_id)->value('status'), "{$who}: and the step's task is done");
        }
    }

    public function test_everybody_else_who_can_see_the_run_is_refused_as_they_always_were_even_with_a_reason(): void
    {
        $run = $this->aRun($this->dan, $this->ann, $this->deptId)['run'];

        foreach (['the person who started it' => $this->dan, 'view only on Department Management' => $this->viewerDept, 'add and view' => $this->adder] as $who => $person) {
            $this->complete($run, 'a', $person, ['override_reason' => 'Because I say so'])
                ->assertForbidden()->assertExactJson(['status' => 0, 'message' => 'This step is assigned to somebody else.']);
        }
        $this->complete($run, 'a', $this->bob, ['override_reason' => 'Because I say so'])->assertNotFound()->assertExactJson(['status' => 0, 'message' => 'Run not found']);

        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);
        $this->assertSame([], $this->overrideReasons($run));
    }

    public function test_a_step_nobody_holds_yet_is_completed_by_a_holder_of_its_role_as_before(): void
    {
        $run = $this->aRun($this->dan, $this->ann, $this->deptId, [], [], ['role', 'hr'])['run'];

        $this->complete($run, 'a', $this->dan)->assertForbidden()->assertJsonPath('message', 'Your role does not match who this step is for.');
        $this->complete($run, 'a', $this->hr)->assertOk();

        $this->assertSame($this->hr, (int) $this->runStep($run, 'a')->assignee_user_id);
        $this->assertSame([], $this->overrideReasons($run), 'taking a step you hold the role of is not acting in somebody\'s place');
    }

    // ─── the actor and the caller ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_actor_is_built_from_the_old_routes_identity_through_the_profile_and_never_a_raw_role_key(): void
    {
        // a profile with NO role_key whose name is "Admin": RoleKey reads the name (30 of 42 profiles on live have no role_key), a raw column read would call this person nobody
        DB::table('tbluserprofilemaster')->insert(['id' => 9990, 'name' => 'Admin', 'role_key' => null]);
        $nameless = $this->person('Nina', 'Nameless', 9990, $this->T);

        $actor = OldDoors::actor(['user' => (object) ['user_profile_id' => 9990], 'user_id' => $nameless, 'sub_institute_id' => $this->T]);
        $this->assertSame([$nameless, $this->T, 9990, 'administrator'], [$actor->userId, $actor->tenantId, $actor->profileId, $actor->role]);
        $this->assertTrue($actor->isAdministrator());

        $employee = OldDoors::actor(['user' => (object) ['user_profile_id' => 9651], 'user_id' => $this->bob, 'sub_institute_id' => $this->T]);
        $this->assertSame('employee', $employee->role);
        $this->assertFalse($employee->isAdministrator());

        $none = OldDoors::actor(['user' => (object) ['user_profile_id' => null], 'user_id' => $this->bob, 'sub_institute_id' => $this->T]);
        $this->assertNull($none->profileId, 'no profile, no rights');
    }

    public function test_the_caller_says_who_may_act_in_somebodys_place(): void
    {
        $run = $this->aRun($this->dan, $this->ann, $this->financeDept)['run'];
        $row = DB::table('department_process_runs')->where('id', $run)->first();
        $doors = new OldDoors(new ProcessScopeAuthority());
        $callerOf = function (int $person) use ($doors, $row) {
            $user = DB::table('tbluser')->where('id', $person)->first();

            return $doors->caller(new Actor($person, (int) $user->sub_institute_id, (int) $user->user_profile_id, RoleKey::forUserId($person)), $row);
        };

        $this->assertSame([true, false, true], [$callerOf($this->admin)->isAdmin, $callerOf($this->admin)->isDepartmentHead, $callerOf($this->admin)->canEdit]);
        $this->assertSame([false, true, false], [$callerOf($this->hector)->isAdmin, $callerOf($this->hector)->isDepartmentHead, $callerOf($this->hector)->canEdit], 'the head of Finance holds no row');
        $this->assertSame([false, false, true], [$callerOf($this->editor)->isAdmin, $callerOf($this->editor)->isDepartmentHead, $callerOf($this->editor)->canEdit]);
        $this->assertSame([false, false, false], [$callerOf($this->viewerDept)->isAdmin, $callerOf($this->viewerDept)->isDepartmentHead, $callerOf($this->viewerDept)->canEdit]);
        $this->assertSame([false, false, false], [$callerOf($this->bob)->isAdmin, $callerOf($this->bob)->isDepartmentHead, $callerOf($this->bob)->canEdit]);
        $this->assertTrue($callerOf($this->hector)->canOverride());
        $this->assertFalse($callerOf($this->dan)->canOverride(), 'starting a run is not a right to act in somebody else\'s place');
    }
}
