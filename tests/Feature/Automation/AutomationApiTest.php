<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\RunExecutor;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The Workflows API through the real routes, middleware and tokens (CONTRACT.md sections 8 and 10).
 *
 * The first tests ever to exercise /api/platform at all (a grep of tests/ found none), so they also pin the gate: one right per verb, the personal right as an
 * alternative, scope-based visibility, and "another organisation's id is not found". Each test names what it protects.
 */
class AutomationApiTest extends TestCase
{
    use BuildsAutomationWorld;

    private const LMS = '/platform-services/workflow?module=lms';

    private const MY = '/platform-services/my-workflows';

    private const ALL = ['view', 'add', 'edit', 'delete'];

    private const BASE = '/api/platform/automations';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function manual(string $title = 'Hello'): array
    {
        return ['trigger' => ['kind' => 'manual'], 'conditions' => [], 'steps' => [['key' => 'tell', 'type' => 'notify', 'when' => [], 'params' => ['to' => 'owner', 'title' => $title, 'body' => 'Body text']]], 'settings' => []];
    }

    /** @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    private function api(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, self::BASE . $path, $body);
    }

    private function admin(int $tenant = self::T): array
    {
        return $this->person('administrator', [self::LMS => self::ALL, self::MY => self::ALL], $tenant);
    }

    private function employee(array $over = [], int $tenant = self::T): array
    {
        return $this->person('employee', [self::MY => self::ALL], $tenant, $over);
    }

    /** Create and switch on a personal manual workflow for a person. Returns its id. */
    private function personalWorkflow(array $as, string $title = 'Hello'): int
    {
        $id = (int) $this->api('POST', '', $as, ['name' => 'My reminder', 'scope_type' => 'personal', 'definition' => $this->manual($title)])->assertCreated()->json('data.id');
        $this->api('POST', "/$id/activate", $as)->assertOk();

        return $id;
    }

    // ─── the gate ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_no_token_is_401_and_a_person_with_no_workflow_right_is_403(): void
    {
        $this->getJson(self::BASE)->assertStatus(401);
        $nobody = $this->person('employee');

        $this->api('GET', '', $nobody)->assertForbidden();
        $this->api('POST', '', $nobody, ['name' => 'x'])->assertForbidden();
    }

    public function test_the_right_must_match_the_verb_a_view_only_person_can_read_but_not_write(): void
    {
        $viewer = $this->person('hr_manager', [self::LMS => ['view']]);
        $admin = $this->admin();
        $id = (int) $this->api('POST', '', $admin, ['name' => 'Org wide', 'scope_type' => 'tenant', 'module' => 'lms', 'definition' => $this->manual()])->json('data.id');

        $this->api('GET', '', $viewer)->assertOk();
        $this->api('GET', "/$id", $viewer)->assertOk();
        $this->api('POST', '', $viewer, ['name' => 'x', 'scope_type' => 'tenant', 'definition' => $this->manual()])->assertForbidden();
        $this->api('PUT', "/$id", $viewer, ['name' => 'Renamed'])->assertForbidden();
        $this->api('POST', "/$id/activate", $viewer)->assertForbidden();
        $this->api('DELETE', "/$id", $viewer)->assertForbidden();
        $this->assertSame('Org wide', DB::table(Tables::AUTOMATION)->where('id', $id)->value('name'));
    }

    public function test_the_personal_right_alone_reaches_the_workflow_api_but_only_for_personal_workflows(): void
    {
        $employee = $this->employee();

        $this->api('GET', '', $employee)->assertOk()->assertJsonPath('data.total', 0);
        $this->api('POST', '', $employee, ['name' => 'Everyone', 'scope_type' => 'tenant', 'definition' => $this->manual()])->assertForbidden();
        $this->api('POST', '', $employee, ['name' => 'Mine', 'scope_type' => 'personal', 'definition' => $this->manual()])->assertCreated();
    }

