<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Orchestration\AgentDescriptor;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\OrchestrationGraphService;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class OrchestrationController extends AiController
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly OrchestrationRunStore $store,
        private readonly OrchestrationGraphService $graph,
    ) {
    }

    public function agents(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $agents = $this->registry->forRole(
                $scope->role,
                $scope->selectedInstituteId,
                $request->query('product'),
                $request->query('domain')
            );

            return $this->success('Central Agent Registry loaded.', [
                'product' => 'hp_erp',
                'sub_institute_id' => $scope->selectedInstituteId,
                'neo4j_available' => $this->graph->isAvailable(),
                'count' => count($agents),
                'agents' => array_map(static fn (AgentDescriptor $d) => $d->toArray(), $agents),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** Competencies that no course develops yet, for this tenant. Read-only: no AI, no writes. */
    public function contentPending(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $limit = $this->limit($request, 20, 50);
            $source = new \App\Services\Lms\Content\G2gPendingCompetencySource();

            return $this->success('Competencies without a course loaded.', [
                'pending_total' => $source->countPending($scope->selectedInstituteId),
                'items' => $source->pending($scope->selectedInstituteId, $limit),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Draft hidden courses for the oldest pending competencies. Needs the edit right and an explicit `confirm: true`;
     * without it the call only lists. At most 5 per call. Drafts stay hidden from learners until someone publishes them.
     */
    public function contentRun(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin && ! in_array(strtolower((string) $scope->role), ['admin', 'administrator', 'hr'], true)) {
                return $this->failure('Only an administrator or HR can generate courses.', 403);
            }
            $validated = $request->validate([
                'confirm' => 'nullable|boolean',
                'limit' => 'nullable|integer|min:1|max:5',
            ]);

            $res = \App\Services\Lms\Content\G2gContentBatch::make()->run(
                $scope->selectedInstituteId,
                (int) ($validated['limit'] ?? 5),
                ! (bool) ($validated['confirm'] ?? false)
            );

            return $this->success(
                ($res['status'] ?? '') === 'dry_run' ? 'Nothing was generated. Send confirm=true to draft these courses.' : 'Draft courses created.',
                $res
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * The common request shape: { agent, product, module, context }. See CommonAgentRun.
     * Runs one registered agent for this institute; role and product checks happen in the executor.
     */
    public function runAgent(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $validated = $request->validate([
                'agent' => 'required|string|max:120',
                'product' => 'nullable|string|in:all,g2g,k12,people_competency,enterprise_brain,shared',
                'module' => 'nullable|string|max:80',
                'context' => 'nullable|array',
            ]);

            $out = app(\App\Domain\AI\Orchestration\CommonAgentRun::class)->run($validated, $scope);

            if (($out['status'] ?? '') === 'rejected') {
                return $this->failure((string) ($out['summary'] ?? 'Not allowed.'), 403);
            }

            return $this->success((string) ($out['summary'] ?: 'Agent run completed.'), $out);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function plan(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $validated = $request->validate([
                'request' => 'required_without:tasks|string|max:2000',
                'product' => 'nullable|string|in:all,g2g,k12,people_competency,enterprise_brain,shared',
                'tasks' => 'nullable|array|min:1|max:20',
                'input' => 'nullable|array',
                'entities' => 'nullable|array',
                'capabilities' => 'nullable|array',
                'max_agents' => 'nullable|integer|min:1|max:12',
            ]);

            $plan = $this->orchestrator->plan((string) ($validated['request'] ?? ''), $scope, $validated);

            return $this->success('Orchestration plan created.', ['plan' => $plan]);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function execute(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $validated = $request->validate([
                'request' => 'required_without:tasks|string|max:2000',
                'product' => 'nullable|string|in:all,g2g,k12,people_competency,enterprise_brain,shared',
                'tasks' => 'nullable|array|min:1|max:20',
                'input' => 'nullable|array',
                'entities' => 'nullable|array',
                'capabilities' => 'nullable|array',
                'max_agents' => 'nullable|integer|min:1|max:12',
            ]);

            $run = $this->orchestrator->orchestrate((string) ($validated['request'] ?? 'Explicit DAG execution'), $scope, $validated);

            return $this->success((string) ($run['summary'] ?? 'Orchestration completed.'), ['run' => $run]);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function stream(Request $request)
    {
        $scope = $this->scope($request);
        $validated = $request->validate([
            'request' => 'required_without:tasks|string|max:2000',
            'product' => 'nullable|string|in:all,g2g,k12,people_competency,enterprise_brain,shared',
            'tasks' => 'nullable|array|min:1|max:20',
            'input' => 'nullable|array',
            'entities' => 'nullable|array',
            'capabilities' => 'nullable|array',
            'max_agents' => 'nullable|integer|min:1|max:12',
        ]);

        return new StreamedResponse(function () use ($validated, $scope): void {
            @ob_end_clean();
            $emit = static function (string $event, array $payload): void {
                echo "event: {$event}\n";
                echo 'data: ' . json_encode($payload) . "\n\n";
                @flush();
            };
            try {
                $run = $this->orchestrator->orchestrate((string) ($validated['request'] ?? 'Explicit DAG execution'), $scope, $validated, $emit);
                $emit('done', ['run' => $run]);
            } catch (Throwable $e) {
                $emit('error', ['message' => $e->getMessage()]);
            }
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache, no-store', 'X-Accel-Buffering' => 'no']);
    }

    public function runs(Request $request)
    {
        try {
            $scope = $this->scope($request);

            return $this->success('Orchestration runs loaded.', [
                'runs' => $this->store->listRuns($scope->selectedInstituteId, $this->limit($request, 30, 100)),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function show(Request $request, string $runReference)
    {
        try {
            $scope = $this->scope($request);
            $run = $this->store->find($runReference, $scope->selectedInstituteId);

            if (! $run) {
                return $this->failure('No such orchestration run in your scope.', 404);
            }

            return $this->success('Orchestration run loaded.', [
                'run' => $run,
                'neo4j_graph' => $this->graph->readRunGraph($runReference, $scope->selectedInstituteId),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function syncGraph(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin && ! $scope->isPlatformOwner) {
                return $this->failure('Administrator privileges required.', 403);
            }
            $result = $this->graph->syncRegistry($this->registry->all($scope->selectedInstituteId));

            return $this->success(
                $result['synced'] ? 'Central Agent Registry synchronized to Neo4j.' : ($result['error'] ?? 'Neo4j unavailable.'),
                $result,
                $result['synced'] ? 200 : 503
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
