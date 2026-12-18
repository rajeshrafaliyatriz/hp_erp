<?php

namespace App\Domain\Process\Graph;

/**
 * Is this process fit to publish? A pure function over steps and edges (Docs/platform-services/process-builder/CONTRACT.md section 3).
 *
 * It began as `DepartmentProcessController::validateGraph`, moved here word for word (the characterization tests proved the move changed nothing). On top of those rules it
 * now also refuses: a step nobody can reach an End from (`dead_end`), a process of more than 200 steps, a step name longer than the 191 characters a task title holds, a
 * "head of department" step in a process that belongs to no department, and a decision or milestone with nobody to do it.
 *
 * Every sentence is written for a first-time user: "step", "who does it", never "node" or "assignee". `DepartmentProcessController` keeps the older wording for its own routes.
 *
 * Does not touch the database: "is this person an active member of the organisation" is the engine's question at the moment a step starts, not the editor's.
 */
class GraphValidator
{
    public const MAX_STEPS = 200;

    /** The longest step name: a step raises a task with that title, and `task.task_title` is varchar(191). */
    public const MAX_TITLE = 191;

    /** Assignee kinds that are meaningless without a value (the person's id, the form field's key). The others name themselves. */
    private const NEEDS_VALUE = ['specific_user', 'dynamic_field'];

    /**
     * @param  array<int, array<string, mixed>|object>  $steps  node_key, step_type, title, assignee_type, ...
     * @param  array<int, array<string, mixed>|object>  $edges  source_node_key, target_node_key, label
     * @param  string  $scope  'department' | 'module' | 'organization'
     * @return list<Problem>
     */
    public function validate(array $steps, array $edges, string $scope = 'department'): array
    {
        if ($steps === []) {
            return [new Problem('empty', null, 'Add at least a Start and an End step before publishing.')];
        }

        $graph = ProcessGraph::from($steps, $edges);
        $problems = [];

        if (count($steps) > self::MAX_STEPS) {
            $problems[] = new Problem('too_many_steps', null, 'This process has ' . count($steps) . ' steps. A process can have at most ' . self::MAX_STEPS . '.', ['found' => count($steps)]);
        }

        $starts = $graph->ofType('start');
        if (count($starts) === 0) {
            $problems[] = new Problem('no_start', null, 'This process has no Start step. Add one so it is clear where it begins.', ['found' => 0]);
        } elseif (count($starts) > 1) {
            $problems[] = new Problem('many_starts', null, 'This process has ' . count($starts) . ' Start steps. Keep one.', ['found' => count($starts)]);
        }
        if ($graph->ofType('end') === []) {
            $problems[] = new Problem('no_end', null, 'This process has no End step. Add one so it is clear when it is finished.');
        }

        foreach ($graph->keys() as $key) {
            $step = (array) $graph->step($key);
            $type = $graph->type($key);
            $title = $graph->title($key);

            if (mb_strlen($title) > self::MAX_TITLE) {
                $problems[] = new Problem('title_too_long', $key, 'The name "' . mb_substr($title, 0, 40) . '..." is ' . mb_strlen($title) . ' characters long. Keep it to ' . self::MAX_TITLE . ' or fewer.', ['length' => mb_strlen($title)]);
            }
            if ($type !== 'end' && $graph->outgoing($key) === []) {
                $problems[] = new Problem('no_outgoing', $key, '"' . $title . '" has no step after it. Connect it to the next step, or to an End.');
            }
            if ($type !== 'start' && $graph->incoming($key) === []) {
                $problems[] = new Problem('no_incoming', $key, 'Nothing leads to "' . $title . '". Connect a step to it, or remove it.');
            }

            if ($type === 'decision') {
                $branches = $graph->outgoing($key);
                $named = array_filter($branches, fn (array $edge) => trim((string) ($edge['label'] ?? '')) !== '');
                if (count($branches) < 2 || count($named) < count($branches)) {
                    $problems[] = new Problem('decision_branches', $key, 'The decision "' . $title . '" needs at least two ways out, and each needs a name such as Yes or No.');
                }
            }

            if ($type === 'notification') {
                // A Notify step tells ONE person, in the app: a role has no single person, and nobody means nobody is told.
                $kind = (string) ($step['assignee_type'] ?? '');
                $value = trim((string) ($step['assignee_value'] ?? ''));
                if ($kind === '' || $kind === 'role' || ($value === '' && in_array($kind, self::NEEDS_VALUE, true))) {
                    $problems[] = new Problem('no_one_told', $key, 'Say who is told by "' . $title . '": a named person, or somebody who takes part in the run.');
                } elseif ($kind === 'department_head' && $scope !== 'department') {
                    $problems[] = new Problem('scope_assignee', $key, '"' . $title . '" is for the head of a department, but this process does not belong to a department. Choose a person instead.');
                }
            }

            if (in_array($type, ProcessGraph::HUMAN_TYPES, true)) {
                $kind = (string) ($step['assignee_type'] ?? '');
                $value = trim((string) ($step['assignee_value'] ?? ''));
                if ($kind === '' || ($value === '' && in_array($kind, self::NEEDS_VALUE, true))) {
                    $problems[] = new Problem('no_assignee', $key, 'Choose who does "' . $title . '".');
                } elseif ($kind === 'department_head' && $scope !== 'department') {
                    $problems[] = new Problem('scope_assignee', $key, '"' . $title . '" is for the head of a department, but this process does not belong to a department. Choose a person or a role instead.');
                }
            }
        }

        // Reachability from Start. A disconnected island is not caught by the checks above when it forms a small loop of its own.
        if (count($starts) === 1) {
            $reachable = $graph->reachableFrom($starts);
            foreach ($graph->keys() as $key) {
                if (! isset($reachable[$key])) {
                    $problems[] = new Problem('unreachable', $key, '"' . $graph->title($key) . '" can never be reached from the start. Connect it, or remove it.');
                }
            }
        }

        // No loops: a run holds one row per step, so a step that came round again would stall the run on its first pass with nothing visibly wrong.
        if ($graph->hasLoop()) {
            $problems[] = new Problem('cycle', null, 'Some steps lead back to an earlier step. A process must move forward from Start to an End.');

            // A step caught in a loop that cannot leave it is where a run would stay for ever. (A step that merely lies upstream of one, or of a step with no way on, is
            // already reported through the loop or through that step's missing way out: saying it again for every step before it would bury the cause.)
            $leavesToAnEnd = $graph->reachingAnEnd();
            foreach ($graph->keys() as $key) {
                if (isset($graph->onALoop()[$key]) && ! isset($leavesToAnEnd[$key])) {
                    $problems[] = new Problem('dead_end', $key, '"' . $graph->title($key) . '" is stuck in a loop with no way out to an End.');
                }
            }
        }

        return $problems;
    }
}
