<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Agent\UniversalAgent;
use App\Services\Ai\Improvement\G2gModelCaller;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Any requirement, worked on with this product's tools. Administrators only; every change waits for a yes. */
class UniversalAgentController extends AiController
{
    public function tools(Request $request)
    {
        return $this->withAgent($request, fn (UniversalAgent $a) => ['tools' => $a->catalogue()]);
    }

    public function start(Request $request)
    {
        return $this->withAgent($request, fn (UniversalAgent $a) => $a->start((string) $request->input('requirement')));
    }

    public function step(Request $request, string $id, string $step)
    {
        return $this->withAgent($request, fn (UniversalAgent $a) => match ($step) {
            'continue' => $a->advance($id),
            'answer' => $a->answer($id, (string) $request->input('answer')),
            'decide' => $a->decide($id, (string) $request->input('key'), $request->boolean('approve')),
            'resume' => $a->resume($id),
            'feedback' => $a->feedback($id, $request->boolean('right'), (string) $request->input('note')),
        });
    }

    private function withAgent(Request $request, \Closure $work)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin && ! $scope->isPlatformOwner) {
                return $this->failure('This agent is for administrators only.', 403);
            }
            $product = (string) ($request->input('product') ?: config('ai.orchestration.product', 'people_competency'));
            if (! in_array($product, (array) config('ai.improvement.products'), true)) {
                return $this->failure('This installation does not serve that product.', 422);
            }
            // A product with no list of its own gets the default tools, so a new product works with no code.
            $classes = (array) (config('ai.agent.providers.' . $product) ?? config('ai.agent.providers.default'));
            @set_time_limit(180);

            return $this->success('Done.', $work(new UniversalAgent(
                (string) config('ai.improvement.directory'),
                new G2gModelCaller(),
                array_map(static fn (string $class) => app($class), $classes),
                $product,
                $scope,
            )));
        } catch (InvalidArgumentException | RuntimeException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
