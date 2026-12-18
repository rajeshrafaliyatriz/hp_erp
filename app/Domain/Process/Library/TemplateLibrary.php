<?php

namespace App\Domain\Process\Library;

use App\Domain\Process\Scope\ModuleKeys;
use Illuminate\Support\Facades\DB;

/**
 * What "Start from a template" offers, as data (Docs/platform-services/process-builder/CONTRACT.md sections 1 and 5).
 *
 * THREE SOURCES, ONE SHAPE:
 *
 *   starter   config/process_builder_templates.php: the 14 procedures of the old Add process page converted to structured steps, and the CRM ones. Keyed `module.name`
 *             (`hrms.onboarding`, `crm.lead_follow_up`), the keys the old page used.
 *   generic   config/department_processes.php `templates`: one starter checklist per category, keyed by the category (`recruitment`). What the Department tab always offered.
 *   own       a process of the organisation with `is_template = 1`, keyed `process:<id>`. What "offer as a template" produces.
 *
 * `preview()` returns a template's steps and connections WITHOUT creating anything: the create sheet shows them before anybody commits to one, and the same graph is what
 * `build()` hands to the creation call, so what was previewed is what is made.
 *
 * A starter's "(Role)" is `actor_hint` in the step's config: a suggestion shown beside the step, never an assignment. The one assignment a template makes is the old
 * Department tab's: a generic template used INSIDE a department points its task and approval steps at the department head, so it is publishable as soon as it is made.
 */
class TemplateLibrary
{
    public function __construct(private readonly GroupRepository $groups)
    {
    }

    /**
     * Every template this organisation can start from, with its steps in brief (type, title, suggested doer, due time) for the preview in the create sheet.
     *
     * @return list<array<string, mixed>>
     */
    public function all(int $tenant): array
    {
        $index = $this->groups->index($tenant);
        $templates = [];

        foreach (array_keys((array) config('process_builder_templates.templates', [])) as $key) {
            $templates[] = $this->summary($this->starter($key), $index, $tenant);
        }
        foreach (array_keys((array) config('department_processes.templates', [])) as $key) {
            $templates[] = $this->summary($this->generic((string) $key), $index, $tenant);
        }
        foreach ($this->ownTemplateIds($tenant) as $id) {
            $templates[] = $this->summary($this->own($tenant, $id), $index, $tenant);
        }

        return $templates;
    }

    /**
     * One template's steps and connections, with throwaway node keys. Nothing is written.
     *
     * @return array<string, mixed>
     */
    public function preview(int $tenant, string $key): array
    {
        return $this->summary($this->resolve($tenant, $key, false), $this->groups->index($tenant), $tenant, true);
    }

    /**
     * The graph to create a process from, with real node keys. `$departmentHead` is true only for a generic template used inside a department.
     *
     * @return array{steps: list<array<string, mixed>>, edges: list<array<string, mixed>>, name: string, description: ?string, group_key: ?string, module_key: ?string, key: string, source: string}
     */
    public function build(int $tenant, string $key, bool $departmentHead = false): array
    {
        $template = $this->resolve($tenant, $key, true);

        if ($departmentHead && $template['source'] === 'generic') {
            foreach ($template['steps'] as $i => $step) {
                if (in_array($step['step_type'], ['task', 'approval'], true) && $step['assignee_type'] === null) {
                    $template['steps'][$i]['assignee_type'] = 'department_head';
                }
            }
        }

        return $template;
    }

    /** @return array<string, mixed> */
    private function resolve(int $tenant, string $key, bool $realKeys): array
    {
        $key = trim($key);

        if (preg_match('/^process:(\d+)$/', $key, $m) === 1) {
            return $this->own($tenant, (int) $m[1], $realKeys);
        }
        if (array_key_exists($key, (array) config('process_builder_templates.templates', []))) {
            return $this->starter($key, $realKeys);
        }
        if (array_key_exists($key, (array) config('department_processes.templates', []))) {
            return $this->generic($key, $realKeys);
        }

        throw new ProcessNotFound('That template was not found.');
    }

