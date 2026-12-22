<?php

namespace App\Domain\AI\Core;

/**
 * Which product (solution) the shared engine is working for right now, and which agents that product may see.
 *
 * One engine serves K-12, G2G, Enterprise Brain and others. The active product comes from the deployment
 * (`ai.orchestration.product`) or, when the caller names one explicitly, from that name. When isolation is on, an agent
 * is visible and runnable only if it belongs to the active product or is `shared` (the coordinator). With isolation
 * off (the default), nothing is filtered, so K-12 behaves exactly as it did before this class existed.
 *
 * No database, no config writes: a plain value object plus two reads of config.
 */
final class ProductContext
{
    public const SHARED = 'shared';

    public function __construct(
        public readonly string $product,
        public readonly bool $isolate,
    ) {
    }

    /** The context for this deployment, optionally narrowed to a product the caller asked for. */
    public static function current(?string $requested = null): self
    {
        $configured = (string) config('ai.orchestration.product', 'k12');
        $isolate = (bool) config('ai.orchestration.isolate_products', false);

        $requested = $requested !== null ? trim($requested) : '';
        $product = ($requested !== '' && $requested !== 'all') ? $requested : $configured;

        return new self($product, $isolate);
    }

    /** Whether an agent of $agentProduct may be listed or run in this context. */
    public function permits(string $agentProduct): bool
    {
        if (! $this->isolate) {
            return true;
        }

        return $agentProduct === $this->product || $agentProduct === self::SHARED;
    }

    /**
     * The product to filter listings by. Null (no filtering) unless isolation is on, so a caller that asks for `all`
     * still sees only its own product while isolated.
     */
    public function listingProduct(?string $requested): ?string
    {
        return $this->isolate ? $this->product : $requested;
    }
}
