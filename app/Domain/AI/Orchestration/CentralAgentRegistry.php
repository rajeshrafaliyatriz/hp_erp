<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Reports\ModuleDataSourceCatalog;
use App\Domain\Gtm\Agents\GtmAgentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

    private const GTM_SLUGS = [
        'gtm-prospecting',
        'gtm-outreach',
        'gtm-deal-coach',
        'gtm-revops',
        'gtm-customer-success',
    ];

    public function __construct(private readonly ModuleDataSourceCatalog $sources)
    {
    }

    /**
     * @return array<int, AgentDescriptor>
     */
    public function all(int $subInstituteId, ?string $product = null, ?string $domain = null): array
    {
        $descriptors = [];

        // 1. GTM domain agents via GtmAgentService
        foreach (GtmAgentService::AGENTS as $class) {
            $slug = $class::slug();
            $unavailable = $class::unavailable();
            $descriptors[$slug] = new AgentDescriptor(
                key: $slug,
                name: $class::name(),
                product: 'people_competency',
                domain: 'gtm',
                module: 'gtm',
                source: 'gtm_agent',
                agentType: 'domain',
                purpose: $class::description(),
                runnerClass: $class,
                capabilities: ['gtm_intelligence', str_replace('gtm-', 'gtm_', $slug)],
                keywords: ['gtm', str_replace(['gtm-', '-'], ['', ' '], $slug), strtolower($class::name())],
                entities: $class::reads(),
                tools: $class::reads(),
                dependencies: $slug === 'gtm-outreach' ? ['gtm-prospecting'] : [],
                produces: ['gtm_analysis', 'draft_recommendations'],
                maxVerb: 'recommend',
                mayExecuteActions: false,
                allowedRoles: ['admin', 'administrator', 'executive'],
                available: $unavailable === null,
                unavailableReason: $unavailable,
                metadata: ['inputs' => $class::inputs()],
            );
        }

        // 2. AgentGateway Organisation Agent
        $descriptors['gateway:organisation'] = new AgentDescriptor(
            key: 'gateway:organisation',
            name: 'Organisation Intelligence Agent',
            product: 'people_competency',
            domain: 'crm',
            module: 'crm_organizations',
            source: 'agent_gateway',
            agentType: 'domain',
            purpose: 'Analyses a CRM/G2G organisation account using bounded evidence-cited context and proposes governed actions.',
            runnerClass: \App\Domain\AgentGateway\OrgAgentService::class,
            capabilities: ['organisation_briefing', 'account_proposals', 'autonomy_governed_actions'],
            keywords: ['organisation', 'organization', 'org account', 'account brief', 'crm account'],
            entities: ['org_account', 'crm_activities', 'crm_deals'],
            tools: ['org_account.context'],
            dependencies: [],
            produces: ['evidence_brief', 'proposals'],
            maxVerb: 'recommend',
            mayExecuteActions: false,
            allowedRoles: ['admin', 'administrator', 'staff', 'employee', 'executive'],
            available: class_exists(\App\Domain\AgentGateway\OrgAgentService::class),
        );

        // 3. CRM AI Agents
        $crmAgents = [
            'crm:prospecting' => [
                'class' => \App\Domain\Crm\Ai\CrmProspectingAgent::class,
                'name' => 'CRM Prospecting Agent',
                'purpose' => 'Scores ICP fit, identifies buying signals and suggests contacts for a CRM organisation.',
                'keywords' => ['crm prospecting', 'icp fit', 'prospect', 'lead qualification'],
                'entities' => ['crm_organizations'],
                'deps' => [],
            ],
            'crm:outreach' => [
                'class' => \App\Domain\Crm\Ai\CrmOutreachAgent::class,
                'name' => 'CRM Outreach Agent',
                'purpose' => 'Drafts personalised outreach emails for a CRM lead or contact.',
                'keywords' => ['crm outreach', 'email draft', 'lead outreach', 'contact email'],
                'entities' => ['crm_leads', 'crm_contacts'],
                'deps' => ['crm:prospecting'],
            ],
            'crm:deal_coach' => [
                'class' => \App\Domain\Crm\Ai\CrmDealCoachAgent::class,
                'name' => 'CRM Deal Coach Agent',
                'purpose' => 'Analyses deal velocity and recommends the next best action for an opportunity.',
                'keywords' => ['deal coach', 'opportunity', 'deal risk', 'next best action'],
                'entities' => ['crm_opportunities'],
                'deps' => ['crm:prospecting'],
            ],
        ];

        foreach ($crmAgents as $key => $cfg) {
            $descriptors[$key] = new AgentDescriptor(
                key: $key,
                name: $cfg['name'],
                product: 'people_competency',
                domain: 'crm',
                module: 'crm',
                source: 'crm_agent',
                agentType: 'domain',
                purpose: $cfg['purpose'],
                runnerClass: $cfg['class'],
                capabilities: ['crm_ai', str_replace(':', '_', $key)],
                keywords: $cfg['keywords'],
                entities: $cfg['entities'],
                tools: [],
                dependencies: $cfg['deps'],
                produces: ['crm_analysis', 'recommendation'],
                maxVerb: 'recommend',
                mayExecuteActions: false,
                allowedRoles: ['admin', 'administrator', 'staff', 'employee', 'executive'],
                available: class_exists($cfg['class']),
            );
        }

        // 3b. Shared-engine content agent: finds competencies no course develops and drafts a course for each.
        $descriptors['g2g:content_generation'] = new AgentDescriptor(
            key: 'g2g:content_generation',
            name: 'G2G Content Generation Agent',
            product: 'people_competency',
            domain: 'lms',
            module: 'lms',
            source: 'content_engine',
            agentType: 'domain',
            purpose: 'Finds the competencies that no course develops yet and drafts a hidden course for each. Lists only unless asked to generate.',
            runnerClass: \App\Services\Lms\Content\G2gContentBatch::class,
            capabilities: ['content_generation', 'course_drafting', 'competency_coverage'],
            keywords: ['content generation', 'generate course', 'draft course', 'competency coverage', 'missing course', 'lms content'],
            entities: ['competency', 'course', 'department', 'jobrole'],
            tools: ['competency', 'jobrole_competency_map', 'course_competency_map'],
            dependencies: [],
            produces: ['pending_competencies', 'draft_courses'],
            maxVerb: 'recommend',
            mayExecuteActions: true,
            allowedRoles: ['admin', 'administrator', 'hr'],
            available: class_exists(\App\Services\Lms\Content\G2gContentBatch::class),
        );

        // 4. Agentic AI & AI Stack tool agents from `agentic_agents`
        if (Schema::hasTable('agentic_agents')) {
            try {
                $rows = DB::table('agentic_agents')
                    ->whereNull('deleted_at')
                    ->where(function ($q) use ($subInstituteId) {
                        $q->where('sub_institute_id', $subInstituteId)
                            ->orWhere(function ($p) {
                                $p->whereNull('sub_institute_id')->where('origin', 'platform');
                            });
                    })
                    ->orderBy('id')
                    ->get();

                $catalogSourceNames = [];
                if (Schema::hasTable('ai_modules')) {
                    try {
                        $catalogSourceNames = array_column($this->sources->all(), 'name');
                    } catch (Throwable) {
                    }
                }

                foreach ($rows as $row) {
                    $slug = (string) ($row->slug ?: ('agentic_' . $row->id));
                    if (in_array($slug, self::GTM_SLUGS, true) || $slug === self::MASTER_AGENT_KEY) {
                        continue;
                    }

                    $tools = json_decode((string) ($row->tools ?? '[]'), true);
                    $tools = is_array($tools) ? array_values(array_map('strval', $tools)) : [];
                    $hasCatalogTool = array_intersect($tools, $catalogSourceNames) !== [];
                    $key = 'agentic:' . $row->id;

                    $moduleKey = (string) ($row->sub_module ?: $row->module ?: 'agentic');
                    $active = (string) $row->status === 'deployed';

                    $descriptors[$key] = new AgentDescriptor(
                        key: $key,
                        name: (string) $row->name,
                        product: 'people_competency',
                        domain: 'people_competency',
                        module: $moduleKey,
                        source: $hasCatalogTool ? 'agentic_tool' : 'agentic_catalogue',
                        agentType: (string) ($row->role ?: 'domain'),
                        purpose: (string) ($row->description ?: $row->function_text ?: $row->name),
                        runnerClass: \App\Http\Controllers\AI\AiToolAgentController::class,
                        capabilities: array_values(array_unique(array_filter([
                            strtolower(str_replace(' ', '_', $moduleKey)),
                            $hasCatalogTool ? 'data_source_read' : 'llm_catalogue_agent',
                        ]))),
                        keywords: array_values(array_filter([
                            strtolower((string) $row->name),
                            strtolower((string) ($row->slug ?? '')),
                            strtolower((string) ($row->module ?? '')),
                            strtolower((string) ($row->sub_module ?? '')),
                        ])),
                        entities: [$moduleKey],
                        tools: $tools,
                        dependencies: [],
                        produces: $hasCatalogTool ? ['tool_rows'] : ['agent_output'],
                        maxVerb: 'recommend',
                        mayExecuteActions: false,
                        allowedRoles: ['admin', 'administrator', 'staff', 'employee', 'executive'],
                        available: $active,
                        unavailableReason: $active ? null : "Agent status is '{$row->status}'.",
                        metadata: [
                            'agentic_id' => (int) $row->id,
                            'slug' => $row->slug,
                            'execution_mode' => $row->execution_mode,
                            'model' => $row->model,
                            'origin' => $row->origin,
                            'sub_module' => $row->sub_module,
                        ],
                    );
                }
            } catch (Throwable) {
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
            available: true,
        );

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