    // ─── making and switching on ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_no_problems_is_an_empty_object_on_the_wire_not_an_empty_list(): void
    {
        $employee = $this->employee();

        // The contract (and the screen's types) say `problems` is a map of field => sentence. An empty PHP array encodes as `[]`; it must reach the client as `{}`.
        $created = $this->api('POST', '', $employee, ['name' => 'Good', 'scope_type' => 'personal', 'definition' => $this->manual()])->assertCreated();
        $this->assertStringContainsString('"problems":{}', $created->getContent());
        $id = $created->json('data.id');
        $this->assertStringContainsString('"problems":{}', $this->api('GET', "/$id", $employee)->getContent());
        $this->assertStringContainsString('"problems":{}', $this->api('PUT', "/$id", $employee, ['name' => 'Renamed'])->getContent());
        $this->assertStringContainsString('"problems":{}', $this->api('POST', '/preview', $employee, ['scope_type' => 'personal', 'definition' => $this->manual()])->getContent());

        // and a draft that is missing something still sends the map it always did
        $half = $this->api('POST', '', $employee, ['name' => 'Half', 'scope_type' => 'personal', 'definition' => ['trigger' => ['kind' => 'manual']]])->assertCreated();
        $this->assertStringContainsString('"problems":{"steps":"Add at least one step: what should happen?"}', $half->getContent());
    }

    public function test_a_draft_can_be_saved_unfinished_and_says_what_is_missing(): void
    {
        $employee = $this->employee();

        $response = $this->api('POST', '', $employee, ['name' => 'Half done', 'scope_type' => 'personal', 'definition' => ['trigger' => ['kind' => 'manual']]])->assertCreated();

        $this->assertArrayHasKey('steps', $response->json('data.problems'), 'no step yet');
        $id = $response->json('data.id');
        $shown = $this->api('GET', "/$id", $employee)->assertOk();
        $this->assertSame('draft', $shown->json('data.status'));
        $this->assertTrue($shown->json('data.is_draft'));
        $this->api('POST', "/$id/activate", $employee)->assertStatus(422)->assertJsonPath('errors.steps', 'Add at least one step: what should happen?');
        $this->assertSame('draft', DB::table(Tables::AUTOMATION)->where('id', $id)->value('status'), 'an unfinished workflow is never switched on');
    }

    public function test_switching_on_publishes_version_one_and_records_who_and_when(): void
    {
        $employee = $this->employee();
        $id = $this->personalWorkflow($employee);

        $row = DB::table(Tables::AUTOMATION)->find($id);
        $this->assertSame('active', $row->status);
        $this->assertNull($row->draft_definition);
        $this->assertNotNull($row->activated_at);
        $this->assertSame($employee['id'], (int) $row->owner_user_id);
        $version = DB::table(Tables::VERSION)->where('automation_id', $id)->first();
        $this->assertSame(1, (int) $version->version_no);
        $this->assertSame($employee['id'], (int) $version->published_by);
        $this->assertStringContainsString('tell you', $version->summary);
        $this->assertSame([], json_decode($version->definition, true)['meta']['modules'], 'a personal workflow touches no module');
    }

    public function test_a_validation_failure_names_each_field_in_a_plain_sentence(): void
    {
        $employee = $this->employee();
        $id = (int) $this->api('POST', '', $employee, ['name' => 'Bad', 'scope_type' => 'personal', 'definition' => [
            'trigger' => ['kind' => 'manual'],
            'steps' => [['key' => 's1', 'type' => 'create_task', 'params' => ['to' => 'team', 'title' => '']], ['key' => 's2', 'type' => 'nonsense']],
        ]])->json('data.id');

        $errors = $this->api('POST', "/$id/activate", $employee)->assertStatus(422)->json('errors');

        $this->assertSame('Choose who this reaches. A personal workflow can only reach the people it is allowed to.', $errors['steps.0.params.to']);
        $this->assertSame('Task is needed.', $errors['steps.0.params.title']);
        $this->assertSame('That is not something this workflow can do.', $errors['steps.1.type']);
    }

    // ─── scope and visibility ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_personal_workflow_is_visible_to_its_owner_and_the_administrator_but_not_to_a_colleague(): void
    {
        $mine = $this->employee();
        $colleague = $this->employee();
        $admin = $this->admin();
        $id = $this->personalWorkflow($mine);

        $this->api('GET', '', $mine)->assertJsonPath('data.total', 1);
        $this->api('GET', '', $colleague)->assertJsonPath('data.total', 0);
        $this->api('GET', "/$id", $colleague)->assertNotFound();
        $this->api('GET', '', $admin)->assertJsonPath('data.total', 1);
        $this->api('GET', "/$id", $admin)->assertOk();
    }

