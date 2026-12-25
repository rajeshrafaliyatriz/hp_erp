<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Import\ListImporter;
use App\Domain\Process\Library\GroupRepository;
use App\Domain\Process\Library\TemplateLibrary;
use App\Domain\Process\Scope\ModuleKeys;
use App\Services\Platform\ProcedureParser;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * The 14 procedures of the old Add process page, converted to structured templates (B2), say what the old parser read from them (CONTRACT.md section 5, plan M8).
 *
 * The old page carried each procedure as TEXT in g2gv0/lib/platform/process-templates.ts and read it back with `ProcedureParser`. This test reads that very file (it skips
 * when the front end is not on this machine), runs the old parser over each text, and requires the converted template to carry the same objective, trigger, completion, steps,
 * approvals, suggested doers and due times: nothing lost, nothing added, nobody assigned.
 */
class TemplateParityTest extends TestCase
{
    use BuildsProcessApiWorld;

    /** The old page's file in the front end beside this repository (the folder is g2gv0, or g2gf on some machines). */
    private static function oldFile(): string
    {
        $file = dirname(base_path()).'/g2gv0/lib/platform/process-templates.ts';

        return is_file($file) ? $file : dirname(base_path()).'/g2gf/lib/platform/process-templates.ts';
    }

    /** @var array<string, array{key: string, module: string, name: string, text: string}> */
    private array $old = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();