    // ─── the three sources ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function starter(string $key, bool $realKeys = false): array
    {
        // Fetched whole and indexed: the keys have dots in them (`hrms.onboarding`), which config()'s own dotted path would read as nesting.
        $t = (array) ((array) config('process_builder_templates.templates', []))[$key];
        $defaults = (array) config('process_builder_templates.default_days', []);
        $n = 0;
        // By reference on purpose: an arrow function takes its variables by value, so its counter would start again at 0 on every call and give every step the key "t1".
        $newKey = function () use ($realKeys, &$n): string {
            return $realKeys ? GraphShape::newKey() : 't' . (++$n);
        };

        $steps = [GraphShape::step(['node_key' => $newKey(), 'step_type' => 'start', 'title' => $this->fit((string) ($t['trigger'] ?? 'Start'))])];
        $byAlias = [];
        $listed = [];

        foreach ((array) ($t['steps'] ?? []) as $i => $item) {
            $type = (string) $item['type'];
            $step = GraphShape::step([
                'node_key' => $newKey(), 'step_type' => $type, 'title' => $this->fit((string) $item['title']),
                'description' => $item['description'] ?? null, 'is_required' => true,
            ]);

            $days = $item['days'] ?? $defaults[$type] ?? null;
            if ($days !== null && in_array($type, ['task', 'approval', 'decision', 'milestone', 'wait_delay'], true)) {
                $step['sla_value'] = (int) $days;
                $step['sla_unit'] = 'days';
            }

            $config = [];
            // "(Notification)" was never a person: such a step is a notification and has no doer to suggest (the old word is kept as `legacy_actor`, so nothing the old text said
            // is lost). Everything else keeps what the old text said as a SUGGESTION.
            if (isset($item['actor']) && $item['actor'] !== '') {
                $config[$type === 'notification' ? 'legacy_actor' : 'actor_hint'] = (string) $item['actor'];
            }
            $step['config'] = $config === [] ? null : $config;

            $steps[] = $step;
            $listed[$i] = $step['node_key'];
            if (isset($item['key'])) {
                $byAlias[(string) $item['key']] = $step['node_key'];
            }
        }

        $end = GraphShape::step(['node_key' => $newKey(), 'step_type' => 'end', 'title' => $this->fit((string) ($t['completion'] ?? 'Done'))]);
        $steps[] = $end;
        $byAlias['end'] = $end['node_key'];

        // Connections: the next step in the list unless a step names where it goes (`next`) or forks (`branches`: label => key of the step it leads to).
        $edges = [];
        $first = $listed[0] ?? $end['node_key'];
        $edges[] = GraphShape::edge($steps[0]['node_key'], $first, null, 0);
        foreach ((array) ($t['steps'] ?? []) as $i => $item) {
            $from = $listed[$i];
            if (isset($item['branches'])) {
                foreach ((array) $item['branches'] as $label => $target) {
                    $edges[] = GraphShape::edge($from, $byAlias[(string) $target] ?? $end['node_key'], (string) $label, count($edges));
                }
                continue;
            }
            $to = isset($item['next']) ? ($byAlias[(string) $item['next']] ?? $end['node_key']) : ($listed[$i + 1] ?? $end['node_key']);
            $edges[] = GraphShape::edge($from, $to, null, count($edges));
        }

        return [
            'key' => $key, 'source' => 'starter', 'name' => (string) $t['name'], 'description' => $t['objective'] ?? null,
            'module_key' => $t['module'] ?? null, 'module_label' => ModuleKeys::FALLBACK_LABELS[$t['module'] ?? ''] ?? null, 'group_key' => $t['group'] ?? null,
            'steps' => GraphShape::stacked($steps), 'edges' => $edges,
        ];
    }

    /** @return array<string, mixed> */
    private function generic(string $category, bool $realKeys = false): array
    {
        $items = (array) config('department_processes.templates.' . $category, []);
        $n = 0;
        $newKey = function () use ($realKeys, &$n): string {
            return $realKeys ? GraphShape::newKey() : 't' . (++$n);
        };

        $steps = [];
        foreach ($items as $item) {
            $steps[] = GraphShape::step(['node_key' => $newKey(), 'step_type' => (string) $item['type'], 'title' => $this->fit((string) $item['title'])]);
        }
        // Every shipped template opens with a Start and closes with an End; one that did not would be a graph nobody could publish.
        if ($steps === [] || $steps[0]['step_type'] !== 'start') {
            array_unshift($steps, GraphShape::step(['node_key' => $newKey(), 'step_type' => 'start', 'title' => 'Start']));
        }
        if (end($steps)['step_type'] !== 'end') {
            $steps[] = GraphShape::step(['node_key' => $newKey(), 'step_type' => 'end', 'title' => 'Done']);
        }

        $label = null;
        foreach ((array) config('department_processes.categories', []) as $c) {
            if (($c['key'] ?? null) === $category) {
                $label = (string) $c['label'];
                break;
            }
        }

        return [
            'key' => $category, 'source' => 'generic', 'name' => $label ?? $category, 'description' => null,
            'module_key' => null, 'module_label' => null, 'group_key' => $category,
            'steps' => GraphShape::stacked($steps), 'edges' => GraphShape::chain($steps),
        ];
    }