    public function test_an_administrator_may_pause_and_archive_a_personal_workflow_but_not_edit_or_run_it(): void
    {
        $mine = $this->employee();
        $admin = $this->admin();
        $id = $this->personalWorkflow($mine);

        $this->api('PUT', "/$id", $admin, ['name' => 'Hijacked'])->assertForbidden();
        $this->api('POST', "/$id/run", $admin)->assertForbidden();
        $this->api('POST', "/$id/pause", $admin)->assertOk();
        $this->api('POST', "/$id/resume", $admin)->assertOk();
        $this->api('DELETE', "/$id", $admin)->assertOk();
        $this->assertSame('My reminder', DB::table(Tables::AUTOMATION)->where('id', $id)->value('name'), 'what it says is its owner\'s alone');
    }

    public function test_another_organisations_workflow_is_not_found_never_forbidden(): void
    {
        $theirs = $this->admin(self::T2);
        $id = (int) $this->api('POST', '', $theirs, ['name' => 'Theirs', 'scope_type' => 'tenant', 'module' => 'lms', 'definition' => $this->manual()])->json('data.id');
        $mine = $this->admin();

        $this->api('GET', "/$id", $mine)->assertNotFound();
        $this->api('PUT', "/$id", $mine, ['name' => 'x'])->assertNotFound();
        $this->api('POST', "/$id/activate", $mine)->assertNotFound();
        $this->api('POST', "/$id/pause", $mine)->assertNotFound();
        $this->api('DELETE', "/$id", $mine)->assertNotFound();
        $this->api('GET', '', $mine)->assertJsonPath('data.total', 0);
    }

    public function test_a_department_workflow_is_visible_to_its_head_and_hr_and_not_to_another_departments_head(): void
    {
        $head = $this->person('department_head', [self::MY => self::ALL]);
        $dept = $this->department(self::T, $head['id']);
        $otherHead = $this->person('department_head', [self::MY => ['view']]);
        $this->department(self::T, $otherHead['id']);
        $hr = $this->person('hr_manager', [self::MY => ['view']]);
        $admin = $this->admin();
        $id = (int) $this->api('POST', '', $head, ['name' => 'Dept review', 'scope_type' => 'department', 'scope_ref' => $dept, 'definition' => $this->manual()])->assertCreated()->json('data.id');

        $this->api('GET', "/$id", $head)->assertOk();
        $this->api('GET', "/$id", $hr)->assertOk();
        $this->api('GET', "/$id", $admin)->assertOk();
        $this->api('GET', "/$id", $otherHead)->assertNotFound();
    }

    // ─── versions: a live change must not touch a run in flight ────────────────────────────────────────────────────────────────────────

    public function test_changing_a_live_workflow_publishes_a_new_version_and_a_queued_run_keeps_the_old_one(): void
    {
        $employee = $this->employee();
        $id = $this->personalWorkflow($employee, 'Old title');
        $runId = (int) $this->api('POST', "/$id/run", $employee)->assertStatus(202)->json('data.run_id');

        $update = $this->api('PUT', "/$id", $employee, ['definition' => $this->manual('New title')])->assertOk();

        $this->assertSame(2, $update->json('data.version'));
        $automation = DB::table(Tables::AUTOMATION)->find($id);
        $this->assertSame(2, (int) DB::table(Tables::VERSION)->where('id', $automation->current_version_id)->value('version_no'));
        $run = DB::table(Tables::RUN)->find($runId);
        $this->assertSame(1, (int) DB::table(Tables::VERSION)->where('id', $run->version_id)->value('version_no'), 'a run keeps the version it was created with');

        // And it RUNS the old definition.
        $executor = new RunExecutor(ProviderRegistry::shared());
        $claimed = $executor->claim($runId, Utc::now());
        $executor->execute($claimed, Utc::now()->addMinute());
        $this->assertSame('Old title', DB::table('g2g_notification')->where('user_id', $employee['id'])->value('subject'));
    }

