<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Core\Contracts\AgentRunner;
use App\Domain\AI\Core\ProductContext;
use App\Services\Ai\AiRequestScope;
use Illuminate\Contracts\Container\Container;
use RuntimeException;

/**
 * Runs one registered agent. It checks the caller's role and that the agent belongs to the active product, then hands the
 * run to the runner registered for the agent's source in `ai.orchestration.agent_runners` (G2gAgentRunner for G2G's own).
 */
final class ExistingAgentExecutor
{
    public function __construct(private readonly Container $container)
    {
    }

    /**
     * @return array{
     *   status: string,
     *   summary: string,
     *   result: array<string, mixed>,
     *   agent_run_id: int|null,
     *   counters: array<string, int>,
     *   error: string|null
     * }
     */
    public function execute(
        AgentDescriptor $descriptor,
        AiRequestScope $scope,
        array $input,
        string $runReference
    ): array {
        if (! $descriptor->permitsRole($scope->role)) {
            return [
                'status' => 'rejected',
                'summary' => "Role '{$scope->role}' is not authorized for '{$descriptor->key}'.",
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => 'Role not authorized.',
            ];
        }

        if (! ProductContext::current()->permits($descriptor->product)) {
            return [
                'status' => 'rejected',
                'summary' => "Agent '{$descriptor->key}' belongs to another product.",
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => 'Agent belongs to another product.',
            ];
        }

        $runnerClass = (string) (config('ai.orchestration.agent_runners', [])[$descriptor->source] ?? '');
        if ($runnerClass === '') {
            throw new RuntimeException("Unsupported agent source '{$descriptor->source}'.");
        }
        $runner = $this->container->make($runnerClass);
        if (! $runner instanceof AgentRunner) {
            throw new RuntimeException("Runner '{$runnerClass}' for source '{$descriptor->source}' does not implement AgentRunner.");
        }

        return $runner->run($descriptor, $scope, $input, $runReference);
    }
}
