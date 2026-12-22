<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Library\ProcessNotFound;
use App\Domain\Process\Library\TemplateLibrary;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * Templates as data (B2, CONTRACT.md sections 1 and 5): the three sources ("starter" conversions and CRM's, the generic checklist of each category, an organisation's own
 * processes marked as templates), a preview that creates nothing, and what a process made from one starts with. The parity of the 14 converted ones with the old page's
 * texts is TemplateParityTest.
 */
class GroupsTemplatesTest extends TestCase
{
    use BuildsProcessApiWorld;

    private TemplateLibrary $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
        $this->library = app(TemplateLibrary::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    public function test_the_library_offers_the_starters_the_generic_checklists_and_nothing_else_until_an_organisation_marks_its_own(): void
    {
        $all = $this->library->all($this->T);
        $bySource = collect($all)->groupBy('source')->map->count()->all();

        $this->assertSame(['starter' => count(config('process_builder_templates.templates')), 'generic' => count(config('department_processes.templates'))], $bySource);
        $this->assertSame(17, $bySource['starter'], '14 converted from the old page and 3 for CRM');
        $this->assertSame(32, $bySource['generic']);
        $this->assertCount(count($all), array_unique(array_column($all, 'key')), 'every key is its own: a bare word is a generic one, a dotted name a starter, process:N an organisation\'s');
        foreach ($all as $template) {
            $this->assertSame(['key', 'source', 'name', 'description', 'module_key', 'module_label', 'group_key', 'group_label', 'step_count', 'steps'], array_keys($template));
            $this->assertNotNull($template['group_label'], $template['key'] . ' says where it is filed');
            $this->assertSame(['start', 'end'], [$template['steps'][0]['step_type'], end($template['steps'])['step_type']], $template['key'] . ' opens with a Start and closes with an End');
        }
    }

    public function test_a_preview_returns_the_steps_and_connections_and_creates_nothing_at_all(): void
    {
        $before = [DB::table('department_processes')->count(), DB::table('department_process_steps')->count(), DB::table('department_process_edges')->count(), DB::table('g2g_event')->count(), DB::table('process_groups')->count()];

        $preview = $this->library->preview($this->T, 'crm.quotation_approval');

        $this->assertSame('Approving a quotation before it is sent', $preview['name']);
        $this->assertSame(['start', 'task', 'approval', 'task', 'wait_delay', 'task', 'end'], array_column($preview['steps'], 'step_type'));
        $this->assertCount(6, $preview['edges']);
        $this->assertSame([3, 'days'], [$preview['steps'][4]['sla_value'], $preview['steps'][4]['sla_unit']], 'a wait step carries the time it waits');
        $this->assertSame($before, [DB::table('department_processes')->count(), DB::table('department_process_steps')->count(), DB::table('department_process_edges')->count(), DB::table('g2g_event')->count(), DB::table('process_groups')->count()]);
    }

    public function test_the_same_template_previews_the_same_and_builds_with_real_keys_that_differ_each_time(): void
    {
        $this->assertSame($this->library->preview($this->T, 'hrms.onboarding'), $this->library->preview($this->T, 'hrms.onboarding'), 'a preview is stable: the screen can compare it');

        $one = $this->library->build($this->T, 'hrms.onboarding');
        $two = $this->library->build($this->T, 'hrms.onboarding');

        $keys = array_column($one['steps'], 'node_key');
        $this->assertCount(6, array_unique($keys));
        $this->assertSame([], array_intersect($keys, array_column($two['steps'], 'node_key')), 'a process made from a template never shares step keys with another');
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $key);
        }
        $this->assertSame(array_column($one['steps'], 'node_key')[0], $one['edges'][0]['source_node_key']);
    }

    public function test_every_template_previews_with_a_key_of_its_own_for_each_step_and_connections_between_steps_that_exist(): void
    {
        foreach ($this->library->all($this->T) as $summary) {
            $key = $summary['key'];
            $preview = $this->library->preview($this->T, $key);
            $keys = array_column($preview['steps'], 'node_key');

            $this->assertSame($keys, array_values(array_unique($keys)), "{$key}: no two steps share a key (the screen finds a step by it)");
            $this->assertSame(1, count(array_filter($preview['steps'], fn ($s) => $s['step_type'] === 'start')), "{$key}: one Start");
            foreach ($preview['edges'] as $edge) {
                $this->assertContains($edge['source_node_key'], $keys, "{$key}: a connection leaves a step that exists");
                $this->assertContains($edge['target_node_key'], $keys, "{$key}: a connection arrives at a step that exists");
                $this->assertNotSame($edge['source_node_key'], $edge['target_node_key'], "{$key}: no step leads to itself");
            }
        }
    }

    public function test_every_template_is_a_sound_graph_and_the_only_thing_left_to_do_is_choose_who_does_each_step(): void
    {
        $validator = $this->realValidatorOrSkip();

        foreach ($this->library->all($this->T) as $summary) {
            foreach (['organization', 'department'] as $scope) {
                $graph = $this->library->build($this->T, $summary['key'], $scope === 'department');
                $codes = array_unique(array_map(fn ($p) => $p->code, $validator->validate($graph['steps'], $graph['edges'], $scope)));

                $this->assertSame([], array_values(array_diff($codes, ['no_assignee', 'no_one_told'])), "{$summary['key']} in {$scope}: nothing wrong but who does what (and who is told), and that is the person's to choose");
            }
        }
    }

    public function test_a_decision_of_a_generic_checklist_leads_both_answers_to_the_next_step_as_the_old_tab_did(): void
    {
        $t = $this->library->preview($this->T, 'task_evaluation');

        $decision = collect($t['steps'])->firstWhere('step_type', 'decision');
        $out = collect($t['edges'])->where('source_node_key', $decision['node_key']);

        $this->assertSame(['Yes', 'No'], $out->pluck('label')->all());
        $this->assertCount(1, $out->pluck('target_node_key')->unique(), 'both go to the step after it: valid, and the editor is where they are made to differ');
    }

    public function test_the_crm_template_with_a_fork_sends_the_two_answers_to_different_steps_and_both_end_at_the_end(): void
    {
        $t = $this->library->preview($this->T, 'crm.lead_follow_up');
        $byKey = collect($t['steps'])->keyBy('node_key');
        $decision = collect($t['steps'])->firstWhere('step_type', 'decision');
        $end = collect($t['steps'])->firstWhere('step_type', 'end');

        $answers = collect($t['edges'])->where('source_node_key', $decision['node_key'])->mapWithKeys(fn ($e) => [$e['label'] => $byKey[$e['target_node_key']]['title']])->all();
        $this->assertSame(['Yes' => 'Book a discovery call', 'No' => 'Record why the lead was closed'], $answers);

        $intoEnd = collect($t['edges'])->where('target_node_key', $end['node_key'])->map(fn ($e) => $byKey[$e['source_node_key']]['title'])->sort()->values()->all();
        $this->assertSame(['Book a discovery call', 'Record why the lead was closed'], $intoEnd);
    }

    public function test_an_organisations_own_templates_are_those_it_marked_and_that_are_live_and_its_own(): void
    {
        $mine = $this->makeProcess(['name' => 'Our own template', 'is_template' => 1, 'category' => 'recruitment', 'module_key' => 'hrit-solutions', 'module_label' => 'HRIT Management', 'scope_type' => 'module'], $this->ann);
        $this->makeProcess(['name' => 'Not marked', 'is_template' => 0], $this->ann);
        $this->makeProcess(['name' => 'Archived template', 'is_template' => 1, 'status' => 'archived'], $this->ann);
        $this->makeProcess(['name' => 'Deleted template', 'is_template' => 1, 'deleted_at' => now()], $this->ann);
        $theirs = $this->makeProcess(['name' => 'Their template', 'is_template' => 1, 'sub_institute_id' => $this->OTHER_T], $this->olive);

        $own = array_values(array_filter($this->library->all($this->T), fn ($t) => $t['source'] === 'own'));

        $this->assertSame(['Our own template'], array_column($own, 'name'));
        $this->assertSame(["process:{$mine}", 'hrit-solutions', 'Recruitment & Hiring', 1], [$own[0]['key'], $own[0]['module_key'], $own[0]['group_label'], $own[0]['step_count']]);

        $this->assertSame('Our own template', $this->library->preview($this->T, "process:{$mine}")['name']);
        foreach (["process:{$theirs}", 'process:999999'] as $key) {
            try {
                $this->library->preview($this->T, $key);
                $this->fail("{$key} should not be found");
            } catch (ProcessNotFound $e) {
                $this->assertSame('That template was not found.', $e->getMessage());
            }
        }
    }

    public function test_a_process_made_from_an_own_template_keeps_its_people_but_gets_steps_of_its_own(): void
    {
        $template = $this->makeProcess(['name' => 'Our own template', 'is_template' => 1, 'description' => 'How we do it'], $this->ann);
        $admin = $this->makeAdmin();

        $made = $this->callApi('POST', '/processes', $admin, ['name' => 'From ours', 'scope_type' => 'organization', 'from' => ['kind' => 'template', 'key' => "process:{$template}"]])->assertCreated()->json('data');

        $this->assertSame('How we do it', $made['description']);
        $this->assertSame(['Start', 'Do the work', 'Done'], array_column($made['steps'], 'title'));
        $this->assertSame('Ann Assignee', $made['steps'][1]['assignee_label'], 'a template of the organisation\'s own keeps who does what');
        $originalKeys = DB::table('department_process_steps')->where('process_id', $template)->pluck('node_key')->all();
        $this->assertSame([], array_intersect($originalKeys, array_column($made['steps'], 'node_key')), 'and its steps are new ones');
        $this->assertFalse($made['is_template'], 'the copy is not itself a template');
    }

    public function test_a_template_filed_under_a_group_that_no_longer_exists_makes_a_process_with_no_group_not_an_error(): void
    {
        $template = $this->makeProcess(['name' => 'Old filing', 'is_template' => 1, 'category' => 'u_gone'], $this->ann);

        $made = $this->callApi('POST', '/processes', $this->makeAdmin(), ['name' => 'From old', 'scope_type' => 'organization', 'from' => ['kind' => 'template', 'key' => "process:{$template}"]])->assertCreated();

        $this->assertNull($made->json('data.group_key'));
    }

    public function test_the_catalog_carries_the_templates_with_their_places_so_the_create_sheet_can_group_them(): void
    {
        $data = $this->callApi('GET', '/catalog', $this->makeAdmin())->assertOk()->json('data');
        $templates = collect($data['templates'])->keyBy('key');

        $this->assertSame(['hrit-solutions', 'HRIT Management', 'hrms.onboarding_offboarding', 'Onboarding and offboarding'], [$templates['hrms.onboarding']['module_key'], $templates['hrms.onboarding']['module_label'], $templates['hrms.onboarding']['group_key'], $templates['hrms.onboarding']['group_label']]);
        $this->assertSame([null, null, 'recruitment', 'Recruitment & Hiring'], [$templates['recruitment']['module_key'], $templates['recruitment']['module_label'], $templates['recruitment']['group_key'], $templates['recruitment']['group_label']], 'a generic checklist belongs to no one module');
        $this->assertSame('generic', $templates['recruitment']['source']);
    }
}
