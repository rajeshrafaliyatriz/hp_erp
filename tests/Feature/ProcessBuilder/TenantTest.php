<?php

namespace Tests\Feature\ProcessBuilder;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * Two organisations (B5, CONTRACT.md section 6): another organisation's id is "not found" on EVERY route that names one, its lists show none of ours, a request body cannot
 * name our rows, and the organisation is the token owner's own, never the one a request asks for (a platform owner included: platform owner accounts get no bypass).
 *
 * Tenant 1 is the one with the data; tenant 2's administrator holds every right there is IN TENANT 2, so the only thing standing between them and tenant 1's rows is the filter.
 */
class TenantTest extends TestCase
{
    use BuildsProcessApiWorld;

    private array $mine;

    private array $theirs;

    private int $process;

    private int $run;

    private int $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
        $this->mine = $this->makeAdmin();
        $this->theirs = $this->makeAdmin($this->OTHER_T);

        $this->process = $this->makeProcess(['name' => 'Ours', 'start_policy' => 'everyone', 'is_template' => 1], $this->ann);
        $this->makePublished($this->process);
        $this->run = $this->makeRun($this->process, DB::table('department_process_steps')->where('process_id', $this->process)->where('step_type', 'task')->value('node_key'), $this->ann)['run'];
        $this->group = (int) $this->callApi('POST', '/groups', $this->mine, ['label' => 'Our group'])->json('data.id');
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    public function test_another_organisations_administrator_finds_every_route_that_names_one_of_our_ids_not_found(): void
    {
        $node = DB::table('department_process_steps')->where('process_id', $this->process)->where('step_type', 'task')->value('node_key');
        $p = $this->process;
        $calls = [
            ['GET', "/processes/{$p}", []],
            ['POST', "/processes/{$p}/validate", []],
            ['GET', "/processes/{$p}/versions", []],
            ['POST', "/processes/{$p}/duplicate", []],
            ['PUT', "/processes/{$p}", ['etag' => 'x', 'name' => 'Taken']],
            ['PUT', "/processes/{$p}/graph", ['etag' => 'x', 'steps' => [], 'edges' => []]],
            ['POST', "/processes/{$p}/publish", []],
            ['POST', "/processes/{$p}/versions/1/restore", []],
            ['DELETE', "/processes/{$p}", []],
            ['PUT', "/groups/{$this->group}", ['label' => 'Taken']],
            ['DELETE', "/groups/{$this->group}", []],
            ['GET', "/runs/{$this->run}", []],
            ['POST', "/processes/{$p}/runs", []],
            ['POST', "/runs/{$this->run}/steps/{$node}/complete", ['override_reason' => 'x']],
            ['POST', "/runs/{$this->run}/steps/{$node}/claim", []],
            ['POST', "/runs/{$this->run}/steps/{$node}/skip", []],
            ['POST', "/runs/{$this->run}/steps/{$node}/reassign", ['user_id' => $this->olive]],
            ['POST', "/runs/{$this->run}/cancel", []],
        ];

        foreach ($calls as [$method, $path, $body]) {
            $this->callApi($method, $path, $this->theirs, $body)->assertNotFound();
        }

        $this->assertSame([], $this->engine->calls, 'the engine was never asked');
        $this->assertSame('Ours', DB::table('department_processes')->where('id', $p)->value('name'));
        $this->assertNull(DB::table('department_processes')->where('id', $p)->value('deleted_at'));
        $this->assertNull(DB::table('process_groups')->where('id', $this->group)->value('deleted_at'));
        $this->assertSame('Our group', DB::table('process_groups')->where('id', $this->group)->value('label'));
        $this->assertSame('running', DB::table('department_process_runs')->where('id', $this->run)->value('status'));
        $this->assertSame(1, DB::table('department_processes')->count(), 'and nothing was made on the way');
    }

    public function test_the_lists_of_another_organisation_show_none_of_ours(): void
    {
        foreach (['/processes', '/processes?status=all', '/processes?templates=1', '/runs', '/runs?mine=1', '/startable', '/queue'] as $path) {
            $response = $this->callApi('GET', $path, $this->theirs)->assertOk();
            $this->assertSame([], $response->json('data.rows'), $path);
        }

        $groups = array_column($this->callApi('GET', '/groups', $this->theirs)->json('data.groups'), 'key');
        $this->assertNotContains('u_our_group', $groups);

        $catalog = $this->callApi('GET', '/catalog', $this->theirs)->assertOk()->json('data');
        $this->assertSame(0, $catalog['organization']['process_count'] + collect($catalog['modules'])->sum('process_count'));
        $this->assertNotContains('process:' . $this->process, array_column($catalog['templates'], 'key'), 'our own template is not theirs to start from');
        $this->assertSame(['organizational-management', 'lms'], array_column($catalog['modules'], 'key'), 'their own menu, not ours');
        $this->assertSame([], $catalog['departments']);
    }