    public function test_a_live_change_must_be_complete_a_draft_may_not_be(): void
    {
        $employee = $this->employee();
        $id = $this->personalWorkflow($employee);

        $this->api('PUT', "/$id", $employee, ['definition' => ['trigger' => ['kind' => 'manual'], 'steps' => []]])->assertStatus(422)->assertJsonPath('errors.steps', 'Add at least one step: what should happen?');
        $this->assertSame(1, DB::table(Tables::VERSION)->where('automation_id', $id)->count(), 'a refused change publishes nothing');
    }

    // ─── on, off and away ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_pause_stops_manual_runs_and_resume_starts_them_again_and_wrong_states_are_conflicts(): void
    {
        $employee = $this->employee();
        $id = $this->personalWorkflow($employee);

        $this->api('POST', "/$id/resume", $employee)->assertStatus(409);
        $this->api('POST', "/$id/pause", $employee)->assertOk()->assertJsonPath('data.status', 'paused');
        $this->api('POST', "/$id/pause", $employee)->assertStatus(409);
        $this->api('POST', "/$id/run", $employee)->assertStatus(409);
        $this->api('POST', "/$id/resume", $employee)->assertOk()->assertJsonPath('data.status', 'active');
        $this->api('POST', "/$id/run", $employee)->assertStatus(202);
        $this->api('POST', "/$id/activate", $employee)->assertStatus(409);
    }

    public function test_resuming_does_not_replay_what_happened_while_paused(): void
    {
        $employee = $this->employee();
        $id = $this->personalWorkflow($employee);
        $before = DB::table(Tables::AUTOMATION)->where('id', $id)->value('activated_at');
        $this->api('POST', "/$id/pause", $employee)->assertOk();
        $this->tick('+3 hours');

        $this->api('POST', "/$id/resume", $employee)->assertOk();

        $this->assertGreaterThan($before, DB::table(Tables::AUTOMATION)->where('id', $id)->value('activated_at'), 'activation is re-stamped, so events from the pause are never acted on');
    }

    public function test_archiving_hides_the_workflow_and_cancels_what_was_waiting(): void
    {
        $employee = $this->employee();
        $id = $this->personalWorkflow($employee);
        $runId = (int) $this->api('POST', "/$id/run", $employee)->json('data.run_id');

        $this->api('DELETE', "/$id", $employee)->assertOk();

        $this->api('GET', "/$id", $employee)->assertNotFound();
        $this->api('GET', '', $employee)->assertJsonPath('data.total', 0);
        $this->assertSame('cancelled', DB::table(Tables::RUN)->where('id', $runId)->value('status'));
        $this->assertSame(1, DB::table(Tables::VERSION)->where('automation_id', $id)->count(), 'the history stays');
    }

    // ─── running ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_same_idempotency_key_is_the_same_run_so_a_double_click_starts_one(): void
    {
        $employee = $this->employee();
        $id = $this->personalWorkflow($employee);

        $first = $this->api('POST', "/$id/run", $employee, ['idempotency_key' => 'click-1'])->assertStatus(202);
        $second = $this->api('POST', "/$id/run", $employee, ['idempotency_key' => 'click-1'])->assertStatus(202);
        $third = $this->api('POST', "/$id/run", $employee, ['idempotency_key' => 'click-2'])->assertStatus(202);

        $this->assertTrue($first->json('data.created'));
        $this->assertFalse($second->json('data.created'));
        $this->assertSame($first->json('data.run_id'), $second->json('data.run_id'));
        $this->assertNotSame($first->json('data.run_id'), $third->json('data.run_id'));
        $this->assertSame(2, DB::table(Tables::RUN)->where('automation_id', $id)->count());
    }

