<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Graph\Problem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * The process definitions through the real routes, middleware and tokens (B5, CONTRACT.md section 5): make, open, list, change, replace the steps, check, publish, restore,
 * copy, delete. The graph validator is a fake (track A's is a skeleton); every test that depends on what the REAL one says is in RealValidatorTest.
 */
class ApiDefinitionTest extends TestCase
{
    use BuildsProcessApiWorld;

    private const SUMMARY = [
        'id', 'name', 'code', 'description', 'scope_type', 'module_key', 'module_label', 'submodule_key', 'submodule_label', 'department_id', 'department_name', 'group_key',
        'group_label', 'group_is_custom', 'status', 'current_version', 'is_template', 'start_policy', 'step_count', 'running_runs', 'updated_at', 'updated_by_name', 'can',
    ];

    private array $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
        $this->boss = $this->makeAdmin();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> the detail of a process made through the API */
    private function made(array $body = [], ?array $as = null): array
    {
        return $this->callApi('POST', '/processes', $as ?? $this->boss, $body + ['name' => 'Leave exception', 'scope_type' => 'organization'])->assertCreated()->json('data');
    }

    // ─── making ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_blank_process_is_a_draft_that_starts_and_ends_and_carries_its_place_explicitly(): void
    {
        $p = $this->made();

        $this->assertSame(self::SUMMARY, array_slice(array_keys($p), 0, count(self::SUMMARY)), 'the summary of the contract, in its order');
        $this->assertSame(['steps', 'edges', 'validation', 'unpublished_changes', 'etag', 'import_issues'], array_slice(array_keys($p), count(self::SUMMARY)), 'import_issues is what a pasted list could not give: empty here');
        $this->assertSame(['draft', 0, 'organization', 'builders', false], [$p['status'], $p['current_version'], $p['scope_type'], $p['start_policy'], $p['is_template']]);
        $this->assertSame(['start', 'end'], array_column($p['steps'], 'step_type'));
        $this->assertCount(1, $p['edges']);

        $row = DB::table('department_processes')->where('id', $p['id'])->first();
        $this->assertSame(0, $row->department_id, 'department_id is written as 0 outside a department, never left NULL or to a default');
        $this->assertNull($row->legacy_ref);
        $this->assertSame($this->boss['id'], (int) $row->created_by);
        $this->assertSame(0, $p['step_count'], 'Start and End are not steps a person does');
    }

    public function test_a_module_and_a_sub_module_are_stored_with_their_labels(): void
    {
        $p = $this->made(['scope_type' => 'module', 'module_key' => 'events', 'submodule_key' => 'organizational-management/organization-setup']);

        $this->assertSame(['organizational-management', 'Organizational Management', 'organizational-management/organization-setup', 'Organization Setup'],
            [$p['module_key'], $p['module_label'], $p['submodule_key'], $p['submodule_label']], 'events is the old key; it files under Organizational Management');
        $this->assertSame(0, (int) DB::table('department_processes')->where('id', $p['id'])->value('department_id'));
    }

    public function test_a_place_the_organisation_does_not_have_is_refused(): void
    {
        $other = $this->makeDepartment('Theirs', null, $this->OTHER_T);

        $this->callApi('POST', '/processes', $this->boss, ['name' => 'X', 'scope_type' => 'module', 'module_key' => 'no-such'])->assertStatus(422)->assertJsonPath('message', 'That module is not available to this organisation.');
        $this->callApi('POST', '/processes', $this->boss, ['name' => 'X', 'scope_type' => 'module', 'module_key' => 'hrms', 'submodule_key' => 'lms/learning'])->assertStatus(422)->assertJsonPath('message', 'That sub-module does not belong to that module.');
        $this->callApi('POST', '/processes', $this->boss, ['name' => 'X', 'scope_type' => 'department', 'department_id' => 999])->assertStatus(422)->assertJsonPath('message', 'That department does not exist.');
        $this->callApi('POST', '/processes', $this->boss, ['name' => 'X', 'scope_type' => 'department', 'department_id' => $other])->assertStatus(422)->assertJsonPath('message', 'That department does not exist.');
        $this->callApi('POST', '/processes', $this->boss, ['name' => 'X'])->assertStatus(422)->assertJsonPath('errors.scope_type.0', 'Required.');
        $this->callApi('POST', '/processes', $this->boss, ['name' => '  ', 'scope_type' => 'organization'])->assertStatus(422)->assertJsonPath('message', 'Give the process a name.');
        $this->callApi('POST', '/processes', $this->boss, ['name' => str_repeat('n', 192), 'scope_type' => 'organization'])->assertStatus(422)->assertJsonPath('message', 'A process name can be at most 191 characters.');
        $this->assertSame(0, DB::table('department_processes')->count(), 'nothing was made by any refused call');
    }

    public function test_a_starter_template_makes_steps_with_suggestions_and_nobody_assigned(): void
    {
        $p = $this->made(['name' => 'Joiner', 'scope_type' => 'module', 'module_key' => 'hrms', 'from' => ['kind' => 'template', 'key' => 'hrms.onboarding']]);

        $this->assertSame('Onboard a new joiner before their first day', $p['description']);
        $this->assertSame('hrms.onboarding_offboarding', $p['group_key'], 'the template says where it is filed');
        $this->assertSame(4, $p['step_count']);
        $steps = $p['steps'];
        $this->assertSame('An offer is accepted', $steps[0]['title']);
        $this->assertSame([null, null, null, null], array_column(array_slice($steps, 1, 4), 'assignee_type'), 'a suggestion is not an assignment');
        $this->assertSame('IT', $steps[1]['config']['actor_hint']);
        $this->assertSame('Nobody yet', $steps[1]['assignee_label']);
        $this->assertSame('approval', $steps[3]['step_type']);
        $codes = array_column($p['validation'], 'code');
        $this->assertSame(['no_assignee', 'no_assignee', 'no_assignee', 'no_assignee'], $codes, 'so it cannot be published until somebody is chosen');
    }

    public function test_a_generic_template_inside_a_department_points_its_steps_at_the_department_head_as_the_old_tab_did(): void
    {
        $dept = $this->makeDepartment('Hiring', $this->ann);

        $inDept = $this->made(['name' => 'Hiring', 'scope_type' => 'department', 'department_id' => $dept, 'from' => ['kind' => 'template', 'key' => 'recruitment']]);
        $assigned = collect($inDept['steps'])->whereIn('step_type', ['task', 'approval'])->pluck('assignee_type')->unique()->all();
        $this->assertSame(['department_head'], $assigned);
        $this->assertSame([], $inDept['validation'], 'publishable at once, as the old Department tab was');
        $this->assertSame('recruitment', $inDept['group_key']);

        $inModule = $this->made(['name' => 'Hiring 2', 'scope_type' => 'module', 'module_key' => 'talent', 'from' => ['kind' => 'template', 'key' => 'recruitment']]);
        $this->assertSame([null], collect($inModule['steps'])->whereIn('step_type', ['task', 'approval'])->pluck('assignee_type')->unique()->all(), 'a department head means nothing outside a department');
    }

    public function test_a_template_with_a_fork_keeps_its_two_ways(): void
    {
        $p = $this->made(['scope_type' => 'module', 'module_key' => 'crm', 'from' => ['kind' => 'template', 'key' => 'crm.lead_follow_up']]);

        $byKey = collect($p['steps'])->keyBy('node_key');
        $decision = collect($p['steps'])->firstWhere('step_type', 'decision');
        $out = collect($p['edges'])->where('source_node_key', $decision['node_key']);

        $this->assertSame(['No', 'Yes'], $out->pluck('label')->sort()->values()->all());
        $this->assertSame(['Book a discovery call', 'Record why the lead was closed'], $out->map(fn ($e) => $byKey[$e['target_node_key']]['title'])->sort()->values()->all());
    }

    public function test_an_unknown_template_or_way_to_start_is_refused(): void
    {
        $this->callApi('POST', '/processes', $this->boss, ['name' => 'X', 'scope_type' => 'organization', 'from' => ['kind' => 'template', 'key' => 'nope.nothing']])->assertNotFound()->assertJsonPath('message', 'That template was not found.');
        $this->callApi('POST', '/processes', $this->boss, ['name' => 'X', 'scope_type' => 'organization', 'from' => ['kind' => 'magic']])->assertStatus(422);
        $this->assertSame(0, DB::table('department_processes')->count());
    }

    public function test_a_process_can_be_started_from_a_copy_of_another_the_person_can_see(): void
    {
        $source = $this->makeProcess(['name' => 'Original', 'scope_type' => 'organization', 'description' => 'Source text']);

        $copy = $this->made(['name' => 'Copy of it', 'scope_type' => 'module', 'module_key' => 'lms', 'from' => ['kind' => 'process', 'id' => $source]]);

        $this->assertSame(['Start', 'Do the work', 'Done'], array_column($copy['steps'], 'title'));
        $this->assertSame('Source text', $copy['description']);
        $this->assertSame('lms', $copy['module_key']);
        $this->assertNotSame($source, $copy['id']);
        $this->assertSame(3, DB::table('department_process_steps')->where('process_id', $source)->count(), 'the original is untouched');
    }

    public function test_duplicate_copies_the_steps_into_a_new_draft_and_never_the_migration_mark_or_the_versions(): void
    {
        $id = $this->makeProcess(['name' => 'Original', 'status' => 'active', 'current_version' => 1, 'code' => 'ORG-1', 'is_template' => 1, 'legacy_ref' => 'g2g_process:7', 'start_policy' => 'everyone']);
        $this->makePublished($id);

        $copy = $this->callApi('POST', "/processes/{$id}/duplicate", $this->boss)->assertCreated()->json('data');

        $this->assertSame('Original (copy)', $copy['name']);
        $this->assertSame(['draft', 0, null, false, 'builders'], [$copy['status'], $copy['current_version'], $copy['code'], $copy['is_template'], $copy['start_policy']]);
        $this->assertNull(DB::table('department_processes')->where('id', $copy['id'])->value('legacy_ref'), 'the unique migration mark must not be copied');
        $this->assertSame(0, DB::table('department_process_versions')->where('process_id', $copy['id'])->count());
        $this->assertSame(['Start', 'Do the work', 'Done'], array_column($copy['steps'], 'title'));
        $this->assertCount(2, $copy['edges']);
        $this->callApi('POST', "/processes/{$id}/duplicate", $this->boss, ['name' => 'Renamed copy'])->assertCreated()->assertJsonPath('data.name', 'Renamed copy');
    }

    // ─── reading ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_opening_a_process_shows_its_steps_in_the_order_they_were_saved_with_who_does_each(): void
    {
        $id = $this->makeProcess(['name' => 'Opened', 'updated_by' => $this->boss['id']]);

        $p = $this->callApi('GET', "/processes/{$id}", $this->boss)->assertOk()->json('data');

        $this->assertSame([0, 1, 2], array_column($p['steps'], 'order'));
        $this->assertSame(['Start', 'Do the work', 'Done'], array_column($p['steps'], 'title'));
        $this->assertSame([null, 'Ann Assignee', null], array_column($p['steps'], 'assignee_label'), 'start and end need nobody; a named person is named');
        $this->assertSame(['node_key', 'step_type', 'title', 'description', 'assignee_type', 'assignee_value', 'assignee_label', 'sla_value', 'sla_unit', 'linked_sop_id', 'linked_policy_id', 'linked_rule_id', 'is_required', 'config', 'position_x', 'position_y', 'order'], array_keys($p['steps'][1]));
        $this->assertSame(2, $p['steps'][1]['sla_value']);
        $this->assertSame('Admin Tester', $p['updated_by_name']);
        $this->assertSame(1, $p['step_count']);
        $this->assertIsString($p['etag']);
        $this->assertSame(['source_node_key', 'target_node_key', 'label', 'order', 'condition'], array_keys($p['edges'][0]));
    }

    public function test_the_validator_is_asked_for_every_process_that_is_opened_and_its_problems_are_returned(): void
    {
        $id = $this->makeProcess(['scope_type' => 'department', 'department_id' => $this->makeDepartment()], null, false);
        $this->makeStep($id, 'task', 'Orphan task');   // no start, no end, nobody to do it

        $p = $this->callApi('GET', "/processes/{$id}", $this->boss)->assertOk()->json('data');

        $this->assertSame(['no_start', 'no_end', 'no_assignee'], array_column($p['validation'], 'code'));
        $this->assertSame(['code' => 'no_assignee', 'node_key' => $p['steps'][0]['node_key'], 'message' => '"Orphan task" needs somebody to do it.'], $p['validation'][2]);
        $this->assertSame('department', $this->validator->calls[0]['scope'], 'the validator is told where the process belongs');
    }

    public function test_the_list_is_paged_searched_and_filtered_on_the_server(): void
    {
        $dept = $this->makeDepartment('Finance');
        $this->makeProcess(['name' => 'Alpha org', 'category' => 'recruitment']);
        $this->makeProcess(['name' => 'Beta module', 'scope_type' => 'module', 'module_key' => 'hrit-solutions', 'submodule_key' => 'hrit-solutions/leave-management', 'module_label' => 'HRIT Management', 'submodule_label' => 'Leave management']);
        $this->makeProcess(['name' => 'Gamma dept', 'scope_type' => 'department', 'department_id' => $dept, 'code' => 'G-1']);
        $this->makeProcess(['name' => 'Delta template', 'is_template' => 1]);
        $this->makeProcess(['name' => 'Epsilon archived', 'status' => 'archived']);
        $this->makeProcess(['name' => 'Other organisation', 'sub_institute_id' => $this->OTHER_T]);
        $this->makeProcess(['name' => 'Deleted', 'deleted_at' => now()]);

        $names = fn (string $q = '') => array_column($this->callApi('GET', '/processes' . $q, $this->boss)->assertOk()->json('data.rows'), 'name');

        $this->assertEqualsCanonicalizing(['Alpha org', 'Beta module', 'Gamma dept', 'Delta template'], $names(), 'this organisation\'s, not deleted, archived ones kept out of the way');
        $this->assertSame(['Epsilon archived'], $names('?status=archived'));
        $this->assertCount(5, $names('?status=all'));
        $this->assertSame(['Beta module'], $names('?scope=module'));
        $this->assertSame(['Beta module'], $names('?module=hrms'), 'a Platform Services key finds the module');
        $this->assertSame(['Beta module'], $names('?module=hrit-solutions&submodule=hrit-solutions/leave-management'));
        $this->assertSame(['Gamma dept'], $names("?department={$dept}"));
        $this->assertSame(['Alpha org'], $names('?group=recruitment'));
        $this->assertSame(['Gamma dept'], $names('?q=g-1'), 'search reaches the code');
        $this->assertSame(['Delta template'], $names('?templates=1'));
        $this->callApi('GET', '/processes?scope=nonsense', $this->boss)->assertStatus(422);
        $this->callApi('GET', '/processes?status=weird', $this->boss)->assertStatus(422);

        $paged = $this->callApi('GET', '/processes?limit=2&page=2', $this->boss)->assertOk()->json('data');
        $this->assertSame(['total' => 4, 'page' => 2, 'per_page' => 2, 'has_more' => false], array_diff_key($paged, ['rows' => 1]));
        $this->assertCount(2, $paged['rows']);
        $this->assertSame(200, $this->callApi('GET', '/processes?limit=9999', $this->boss)->json('data.per_page'), 'the page size is capped');
    }

    public function test_a_row_of_the_list_says_where_it_belongs_how_big_it_is_and_what_the_person_may_do(): void
    {
        $dept = $this->makeDepartment('Finance');
        $id = $this->makeProcess(['name' => 'Row', 'scope_type' => 'department', 'department_id' => $dept, 'status' => 'active', 'current_version' => 1, 'start_policy' => 'everyone']);
        $this->makePublished($id);
        $this->makeRun($id, null, null);
        $this->makeRun($id, null, null, ['status' => 'completed']);

        $row = $this->callApi('GET', '/processes', $this->boss)->assertOk()->json('data.rows.0');

        $this->assertSame(array_slice(self::SUMMARY, 0, 23), array_keys($row));
        $this->assertSame(['Finance', 1, 1], [$row['department_name'], $row['step_count'], $row['running_runs']], 'the department\'s name; one step; one run still going');
        $this->assertSame(['edit' => true, 'delete' => true, 'start' => true, 'publish' => true], $row['can']);
    }

    public function test_a_process_of_a_department_that_no_longer_exists_is_still_listed(): void
    {
        $gone = $this->makeDepartment('Merged away');
        $id = $this->makeProcess(['name' => 'Orphan of a merge', 'scope_type' => 'department', 'department_id' => $gone]);
        DB::table('hrms_departments')->where('id', $gone)->delete();

        $rows = $this->callApi('GET', '/processes', $this->boss)->assertOk()->json('data.rows');

        $this->assertSame([$id], array_column($rows, 'id'), 'a join that needs the department would lose the process the day its department is merged');
        $this->assertNull($rows[0]['department_name']);
        $this->assertSame($gone, $rows[0]['department_id']);
    }

    // ─── changing the details ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_details_change_and_each_change_asks_for_the_etag_it_was_opened_with(): void
    {
        $p = $this->made();
        $this->callApi('POST', '/groups', $this->boss, ['label' => 'Vendor audits'])->assertCreated();

        $this->callApi('PUT', "/processes/{$p['id']}", $this->boss, ['name' => 'No etag'])->assertStatus(422)->assertJsonPath('message', 'Open the process again before saving it.');

        $saved = $this->callApi('PUT', "/processes/{$p['id']}", $this->boss, [
            'etag' => $p['etag'], 'name' => '  New <b>name</b> ', 'description' => 'Why it exists', 'code' => 'LV-1', 'group_key' => 'u_vendor_audits', 'start_policy' => 'everyone', 'is_template' => true,
        ])->assertOk()->json('data');

        $this->assertSame(['New name', 'Why it exists', 'LV-1', 'u_vendor_audits', 'everyone', true], [$saved['name'], $saved['description'], $saved['code'], $saved['group_key'], $saved['start_policy'], $saved['is_template']]);
        $this->assertSame($this->boss['id'], (int) DB::table('department_processes')->where('id', $p['id'])->value('updated_by'));
    }

    public function test_a_save_made_on_top_of_a_newer_one_is_refused_with_the_sentence_the_contract_gives(): void
    {
        $p = $this->made();
        $mine = $p['etag'];

        $theirs = $this->callApi('PUT', "/processes/{$p['id']}/graph", $this->makeAdmin(), ['etag' => $mine, 'steps' => $p['steps'], 'edges' => $p['edges']])->assertOk();
        $this->assertNotSame($mine, $theirs->json('data.etag'), 'a save changes the etag even when the clock has not moved (it is one frozen second in this test)');

        $this->callApi('PUT', "/processes/{$p['id']}", $this->boss, ['etag' => $mine, 'name' => 'Too late'])->assertStatus(409)->assertJsonPath('message', 'Somebody saved this process after you opened it.');
        $this->callApi('PUT', "/processes/{$p['id']}/graph", $this->boss, ['etag' => $mine, 'steps' => [], 'edges' => []])->assertStatus(409);
        $this->callApi('POST', "/processes/{$p['id']}/publish", $this->boss, ['etag' => $mine])->assertStatus(409);
        $this->assertSame('Leave exception', DB::table('department_processes')->where('id', $p['id'])->value('name'));
        $this->assertSame(2, DB::table('department_process_steps')->where('process_id', $p['id'])->count(), 'and nothing of the stale save was written');

        $this->callApi('PUT', "/processes/{$p['id']}", $this->boss, ['etag' => $theirs->json('data.etag'), 'name' => 'On time'])->assertOk();
    }

    public function test_where_a_process_belongs_cannot_be_changed_but_the_same_place_may_be_sent_back(): void
    {
        $p = $this->made(['scope_type' => 'module', 'module_key' => 'lms']);

        $this->callApi('PUT', "/processes/{$p['id']}", $this->boss, ['etag' => $p['etag'], 'scope_type' => 'organization'])->assertStatus(422)
            ->assertJsonPath('message', 'Where a process belongs cannot be changed. Copy it to the new place instead.');
        $this->callApi('PUT', "/processes/{$p['id']}", $this->boss, ['etag' => $p['etag'], 'module_key' => 'crm'])->assertStatus(422);
        $this->callApi('PUT', "/processes/{$p['id']}", $this->boss, ['etag' => $p['etag'], 'scope_type' => 'module', 'module_key' => 'lms', 'department_id' => 0, 'name' => 'Same place'])->assertOk();
    }

    public function test_archiving_and_bringing_back_follow_the_rules_of_a_process_that_was_or_was_not_published(): void
    {
        $id = $this->makeProcess(['status' => 'active', 'current_version' => 1]);
        $this->makePublished($id);
        $etag = fn () => $this->callApi('GET', "/processes/{$id}", $this->boss)->json('data.etag');

        $this->callApi('PUT', "/processes/{$id}", $this->boss, ['etag' => $etag(), 'status' => 'draft'])->assertStatus(422);
        $this->callApi('PUT', "/processes/{$id}", $this->boss, ['etag' => $etag(), 'status' => 'active'])->assertStatus(422)->assertJsonPath('message', 'A process becomes active when it is published.');
        $this->callApi('PUT', "/processes/{$id}", $this->boss, ['etag' => $etag(), 'status' => 'archived'])->assertOk()->assertJsonPath('data.status', 'archived');
        $this->callApi('PUT', "/processes/{$id}", $this->boss, ['etag' => $etag(), 'status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');

        $never = $this->makeProcess(['status' => 'archived', 'current_version' => 0]);
        $this->callApi('PUT', "/processes/{$never}", $this->boss, ['etag' => $this->callApi('GET', "/processes/{$never}", $this->boss)->json('data.etag'), 'status' => 'active'])->assertStatus(422)
            ->assertJsonPath('message', 'This process was never published. Publish it to make it active.');
    }

    // ─── replacing the steps ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_steps_are_replaced_as_a_whole_and_a_graph_with_problems_is_saved_and_the_problems_come_back(): void
    {
        $p = $this->made();
        $a = 'node-a';
        $b = 'node-b';
        $c = 'node-c';
        $steps = [
            $this->wireStep($a, 'start', 'Begin'),
            $this->wireStep($b, 'task', 'Check it', ['description' => 'Look <i>twice</i>', 'config' => ['actor_hint' => 'HR']]),   // nobody chosen: a problem, not a refusal
            $this->wireStep($c, 'end', 'Finish'),
        ];
        $edges = [['source_node_key' => $a, 'target_node_key' => $b], ['source_node_key' => $b, 'target_node_key' => $c, 'label' => 'Done']];

        $saved = $this->callApi('PUT', "/processes/{$p['id']}/graph", $this->boss, ['etag' => $p['etag'], 'steps' => $steps, 'edges' => $edges])->assertOk()
            ->assertJsonPath('message', 'Saved. 1 thing needs fixing before you can publish.');

        $this->assertSame(['Begin', 'Check it', 'Finish'], array_column($saved->json('data.steps'), 'title'));
        $this->assertSame('Look twice', $saved->json('data.steps.1.description'), 'markup is not stored');
        $this->assertSame(['actor_hint' => 'HR'], $saved->json('data.steps.1.config'));
        $this->assertSame(['no_assignee'], array_column($saved->json('data.validation'), 'code'));
        $this->assertSame(['Done'], array_values(array_filter(array_column($saved->json('data.edges'), 'label'))), 'an answer on a connection is kept');
        $this->assertSame(3, DB::table('department_process_steps')->where('process_id', $p['id'])->count(), 'the old two are gone, the new three are in');
    }

    public function test_a_graph_that_cannot_be_stored_is_refused_before_anything_changes(): void
    {
        $p = $this->made();
        $before = DB::table('department_process_steps')->where('process_id', $p['id'])->pluck('node_key')->all();
        $ok = [$this->wireStep('s', 'start', 'Start'), $this->wireStep('e', 'end', 'End')];

        $bad = [
            'a name that is too long' => [[...$ok, $this->wireStep('t', 'task', str_repeat('x', 192))], [], 'Step 3: the name is longer than 191 characters.'],
            'a step with no name' => [[...$ok, $this->wireStep('t', 'task', '  ')], [], 'Step 3 needs a name.'],
            'a type nobody knows' => [[$this->wireStep('s', 'wizard', 'Start')], [], 'Step 1 has a type that is not known.'],
            'two steps with one key' => [[...$ok, $this->wireStep('s', 'task', 'Again')], [], 'Steps 1 and 3 have the same key. Every step needs its own.'],
            'a connection to nowhere' => [$ok, [['source_node_key' => 's', 'target_node_key' => 'ghost']], 'Connection 1 joins a step that is not in the list.'],
            'a repeated connection' => [$ok, [['source_node_key' => 's', 'target_node_key' => 'e'], ['source_node_key' => 's', 'target_node_key' => 'e']], 'Connection 2 repeats an earlier one.'],
            'a person that is not a number' => [[...$ok, $this->wireStep('t', 'task', 'T', ['assignee_type' => 'specific_user', 'assignee_value' => 'Ann'])], [], 'Step 3: choose a person from the list.'],
            'a kind of doer nobody knows' => [[...$ok, $this->wireStep('t', 'task', 'T', ['assignee_type' => 'psychic'])], [], 'Step 3: who does it is not one of the choices.'],
            'a due time in weeks' => [[...$ok, $this->wireStep('t', 'task', 'T', ['sla_value' => 2, 'sla_unit' => 'weeks'])], [], 'Step 3: the time to do it is in hours or days.'],
            'a key with a space' => [[$this->wireStep('bad key', 'start', 'Start')], [], 'Step 1 needs a key of up to 36 letters, numbers or dashes.'],
        ];
        foreach ($bad as $why => [$steps, $edges, $sentence]) {
            $this->callApi('PUT', "/processes/{$p['id']}/graph", $this->boss, ['etag' => $p['etag'], 'steps' => $steps, 'edges' => $edges])
                ->assertStatus(422)->assertJsonPath('message', $sentence);
            $this->assertSame($before, DB::table('department_process_steps')->where('process_id', $p['id'])->pluck('node_key')->all(), "{$why}: the old steps are all still there");
        }
    }

    public function test_a_half_chosen_doer_is_stored_as_nobody_yet_not_as_half_an_assignment(): void
    {
        $p = $this->made();
        $steps = [
            $this->wireStep('s', 'start', 'Start'),
            $this->wireStep('a', 'task', 'A', ['assignee_type' => 'specific_user', 'assignee_value' => '']),
            $this->wireStep('b', 'task', 'B', ['assignee_type' => 'department_head', 'assignee_value' => 'junk']),
            $this->wireStep('c', 'task', 'C', ['assignee_type' => 'specific_user', 'assignee_value' => (string) $this->ann]),
            $this->wireStep('e', 'end', 'End'),
        ];

        $saved = $this->callApi('PUT', "/processes/{$p['id']}/graph", $this->boss, ['etag' => $p['etag'], 'steps' => $steps, 'edges' => []])->assertOk()->json('data.steps');

        $this->assertSame([[null, null], ['department_head', null], ['specific_user', (string) $this->ann]], array_map(fn ($s) => [$s['assignee_type'], $s['assignee_value']], array_slice($saved, 1, 3)));
        $this->assertSame(['Nobody yet', 'The head of the department', 'Ann Assignee'], array_column(array_slice($saved, 1, 3), 'assignee_label'));
    }

    public function test_a_save_that_fails_half_way_leaves_every_step_and_connection_as_it_was(): void
    {
        $p = $this->made();
        $id = $p['id'];
        $this->callApi('PUT', "/processes/{$id}/graph", $this->boss, [
            'etag' => $p['etag'], 'steps' => [$this->wireStep('s', 'start', 'Start'), $this->wireStep('x', 'task', 'Keep me'), $this->wireStep('e', 'end', 'End')],
            'edges' => [['source_node_key' => 's', 'target_node_key' => 'x'], ['source_node_key' => 'x', 'target_node_key' => 'e']],
        ])->assertOk();
        $current = $this->callApi('GET', "/processes/{$id}", $this->boss)->json('data');
        $titles = array_column($current['steps'], 'title');

        // the database "fails" while the new connections are being written, after the steps were already replaced
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'insert into "department_process_edges"')) {
                throw new \RuntimeException('the disk is full');
            }
        });
        $response = $this->callApi('PUT', "/processes/{$id}/graph", $this->boss, [
            'etag' => $current['etag'], 'steps' => [$this->wireStep('s', 'start', 'Start'), $this->wireStep('y', 'task', 'Replacement'), $this->wireStep('e', 'end', 'End')],
            'edges' => [['source_node_key' => 's', 'target_node_key' => 'y'], ['source_node_key' => 'y', 'target_node_key' => 'e']],
        ]);

        $this->assertGreaterThanOrEqual(400, $response->status());
        $this->assertSame($titles, DB::table('department_process_steps')->where('process_id', $id)->orderBy('id')->pluck('title')->all(), 'the steps are the ones that were saved before: none lost, none half-replaced');
        $this->assertSame(2, DB::table('department_process_edges')->where('process_id', $id)->count());
    }

    public function test_the_check_route_looks_at_the_stored_graph_or_at_one_that_was_sent_and_stores_nothing(): void
    {
        $id = $this->makeProcess(['scope_type' => 'organization']);
        $before = DB::table('department_process_steps')->pluck('id')->all();

        $stored = $this->callApi('POST', "/processes/{$id}/validate", $this->boss)->assertOk();
        $this->assertSame(['ok' => true, 'validation' => []], $stored->json('data'));

        $sent = $this->callApi('POST', "/processes/{$id}/validate", $this->boss, ['steps' => [$this->wireStep('t', 'task', 'Alone')], 'edges' => []])->assertOk();
        $this->assertFalse($sent->json('data.ok'));
        $this->assertSame(['no_start', 'no_end', 'no_assignee'], array_column($sent->json('data.validation'), 'code'));
        $this->assertSame($before, DB::table('department_process_steps')->pluck('id')->all(), 'checking never writes');

        $this->callApi('POST', "/processes/{$id}/validate", $this->boss, ['steps' => 'nonsense'])->assertStatus(422);
    }

    // ─── publishing ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_process_with_any_problem_cannot_be_published_and_the_problems_are_listed(): void
    {
        $p = $this->made(['from' => ['kind' => 'template', 'key' => 'hrms.onboarding'], 'scope_type' => 'module', 'module_key' => 'hrms']);

        $this->callApi('POST', "/processes/{$p['id']}/publish", $this->boss)->assertStatus(422)
            ->assertJsonPath('message', 'This process is not ready to publish.')
            ->assertJsonPath('errors.0.code', 'no_assignee')
            ->assertJsonPath('errors.0.node_key', $p['steps'][1]['node_key']);
        $this->assertSame(0, DB::table('department_process_versions')->count());
        $this->assertSame(['draft', 0], [DB::table('department_processes')->where('id', $p['id'])->value('status'), (int) DB::table('department_processes')->where('id', $p['id'])->value('current_version')]);

        $this->validator->extra[] = new Problem('cycle', null, 'The process contains a loop.');
        $this->callApi('POST', "/processes/{$p['id']}/publish", $this->boss)->assertStatus(422);
    }

    public function test_the_detail_says_whether_there_is_anything_to_publish(): void
    {
        $id = $this->makeProcess(['name' => 'Ready']);
        $changes = fn () => $this->callApi('GET', "/processes/{$id}", $this->boss)->assertOk()->json('data.unpublished_changes');

        $this->assertTrue($changes(), 'never published, and it has steps: there is something to publish');

        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk();
        $this->assertFalse($changes(), 'just published: nothing to publish, so the screen does not shout "Publish"');

        $this->makeStep($id, 'milestone', 'A later step', ['assignee_type' => 'run_starter']);
        $this->assertTrue($changes(), 'an edit since the publish: there is something to publish again');

        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk();
        $this->assertFalse($changes(), 'published again: nothing to publish');
    }

    public function test_publishing_writes_the_next_version_as_a_snapshot_and_makes_the_process_active(): void
    {
        $id = $this->makeProcess(['name' => 'Ready', 'category' => 'recruitment', 'description' => 'D']);

        $first = $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk()->assertJsonPath('message', 'Published as version 1.');
        $this->assertSame(['active', 1, 1], [$first->json('data.status'), $first->json('data.current_version'), $first->json('data.version')]);
        $this->assertSame('First version.', $first->json('data.changes'));

        $this->makeStep($id, 'milestone', 'A later step', ['assignee_type' => 'run_starter']);
        $second = $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk()->assertJsonPath('message', 'Published as version 2.');
        $this->assertSame('1 step added.', $second->json('data.changes'));

        $this->assertSame([1, 2], DB::table('department_process_versions')->where('process_id', $id)->orderBy('version_number')->pluck('version_number')->map(fn ($v) => (int) $v)->all());
        $version = DB::table('department_process_versions')->where('process_id', $id)->where('version_number', 1)->first();
        $this->assertSame($this->boss['id'], (int) $version->published_by);
        $snapshot = json_decode($version->snapshot, true);
        $this->assertSame(['name' => 'Ready', 'category' => 'recruitment', 'description' => 'D'], array_intersect_key($snapshot, ['name' => 1, 'category' => 1, 'description' => 1]));
        $this->assertSame(['Start', 'Do the work', 'Done'], array_column($snapshot['steps'], 'title'));
    }

    public function test_the_snapshot_is_the_one_the_old_publish_writes_so_the_old_engine_can_read_it(): void
    {
        $dept = $this->makeDepartment('Ops', $this->ann);
        $new = $this->makeProcess(['name' => 'Same graph', 'scope_type' => 'department', 'department_id' => $dept, 'category' => 'onboarding', 'description' => 'D']);
        $old = $this->makeProcess(['name' => 'Same graph', 'scope_type' => 'department', 'department_id' => $dept, 'category' => 'onboarding', 'description' => 'D']);

        $this->callApi('POST', "/processes/{$new}/publish", $this->boss)->assertOk();
        $this->withHeaders($this->boss['h'])->postJson("/api/department-processes/{$old}/publish")->assertOk();   // the OLD route, the OLD code

        $shape = function (int $process) {
            $s = json_decode(DB::table('department_process_versions')->where('process_id', $process)->value('snapshot'), true);
            $task = collect($s['steps'])->firstWhere('step_type', 'task');
            $titles = array_column($s['steps'], 'title');
            sort($titles);

            return [
                'top' => array_keys($s),
                'step' => array_keys($task),
                'edge' => array_keys($s['edges'][0]),
                'types' => array_map(fn ($v) => get_debug_type($v), $task),
                'edge_types' => array_map(fn ($v) => get_debug_type($v), $s['edges'][0]),
                // the OLD code leaves the order of the rows to the database (which hands them back by the index it used, i.e. by node key); the new one writes them in the order
                // the author saved them, so the run view lists the steps in the author's order. The CONTENT is what must agree.
                'titles' => $titles,
                'meta' => [$s['name'], $s['category'], $s['description']],
                'task' => [$task['title'], $task['assignee_type'], $task['assignee_value'], $task['sla_value'], $task['sla_unit']],
            ];
        };

        $this->assertSame($shape($old), $shape($new), 'same keys, same value types, same content');
        $this->assertSame(['name', 'category', 'description', 'steps', 'edges'], $shape($new)['top']);

        $inOrder = array_column(json_decode(DB::table('department_process_versions')->where('process_id', $new)->value('snapshot'), true)['steps'], 'title');
        $this->assertSame(['Start', 'Do the work', 'Done'], $inOrder, 'and the new snapshot lists the steps the way the author wrote them');
    }

    public function test_a_person_chosen_who_is_not_a_member_or_a_role_nobody_has_blocks_publishing(): void
    {
        $id = $this->makeProcess();
        $stranger = $this->olive;   // a member of the OTHER organisation
        $gone = $this->person('Gone', 'Person', 9651, $this->T);
        DB::table('tbluser')->where('id', $gone)->update(['status' => 0]);

        foreach ([[(string) $stranger, 'assignee_not_member'], [(string) $gone, 'assignee_not_member'], ['99999', 'assignee_not_member']] as [$who, $code]) {
            DB::table('department_process_steps')->where('process_id', $id)->where('step_type', 'task')->update(['assignee_type' => 'specific_user', 'assignee_value' => $who]);
            $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertStatus(422)->assertJsonPath('errors.0.code', $code);
        }

        DB::table('department_process_steps')->where('process_id', $id)->where('step_type', 'task')->update(['assignee_type' => 'role', 'assignee_value' => 'finance_ninja']);
        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertStatus(422)->assertJsonPath('errors.0.code', 'assignee_unknown_role')
            ->assertJsonPath('errors.0.message', '"Do the work": "Finance ninja" is not a role in this organisation, so nobody could take it. Choose another role.');

        DB::table('department_process_steps')->where('process_id', $id)->where('step_type', 'task')->update(['assignee_type' => 'role', 'assignee_value' => 'hr_manager']);
        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk();
        $this->assertSame(0, DB::table('department_process_versions')->where('process_id', $id)->where('version_number', '!=', 1)->count());
    }

    public function test_an_archived_process_cannot_be_published_or_have_its_steps_replaced(): void
    {
        $id = $this->makeProcess(['status' => 'archived']);
        $etag = $this->callApi('GET', "/processes/{$id}", $this->boss)->json('data.etag');

        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertStatus(422)->assertJsonPath('message', 'This process is archived. Bring it back before publishing it.');
        $this->callApi('PUT', "/processes/{$id}/graph", $this->boss, ['etag' => $etag, 'steps' => [], 'edges' => []])->assertStatus(422);
    }

    // ─── versions ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_versions_say_what_changed_step_by_step_and_what_the_draft_has_changed_since(): void
    {
        $id = $this->makeProcess();
        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk();
        $work = DB::table('department_process_steps')->where('process_id', $id)->where('step_type', 'task')->value('node_key');
        DB::table('department_process_steps')->where('process_id', $id)->where('node_key', $work)->update(['title' => 'Do the work properly', 'sla_value' => 5]);
        $extra = $this->makeStep($id, 'task', 'Extra', ['assignee_type' => 'run_starter']);
        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk();

        $data = $this->callApi('GET', "/processes/{$id}/versions", $this->boss)->assertOk()->json('data');

        $this->assertSame(2, $data['current_version']);
        $this->assertSame([2, 1], array_column($data['versions'], 'version'), 'newest first');
        $this->assertSame([true, false], array_column($data['versions'], 'is_current'));
        $this->assertSame('First version.', $data['versions'][1]['changes']['summary']);
        $two = $data['versions'][0]['changes'];
        $this->assertSame('1 step added, 1 step changed.', $two['summary']);
        $this->assertSame(['Extra'], array_column($two['steps_added'], 'title'));
        $this->assertSame([['node_key' => $work, 'title' => 'Do the work properly', 'step_type' => 'task', 'changed' => ['its name', 'when it is due']]], $two['steps_changed']);
        $this->assertSame('Admin Tester', $data['versions'][0]['published_by_name']);
        $this->assertFalse($data['draft']['has_changes']);

        // what the History tab reads: each version's own steps and connections, and its author and date under the names every record uses
        $newest = $data['versions'][0];
        $this->assertSame([$newest['published_at'], 'Admin Tester'], [$newest['created_at'], $newest['created_by_name']]);
        $this->assertSame(['Start', 'Do the work properly', 'Done', 'Extra'], array_column($newest['steps'], 'title'));
        $this->assertSame(['Start', 'Do the work', 'Done'], array_column($data['versions'][1]['steps'], 'title'), 'each version has the graph it was published with');
        $this->assertCount(2, $data['versions'][1]['edges']);
        $live = $this->callApi('GET', "/processes/{$id}", $this->boss)->assertOk()->json('data');
        $this->assertSame([$live['steps'], $live['edges']], [$newest['steps'], $newest['edges']], 'one shape for the draft and for a version, so one reader serves both');

        DB::table('department_process_steps')->where('process_id', $id)->where('node_key', $extra)->delete();
        $after = $this->callApi('GET', "/processes/{$id}/versions", $this->boss)->json('data.draft');
        $this->assertTrue($after['has_changes']);
        $this->assertSame('1 step removed.', $after['changes']['summary']);
    }

    public function test_the_history_shows_the_newest_twenty_versions_and_the_oldest_of_them_says_truly_what_it_changed(): void
    {
        $id = $this->makeProcess(['status' => 'active', 'current_version' => 22]);
        // versions written by the OLD code: bare rows, none of the later columns
        $plain = [['node_key' => 'k1', 'step_type' => 'start', 'title' => 'Start'], ['node_key' => 'k2', 'step_type' => 'end', 'title' => 'Done']];
        $withThree = [$plain[0], ['node_key' => 'k3', 'step_type' => 'task', 'title' => 'Added in three'], $plain[1]];
        $edges = [['source_node_key' => 'k1', 'target_node_key' => 'k2']];
        foreach (range(1, 22) as $n) {
            DB::table('department_process_versions')->insert([
                'process_id' => $id, 'sub_institute_id' => $this->T, 'version_number' => $n, 'published_by' => $this->admin, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                'snapshot' => json_encode(['name' => 'N', 'steps' => $n >= 3 ? $withThree : $plain, 'edges' => $edges]),
            ]);
        }

        $versions = $this->callApi('GET', "/processes/{$id}/versions", $this->boss)->assertOk()->json('data.versions');

        $this->assertSame(range(22, 3), array_column($versions, 'version'), 'twenty, newest first: versions 1 and 2 are not sent');
        $oldest = $versions[19];
        $this->assertSame('1 step added.', $oldest['changes']['summary'], 'compared with the version before it (which is not sent), not with "nothing"');
        $this->assertSame(['Start', 'Added in three', 'Done'], array_column($oldest['steps'], 'title'));
        $this->assertSame('No changes.', $versions[0]['changes']['summary']);
        foreach ($versions as $row) {
            $this->assertArrayHasKey('steps', $row);
            $this->assertArrayHasKey('edges', $row);
            $this->assertSame(['source_node_key' => 'k1', 'target_node_key' => 'k2', 'label' => null, 'order' => 0, 'condition' => null], $row['edges'][0]);
        }
    }

    // ─── restoring ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_restoring_puts_an_earlier_version_on_screen_without_taking_the_process_out_of_service(): void
    {
        $id = $this->makeProcess();
        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk();
        $this->makeStep($id, 'task', 'Added later', ['assignee_type' => 'run_starter']);
        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk();
        $this->assertCount(4, DB::table('department_process_steps')->where('process_id', $id)->get());

        $restored = $this->callApi('POST', "/processes/{$id}/versions/1/restore", $this->boss)->assertOk()
            ->assertJsonPath('message', 'Version 1 is back on screen as a draft. Publish it to use it.');

        $this->assertSame(['Start', 'Do the work', 'Done'], array_column($restored->json('data.steps'), 'title'));
        $this->assertSame('active', $restored->json('data.status'), 'still active: the old restore set it to draft and so blocked every Start');
        $this->assertSame(2, $restored->json('data.current_version'), 'the version in force is untouched until the restored draft is published');
        $this->assertTrue($restored->json('data.can.start'));
        $this->assertSame(2, DB::table('department_process_versions')->where('process_id', $id)->count(), 'restoring writes no version');

        $this->callApi('POST', "/processes/{$id}/publish", $this->boss)->assertOk()->assertJsonPath('data.current_version', 3);
        $this->callApi('POST', "/processes/{$id}/versions/9/restore", $this->boss)->assertNotFound()->assertJsonPath('message', 'That version was not found.');
    }

    public function test_a_version_written_by_the_old_code_with_missing_fields_still_restores(): void
    {
        $id = $this->makeProcess(['status' => 'active', 'current_version' => 1]);
        DB::table('department_process_versions')->insert([
            'process_id' => $id, 'sub_institute_id' => $this->T, 'version_number' => 1, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            'snapshot' => json_encode(['name' => 'Old', 'steps' => [['node_key' => 'k1', 'step_type' => 'start', 'title' => 'S'], ['node_key' => 'k2', 'step_type' => 'end', 'title' => 'E', 'config' => '{"a":1}']], 'edges' => [['source_node_key' => 'k1', 'target_node_key' => 'k2']]]),
        ]);

        $p = $this->callApi('POST', "/processes/{$id}/versions/1/restore", $this->boss)->assertOk()->json('data');

        $this->assertSame(['S', 'E'], array_column($p['steps'], 'title'));
        $this->assertSame(['a' => 1], $p['steps'][1]['config']);
        $this->assertTrue($p['steps'][0]['is_required']);
        $this->assertCount(1, $p['edges']);
    }

    // ─── deleting ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_process_nobody_has_run_is_deleted_and_is_then_not_found(): void
    {
        $id = $this->makeProcess();

        $this->callApi('DELETE', "/processes/{$id}", $this->boss)->assertOk()->assertJsonPath('message', 'Process deleted.')->assertJsonPath('data', ['id' => $id, 'archived' => false, 'deleted' => true]);

        $this->assertSame($this->boss['id'], (int) DB::table('department_processes')->where('id', $id)->value('deleted_by'));
        $this->callApi('GET', "/processes/{$id}", $this->boss)->assertNotFound();
        $this->callApi('DELETE', "/processes/{$id}", $this->boss)->assertNotFound();
    }

    public function test_a_process_that_has_been_run_is_archived_never_deleted(): void
    {
        $id = $this->makeProcess();
        $this->makePublished($id);
        $this->makeRun($id, null, null);

        $this->callApi('DELETE', "/processes/{$id}", $this->boss)->assertOk()
            ->assertJsonPath('message', 'This process has runs, so it was archived instead of deleted.')->assertJsonPath('data', ['id' => $id, 'archived' => true, 'deleted' => false]);

        $this->assertNull(DB::table('department_processes')->where('id', $id)->value('deleted_at'));
        $this->assertSame('archived', DB::table('department_processes')->where('id', $id)->value('status'));
        $this->assertSame(1, DB::table('department_process_runs')->where('process_id', $id)->count(), 'the run and its history are kept');
        $this->assertNotContains($id, array_column($this->callApi('GET', '/processes', $this->boss)->json('data.rows'), 'id'), 'out of the default list');
        $this->assertContains($id, array_column($this->callApi('GET', '/processes?status=archived', $this->boss)->json('data.rows'), 'id'));
    }

    // ─── what is recorded ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_change_leaves_an_event_about_the_process_by_the_person_who_made_it(): void
    {
        $p = $this->made(['name' => 'Eventful']);
        $etag = $p['etag'];
        $saved = $this->callApi('PUT', "/processes/{$p['id']}", $this->boss, ['etag' => $etag, 'name' => 'Eventful 2'])->assertOk()->json('data');
        $work = $this->callApi('PUT', "/processes/{$p['id']}/graph", $this->boss, ['etag' => $saved['etag'], 'steps' => [
            $this->wireStep('s', 'start', 'S'), $this->wireStep('t', 'task', 'T', ['assignee_type' => 'run_starter']), $this->wireStep('e', 'end', 'E'),
        ], 'edges' => [['source_node_key' => 's', 'target_node_key' => 't'], ['source_node_key' => 't', 'target_node_key' => 'e']]])->assertOk()->json('data');
        $this->callApi('POST', "/processes/{$p['id']}/publish", $this->boss, ['etag' => $work['etag']])->assertOk();
        $this->callApi('DELETE', "/processes/{$p['id']}", $this->boss)->assertOk();

        $events = DB::table('g2g_event')->where('entity_type', 'process')->where('entity_id', $p['id'])->orderBy('id')->get();

        // published but never run, so the delete really deletes
        $this->assertSame(
            ['process.definition.created', 'process.definition.updated', 'process.definition.updated', 'process.definition.published', 'process.definition.deleted'],
            $events->pluck('type')->all()
        );
        $this->assertSame([$this->boss['id']], $events->pluck('actor_id')->unique()->map(fn ($id) => (int) $id)->all(), 'every one by the person who did it');
        $this->assertSame($this->T, (int) $events->pluck('sub_institute_id')->unique()->first());
        $this->assertSame(
            ['name' => 'Eventful', 'scope_type' => 'organization', 'module_key' => null, 'department_id' => 0, 'from' => 'blank', 'steps' => 2, 'process_id' => $p['id'], 'process_name' => 'Eventful'],
            json_decode($events[0]->payload, true)
        );
        // the facts travel with the event: a line written before a rename keeps the name it was written under, and the published line names the process as it was THEN
        $this->assertSame(['version' => 1, 'steps' => 3, 'process_id' => $p['id'], 'process_name' => 'Eventful 2'], json_decode($events[3]->payload, true));
        $this->assertSame(['Eventful', 'Eventful 2', 'Eventful 2', 'Eventful 2', 'Eventful 2'], $events->map(fn ($e) => json_decode($e->payload, true)['process_name'])->all(), 'every event of the process names it');
    }

    public function test_who_may_start_it_takes_only_the_two_words_the_screen_offers_and_a_refused_save_changes_nothing(): void
    {
        $p = $this->made();

        $this->callApi('PUT', "/processes/{$p['id']}", $this->boss, ['etag' => $p['etag'], 'name' => 'Not saved', 'start_policy' => 'nobody'])
            ->assertStatus(422)->assertJsonPath('errors.start_policy.0', 'Unknown choice.');

        $row = DB::table('department_processes')->where('id', $p['id'])->first();
        $this->assertSame('builders', $row->start_policy, 'an unknown word is never stored: it would read as "everyone"');
        $this->assertSame('Leave exception', $row->name, 'and the rest of that save was refused with it');
    }

    public function test_a_failing_event_write_never_undoes_the_change_it_describes(): void
    {
        // the event store is the one thing that is allowed to break: the process must still be made
        Schema::drop('g2g_event');

        $this->callApi('POST', '/processes', $this->boss, ['name' => 'Made anyway', 'scope_type' => 'organization'])->assertCreated();

        $this->assertSame(1, DB::table('department_processes')->where('name', 'Made anyway')->count());
    }
}
