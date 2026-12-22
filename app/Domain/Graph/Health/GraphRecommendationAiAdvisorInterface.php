<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

/**
 * Epic 6 — ported verbatim from `hpbrain_backend`'s
 * `App\Domain\Graph\Health\GraphRecommendationAiAdvisorInterface`.
 *
 * Unlike EB, where this interface was declared but never bound to anything
 * (dead code — `GraphRecommendationEngine`'s `$aiAdvisor` constructor
 * parameter always resolved to its `null` default), G2G binds this properly:
 * see `AppServiceProvider::register()`, which conditions the binding on this
 * application's own AI-provider gateway check (`AiModelClient` /
 * `AiConfigurationResolver` — the same gateway `EvidenceRagController`
 * already calls for the Graph RAG epic), not on a new one invented for this
 * card.
 *
 * Optional AI/LLM advisor port for enriching and ranking graph health
 * recommendations.
 */
interface GraphRecommendationAiAdvisorInterface
{
    /**
     * Enhance or re-rank heuristic recommendations using an AI model.
     *
     * @param  array<int, array<string, mixed>>  $recommendations
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    public function advise(array $recommendations, array $context = []): array;
}
