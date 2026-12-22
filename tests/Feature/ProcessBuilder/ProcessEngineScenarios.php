<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Authority\ProcessScopeAuthority;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessWorld;

/**
 * Helpers the run-engine tests of Track A share (characterization, engine, task sync). Not a test: PHPUnit only loads files that end in `Test.php`.
 *
 * It sits on the lead's `BuildsProcessWorld` (tenant 1 under test, tenant 2 an outsider, school year "2025", today 8 Dec 2026 09:00) and adds the two things every scenario
 * needs: a process built in one line from a node list and an edge list, and calls through the REAL routes with REAL Sanctum tokens, so a test reads like what a person does.
 *
 * Node specs are `n(type, title, assignee, extra)`; an edge is `[from, to]` or `[from, to, label]`. Node keys are readable on purpose ('start', 'a', 'end'); the real ones are uuids.
 */
trait ProcessEngineScenarios
{
    use BuildsProcessWorld;

    protected int $deptId;

    protected function setUpProcessScenarios(bool $withProcessBuilderSchema = true): void
    {
        $this->buildProcessWorld($withProcessBuilderSchema);
        $this->deptId = (int) DB::table('hrms_departments')->insertGetId(['department' => 'People', 'sub_institute_id' => $this->T, 'head_user_id' => $this->head]);
        $this->seedOldDoorRights();
    }

