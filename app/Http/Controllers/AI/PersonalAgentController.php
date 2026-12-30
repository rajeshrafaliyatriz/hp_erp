<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\ModuleAutomation\G2gPersonalAgents;
use App\Services\Ai\AiRequestScope;
use Illuminate\Http\Request;
use Throwable;

/**
 * A person's own agent. Anyone signed in may make and see theirs. Giving it work follows the same rule as the other task
 * agents (administrator or HR), because the task agent reaches the application's APIs.
 */
class PersonalAgentController extends AiController
{
    public function __construct(private readonly G2gPersonalAgents $agents)
    {
    }

    public function handleStep(Request $request, string $step = 'home')
    {
        $a = $request->validate([
            'about' => ['nullable', 'string', 'max:300'], 'style' => ['nullable', 'string', 'max:40'], 'avatar' => ['nullable', 'string', 'max:8'],
            'name' => [$step === 'create' ? 'required' : 'nullable', 'string', 'max:60'], 'title' => ['nullable', 'string', 'max:90'],
            'helps' => ['nullable', 'array', 'max:8'], 'helps.*' => ['string', 'max:140'],
            'priorities' => ['nullable', 'array', 'max:8'], 'priorities.*' => ['string', 'max:140'],
            'areas' => ['nullable', 'array', 'max:8'], 'areas.*' => ['string', 'max:140'],
            'agent_id' => [$step === 'ask' ? 'required' : 'nullable', 'integer', 'min:1'],
            'requirement' => [$step === 'ask' ? 'required' : 'nullable', 'string', 'min:3', 'max:1500'],
        ]);
        try {
            $scope = $this->scope($request);
            $data = match ($step) {
                'design' => $this->agents->design($a, $scope),
                'create' => $this->agents->create($a, $scope),
                'skip' => tap(['skipped' => true], fn () => $this->agents->skip($scope)),
                'ask' => $this->mayWork($scope) ? $this->agents->ask((int) $a['agent_id'], $a['requirement'], $scope)
                    : throw new \InvalidArgumentException('Your agent is ready, but giving it work is open to administrators and HR for now.'),
                default => $this->agents->home($scope) + ['can_work' => $this->mayWork($scope)],
            };

            return $this->success('Done.', $data);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    private function mayWork(AiRequestScope $scope): bool
    {
        return $scope->isAdmin || in_array(strtolower((string) $scope->role), ['admin', 'administrator', 'hr'], true);
    }
}
