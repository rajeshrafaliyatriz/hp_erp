<?php

namespace App\Domain\AI\Orchestration;

/**
 * Canonical descriptor for any real agent a product registers with the shared engine (LMS K-12 and G2G).
 *
 * Wraps existing domain agents, sequential module pipelines and intelligence services into one uniform contract without
 * replacing or duplicating them. SHARED: this file is byte-identical in K-12 and G2G (see CoreSharedFilesTest).
 */
final class AgentDescriptor
{
    /**
     * @param  array<int, string>  $capabilities
     * @param  array<int, string>  $keywords
     * @param  array<int, string>  $entities
     * @param  array<int, string>  $signals
     * @param  array<int, string>  $tools
     * @param  array<int, string>  $dependencies
     * @param  array<int, string>  $produces
     * @param  array<int, string>  $allowedRoles
     * @param  array<string, mixed>  $metadata
     * @param  array<string, array<int, string>>  $knowledgeSources  What the agent reads at run time, by kind:
     *                                                              tables, graph, knowledge_base, tools. Declared, not enforced.
     * @param  bool  $roleMatchIgnoresCase  false (K-12): roles must match exactly. true (G2G): 'Admin' matches 'admin'.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $product,
        public readonly string $domain,
        public readonly string $module,
        public readonly string $source,
        public readonly string $agentType,
        public readonly string $purpose,
        public readonly string $runnerClass,
        public readonly array $capabilities = [],
        public readonly array $keywords = [],
        public readonly array $entities = [],
        public readonly array $signals = [],
        public readonly array $tools = [],
        public readonly array $dependencies = [],
        public readonly array $produces = [],
        public readonly string $maxVerb = 'recommend',
        public readonly bool $mayExecuteActions = false,
        public readonly array $allowedRoles = ['admin', 'staff'],
        public readonly bool $available = true,
        public readonly ?string $unavailableReason = null,
        public readonly array $metadata = [],
        public readonly array $knowledgeSources = [],
        public readonly bool $roleMatchIgnoresCase = false,
    ) {
    }

    public function permitsRole(string $role): bool
    {
        if ($this->allowedRoles === []) {
            return $role !== 'student';
        }

        // An explicit wildcard, for a product whose agents are open to every role.
        if (in_array('all', $this->allowedRoles, true)) {
            return true;
        }

        if ($this->roleMatchIgnoresCase) {
            return in_array(strtolower($role), array_map('strtolower', $this->allowedRoles), true);
        }

        return in_array($role, $this->allowedRoles, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'agent_key' => $this->key,
            'name' => $this->name,
            'product' => $this->product,
            'domain' => $this->domain,
            'module' => $this->module,
            'source' => $this->source,
            'agent_type' => $this->agentType,
            'purpose' => $this->purpose,
            'runner_class' => $this->runnerClass,
            'capabilities' => $this->capabilities,
            'keywords' => $this->keywords,
            'entities' => $this->entities,
            'signals' => $this->signals,
            'tools' => $this->tools,
            'dependencies' => $this->dependencies,
            'produces' => $this->produces,
            'max_verb' => $this->maxVerb,
            'may_execute_actions' => $this->mayExecuteActions,
            'allowed_roles' => $this->allowedRoles,
            'available' => $this->available,
            'unavailable_reason' => $this->unavailableReason,
            'metadata' => $this->metadata,
            'knowledge_sources' => $this->knowledgeSources,
        ];
    }
}
