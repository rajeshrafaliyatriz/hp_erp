<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Core\ProductContext;
use App\Services\Ai\AiRequestScope;
use InvalidArgumentException;

/**
 * One request shape for running any registered agent, whichever product owns it:
 *
 *   { "agent": "g2g:content_generation", "product": "g2g", "module": "lms", "context": { ... } }
 *
 * It resolves the agent in the central registry (so product isolation and the institute scope apply), refuses a request
 * that names another product or module than the agent's own, and runs it through ExistingAgentExecutor, which checks the
 * caller's role and then uses the agent's runner. It adds no new way to reach data: whatever the agent could do through
 * the orchestrator, it can do here, and nothing more.
 */
final class CommonAgentRun
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly ExistingAgentExecutor $executor,
    ) {
    }

    /**
     * @param  array{agent:string, product?:?string, module?:?string, context?:array<string,mixed>}  $request
     * @return array<string, mixed>
     */
    public function run(array $request, AiRequestScope $scope): array
    {
        $key = trim((string) ($request['agent'] ?? ''));
        if ($key === '') {
            throw new InvalidArgumentException('An agent key is required.');
        }

        $descriptor = $this->registry->find($key, $scope->selectedInstituteId);
        if ($descriptor === null) {
            throw new InvalidArgumentException("Unknown agent '{$key}' for this product.");
        }

        $product = self::canonicalProduct($request['product'] ?? null);
        if ($product !== null && $product !== $descriptor->product && $descriptor->product !== ProductContext::SHARED) {
            throw new InvalidArgumentException("Agent '{$key}' belongs to product '{$descriptor->product}', not '{$product}'.");
        }

        $module = isset($request['module']) ? strtolower(trim((string) $request['module'])) : '';
        if ($module !== '' && $module !== 'all' && ! self::moduleMatches($module, $descriptor)) {
            throw new InvalidArgumentException("Agent '{$key}' belongs to module '{$descriptor->module}', not '{$module}'.");
        }

        $reference = 'agent-' . bin2hex(random_bytes(6));
        $out = $this->executor->execute($descriptor, $scope, (array) ($request['context'] ?? []), $reference);

        return [
            'agent' => $descriptor->key,
            'product' => $descriptor->product,
            'module' => $descriptor->module,
            'run_reference' => $reference,
            'status' => $out['status'] ?? 'failed',
            'summary' => $out['summary'] ?? '',
            'result' => $out['result'] ?? [],
            'counters' => $out['counters'] ?? [],
            'error' => $out['error'] ?? null,
            'knowledge_sources' => $descriptor->knowledgeSources,
        ];
    }

    /** 'g2g' and 'G2G' are the same product as `people_competency`; null/'all' mean "no product named". */
    public static function canonicalProduct(mixed $product): ?string
    {
        $p = strtolower(trim((string) $product));
        if ($p === '' || $p === 'all') {
            return null;
        }
        $aliases = (array) config('ai.orchestration.product_aliases', []);

        return (string) ($aliases[$p] ?? $p);
    }

    private static function moduleMatches(string $module, AgentDescriptor $d): bool
    {
        return in_array($module, [strtolower($d->module), strtolower($d->domain)], true);
    }
}
