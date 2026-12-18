<?php

namespace App\Domain\Process\Library;

use Illuminate\Support\Str;

/**
 * The one shape a process's steps and connections have between the library, the importer and the API: the columns of `department_process_steps` and
 * `department_process_edges` as plain arrays, with `config` already decoded. Templates, an import and a copied process all produce it; saving a graph consumes it.
 *
 * Kept as arrays (not classes) because that is what the pure validator takes (App\Domain\Process\Graph\GraphValidator::validate) and what is stored as JSON.
 */
final class GraphShape
{
    /** Types that need a person (or a role) to do them: they raise a task. */
    public const HUMAN_TYPES = ['task', 'approval', 'decision', 'milestone'];

    /** The step types a new graph may use. `sub_process` stays readable (an old graph may hold one) but is not offered. */
    public const ALL_TYPES = ['start', 'end', 'task', 'approval', 'decision', 'milestone', 'wait_delay', 'notification', 'sop_reference', 'policy_reference', 'rule_reference', 'sub_process'];

    /** How a step is given to somebody. See CONTRACT.md section 2. */
    public const ASSIGNEE_TYPES = ['specific_user', 'role', 'department_head', 'dynamic_field', 'run_starter', 'previous_doer', 'subject_manager'];

    /** @var array<string, mixed> */
    private const STEP_DEFAULTS = [
        'node_key' => null, 'step_type' => 'task', 'title' => '', 'description' => null, 'assignee_type' => null, 'assignee_value' => null,
        'sla_value' => null, 'sla_unit' => null, 'linked_sop_id' => null, 'linked_policy_id' => null, 'linked_rule_id' => null,
        'is_required' => true, 'config' => null, 'position_x' => 0, 'position_y' => 0,
    ];

    /**
     * A step with every field present.
     *
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    public static function step(array $step): array
    {
        return array_replace(self::STEP_DEFAULTS, array_intersect_key($step, self::STEP_DEFAULTS));
    }

    /** @return array{source_node_key: string, target_node_key: string, label: ?string, order: int, condition: mixed} */
    public static function edge(string $from, string $to, ?string $label = null, int $order = 0, mixed $condition = null): array
    {
        return ['source_node_key' => $from, 'target_node_key' => $to, 'label' => $label, 'order' => $order, 'condition' => $condition];
    }

    /** A new node key. 36 characters, the column's width. */
    public static function newKey(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Lay steps out one under the other, the way every starter graph is drawn (the Map lays itself out; this only keeps the old canvas readable).
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    public static function stacked(array $steps): array
    {
        foreach (array_values($steps) as $i => $step) {
            $steps[$i]['position_x'] = 0;
            $steps[$i]['position_y'] = $i * 120;
        }

        return array_values($steps);
    }

    /**
     * A straight line Start -> each step -> End, in the order given. A decision fans out to the same next step under two labels ("Yes" and "No"): that is a valid graph a
     * person can re-route in the editor, and it is what the old template starter did, so a template means the same thing it always did.
     *
     * @param  list<array<string, mixed>>  $steps  with `node_key` set, Start and End included
     * @return list<array<string, mixed>>
     */
    public static function chain(array $steps): array
    {
        $edges = [];
        for ($i = 0; $i + 1 < count($steps); $i++) {
            $labels = ($steps[$i]['step_type'] ?? null) === 'decision' ? ['Yes', 'No'] : [null];
            foreach ($labels as $label) {
                $edges[] = self::edge((string) $steps[$i]['node_key'], (string) $steps[$i + 1]['node_key'], $label, count($edges));
            }
        }

        return $edges;
    }
}
