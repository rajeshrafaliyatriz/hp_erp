<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Ai\AiRequestScope;
use InvalidArgumentException;

final class TaskDecomposer
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly AgentSelector $selector,
    ) {
    }

    public function decompose(string $request, AiRequestScope $scope, array $options = []): array
    {
        $product = isset($options['product']) ? (string) $options['product'] : null;
        $explicitTasks = is_array($options['tasks'] ?? null) ? $options['tasks'] : [];
        $sharedInput = is_array($options['input'] ?? null) ? $options['input'] : [];

        if ($explicitTasks !== []) {
            $normalized = $this->normalizeExplicitTasks($explicitTasks, $scope, $sharedInput);
            $this->validateDag($normalized);

            return [
                'mode' => 'explicit_dag',
                'knowledge_graph_used' => false,
                'selection_rationale' => array_map(
                    static fn (array $t) => ['agent_key' => $t['agent_key'], 'task_id' => $t['task_id'], 'reason' => 'explicitly_specified'],
                    $normalized
                ),
                'rejected_candidates' => [],
                'tasks' => $normalized,
            ];
        }

        $selection = $this->selector->select(
            $request,
            $scope,
            $product,
            (array) ($options['entities'] ?? []),
            (array) ($options['capabilities'] ?? []),
            (int) ($options['max_agents'] ?? 6)
        );

        $tasks = [];
        $agentToTaskId = [];

        foreach ($selection['selected'] as $idx => $item) {
            /** @var AgentDescriptor $d */
            $d = $item['descriptor'];
            $taskId = 'task_' . ($idx + 1) . '_' . preg_replace('/[^a-z0-9_]+/i', '_', $d->key);
            $agentToTaskId[$d->key] = $taskId;

            $tasks[] = [
                'task_id' => $taskId,
                'agent_key' => $d->key,
                'agent_name' => $d->name,
                'product' => $d->product,
                'module' => $d->module,
                'execution_mode' => 'parallel',
                'depends_on' => [],
                'condition' => [],
                'input' => $sharedInput,
                'input_mapping' => [],
                'required' => true,
                'max_retries' => 0,
                'score' => $item['score'],
                'reasons' => $item['reasons'],
                'descriptor_dependencies' => $item['graph_dependencies'] ?? $d->dependencies,
            ];
        }

        foreach ($tasks as &$task) {
            $deps = [];
            foreach ($task['descriptor_dependencies'] as $depKey) {
                if (isset($agentToTaskId[$depKey]) && $agentToTaskId[$depKey] !== $task['task_id']) {
                    $deps[] = $agentToTaskId[$depKey];
                }
            }
            if ($deps !== []) {
                $task['depends_on'] = array_values(array_unique($deps));
                $task['execution_mode'] = 'sequential';
            }
            unset($task['descriptor_dependencies']);
        }
        unset($task);

        if ($tasks !== []) {
            $this->validateDag($tasks);
        }

        return [
            'mode' => 'auto_decomposed',
            'knowledge_graph_used' => $selection['knowledge_graph_used'],
            'selection_rationale' => array_map(
                static fn (array $t) => [
                    'task_id' => $t['task_id'],
                    'agent_key' => $t['agent_key'],
                    'product' => $t['product'],
                    'score' => $t['score'] ?? null,
                    'reasons' => $t['reasons'] ?? [],
                    'depends_on' => $t['depends_on'],
                    'execution_mode' => $t['execution_mode'],
                ],
                $tasks
            ),
            'rejected_candidates' => $selection['rejected'],
            'tasks' => $tasks,
        ];
    }

    private function normalizeExplicitTasks(array $rawTasks, AiRequestScope $scope, array $sharedInput): array
    {
        $out = [];
        $seen = [];

        foreach ($rawTasks as $idx => $raw) {
            if (! is_array($raw)) {
                throw new InvalidArgumentException("Task at index {$idx} must be an object.");
            }
            $agentKey = trim((string) ($raw['agent_key'] ?? ''));
            if ($agentKey === '') {
                throw new InvalidArgumentException("Task at index {$idx} is missing agent_key.");
            }
            if ($agentKey === CentralAgentRegistry::MASTER_AGENT_KEY) {
                throw new InvalidArgumentException('Master orchestrator cannot invoke itself.');
            }
            $d = $this->registry->find($agentKey, $scope->selectedInstituteId);
            if (! $d) {
                throw new InvalidArgumentException("Unknown agent '{$agentKey}'.");
            }
            if (! $d->available) {
                throw new InvalidArgumentException("Agent '{$agentKey}' is unavailable: " . ($d->unavailableReason ?? 'unavailable'));
            }
            if (! $d->permitsRole($scope->role)) {
                throw new InvalidArgumentException("Role '{$scope->role}' cannot invoke '{$agentKey}'.");
            }

            $taskId = trim((string) ($raw['task_id'] ?? ('task_' . ($idx + 1))));
            if (isset($seen[$taskId])) {
                throw new InvalidArgumentException("Duplicate task_id '{$taskId}'.");
            }
            $seen[$taskId] = true;

            $mode = strtolower((string) ($raw['execution_mode'] ?? ($raw['depends_on'] ?? [] ? 'sequential' : 'parallel')));
            if (! in_array($mode, ['sequential', 'parallel', 'conditional'], true)) {
                $mode = 'sequential';
            }

            $out[] = [
                'task_id' => $taskId,
                'agent_key' => $d->key,
                'agent_name' => $d->name,
                'product' => $d->product,
                'module' => $d->module,
                'execution_mode' => $mode,
                'depends_on' => array_values(array_filter(array_map('strval', (array) ($raw['depends_on'] ?? [])), 'strlen')),
                'condition' => is_array($raw['condition'] ?? null) ? $raw['condition'] : [],
                'input' => array_merge($sharedInput, is_array($raw['input'] ?? null) ? $raw['input'] : []),
                'input_mapping' => is_array($raw['input_mapping'] ?? null) ? $raw['input_mapping'] : [],
                'required' => (bool) ($raw['required'] ?? true),
                'max_retries' => max(0, min((int) ($raw['max_retries'] ?? 0), 3)),
            ];
        }

        return $out;
    }

    public function validateDag(array $tasks): void
    {
        $byId = [];
        $inDegree = [];
        $children = [];

        foreach ($tasks as $t) {
            $id = $t['task_id'];
            $byId[$id] = $t;
            $inDegree[$id] = 0;
            $children[$id] = [];
        }

        foreach ($tasks as $t) {
            $id = $t['task_id'];
            foreach ($t['depends_on'] as $dep) {
                if (! isset($byId[$dep])) {
                    throw new InvalidArgumentException("Task '{$id}' depends on unknown task '{$dep}'.");
                }
                if ($dep === $id) {
                    throw new InvalidArgumentException("Task '{$id}' cannot depend on itself.");
                }
                $inDegree[$id]++;
                $children[$dep][] = $id;
            }
        }

        $queue = [];
        foreach ($inDegree as $id => $deg) {
            if ($deg === 0) {
                $queue[] = $id;
            }
        }

        $visited = 0;
        while ($queue !== []) {
            $cur = array_shift($queue);
            $visited++;
            foreach ($children[$cur] as $child) {
                $inDegree[$child]--;
                if ($inDegree[$child] === 0) {
                    $queue[] = $child;
                }
            }
        }

        if ($visited !== count($tasks)) {
            throw new InvalidArgumentException('Task dependency graph contains a cycle.');
        }
    }
}