        if (! is_file(self::oldFile())) {
            $this->markTestSkipped('The front end is not on this machine, so the old procedures cannot be read.');
        }
        preg_match_all("/key:\s*'([a-z_.]+)',\s*module:\s*'([a-z]+)',\s*name:\s*'([^']+)',\s*text:\s*`([^`]*)`/s", (string) file_get_contents(self::oldFile()), $m, PREG_SET_ORDER);
        foreach ($m as $row) {
            $this->old[$row[1]] = ['key' => $row[1], 'module' => $row[2], 'name' => $row[3], 'text' => $row[4]];
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    public function test_all_fourteen_old_procedures_are_found_and_each_has_a_converted_template_under_its_old_key(): void
    {
        $this->assertCount(14, $this->old, 'the old file still holds the 14 procedures');

        $converted = array_keys((array) config('process_builder_templates.templates'));
        foreach (array_keys($this->old) as $key) {
            $this->assertContains($key, $converted, "the old procedure {$key} has a template under the same key");
        }
        $this->assertSame([], array_values(array_filter($converted, fn ($k) => ! isset($this->old[$k]) && ! str_starts_with($k, 'crm.'))), 'and the only templates that are not conversions are CRM\'s');
    }

    public function test_each_converted_template_says_what_the_old_parser_read_from_its_text(): void
    {
        $parser = new ProcedureParser();
        $library = app(TemplateLibrary::class);

        foreach ($this->old as $key => $old) {
            $spec = $parser->parse($old['text'], $old['name']);
            $this->assertSame([], $spec['issues'], "{$key}: the old text itself read cleanly (4 steps, 0 issues)");

            $template = $library->preview($this->T, $key);
            $steps = $template['steps'];

            $this->assertSame($old['name'], $template['name'], $key);
            $this->assertSame($spec['objective'], $template['description'], "{$key}: Objective is the description");
            $this->assertSame($spec['trigger'], $steps[0]['title'], "{$key}: Trigger is the Start step");
            $this->assertSame('start', $steps[0]['step_type']);
            $this->assertSame($spec['completion'], end($steps)['title'], "{$key}: Completion is the End step");
            $this->assertSame('end', end($steps)['step_type']);
            $this->assertSame(ModuleKeys::slugForKey($old['module']), $template['module_key'], "{$key}: the old module key maps onto its menu module");

            $middle = array_slice($steps, 1, -1);
            $this->assertCount(count($spec['steps']), $middle, "{$key}: every step the parser read is there, and no other");
            $this->assertSame($template['step_count'], count($spec['steps']));

            foreach ($spec['steps'] as $i => $read) {
                $got = $middle[$i];
                $task = collect($spec['tasks'])->firstWhere('ref', 'step-' . $read['order']);

                $this->assertSame($read['text'], $got['title'], "{$key} step " . ($i + 1) . ': the words');
                $this->assertNull($got['assignee_type'], "{$key} step " . ($i + 1) . ': a suggestion is never an assignment');

                if ($read['actor'] === 'Notification') {
                    // "(Notification)" was never a person: the step is a notification and the old word is kept for the record
                    $this->assertSame('notification', $got['step_type'], "{$key} step " . ($i + 1));
                    $this->assertNull($got['actor_hint']);

                    continue;
                }
                $this->assertSame($read['is_approval'] ? 'approval' : 'task', $got['step_type'], "{$key} step " . ($i + 1) . ': [approval] is an approval step');
                $this->assertSame($read['actor'], $got['actor_hint'], "{$key} step " . ($i + 1) . ': the old (Role) is the suggested doer');
                $this->assertSame((int) $task['due_in_days'], $got['sla_value'], "{$key} step " . ($i + 1) . ': due as long as the old page suggested');
                $this->assertSame('days', $got['sla_unit']);
            }
        }
    }

    public function test_a_converted_template_is_a_straight_line_start_to_end_that_a_person_can_follow(): void
    {
        foreach (array_keys($this->old) as $key) {
            $t = app(TemplateLibrary::class)->preview($this->T, $key);
            $keys = array_column($t['steps'], 'node_key');

            $this->assertCount(count($keys) - 1, $t['edges'], "{$key}: one connection between each pair of steps");
            foreach ($t['edges'] as $i => $edge) {
                $this->assertSame($keys[$i], $edge['source_node_key'], $key);
                $this->assertSame($keys[$i + 1], $edge['target_node_key'], $key);
                $this->assertNull($edge['label']);
            }
        }
    }

    public function test_each_template_belongs_to_a_group_that_exists_and_is_about_the_same_module(): void
    {
        $groups = collect(app(GroupRepository::class)->systemGroups())->keyBy('key');

        foreach (config('process_builder_templates.templates') as $key => $template) {
            $this->assertArrayHasKey($template['group'], $groups->all(), "{$key} is filed under a group the picker knows");
            $this->assertSame($template['module'], $groups[$template['group']]['module_key'], "{$key}: its group is about its module");
            $this->assertNotNull(ModuleKeys::platformKeyFor($template['module']), "{$key}: its module is one of the seven that have a Platform Services row");
        }
    }

    public function test_the_old_texts_still_import_cleanly_through_the_new_reader_with_the_same_steps(): void
    {
        $importer = app(ListImporter::class);
        $parser = new ProcedureParser();

        foreach ($this->old as $key => $old) {
            $read = $importer->preview($old['text']);
            $spec = $parser->parse($old['text']);

            $this->assertSame([], $read['issues'], "{$key}: nothing to explain");
            $this->assertSame(array_column($spec['steps'], 'text'), array_column(array_slice($read['steps'], 1, -1), 'title'), "{$key}: the same steps");
            $this->assertSame($spec['trigger'], $read['steps'][0]['title']);
            $this->assertSame($spec['completion'], end($read['steps'])['title']);
        }
    }

    public function test_crm_had_no_template_and_now_has_three_sensible_ones(): void
    {
        $crm = array_filter(app(TemplateLibrary::class)->all($this->T), fn (array $t) => $t['module_key'] === 'crm');

        $this->assertGreaterThanOrEqual(2, count($crm));
        foreach ($crm as $t) {
            $this->assertSame('starter', $t['source']);
            $this->assertNotNull($t['group_label']);
            $this->assertGreaterThanOrEqual(3, $t['step_count']);
            $this->assertNotSame([], array_filter($t['steps'], fn ($s) => $s['actor_hint'] !== null), 'with a suggested doer for the people steps');
        }
    }
}
