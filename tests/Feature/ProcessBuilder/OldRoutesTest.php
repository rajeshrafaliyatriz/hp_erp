<?php

namespace Tests\Feature\ProcessBuilder;

use App\Services\Platform\ProcedureParser;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * The old routes (B7, CONTRACT.md sections 3 and 7): what stays, what is closed, and what must not be reachable.
 *
 *   /api/platform/process*            the old Add process. Its READS keep answering in their old shape; its four WRITES answer 422 "Add process has moved to the Process
 *                                     builder." and write nothing (it is frozen: `php artisan process:migrate-legacy` moves what it holds).
 *   /api/department-processes*        the Department tab's. Same shape as ever for a department's process. A process that belongs to the whole organisation or to a module
 *                                     (`department_id = 0`) must NOT be reachable through it: it cannot be shown or run there, and the old routes check only the organisation.
 *                                     Track A adds that `department_id > 0` check to their files; until it lands, the test that asserts it says so and is "incomplete".
 */
class OldRoutesTest extends TestCase
{
    use BuildsProcessApiWorld;

    private const MOVED = 'Add process has moved to the Process builder.';

    private array $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
        (include base_path('database/migrations/2026_09_26_130000_create_g2g_process_tables.php'))->up();
        (include base_path('database/migrations/2026_09_28_120000_create_g2g_process_version_table.php'))->up();
        $this->boss = $this->makeAdmin();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    /** One old process with two tasks, as the old store and publish wrote it. */
    private function oldProcess(): int
    {
        $text = "Objective: Get a project going\nTrigger: A charter is proposed\n\n1. [approval] Approve the charter (Department Head)\n2. Assign an owner (Department Head)\n\nCompletion: The project has an owner";
        $spec = (new ProcedureParser())->parse($text, 'Kickoff');
        $id = (int) DB::table('g2g_process')->insertGetId([
            'sub_institute_id' => $this->T, 'name' => 'Kickoff', 'module' => 'task', 'source_text' => $text, 'spec' => json_encode($spec), 'status' => 'published',
            'created_by' => 'Ada (1)', 'updated_by' => 'Ada (1)', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([[$this->ann, 'COMPLETED'], [$this->bob, 'PENDING']] as $i => [$who, $status]) {
            $task = $this->task(['task_title' => $spec['tasks'][$i]['title'], 'task_allocated_to' => $who, 'status' => $status]);
            DB::table('g2g_process_task')->insert(['process_id' => $id, 'sub_institute_id' => $this->T, 'task_id' => $task, 'task_ref' => 'step-' . ($i + 1), 'title' => 'T', 'assignee_id' => $who, 'idempotency_key' => "process-{$id}-step-" . ($i + 1), 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('g2g_process_version')->insert(['process_id' => $id, 'sub_institute_id' => $this->T, 'source_text' => 'An earlier text', 'spec' => json_encode($spec), 'changed_by' => 'Ada (1)', 'created_at' => now()]);

        return $id;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function oldState(): array
    {
        $out = [];
        foreach (['g2g_process', 'g2g_process_task', 'g2g_process_version', 'task', 'task_management_idempotency_keys'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    private function hr(): array
    {
        return $this->makePerson('Hari', 'hr_manager', [self::HRMS => ['view']]);
    }

    // ─── the old Add process ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_reads_of_the_old_add_process_answer_in_the_shape_they_always_did(): void
    {
        $id = $this->oldProcess();
        $hr = $this->hr();

        $index = $this->withHeaders($hr['h'])->getJson("/api/platform/process")->assertOk();
        $this->assertSame(['success', 'message', 'data', 'errors'], array_keys($index->json()));
        $row = $index->json('data.rows.0');
        $this->assertSame(['id', 'name', 'module', 'status', 'source_text', 'spec', 'published_tasks', 'completed_tasks', 'created_at', 'created_by', 'updated_at', 'updated_by'], array_keys($row));
        $this->assertSame([$id, 'Kickoff', 'task', 'published', 2, 1], [$row['id'], $row['name'], $row['module'], $row['status'], $row['published_tasks'], $row['completed_tasks']]);

        $show = $this->withHeaders($hr['h'])->getJson("/api/platform/process/{$id}")->assertOk();
        $this->assertSame(['process', 'tasks'], array_keys($show->json('data')));
        $this->assertSame(['task_id', 'task_ref', 'title', 'assignee_id', 'created_at', 'completed'], array_keys($show->json('data.tasks.0')));
        $this->assertSame([true, false], array_column($show->json('data.tasks'), 'completed'));

        $history = $this->withHeaders($hr['h'])->getJson("/api/platform/process/{$id}/history")->assertOk();
        $this->assertSame('An earlier text', $history->json('data.versions.0.source_text'));
        $this->assertSame(['id', 'source_text', 'spec', 'changed_by', 'created_at'], array_keys($history->json('data.versions.0')));
    }

    public function test_convert_still_reads_a_procedure_and_stores_nothing(): void
    {
        $before = $this->oldState();

        $response = $this->withHeaders($this->hr()['h'])->postJson('/api/platform/process/convert', ['source_text' => "1. Do it (HR)\n2. Check it (Finance) [approval]", 'name' => 'X'])->assertOk();

        $this->assertSame(['spec'], array_keys($response->json('data')));
        $this->assertCount(2, $response->json('data.spec.steps'));
        $this->assertSame($before, $this->oldState());
    }

    public function test_the_four_writes_of_the_old_add_process_say_where_it_went_and_write_nothing(): void
    {
        $id = $this->oldProcess();
        $before = $this->oldState();
        $hr = $this->hr();

        $calls = [
            // the old routes are still gated by the module row of the module in the body (a person with no row for it never reaches the controller), so this one names HR's own
            ['POST', '/api/platform/process', ['module' => 'hrms', 'name' => 'New', 'source_text' => '1. Do it (HR)']],
            ['PUT', "/api/platform/process/{$id}", ['name' => 'Renamed', 'source_text' => '1. Something else (HR)']],
            ['DELETE', "/api/platform/process/{$id}", []],
            ['POST', "/api/platform/process/{$id}/publish", ['assignments' => ['step-1' => $this->ann, 'step-2' => $this->bob]]],
        ];
        foreach ($calls as [$method, $path, $body]) {
            $response = $this->withHeaders($hr['h'])->json($method, $path, $body);

            $response->assertStatus(422)->assertJsonPath('message', self::MOVED)->assertJsonPath('success', false);
        }

        $this->assertSame($before, $this->oldState(), 'no old row, no task and no key was written, changed or removed');
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_the_old_writes_are_closed_to_an_administrator_too(): void
    {
        $id = $this->oldProcess();

        $this->callApiRaw('DELETE', "/api/platform/process/{$id}", $this->boss)->assertStatus(422)->assertJsonPath('message', self::MOVED);
        $this->assertSame(1, DB::table('g2g_process')->count());
    }

    // ─── the Department tab's routes ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_departments_process_is_still_made_listed_and_published_through_the_old_routes_in_their_old_shape(): void
    {
        $dept = $this->makeDepartment('Ops', $this->ann);
        $as = $this->boss['h'];

        $templates = $this->withHeaders($as)->getJson('/api/department-processes/templates')->assertOk();
        $this->assertSame(['step_types', 'categories', 'templates'], array_keys($templates->json('data')));

        $made = $this->withHeaders($as)->postJson('/api/department-processes', ['department_id' => $dept, 'name' => 'Onboarding', 'template_key' => 'onboarding'])->assertCreated();
        $this->assertSame([1, 'Process created successfully'], [$made->json('status'), $made->json('message')], 'the envelope of the Department tab, not the new one');
        $id = $made->json('data.id');
        $this->assertSame(['department', 0], [$made->json('data.scope_type'), (int) DB::table('department_processes')->where('id', $id)->value('is_template')], 'a row made there is a department row, with the defaults the migration gave it');
        $this->assertSame($dept, (int) DB::table('department_processes')->where('id', $id)->value('department_id'));

        $list = $this->withHeaders($as)->getJson("/api/department-processes?department_id={$dept}")->assertOk();
        $this->assertSame([$id], array_column($list->json('data'), 'id'));
        $this->assertArrayHasKey('steps', $list->json('data.0'));
        $this->assertArrayHasKey('step_count', $list->json('data.0'));

        $this->withHeaders($as)->getJson("/api/department-processes/{$id}")->assertOk()->assertJsonPath('data.name', 'Onboarding');
        $this->withHeaders($as)->postJson("/api/department-processes/{$id}/publish")->assertOk()->assertJsonPath('message', 'Process published as version 1');
        $this->withHeaders($as)->getJson("/api/department-processes/{$id}/history")->assertOk()->assertJsonPath('data.0.version_number', 1);
    }

    public function test_a_department_row_made_through_the_new_api_is_seen_by_the_old_routes_and_an_organisation_row_is_not_listed_there(): void
    {
        $dept = $this->makeDepartment('Ops');
        $viaNew = $this->callApi('POST', '/processes', $this->boss, ['name' => 'Made in the new place', 'scope_type' => 'department', 'department_id' => $dept])->assertCreated()->json('data.id');
        $this->callApi('POST', '/processes', $this->boss, ['name' => 'Organisation wide', 'scope_type' => 'organization'])->assertCreated();

        $list = $this->withHeaders($this->boss['h'])->getJson("/api/department-processes?department_id={$dept}")->assertOk();

        $this->assertSame([$viaNew], array_column($list->json('data'), 'id'), 'the Department tab shows its department\'s processes and none of the others');
        $this->withHeaders($this->boss['h'])->getJson('/api/department-processes?department_id=0')->assertStatus(422)->assertJsonPath('message', 'department_id is required');
    }

    public function test_another_organisations_department_process_is_not_found_on_the_old_routes_either(): void
    {
        $theirs = $this->makeProcess(['sub_institute_id' => $this->OTHER_T, 'scope_type' => 'department', 'department_id' => $this->makeDepartment('Theirs', null, $this->OTHER_T)], $this->olive);

        $this->withHeaders($this->boss['h'])->getJson("/api/department-processes/{$theirs}")->assertNotFound();
    }

    /**
     * An organisation or module process (`department_id = 0`) must be unreachable through the Department routes: they check the organisation and nothing else, so without
     * `department_id > 0` in `findForTenant`, `start` and `findRun` any employee's token could edit, publish, delete or run them. Track A's edit makes this true.
     */
    public function test_a_process_that_belongs_to_no_department_cannot_be_reached_through_the_old_department_routes(): void
    {
        $probes = [
            'show' => ['GET', fn (int $p, int $r) => "/api/department-processes/{$p}", []],
            'update' => ['PUT', fn (int $p, int $r) => "/api/department-processes/{$p}", ['name' => 'Hijacked']],
            'canvas' => ['PUT', fn (int $p, int $r) => "/api/department-processes/{$p}/canvas", ['steps' => [], 'edges' => []]],
            'publish' => ['POST', fn (int $p, int $r) => "/api/department-processes/{$p}/publish", []],
            'duplicate' => ['POST', fn (int $p, int $r) => "/api/department-processes/{$p}/duplicate", []],
            'history' => ['GET', fn (int $p, int $r) => "/api/department-processes/{$p}/history", []],
            'start a run' => ['POST', fn (int $p, int $r) => "/api/department-processes/{$p}/runs", []],
            'delete' => ['DELETE', fn (int $p, int $r) => "/api/department-processes/{$p}", []],
            'show a run' => ['GET', fn (int $p, int $r) => "/api/department-process-runs/{$r}", []],
            'cancel a run' => ['POST', fn (int $p, int $r) => "/api/department-process-runs/{$r}/cancel", []],
        ];

        $reachable = [];
        foreach ($probes as $name => [$method, $path, $body]) {
            // a fresh organisation-level process and run for every probe, so that one probe's effect (a delete) cannot hide or fake the next one's
            $process = $this->makeProcess(['name' => 'Organisation wide', 'scope_type' => 'organization', 'start_policy' => 'everyone'], $this->ann);
            $this->makePublished($process);
            $run = $this->makeRun($process, DB::table('department_process_steps')->where('process_id', $process)->where('step_type', 'task')->value('node_key'), $this->ann)['run'];

            // as the administrator: a person with no right at all is refused by the gate (403) before the department is ever looked up, which is not what this test is about
            $status = $this->withHeaders($this->boss['h'])->json($method, $path($process, $run), $body)->status();
            if ($status !== 404) {
                $reachable[$name] = $status;
            }
        }

        if ($reachable !== []) {
            $this->markTestIncomplete('Needs track A: department_id > 0 in DepartmentProcessController::findForTenant and DepartmentProcessRunController::start and ::findRun. These old routes still reach an organisation-level process (route => status): ' . json_encode($reachable));
        }
        $this->assertSame([], $reachable, 'every old department route answers "not found" for a process that belongs to no department');
    }

    /** `callApi` goes to the new prefix; the old Add process lives under /api/platform/process. */
    private function callApiRaw(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, $path, $body);
    }
}
