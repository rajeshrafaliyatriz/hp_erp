<?php

namespace App\Domain\AI\Orchestration;

/**
 * Where a product adds its own agents to the shared registry.
 *
 * The registry knows how to list, filter by product and run agents; it should not need to know every product's agents.
 * A product registers a provider in `ai.orchestration.agent_providers` and the registry merges whatever it returns.
 * A built-in agent with the same key always wins, so a provider can add agents but never replace one.
 *
 * A provider only describes agents. It must not write, call the AI, or query beyond what building the descriptors
 * needs, because the registry lists agents on every request.
 */
interface AgentProvider
{
    /**
     * @return array<int, AgentDescriptor>
     */
    public function descriptors(?int $subInstituteId): array;
}
