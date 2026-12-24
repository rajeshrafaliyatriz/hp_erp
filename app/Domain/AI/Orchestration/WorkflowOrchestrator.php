<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Ai\AiRequestScope;
use Throwable;

final class WorkflowOrchestrator
{
    private const MAX_WAVES = 25;

    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly TaskDecomposer $decomposer,
        private readonly AgentHandoffBus $handoffs,
        private readonly ExistingAgentExecutor $executor,
        private readonly ConditionEvaluator $conditions,
        private readonly OrchestrationRunStore $store,
        private readonly OrchestrationGraphService $graph,
    ) {
    }

    public function plan(string $requestText, AiRequestScope $scope, array $options = []): array
    {
        return $this->decomposer->decompose($requestText, $scope, $options);
    }

    public function orchestrate(
        string $requestText,
        AiRequestScope $scope,
        array $options = [],
        ?callable $onEvent = null
    ): array {
        $startedAt = microtime(true);
        $product = (string) ($options['product'] ?? 'people_competency');

        $plan = $this->decomposer->decompose($requestText, $scope, $options);
        $state = $this->store->openRun($requestText, $scope, $plan, $product);

        $emit = static function (string $event, array $payload) use ($onEvent): void {
            if ($onEvent !== null) {
                $onEvent($event, $payload);
            }
        };

        $emit('orchestration.started', [
            'run_reference' => $state['run_reference'],
            'task_count' => count($state['tasks']),
        ]);

        if ($state['tasks'] === []) {
            $state['status'] = 'completed';
            $state['summary'] = 'No matching active agents were selected for the supplied request.';
            $state['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
            $this->store->appendLog($state, 'warning', 'orchestration.no_agents', $state['summary']);
            $this->store->closeRun($state, $scope);
            $emit('orchestration.completed', $state);

            return $state;
        }

        $evalState = [
            'input' => is_array($options['input'] ?? null) ? $options['input'] : [],
            'tasks' => [],
        ];

        $wave = 0;
        while ($wave++ < self::MAX_WAVES) {
            $ready = $this->readyTasks($state['tasks']);
            if ($ready === []) {
                break;
            }

            $waveIds = array_map(static fn (array $t) => $t['task_id'], $ready);
            $state['current_wave'] = $wave;
            $state['waves'][] = [
                'wave' => $wave,
                'execution_style' => count($waveIds) > 1 ? 'parallel' : ($ready[0]['execution_mode'] ?? 'sequential'),
                'task_ids' => $waveIds,
                'started_at' => now()->toIso8601String(),
            ];
            $emit('orchestration.wave.started', ['wave' => $wave, 'task_ids' => $waveIds, 'parallel' => count($waveIds) > 1]);

            foreach ($ready as $task) {
                $tid = $task['task_id'];
                $failedDeps = $this->failedDependencies($task, $state['tasks']);
                if ($failedDeps !== []) {
                    $reason = 'Skipped because upstream dependency failed: ' . implode(', ', $failedDeps);
                    $this->store->updateTask($state, $tid, ['wave' => $wave, 'status' => 'blocked_by_dependency', 'error' => $reason, 'finished_at' => now()->toIso8601String()], $scope);
                    $this->store->appendLog($state, 'warning', 'orchestration.task.blocked', $reason, ['task_id' => $tid]);
                    $evalState['tasks'][$tid] = $state['tasks'][$tid];
                    $emit('orchestration.task.blocked', ['task_id' => $tid, 'reason' => $reason]);
                    continue;
                }

                $condition = (array) ($task['condition'] ?? []);
                if ($condition !== [] && ! $this->conditions->passes($condition, $evalState)) {
                    $failures = $this->conditions->explainFailures($condition, $evalState);
                    $reason = $failures !== [] ? implode(' ', $failures) : 'Condition evaluated to false.';
                    $this->store->updateTask($state, $tid, ['wave' => $wave, 'status' => 'skipped', 'summary' => $reason, 'finished_at' => now()->toIso8601String()], $scope);
                    $this->store->appendLog($state, 'info', 'orchestration.task.skipped', $reason, ['task_id' => $tid]);
                    $evalState['tasks'][$tid] = $state['tasks'][$tid];
                    $emit('orchestration.task.skipped', ['task_id' => $tid, 'reason' => $reason]);
                    continue;
                }

                $handoffData = $this->handoffs->prepareInput($task, $evalState);
                foreach ($handoffData['handoffs'] as $ho) {
                    $this->store->recordHandoff($state, $ho, $scope);
                    $emit('orchestration.handoff', $ho);
                }

                $this->runTask($state, $tid, $handoffData['resolved_input'], $wave, $scope, $emit);
                $evalState['tasks'][$tid] = $state['tasks'][$tid];
            }

            $state['waves'][count($state['waves']) - 1]['finished_at'] = now()->toIso8601String();
            $emit('orchestration.wave.completed', ['wave' => $wave, 'task_ids' => $waveIds]);
        }

        $counts = $this->counts($state['tasks']);
        $state['status'] = ($counts['failed'] > 0 && $counts['completed'] === 0)
            ? 'failed'
            : (($counts['failed'] > 0 || $counts['blocked'] > 0) ? 'partial' : 'completed');

        $state['aggregated_results'] = array_map(static fn (array $t) => [
            'agent_key' => $t['agent_key'],
            'agent_name' => $t['agent_name'],
            'status' => $t['status'],
            'summary' => $t['summary'],
            'error' => $t['error'],
            'result' => $t['result'],
        ], $state['tasks']);

        $state['summary'] = sprintf(
            'Orchestrated %d agent task(s): %d completed, %d skipped, %d blocked, %d failed; %d handoff(s).',
            count($state['tasks']),
            $counts['completed'],
            $counts['skipped'],
            $counts['blocked'],
            $counts['failed'],
            count($state['handoffs'])
        );
        $state['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
        $state['neo4j_projected'] = $this->graph->recordRunGraph($state, $scope);
        $this->store->appendLog($state, 'info', 'orchestration.run.completed', $state['summary']);
        $this->store->closeRun($state, $scope);
        $emit('orchestration.completed', ['run_reference' => $state['run_reference'], 'status' => $state['status'], 'summary' => $state['summary']]);

        return $state;
    }

    private function runTask(array &$state, string $tid, array $resolvedInput, int $wave, AiRequestScope $scope, callable $emit): void
    {
        $task = $state['tasks'][$tid];
        $descriptor = $this->registry->find($task['agent_key'], $scope->selectedInstituteId);

        if (! $descriptor || ! $descriptor->available) {
            $err = 'Agent is unavailable in CentralAgentRegistry.';
            $this->store->updateTask($state, $tid, ['wave' => $wave, 'status' => 'failed', 'error' => $err, 'finished_at' => now()->toIso8601String()], $scope);
            $this->store->appendLog($state, 'error', 'orchestration.task.failed', $err, ['task_id' => $tid]);
            $emit('orchestration.task.failed', ['task_id' => $tid, 'error' => $err]);

            return;
        }

        $maxAttempts = 1 + max(0, (int) ($task['max_retries'] ?? 0));
        $clock = microtime(true);
        $this->store->updateTask($state, $tid, ['wave' => $wave, 'status' => 'running', 'started_at' => now()->toIso8601String()], $scope);
        $emit('orchestration.task.started', ['task_id' => $tid, 'agent_key' => $descriptor->key, 'wave' => $wave]);

        $outcome = null;
        for ($i = 1; $i <= $maxAttempts; $i++) {
            try {
                $outcome = $this->executor->execute($descriptor, $scope, $resolvedInput, $state['run_reference']);
            } catch (Throwable $e) {
                $outcome = ['status' => 'failed', 'summary' => $e->getMessage(), 'result' => [], 'agent_run_id' => null, 'counters' => [], 'error' => $e->getMessage()];
            }
            if ($outcome['status'] !== 'failed') {
                break;
            }
        }

        $ms = (int) round((microtime(true) - $clock) * 1000);
        $status = (string) ($outcome['status'] ?? 'failed');
        $this->store->updateTask($state, $tid, [
            'status' => $status,
            'summary' => (string) ($outcome['summary'] ?? ''),
            'result' => (array) ($outcome['result'] ?? []),
            'agent_run_id' => $outcome['agent_run_id'] ?? null,
            'counters' => (array) ($outcome['counters'] ?? []),
            'error' => $outcome['error'] ?? null,
            'attempts' => $maxAttempts,
            'finished_at' => now()->toIso8601String(),
            'duration_ms' => $ms,
        ], $scope);

        if (in_array($status, ['failed', 'rejected'], true)) {
            $this->store->appendLog($state, 'error', 'orchestration.task.failed', (string) ($outcome['error'] ?? 'Failed'), ['task_id' => $tid]);
            $emit('orchestration.task.failed', ['task_id' => $tid, 'error' => $outcome['error'] ?? 'Failed']);
        } else {
            $this->store->appendLog($state, 'info', 'orchestration.task.completed', (string) ($outcome['summary'] ?? 'Completed'), ['task_id' => $tid]);
            $emit('orchestration.task.completed', ['task_id' => $tid, 'summary' => $outcome['summary'] ?? 'Completed']);
        }
    }

    private function readyTasks(array $tasks): array
    {
        $terminal = ['completed', 'skipped', 'failed', 'rejected', 'timed_out', 'blocked_by_dependency'];
        $ready = [];
        foreach ($tasks as $t) {
            if ($t['status'] !== 'pending') {
                continue;
            }
            $ok = true;
            foreach ((array) ($t['depends_on'] ?? []) as $dep) {
                if (! in_array($tasks[$dep]['status'] ?? 'pending', $terminal, true)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $ready[] = $t;
            }
        }

        return $ready;
    }

    private function failedDependencies(array $task, array $tasks): array
    {
        $failed = [];
        foreach ((array) ($task['depends_on'] ?? []) as $dep) {
            if (in_array($tasks[$dep]['status'] ?? 'pending', ['failed', 'rejected', 'timed_out', 'blocked_by_dependency'], true)) {
                $failed[] = $dep;
            }
        }

        return $failed;
    }

    private function counts(array $tasks): array
    {
        $c = ['completed' => 0, 'skipped' => 0, 'failed' => 0, 'blocked' => 0];
        foreach ($tasks as $t) {
            match ($t['status']) {
                'completed' => $c['completed']++,
                'skipped' => $c['skipped']++,
                'blocked_by_dependency' => $c['blocked']++,
                default => $c['failed']++,
            };
        }

        return $c;
    }
}