    public function test_a_request_body_cannot_name_our_rows(): void
    {
        $dept = $this->makeDepartment('Ours only');
        $base = ['name' => 'Smuggler', 'scope_type' => 'organization'];

        $this->callApi('POST', '/processes', $this->theirs, $base + ['from' => ['kind' => 'process', 'id' => $this->process]])->assertNotFound();
        $this->callApi('POST', '/processes', $this->theirs, $base + ['from' => ['kind' => 'template', 'key' => 'process:' . $this->process]])->assertNotFound();
        $this->callApi('POST', '/processes', $this->theirs, ['name' => 'X', 'scope_type' => 'department', 'department_id' => $dept])->assertStatus(422)->assertJsonPath('message', 'That department does not exist.');
        $this->callApi('POST', '/processes', $this->theirs, $base + ['group_key' => 'u_our_group'])->assertStatus(422)->assertJsonPath('message', 'Choose a group from the list, or create it first.');
        $this->callApi('POST', '/processes', $this->theirs, ['name' => 'X', 'scope_type' => 'module', 'module_key' => 'hrms'])->assertStatus(422)->assertJsonPath('message', 'That module is not available to this organisation.');
        $this->callApi('POST', '/processes', $this->theirs, ['name' => 'X', 'scope_type' => 'module', 'module_key' => 'crm/support'])->assertStatus(422);
        $this->assertSame(1, DB::table('department_processes')->count());

        // a person of ours cannot be given a step of theirs, and a step of ours cannot go to a person of theirs
        $mineRun = $this->makeProcess(['sub_institute_id' => $this->OTHER_T, 'start_policy' => 'everyone'], $this->olive);
        $this->makePublished($mineRun);
        $theirRun = $this->makeRun($mineRun, DB::table('department_process_steps')->where('process_id', $mineRun)->where('step_type', 'task')->value('node_key'), $this->olive)['run'];
        $this->callApi('POST', "/runs/{$theirRun}/steps/" . DB::table('department_process_steps')->where('process_id', $mineRun)->where('step_type', 'task')->value('node_key') . '/reassign', $this->theirs, ['user_id' => $this->ann])
            ->assertStatus(422)->assertJsonPath('message', 'Choose an active person of this organisation.');
    }

    public function test_the_organisation_is_the_token_owners_own_whatever_the_request_says(): void
    {
        // the request names organisation 1 in every way a request can
        $named = $this->withHeaders($this->theirs['h'] + ['X-AI-Institute-Id' => (string) $this->T, 'X-MCP-Institute-Id' => (string) $this->T]);

        $made = $named->postJson(self::BASE . '/processes?sub_institute_id=' . $this->T, ['name' => 'Theirs', 'scope_type' => 'organization', 'sub_institute_id' => $this->T])->assertCreated();

        $this->assertSame($this->OTHER_T, (int) DB::table('department_processes')->where('id', $made->json('data.id'))->value('sub_institute_id'));
        $list = $named->getJson(self::BASE . '/processes?sub_institute_id=' . $this->T)->assertOk()->json('data.rows');
        $this->assertSame(['Theirs'], array_column($list, 'name'), 'their list, however loudly the request asks for ours');
    }

    public function test_a_platform_owner_gets_no_bypass_of_the_tenant_filter(): void
    {
        Schema::create('platform_owners', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->timestamp('revoked_at')->nullable();
        });
        DB::table('platform_owners')->insert(['user_id' => $this->theirs['id']]);

        // the AI console lets a platform owner act in an organisation they name; the Process builder must not
        $named = $this->withHeaders($this->theirs['h'] + ['X-AI-Institute-Id' => (string) $this->T]);

        $this->assertSame([], $named->getJson(self::BASE . '/processes')->assertOk()->json('data.rows'));
        $named->getJson(self::BASE . "/processes/{$this->process}")->assertNotFound();
        $named->getJson(self::BASE . "/runs/{$this->run}")->assertNotFound();
        $made = $named->postJson(self::BASE . '/processes', ['name' => 'Theirs', 'scope_type' => 'organization'])->assertCreated();
        $this->assertSame($this->OTHER_T, (int) DB::table('department_processes')->where('id', $made->json('data.id'))->value('sub_institute_id'));
        $this->assertSame(1, DB::table('department_processes')->where('sub_institute_id', $this->T)->count(), 'nothing was added to ours');
    }

    public function test_the_events_of_a_change_are_filed_under_the_organisation_that_made_it(): void
    {
        $this->callApi('POST', '/processes', $this->theirs, ['name' => 'Theirs', 'scope_type' => 'organization'])->assertCreated();

        $events = DB::table('g2g_event')->where('type', 'process.definition.created')->get();

        $this->assertSame([$this->OTHER_T], $events->pluck('sub_institute_id')->map(fn ($t) => (int) $t)->unique()->all());
        $this->assertSame([$this->theirs['id']], $events->pluck('actor_id')->map(fn ($t) => (int) $t)->unique()->all());
    }
}
