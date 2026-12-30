<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Improvement\ImprovementApi;
use App\Domain\AI\Improvement\ImprovementEngine;
use App\Domain\AI\Improvement\ImprovementStore;
use App\Services\Ai\Improvement\G2gModelCaller;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Test sets, versions, the meta agent and approval. Administrators only; see ImprovementEngine for the rules. */
class ImprovementController extends AiController
{
    public function index(Request $request)
    {
        return $this->withEngine($request, fn (ImprovementEngine $e) => [
            'agents' => $e->agents(),
            'agent' => $request->query('agent') ? $e->view((string) $request->query('agent')) : null,
        ]);
    }

    public function act(Request $request, string $action)
    {
        return $this->withEngine($request, fn (ImprovementEngine $e) => ImprovementApi::handle($e, $action, $request->all()));
    }

    private function withEngine(Request $request, \Closure $work)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin && ! $scope->isPlatformOwner) {
                return $this->failure('Agent improvement is for administrators only.', 403);
            }
            $product = (string) ($request->input('product') ?: config('ai.orchestration.product', 'people_competency'));
            if (! in_array($product, (array) config('ai.improvement.products'), true)) {
                return $this->failure('This installation does not serve that product.', 422);
            }
            $targets = [];
            foreach ((array) config('ai.improvement.targets') as $class) {
                $target = app($class);
                $targets[$target->key()] = $target;
            }
            @set_time_limit(180);

            return $this->success('Done.', $work(new ImprovementEngine(
                new ImprovementStore((string) config('ai.improvement.directory')),
                new G2gModelCaller(),
                $targets,
                $product,
                (int) $scope->selectedInstituteId,
                (int) $scope->userId,
            )));
        } catch (InvalidArgumentException | RuntimeException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