    /** @return array<string, mixed> */
    private function own(int $tenant, int $id, bool $realKeys = false): array
    {
        $process = DB::table('department_processes')
            ->where('id', $id)->where('sub_institute_id', $tenant)->where('is_template', 1)->whereNull('deleted_at')->first();
        if ($process === null) {
            throw new ProcessNotFound('That template was not found.');
        }

        $steps = [];
        $map = [];
        foreach (DB::table('department_process_steps')->where('process_id', $id)->orderBy('id')->get() as $row) {
            $key = $realKeys ? GraphShape::newKey() : (string) $row->node_key;
            $map[(string) $row->node_key] = $key;
            $steps[] = GraphShape::step([
                'node_key' => $key, 'step_type' => $row->step_type, 'title' => $row->title, 'description' => $row->description,
                'assignee_type' => $row->assignee_type, 'assignee_value' => $row->assignee_value, 'sla_value' => $row->sla_value, 'sla_unit' => $row->sla_unit,
                'linked_sop_id' => $row->linked_sop_id, 'linked_policy_id' => $row->linked_policy_id, 'linked_rule_id' => $row->linked_rule_id,
                'is_required' => (bool) $row->is_required, 'config' => $this->decode($row->config), 'position_x' => $row->position_x, 'position_y' => $row->position_y,
            ]);
        }
        $edges = [];
        foreach (DB::table('department_process_edges')->where('process_id', $id)->orderBy('order')->orderBy('id')->get() as $row) {
            if (isset($map[(string) $row->source_node_key], $map[(string) $row->target_node_key])) {
                $edges[] = GraphShape::edge($map[(string) $row->source_node_key], $map[(string) $row->target_node_key], $row->label, (int) $row->order, $this->decode($row->condition));
            }
        }

        return [
            'key' => 'process:' . $id, 'source' => 'own', 'name' => (string) $process->name, 'description' => $process->description,
            'module_key' => $process->module_key, 'module_label' => $process->module_label, 'group_key' => $process->category, 'steps' => $steps, 'edges' => $edges,
        ];
    }

    /** @return list<int> */
    private function ownTemplateIds(int $tenant): array
    {
        return DB::table('department_processes')
            ->where('sub_institute_id', $tenant)->where('is_template', 1)->whereNull('deleted_at')->where('status', '!=', 'archived')
            ->orderBy('name')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    // ─── presentation ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $t
     * @param  array<string, array<string, mixed>>  $index  GroupRepository::index
     * @return array<string, mixed>
     */
    private function summary(array $t, array $index, int $tenant, bool $withEdges = false): array
    {
        $out = [
            'key' => $t['key'],
            'source' => $t['source'],
            'name' => $t['name'],
            'description' => $t['description'],
            'module_key' => $t['module_key'],
            'module_label' => $t['module_label'],
            'group_key' => $t['group_key'],
            'group_label' => $this->groups->labelFor($tenant, $t['group_key'], $index),
            'step_count' => count(array_filter($t['steps'], fn (array $s) => ! in_array($s['step_type'], ['start', 'end'], true))),
            'steps' => array_map(fn (array $s) => [
                'node_key' => $s['node_key'], 'step_type' => $s['step_type'], 'title' => $s['title'],
                'actor_hint' => $s['config']['actor_hint'] ?? null, 'assignee_type' => $s['assignee_type'],
                'sla_value' => $s['sla_value'], 'sla_unit' => $s['sla_unit'],
            ], $t['steps']),
        ];

        if ($withEdges) {
            $out['edges'] = array_map(fn (array $e) => ['source_node_key' => $e['source_node_key'], 'target_node_key' => $e['target_node_key'], 'label' => $e['label'], 'order' => $e['order']], $t['edges']);
        }

        return $out;
    }

    /** A title the column holds: the old text was never near the limit, but data in a config file is checked by use, not by faith. */
    private function fit(string $title): string
    {
        return mb_substr(trim($title), 0, 191);
    }

    /** @return array<string, mixed>|null */
    private function decode(mixed $json): ?array
    {
        if (is_array($json)) {
            return $json;
        }
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? $decoded : null;
    }
}