    /**
     * The two menu rows that open the OLD department process routes (`OldDoors::gate`) and who holds them: the administrator holds every verb on both, and the profile of the
     * department's head holds the Department Management row (what a head is given to run their own tab). Everyone else holds nothing, which is what the characterization tests rely
     * on to call those routes as the administrator. A person with exactly the rights a test names is built in `OldDoorsTest`.
     */
    protected function seedOldDoorRights(): void
    {
        $rows = [
            ['Process builder', ProcessScopeAuthority::ADD_PROCESS_LINK, [$this->admin]],
            ['Department Management', ProcessScopeAuthority::DEPARTMENT_LINK, [$this->admin, $this->head]],
        ];
        foreach ($rows as [$name, $link, $people]) {
            $menu = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => $name, 'parent_id' => 0, 'level' => 2, 'access_link' => $link, 'status' => 1, 'sort_order' => 0]);
            foreach ($people as $person) {
                DB::table('tblgroupwise_rights_g2g')->insert([
                    'sub_institute_id' => $this->T, 'menu_id' => $menu, 'profile_id' => (int) DB::table('tbluser')->where('id', $person)->value('user_profile_id'),
                    'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1,
                ]);
            }
        }
    }

    protected function tearDownProcessScenarios(): void
    {
        $this->tearDownProcessWorld();
    }

    /**
     * One node of a process.
     *
     * @param  array{0: string, 1?: string|int|null}|null  $assignee  ['specific_user', 12] | ['role', 'hr'] | ['department_head'] | ['dynamic_field', 'candidate_id'] | ...
     * @param  array<string,mixed>  $extra  sla_value, sla_unit, is_required, description, config, linked_*
     * @return array<string,mixed>
     */
    protected function n(string $type, ?string $title = null, ?array $assignee = null, array $extra = []): array
    {
        return $extra + [
            'step_type' => $type,
            'title' => $title ?? ucfirst($type),
            'assignee_type' => $assignee[0] ?? null,
            'assignee_value' => isset($assignee[1]) ? (string) $assignee[1] : null,
        ];
    }

    /**
     * Insert a draft process with its steps and edges straight into the tables (what the canvas save writes), and return its id.
     *
     * @param  array<string, array<string,mixed>>  $nodes  node key => n(...)
     * @param  list<array{0: string, 1: string, 2?: string}>  $edges
     * @param  array<string,mixed>  $over  columns of department_processes to override (name, department_id, sub_institute_id, scope_type, ...)
     */
    protected function makeProcess(array $nodes, array $edges, array $over = []): int
    {
        $tenant = (int) ($over['sub_institute_id'] ?? $this->T);
        $id = (int) DB::table('department_processes')->insertGetId($over + [
            'department_id' => $this->deptId, 'sub_institute_id' => $tenant, 'name' => 'Onboarding', 'category' => 'onboarding', 'description' => 'How we welcome a person',
            'status' => 'draft', 'current_version' => 0, 'trigger_type' => 'manual', 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $y = 0;
        foreach ($nodes as $key => $node) {
            DB::table('department_process_steps')->insert($node + [
                'process_id' => $id, 'sub_institute_id' => $tenant, 'node_key' => $key, 'position_x' => 0, 'position_y' => $y += 100, 'is_required' => 1,
                'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach ($edges as $i => $edge) {
            DB::table('department_process_edges')->insert([
                'process_id' => $id, 'sub_institute_id' => $tenant, 'source_node_key' => $edge[0], 'target_node_key' => $edge[1], 'label' => $edge[2] ?? null,
                'order' => $i, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    /** start -> a -> end, `a` a task for Ann. The smallest process that runs. */
    protected function oneStepProcess(array $over = []): int
    {
        return $this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Collect documents', ['specific_user', $this->ann]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end']],
            $over
        );
    }

    /** The process as published (through the real route, by the administrator). Returns the process id. */
    protected function published(int $processId): int
    {
        $this->req('POST', "department-processes/{$processId}/publish", $this->admin)->assertOk();

        return $processId;
    }

    /**
     * Publish without the old route (which no longer reaches a process that belongs to no department): the snapshot and the version row `publish()` writes, so the
     * engine can start a run of an organisation- or module-level process in a test.
     */
    protected function publishedDirectly(int $processId): int
    {
        $process = DB::table('department_processes')->where('id', $processId)->first();
        $version = (int) $process->current_version + 1;
        DB::table('department_process_versions')->insert([
            'process_id' => $processId, 'sub_institute_id' => $process->sub_institute_id, 'version_number' => $version,
            'snapshot' => json_encode([
                'name' => $process->name, 'category' => $process->category, 'description' => $process->description,
                'steps' => DB::table('department_process_steps')->where('process_id', $processId)->get(), 'edges' => DB::table('department_process_edges')->where('process_id', $processId)->get(),
            ]),
            'published_by' => $this->admin, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('department_processes')->where('id', $processId)->update(['status' => 'active', 'current_version' => $version]);

        return $processId;
    }

    /**
     * Every key of `$expected` is in the payload with the same value. A payload also carries the facts every line has (process, run, step), so the keys a test cares about
     * are checked one by one instead of the whole array.
     *
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $payload
     */
    protected function assertPayloadHas(array $expected, array $payload, string $message = ''): void
    {
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $payload, $message . " (no '{$key}')");
            $this->assertSame($value, $payload[$key], $message . " ('{$key}')");
        }
    }

    /** A request through the real route `/api/<uri>` as this person. */
    protected function req(string $method, string $uri, int $user, array $body = [])
    {
        return $this->withHeaders($this->as($user))->json($method, '/api/' . ltrim($uri, '/'), $body);
    }

    /** Start a run through the old route and return its id. */
    protected function startRun(int $processId, int $user, array $body = []): int
    {
        $response = $this->req('POST', "department-processes/{$processId}/runs", $user, $body);
        $response->assertCreated();

        return (int) $response->json('data.id');
    }

    /** Complete a step through the old route (the response is returned so a test can assert a refusal). */
    protected function complete(int $runId, string $node, int $user, array $body = [])
    {
        return $this->req('POST', "department-process-runs/{$runId}/steps/{$node}/complete", $user, $body);
    }

    /** @return array<string,string> node key => status of every run step the run has reached, in the order they were reached */
    protected function states(int $runId): array
    {
        return DB::table('department_process_run_steps')->where('run_id', $runId)->orderBy('id')->pluck('status', 'step_node_key')->all();
    }

    protected function runStep(int $runId, string $node): ?object
    {
        return DB::table('department_process_run_steps')->where('run_id', $runId)->where('step_node_key', $node)->first();
    }

    protected function runRow(int $runId): object
    {
        return DB::table('department_process_runs')->where('id', $runId)->first();
    }

    /** @return list<string> the run's own timeline, oldest first: "event_type" or "event_type:node" */
    protected function timeline(int $runId): array
    {
        return DB::table('department_process_run_events')->where('run_id', $runId)->orderBy('id')->get()
            ->map(function ($e) {
                $node = json_decode((string) $e->payload, true)['step_node_key'] ?? null;

                return $node === null ? $e->event_type : $e->event_type . ':' . $node;
            })->all();
    }

    /** @return array<int, object> the task rows in the order they were made */
    protected function tasks(): array
    {
        return DB::table('task')->orderBy('id')->get()->all();
    }
}
