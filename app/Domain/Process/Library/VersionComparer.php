<?php

namespace App\Domain\Process\Library;

/**
 * What changed between two versions of a process, step by step (Docs/platform-services/process-builder/CONTRACT.md section 5, `GET /processes/{id}/versions`).
 *
 * Steps are matched by their key, so renaming a step is a CHANGE, not one removed and another added. Where a step sits on the canvas and the bookkeeping columns (ids, who
 * saved, when) are not part of what a process says, so they never count.
 */
final class VersionComparer
{
    /** The fields of a step that make up what it says, and how a person would name the thing that changed. */
    private const FIELDS = [
        'step_type' => 'what kind of step it is', 'title' => 'its name', 'description' => 'its instructions', 'assignee_type' => 'who does it', 'assignee_value' => 'who does it',
        'sla_value' => 'when it is due', 'sla_unit' => 'when it is due', 'linked_sop_id' => 'its linked SOP', 'linked_policy_id' => 'its linked policy',
        'linked_rule_id' => 'its linked rule', 'is_required' => 'whether it is required',
    ];

    /**
     * @param  array{steps: list<array<string, mixed>>, edges: list<array<string, mixed>>}|null  $before  null for the first version
     * @param  array{steps: list<array<string, mixed>>, edges: list<array<string, mixed>>}  $after
     * @return array{summary: string, steps_added: list<array<string, mixed>>, steps_removed: list<array<string, mixed>>, steps_changed: list<array<string, mixed>>, connections_added: list<array<string, mixed>>, connections_removed: list<array<string, mixed>>}
     */
    public static function compare(?array $before, array $after): array
    {
        $empty = ['steps_removed' => [], 'steps_changed' => [], 'connections_added' => [], 'connections_removed' => []];
        if ($before === null) {
            return ['summary' => 'First version.', 'steps_added' => array_map(fn (array $s) => self::brief($s), $after['steps'])] + $empty;
        }

        $was = self::byKey($before['steps']);
        $is = self::byKey($after['steps']);

        $added = $removed = $changed = [];
        foreach ($is as $key => $step) {
            if (! isset($was[$key])) {
                $added[] = self::brief($step);

                continue;
            }
            $fields = [];
            foreach (self::FIELDS as $field => $words) {
                if (self::norm($was[$key][$field] ?? null) !== self::norm($step[$field] ?? null)) {
                    $fields[$words] = true;
                }
            }
            if ($fields !== []) {
                $changed[] = self::brief($step) + ['changed' => array_keys($fields)];
            }
        }
        foreach ($was as $key => $step) {
            if (! isset($is[$key])) {
                $removed[] = self::brief($step);
            }
        }

        $edgesWas = self::edgeSet($before['edges'], $was);
        $edgesIs = self::edgeSet($after['edges'], $is);
        $connAdded = array_values(array_diff_key($edgesIs, $edgesWas));
        $connRemoved = array_values(array_diff_key($edgesWas, $edgesIs));

        $parts = [];
        foreach ([[count($added), 'added'], [count($removed), 'removed'], [count($changed), 'changed']] as [$n, $word]) {
            if ($n > 0) {
                $parts[] = $n . ($n === 1 ? ' step ' : ' steps ') . $word;
            }
        }
        foreach ([[count($connAdded), 'added'], [count($connRemoved), 'removed']] as [$n, $word]) {
            if ($n > 0) {
                $parts[] = $n . ($n === 1 ? ' connection ' : ' connections ') . $word;
            }
        }

        return [
            'summary' => $parts === [] ? 'No changes.' : ucfirst(implode(', ', $parts)) . '.',
            'steps_added' => $added, 'steps_removed' => $removed, 'steps_changed' => $changed,
            'connections_added' => $connAdded, 'connections_removed' => $connRemoved,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array<string, array<string, mixed>>
     */
    private static function byKey(array $steps): array
    {
        $out = [];
        foreach ($steps as $step) {
            $out[(string) $step['node_key']] = $step;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array{node_key: string, title: string, step_type: string}
     */
    private static function brief(array $step): array
    {
        return ['node_key' => (string) $step['node_key'], 'title' => (string) ($step['title'] ?? ''), 'step_type' => (string) ($step['step_type'] ?? '')];
    }

    /**
     * Connections as "from step X to step Y (answer)", named by the steps' titles so the list reads in words.
     *
     * @param  list<array<string, mixed>>  $edges
     * @param  array<string, array<string, mixed>>  $byKey
     * @return array<string, array<string, mixed>>
     */
    private static function edgeSet(array $edges, array $byKey): array
    {
        $out = [];
        foreach ($edges as $edge) {
            $signature = $edge['source_node_key'] . '|' . $edge['target_node_key'] . '|' . (string) ($edge['label'] ?? '');
            $out[$signature] = [
                'from' => (string) ($byKey[$edge['source_node_key']]['title'] ?? $edge['source_node_key']),
                'to' => (string) ($byKey[$edge['target_node_key']]['title'] ?? $edge['target_node_key']),
                'label' => ($edge['label'] ?? '') === '' ? null : (string) $edge['label'],
            ];
        }

        return $out;
    }

    /** A value in the form it compares in: the database hands numbers back as strings, `null` and "" mean the same, booleans are 0/1. */
    private static function norm(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }
}