    public function test_an_event_workflow_cannot_be_run_by_hand(): void
    {
        $admin = $this->admin();
        $id = (int) $this->api('POST', '', $admin, ['name' => 'On event', 'scope_type' => 'tenant', 'module' => 'lms', 'definition' => ['trigger' => ['kind' => 'event', 'event' => 'test.thing_happened'], 'steps' => [['key' => 's', 'type' => 'notify', 'params' => ['to' => 'subject', 'title' => 'x']]]]])->assertCreated()->json('data.id');
        $this->api('POST', "/$id/activate", $admin)->assertOk();

        $this->api('POST', "/$id/run", $admin)->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'Try it'));
    }

    public function test_a_run_tells_its_story_in_plain_words(): void
    {
        $employee = $this->employee(['first_name' => 'Meera', 'last_name' => 'Shah']);
        $id = $this->personalWorkflow($employee, 'Weekly report');
        $runId = (int) $this->api('POST', "/$id/run", $employee)->json('data.run_id');
        $executor = new RunExecutor(ProviderRegistry::shared());
        $executor->execute($executor->claim($runId, Utc::now()), Utc::now()->addMinute());

        $run = $this->api('GET', "/runs/$runId", $employee)->assertOk()->json('data');

        $this->assertSame('Done', $run['status_label']);
        $this->assertSame('Meera Shah pressed Run.', $run['why']);
        $this->assertSame('Tell you', $run['steps'][0]['sentence']);
        $this->assertSame('Told 1 person: "Weekly report".', $run['steps'][0]['result']);
        $this->assertSame(1, $run['records_affected']);
        $this->assertNull($run['next']);
        $this->assertFalse($run['can_cancel']);
        $encoded = json_encode($run);
        foreach (['claimed_by', 'lease', 'idempotency', 'dedupe'] as $internal) {
            $this->assertStringNotContainsStringIgnoringCase($internal, $encoded, "$internal is internal and must not reach a screen");
        }
        $this->assertSame(1, $this->api('GET', '/runs', $employee)->json('data.total'));
    }

    public function test_a_run_is_visible_exactly_when_its_workflow_is(): void
    {
        $mine = $this->employee();
        $colleague = $this->employee();
        $id = $this->personalWorkflow($mine);
        $runId = (int) $this->api('POST', "/$id/run", $mine)->json('data.run_id');

        $this->api('GET', "/runs/$runId", $colleague)->assertNotFound();
        $this->api('GET', '/runs', $colleague)->assertJsonPath('data.total', 0);
        $this->api('POST', "/runs/$runId/cancel", $colleague)->assertNotFound();
    }

    public function test_a_run_can_be_cancelled_and_a_failed_run_retried(): void
    {
        $admin = $this->admin();
        $id = (int) $this->api('POST', '', $admin, ['name' => 'Fails', 'scope_type' => 'tenant', 'module' => 'platform', 'definition' => ['trigger' => ['kind' => 'manual'], 'steps' => [['key' => 'x', 'type' => 'test.refuse', 'params' => ['to' => 'owner']]], 'settings' => ['pause_after_failures' => 0]]])->assertCreated()->json('data.id');
        $this->api('POST', "/$id/activate", $admin)->assertOk();

        $queued = (int) $this->api('POST', "/$id/run", $admin, ['idempotency_key' => 'a'])->json('data.run_id');
        $this->api('POST', "/runs/$queued/cancel", $admin)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->api('POST', "/runs/$queued/cancel", $admin)->assertStatus(409);
        $this->api('POST', "/runs/$queued/retry", $admin)->assertStatus(409);

        $failing = (int) $this->api('POST', "/$id/run", $admin, ['idempotency_key' => 'b'])->json('data.run_id');
        $executor = new RunExecutor(ProviderRegistry::shared());
        $executor->execute($executor->claim($failing, Utc::now()), Utc::now()->addMinute());
        $this->assertSame('failed', DB::table(Tables::RUN)->where('id', $failing)->value('status'));

        $this->api('POST', "/runs/$failing/retry", $admin)->assertOk()->assertJsonPath('data.status', 'queued');
        $this->assertSame(1, (int) DB::table(Tables::RUN)->where('id', $failing)->value('manual_retries'));
        $this->assertSame('pending', DB::table(Tables::STEP)->where('run_id', $failing)->value('status'), 'the failed step starts again');
    }

    public function test_hand_retries_are_capped(): void
    {
        config(['automation.limits.max_manual_retries' => 2]);
        $admin = $this->admin();
        $id = $this->workflow(['steps' => [$this->step('x', 'test.refuse')], 'settings' => ['retries' => 0, 'overlap' => 'skip', 'misfire' => 'fire_once', 'misfire_grace_min' => 60, 'pause_after_failures' => 0]], ['owner_user_id' => $admin['id']]);
        $run = $this->queueRun($id);
        $executor = new RunExecutor(ProviderRegistry::shared());

        foreach ([1, 2] as $n) {
            $executor->execute($executor->claim($run, Utc::now()), Utc::now()->addMinute());
            $this->api('POST', "/runs/$run/retry", $admin)->assertOk();
        }
        $executor->execute($executor->claim($run, Utc::now()), Utc::now()->addMinute());

        $this->api('POST', "/runs/$run/retry", $admin)->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'Fix the cause'));
    }

    // ─── preview writes nothing ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_preview_describes_the_workflow_and_writes_nothing(): void
    {
        $employee = $this->employee();
        $before = [DB::table(Tables::AUTOMATION)->count(), DB::table(Tables::VERSION)->count(), DB::table(Tables::RUN)->count(), DB::table('g2g_notification')->count()];

        $preview = $this->api('POST', '/preview', $employee, ['scope_type' => 'personal', 'definition' => $this->manual('Hi')])->assertOk()->json('data');

        $this->assertSame('When someone presses Run, tell you.', $preview['sentence']);
        $this->assertSame([], $preview['problems']);
        $this->assertSame(1, $preview['steps'][0]['reaches'], 'the step would reach one person: the owner');
        $this->assertSame($before, [DB::table(Tables::AUTOMATION)->count(), DB::table(Tables::VERSION)->count(), DB::table(Tables::RUN)->count(), DB::table('g2g_notification')->count()]);
    }

    public function test_preview_reports_a_word_the_scope_may_not_use_without_saving_anything(): void
    {
        $head = $this->person('department_head', [self::MY => self::ALL]);
        $dept = $this->department(self::T, $head['id']);

        $preview = $this->api('POST', '/preview', $head, ['scope_type' => 'department', 'scope_ref' => $dept, 'definition' => ['trigger' => ['kind' => 'manual'], 'steps' => [['key' => 's', 'type' => 'notify', 'params' => ['to' => 'team', 'title' => 'x']]]]])->assertOk()->json('data');

        $this->assertArrayHasKey('steps.0.params.to', $preview['problems'], 'a department workflow may not use the team word');
    }

    // ─── the screens' own data ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_registry_and_health_answer_for_anyone_who_may_read(): void
    {
        $employee = $this->employee();

        $registry = $this->api('GET', '/registry', $employee)->assertOk()->json('data');
        $this->assertContains('notify', array_column($registry['actions'], 'key'));
        $this->assertContains('test.thing_happened', array_column($registry['triggers'], 'type'));
        $this->assertSame(['owner', 'subject'], $registry['scopes'][0]['targets'], 'a personal workflow is offered only its own people');

        $health = $this->api('GET', '/health', $employee)->assertOk()->json('data');
        $this->assertSame('never', $health['status']);
        $this->assertStringContainsString('never run', $health['message']);
    }

    public function test_the_list_filters_and_pages(): void
    {
        $admin = $this->admin();
        foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
            $this->api('POST', '', $admin, ['name' => $name, 'scope_type' => 'tenant', 'module' => 'lms', 'definition' => $this->manual()])->assertCreated();
        }

        $this->assertSame(3, $this->api('GET', '', $admin)->json('data.total'));
        $this->assertSame(1, $this->api('GET', '?q=bet', $admin)->json('data.total'));
        $this->assertSame(0, $this->api('GET', '?status=active', $admin)->json('data.total'));
        $page = $this->api('GET', '?limit=2&page=2', $admin)->json('data');
        $this->assertCount(1, $page['rows']);
        $this->assertFalse($page['has_more']);
        $this->assertSame(3, $page['total']);
    }

    public function test_a_row_offers_only_the_buttons_the_person_may_press(): void
    {
        $viewer = $this->person('hr_manager', [self::LMS => ['view']]);
        $admin = $this->admin();
        $id = (int) $this->api('POST', '', $admin, ['name' => 'Org wide', 'scope_type' => 'tenant', 'module' => 'lms', 'definition' => $this->manual()])->json('data.id');
        $this->api('POST', "/$id/activate", $admin)->assertOk();

        $forViewer = $this->api('GET', '', $viewer)->json('data.rows.0.can');
        $forAdmin = $this->api('GET', '', $admin)->json('data.rows.0.can');

        $this->assertSame(['edit' => false, 'run' => false, 'pause' => false, 'archive' => false], $forViewer);
        $this->assertSame(['edit' => true, 'run' => true, 'pause' => true, 'archive' => true], $forAdmin);
    }
}
