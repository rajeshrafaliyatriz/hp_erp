<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Support\AiAuditLogger;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Persists hp_erp orchestration runs in existing `agentic_workflows`,
 * `agentic_workflow_runs`, `agentic_workflow_step_runs`, `agentic_messages`,
 * `ai_audit_logs`, and `Cache` with zero unnecessary migrations.
 */
final class OrchestrationRunStore
{
    private const CACHE_TTL = 7200;

    public function __construct(private readonly AiAuditLogger $audit)
    {
    }

    public function openRun(string $requestText, AiRequestScope $scope, array $plan, string $product = 'people_competency'): array
    {
        $runRef = 'ORCH-' . strtoupper(Str::random(8)) . '-' . time();
        $now = now()->toIso8601String();

        $tasks = [];
        foreach ((array) ($plan['tasks'] ?? []) as $idx => $task) {
            $tasks[$task['task_id']] = [
                'task_id' => $task['task_id'],
                'sequence' => $idx + 1,
                'agent_key' => $task['agent_key'],
                'agent_name' => $task['agent_name'] ?? $task['agent_key'],
                'product' => $task['product'] ?? 'people_competency',
                'module' => $task['module'] ?? '',
                'execution_mode' => $task['execution_mode'] ?? 'sequential',
                'depends_on' => $task['depends_on'] ?? [],
                'condition' => $task['condition'] ?? [],
                'input' => is_array($task['input'] ?? null) ? $task['input'] : [],
                'input_mapping' => is_array($task['input_mapping'] ?? null) ? $task['input_mapping'] : [],
                'max_retries' => (int) ($task['max_retries'] ?? 0),
                'wave' => null,
                'status' => 'pending',
                'summary' => null,
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => null,
                'attempts' => 0,
                'started_at' => null,
                'finished_at' => null,
                'duration_ms' => null,
            ];
        }

        $workflowRunId = $this->openAgenticWorkflowRun($scope, $tasks);

        $state = [
            'run_reference' => $runRef,
            'workflow_run_id' => $workflowRunId,
            'sub_institute_id' => $scope->selectedInstituteId,
            'initiated_by' => $scope->userId,
            'actor_role' => $scope->role,
            'product' => $product,
            'request' => $requestText,
            'mode' => $plan['mode'] ?? 'auto_decomposed',
            'knowledge_graph_used' => (bool) ($plan['knowledge_graph_used'] ?? false),
            'neo4j_projected' => false,
            'selection_rationale' => $plan['selection_rationale'] ?? [],
            'rejected_candidates' => $plan['rejected_candidates'] ?? [],
            'status' => 'running',
            'current_wave' => 0,
            'tasks' => $tasks,
            'waves' => [],
            'handoffs' => [],
            'logs' => [
                ['at' => $now, 'level' => 'info', 'event' => 'orchestration.run.started', 'message' => "Orchestration {$runRef} started."],
            ],
            'errors' => [],
            'summary' => null,
            'aggregated_results' => [],
            'started_at' => $now,
            'finished_at' => null,
            'duration_ms' => null,
        ];

        $this->cacheState($state);
        $this->indexRun($scope->selectedInstituteId, $runRef);

        $this->audit->record('orchestration.run.started', $scope, [
            'actor_type' => 'agent',
            'actor_label' => 'Master AI Orchestration Agent',
            'related_type' => 'agentic_workflow_runs',
            'related_id' => $workflowRunId,
            'message' => "Orchestration {$runRef} started.",
            'payload' => ['run_reference' => $runRef, 'request' => $requestText, 'tasks' => array_keys($tasks)],
        ]);

        return $state;
    }

    public function updateTask(array &$state, string $taskId, array $patch, AiRequestScope $scope): void
    {
        if (! isset($state['tasks'][$taskId])) {
            return;
        }
        $state['tasks'][$taskId] = array_merge($state['tasks'][$taskId], $patch);
        $t = $state['tasks'][$taskId];

        if (! empty($t['step_run_id']) && Schema::hasTable('agentic_workflow_step_runs')) {
            try {
                DB::table('agentic_workflow_step_runs')
                    ->where('id', (int) $t['step_run_id'])
                    ->update([
                        'run_id' => $t['agent_run_id'],
                        'status' => match ($t['status']) {
                            'completed' => 'completed',
                            'running' => 'processing',
                            'skipped', 'blocked_by_dependency' => 'completed',
                            'failed', 'rejected', 'timed_out' => 'error',
                            default => 'idle',
                        },
                        'output' => $t['result'] !== [] ? json_encode($t['result']) : null,
                        'error' => $t['error'],
                        'started_at' => $t['started_at'] ? date('Y-m-d H:i:s', strtotime((string) $t['started_at'])) : null,
                        'completed_at' => $t['finished_at'] ? date('Y-m-d H:i:s', strtotime((string) $t['finished_at'])) : null,
                        'updated_at' => now(),
                    ]);
            } catch (Throwable) {
            }
        }

        $this->cacheState($state);
    }

