<?php

namespace App\Http\Controllers\AI;

use App\Domain\SharedContext\ContextAssembler;
use App\Domain\SharedContext\Rejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Shared Context — G2G's thin HTTP face on `ContextAssemblyContract`.
 *
 * Mirrors `ContextGraphController` deliberately: same base class, same
 * `$this->scope($request)`/`$this->success()`/`$this->failure()` pattern,
 * same capability gate (`routes/ai.php`'s `knowledge-graph` link — this is
 * that capability's third facet, alongside the Knowledge Graph browser and
 * the Context Graph provenance view). It does no assembly of its own: every
 * field in the response comes from `ContextAssembler::assemble()`.
 *
 * `unauthorized` and `not_found` are told apart as distinct `Rejected`
 * reasons for this class's own tests, but neither is ever shown with more
 * detail than the other — a caller who gets a 403 learns only that they
 * cannot see this, never whether it would otherwise have existed; a caller
 * who gets a 404 learns only that the id did not resolve. That is the same
 * non-leaking discipline `ContextGraphController`'s own anchor resolution
 * already applies.
 */
class SharedContextController extends AiController
{
    public function __construct(private readonly ContextAssembler $assembler)
    {
    }

    public function show(Request $request, string $entityType, string $entityId): JsonResponse
    {
        try {
            $scope = [
                ContextAssembler::SCOPE_KEY => $this->scope($request),
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'task_id' => $request->input('task_id'),
                'module' => $request->input('module'),
                'session_id' => $request->input('session_id'),
                'intent_hint' => $request->input('intent_hint'),
            ];

            $result = $this->assembler->assemble($scope);

            if ($result instanceof Rejected) {
                return $this->rejection($result);
            }

            return $this->success('Shared context.', $result->toArray());
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    private function rejection(Rejected $rejected): JsonResponse
    {
        return match ($rejected->reason) {
            Rejected::UNAUTHORIZED => $this->failure('You do not have access to this context.', 403),
            Rejected::NOT_FOUND => $this->failure('That entity was not found.', 404),
            Rejected::AMBIGUOUS_SCOPE => $this->failure('entity_type and entity_id must both be given, or neither.', 422),
        };
    }
}
