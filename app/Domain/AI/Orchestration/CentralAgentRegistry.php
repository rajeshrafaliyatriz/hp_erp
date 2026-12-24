<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Core\ProductContext;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Central Agent Registry for Product 2 (G2G / People & Competency / HR-CRM-GTM in hp_erp).
 *
 * Discovers real existing agents across:
 *   1. `agentic_agents` (tenant-scoped + platform catalogue agents, incl. AI Stack tool agents)
 *   2. GTM Domain Agents (`App\Domain\Gtm\Agents\GtmAgentService`)
 *   3. AgentGateway Organisation Agent (`App\Domain\AgentGateway\OrgAgentService`)
 *   4. CRM AI Agents (`CrmProspectingAgent`, `CrmOutreachAgent`, `CrmDealCoachAgent`)
 *   5. `ai_master_orchestrator` (coordinator)
 */
final class CentralAgentRegistry
{
    public const MASTER_AGENT_KEY = 'ai_master_orchestrator';

    public function __construct(private readonly Container $container)
    {
    }

    /**
     * @return array<int, AgentDescriptor>
     */
    public function all(int $subInstituteId, ?string $product = null, ?string $domain = null): array
    {
        $descriptors = [];

        // 1-4. G2G's own agents, from their provider. A later entry with the same key replaces an earlier one, as before.
        foreach ([G2gAgentProvider::class] as $builtIn) {
            foreach ($this->container->make($builtIn)->descriptors($subInstituteId) as $descriptor) {
                $descriptors[$descriptor->key] = $descriptor;
            }
        }


        // 5. Master Orchestration Agent
        $descriptors[self::MASTER_AGENT_KEY] = new AgentDescriptor(
            key: self::MASTER_AGENT_KEY,
            name: 'Master AI Orchestration Agent',
            product: 'shared',
            domain: 'shared',
            module: 'orchestration',
            source: 'coordinator',
            agentType: 'coordinator',
            purpose: 'Centralized coordinator for multi-agent DAG workflows across HR, Competency, GTM, CRM, and LMS modules.',
            runnerClass: WorkflowOrchestrator::class,
            capabilities: ['task_decomposition', 'agent_selection', 'dag_orchestration', 'multi_agent_handoff'],
            keywords: ['orchestrate', 'coordinate', 'multi-agent', 'workflow'],
            entities: ['org_account', 'staff', 'skill', 'task', 'gtm_accounts'],
            tools: [],
            dependencies: [],
            produces: ['orchestration_plan', 'handoffs', 'aggregated_result'],
            maxVerb: 'recommend',
            mayExecuteActions: false,
            allowedRoles: ['admin', 'administrator', 'staff', 'employee', 'executive'],
            roleMatchIgnoresCase: true,
            available: true,
        );

        // 6. Agents a product contributes through its own provider. Built-ins win on a clash; a provider that throws is
        // reported and skipped, so one product cannot break the listing.
        foreach ((array) config('ai.orchestration.agent_providers', []) as $providerClass) {
            try {
                $provider = $this->container->make($providerClass);
                if (! $provider instanceof AgentProvider) {
                    continue;
                }
                foreach ($provider->descriptors($subInstituteId) as $extra) {
                    if ($extra instanceof AgentDescriptor) {
                        $descriptors[$extra->key] ??= $extra;
                    }
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        // With isolation on, only this product's agents (and `shared`) are visible; off (default) leaves $product alone.
        $product = ProductContext::current()->listingProduct($product);

        return array_values(array_filter($descriptors, static function (AgentDescriptor $d) use ($product, $domain): bool {
            if ($product !== null && $product !== '' && $product !== 'all') {
                if ($d->product !== $product && $d->product !== 'shared') {
                    return false;
                }
            }
            if ($domain !== null && $domain !== '' && $domain !== 'all') {
                if ($d->domain !== $domain && $d->domain !== 'shared') {
                    return false;
                }
            }

            return true;
        }));
    }

    public function find(string $agentKey, int $subInstituteId): ?AgentDescriptor
    {
        foreach ($this->all($subInstituteId) as $descriptor) {
            if ($descriptor->key === $agentKey) {
                return $descriptor;
            }
        }

        return null;
    }

    /** @return array<int, AgentDescriptor> */
    public function forRole(string $role, int $subInstituteId, ?string $product = null, ?string $domain = null): array
    {
        return array_values(array_filter(
            $this->all($subInstituteId, $product, $domain),
            static fn (AgentDescriptor $d) => $d->permitsRole($role)
        ));
    }
}