    public function recordHandoff(array &$state, array $handoff, AiRequestScope $scope): void
    {
        $state['handoffs'][] = $handoff;
        $state['logs'][] = [
            'at' => $handoff['at'] ?? now()->toIso8601String(),
            'level' => 'info',
            'event' => 'orchestration.handoff',
            'message' => sprintf('Handoff %s -> %s', $handoff['from_agent'] ?? '', $handoff['to_agent'] ?? ''),
            'meta' => $handoff,
        ];

        if (! empty($state['workflow_run_id']) && Schema::hasTable('agentic_messages')) {
            try {
                DB::table('agentic_messages')->insert([
                    'sub_institute_id' => $scope->selectedInstituteId,
                    'workflow_run_id' => $state['workflow_run_id'],
                    'from_agent_id' => is_numeric(str_replace('agentic:', '', (string) $handoff['from_agent'])) ? (int) str_replace('agentic:', '', (string) $handoff['from_agent']) : null,
                    'to_agent_id' => is_numeric(str_replace('agentic:', '', (string) $handoff['to_agent'])) ? (int) str_replace('agentic:', '', (string) $handoff['to_agent']) : null,
                    'message' => sprintf('[%s -> %s] %s', $handoff['from_agent'] ?? '', $handoff['to_agent'] ?? '', (string) ($handoff['summary'] ?? '')),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (Throwable) {
            }
        }

        $this->audit->record('orchestration.handoff', $scope, [
            'actor_type' => 'agent',
            'actor_label' => (string) ($handoff['from_agent'] ?? 'orchestrator'),
            'related_type' => 'agentic_workflow_runs',
            'related_id' => $state['workflow_run_id'] ?? null,
            'message' => sprintf('Handoff %s -> %s', $handoff['from_agent'] ?? '', $handoff['to_agent'] ?? ''),
            'payload' => ['run_reference' => $state['run_reference']] + $handoff,
        ]);

        $this->cacheState($state);
    }

    public function appendLog(array &$state, string $level, string $event, string $message, array $meta = []): void
    {
        $state['logs'][] = ['at' => now()->toIso8601String(), 'level' => $level, 'event' => $event, 'message' => $message, 'meta' => $meta];
        if ($level === 'error') {
            $state['errors'][] = ['at' => now()->toIso8601String(), 'event' => $event, 'message' => $message, 'meta' => $meta];
        }
        $this->cacheState($state);
    }

    public function closeRun(array &$state, AiRequestScope $scope): void
    {
        $state['finished_at'] = now()->toIso8601String();
        $this->cacheState($state);

        if (! empty($state['workflow_run_id']) && Schema::hasTable('agentic_workflow_runs')) {
            try {
                DB::table('agentic_workflow_runs')
                    ->where('id', (int) $state['workflow_run_id'])
                    ->where('sub_institute_id', $scope->selectedInstituteId)
                    ->update([
                        'status' => $state['status'] === 'failed' ? 'error' : 'completed',
                        'completed_at' => now(),
                        'updated_at' => now(),
                    ]);
            } catch (Throwable) {
            }
        }

        $this->audit->record('orchestration.run.completed', $scope, [
            'actor_type' => 'agent',
            'actor_label' => 'Master AI Orchestration Agent',
            'related_type' => 'agentic_workflow_runs',
            'related_id' => $state['workflow_run_id'] ?? null,
            'outcome' => $state['status'] === 'failed' ? 'failure' : 'success',
            'message' => (string) ($state['summary'] ?? 'Orchestration finished.'),
            'payload' => [
                'run_reference' => $state['run_reference'],
                'status' => $state['status'],
                'duration_ms' => $state['duration_ms'],
                'handoffs' => count((array) ($state['handoffs'] ?? [])),
                'errors' => $state['errors'] ?? [],
                'state' => $state,
            ],
        ]);
    }

    public function find(string $runReference, int $subInstituteId): ?array
    {
        $cached = Cache::get("hp_erp:orchestration_run:{$subInstituteId}:{$runReference}");
        if (is_array($cached) && (int) ($cached['sub_institute_id'] ?? 0) === $subInstituteId) {
            return $cached;
        }

        if (Schema::hasTable('ai_audit_logs')) {
            $row = DB::table('ai_audit_logs')
                ->where('sub_institute_id', $subInstituteId)
                ->where('event_type', 'orchestration.run.completed')
                ->where('payload', 'like', '%' . $runReference . '%')
                ->orderByDesc('id')
                ->first();

            if ($row) {
                $payload = json_decode((string) $row->payload, true);
                if (is_array($payload['state'] ?? null) && ($payload['state']['run_reference'] ?? '') === $runReference) {
                    return $payload['state'];
                }
            }
        }

        return null;
    }

    public function listRuns(int $subInstituteId, int $limit = 30): array
    {
        $out = [];
        $seen = [];

        $index = Cache::get("hp_erp:orchestration_index:{$subInstituteId}", []);
        foreach (array_reverse(is_array($index) ? $index : []) as $ref) {
            $state = $this->find((string) $ref, $subInstituteId);
            if ($state !== null) {
                $seen[$ref] = true;
                $out[] = [
                    'run_reference' => $state['run_reference'],
                    'workflow_run_id' => $state['workflow_run_id'] ?? null,
                    'status' => $state['status'] ?? 'running',
                    'product' => $state['product'] ?? 'people_competency',
                    'request' => $state['request'] ?? '',
                    'task_count' => count((array) ($state['tasks'] ?? [])),
                    'handoff_count' => count((array) ($state['handoffs'] ?? [])),
                    'knowledge_graph_used' => (bool) ($state['knowledge_graph_used'] ?? false),
                    'summary' => $state['summary'] ?? null,
                    'duration_ms' => $state['duration_ms'] ?? null,
                    'started_at' => $state['started_at'] ?? null,
                    'finished_at' => $state['finished_at'] ?? null,
                ];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        if (count($out) < $limit && Schema::hasTable('ai_audit_logs')) {
            $rows = DB::table('ai_audit_logs')
                ->where('sub_institute_id', $subInstituteId)
                ->where('event_type', 'orchestration.run.completed')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();

            foreach ($rows as $row) {
                $payload = json_decode((string) $row->payload, true);
                $state = $payload['state'] ?? null;
                if (! is_array($state) || empty($state['run_reference']) || isset($seen[$state['run_reference']])) {
                    continue;
                }
                $seen[$state['run_reference']] = true;
                $out[] = [
                    'run_reference' => $state['run_reference'],
                    'workflow_run_id' => $state['workflow_run_id'] ?? null,
                    'status' => $state['status'] ?? 'completed',
                    'product' => $state['product'] ?? 'people_competency',
                    'request' => $state['request'] ?? '',
                    'task_count' => count((array) ($state['tasks'] ?? [])),
                    'handoff_count' => count((array) ($state['handoffs'] ?? [])),
                    'knowledge_graph_used' => (bool) ($state['knowledge_graph_used'] ?? false),
                    'summary' => $state['summary'] ?? null,
                    'duration_ms' => $state['duration_ms'] ?? null,
                    'started_at' => $state['started_at'] ?? null,
                    'finished_at' => $state['finished_at'] ?? null,
                ];
            }
        }

        return array_slice($out, 0, $limit);
    }

    private function openAgenticWorkflowRun(AiRequestScope $scope, array &$tasks): ?int
    {
        if (! Schema::hasTable('agentic_workflows') || ! Schema::hasTable('agentic_workflow_runs')) {
            return null;
        }

        try {
            $wf = DB::table('agentic_workflows')
                ->where('sub_institute_id', $scope->selectedInstituteId)
                ->where('name', 'Master AI Orchestration Workflow')
                ->whereNull('deleted_at')
                ->first();

            $wfId = $wf ? (int) $wf->id : (int) DB::table('agentic_workflows')->insertGetId([
                'sub_institute_id' => $scope->selectedInstituteId,
                'name' => 'Master AI Orchestration Workflow',
                'description' => 'Centralized DAG orchestration workflow across HR, Competency, GTM, and CRM agents.',
                'mode' => 'sequential',
                'status' => 'active',
                'created_by' => $scope->userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $runId = (int) DB::table('agentic_workflow_runs')->insertGetId([
                'sub_institute_id' => $scope->selectedInstituteId,
                'workflow_id' => $wfId,
                'status' => 'running',
                'started_at' => now(),
                'created_by' => $scope->userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (Schema::hasTable('agentic_workflow_step_runs')) {
                foreach ($tasks as $tid => $t) {
                    $tasks[$tid]['step_run_id'] = (int) DB::table('agentic_workflow_step_runs')->insertGetId([
                        'sub_institute_id' => $scope->selectedInstituteId,
                        'workflow_run_id' => $runId,
                        'workflow_step_id' => null,
                        'agent_id' => null,
                        'sequence' => (int) $t['sequence'],
                        'status' => 'idle',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            return $runId;
        } catch (Throwable) {
            return null;
        }
    }

    private function cacheState(array $state): void
    {
        Cache::put("hp_erp:orchestration_run:{$state['sub_institute_id']}:{$state['run_reference']}", $state, self::CACHE_TTL);
    }

    private function indexRun(int $inst, string $ref): void
    {
        $key = "hp_erp:orchestration_index:{$inst}";
        $list = Cache::get($key, []);
        $list = is_array($list) ? $list : [];
        $list[] = $ref;
        Cache::put($key, array_slice(array_values(array_unique($list)), -100), self::CACHE_TTL);
    }
}
