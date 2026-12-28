<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Reports\ModuleDataSourceCatalog;
use App\Domain\Gtm\Agents\GtmAgentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * G2G's own agents for the shared registry: the GTM agents, the organisation agent, the CRM agents, the content
 * agent, and the agents stored in `agentic_agents`.
 *
 * Moved here unchanged from CentralAgentRegistry, the same way K-12's agents moved into K12AgentProvider. The registry
 * lists exactly the same agents; G2gAgentProviderTest and the orchestration tests pin that.
 */
final class G2gAgentProvider implements AgentProvider
{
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

    /** @return array<int, AgentDescriptor> */
    public function descriptors(?int $subInstituteId): array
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
                roleMatchIgnoresCase: true,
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
                roleMatchIgnoresCase: true,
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
                roleMatchIgnoresCase: true,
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
            roleMatchIgnoresCase: true,
            available: class_exists(\App\Services\Lms\Content\G2gContentBatch::class),
            // G2G's own knowledge (KASBA), never K-12's.
            knowledgeSources: ['tables' => ['competency', 'competency_kasba_item', 'jobrole_competency_map', 's_user_jobrole', 'hrms_departments', 'course_competency_map']],
        );

        // 3c. Shared-engine assessment agent: finds job roles with mapped KASBA items but no test, drafts a test for each.
        $descriptors['g2g:assessment_generation'] = new AgentDescriptor(
            key: 'g2g:assessment_generation',
            name: 'G2G Assessment Generation Agent',
            product: 'people_competency',
            domain: 'lms',
            module: 'lms',
            source: 'assessment_engine',
            agentType: 'domain',
            purpose: 'Finds job roles whose competencies have no assessment test yet and drafts one per role from the role\'s own KASBA items. Lists only unless asked to generate. Never publishes.',
            runnerClass: \App\Services\Lms\Assessment\G2gAssessmentBatch::class,
            capabilities: ['assessment_generation', 'question_generation', 'kasba_assessment'],
            keywords: ['assessment', 'generate assessment', 'question generation', 'kasba assessment', 'role test', 'competency test'],
            entities: ['competency', 'jobrole', 'kasba_item', 'assessment'],
            tools: ['jobrole_competency_map', 'competency_kasba_item', 'competency_assessment_test'],
            dependencies: [],
            produces: ['pending_jobroles', 'draft_assessments'],
            maxVerb: 'recommend',
            mayExecuteActions: true,
            allowedRoles: ['admin', 'administrator', 'hr'],
            roleMatchIgnoresCase: true,
            available: class_exists(\App\Services\Lms\Assessment\G2gAssessmentBatch::class),
            // G2G's own skills and knowledge (KASBA), never K-12's.
            knowledgeSources: ['tables' => ['s_user_jobrole', 'jobrole_competency_map', 'competency', 'competency_kasba_item', 'competency_assessment_test', 'competency_assessment_question']],
        );

        // 3c-2. Course Builder agent: the person says what course they want; the agent fills the wizard's five steps through the LMS's own endpoints.
        $descriptors['g2g:course_builder'] = new AgentDescriptor(
            key: 'g2g:course_builder',
            name: 'G2G Course Builder Agent',
            product: 'people_competency',
            domain: 'lms',
            module: 'lms',
            source: 'course_builder',
            agentType: 'domain',
            purpose: 'Builds a course from a requirement exactly as the Course Builder wizard does: basic information, modules and lessons, quiz, certification and publish settings. Shows the plan first; saves a draft only after you approve; never publishes.',
            runnerClass: \App\Services\Lms\Builder\G2gCourseBuilderAgent::class,
            capabilities: ['course_creation', 'course_builder', 'quiz_generation'],
            keywords: ['create course', 'build course', 'new course', 'course builder', 'training course', 'course on'],
            entities: ['course', 'module', 'lesson', 'quiz', 'department', 'jobrole'],
            tools: ['lms/courses', 'lms/learning/chapters', 'lms/learning/content', 'lms/assessments'],
            dependencies: [],
            produces: ['course_plan', 'draft_course'],
            maxVerb: 'recommend',
            mayExecuteActions: true,
            allowedRoles: ['admin', 'administrator', 'hr'],
            roleMatchIgnoresCase: true,
            available: class_exists(\App\Services\Lms\Builder\G2gCourseBuilderAgent::class),
            knowledgeSources: ['tables' => ['hrms_departments', 'jobrole_competency_map', 'competency', 's_user_jobrole', 'sub_std_map', 'chapter_master', 'content_master', 'question_paper']],
        );

        // 3c-3. The Course Builder's team: small agents the coordinator (g2g:course_builder) hands the work to. They live in the registry so
        // the engine can find and reuse them, and they only ever run as part of a course build (they write nothing themselves).
        foreach ([
            'course_outline' => ['Course Outline Agent', 'Designs the course structure from a requirement: title, summary, modules, lesson titles and objectives, certification.', ['course_outline'], ['hrms_departments', 'jobrole_competency_map', 'competency', 's_user_jobrole']],
            'course_lesson_writer' => ['Course Lesson Writer Agent', 'Writes the real teaching content of each lesson of a module (introduction, key points, example, summary) from the outline.', ['lesson_writing'], ['competency']],
            'course_quiz_writer' => ['Course Quiz Writer Agent', 'Writes multiple-choice quiz questions that test what the written lessons teach.', ['quiz_generation'], []],
        ] as $key => [$name, $purpose, $caps, $tables]) {
            $descriptors["g2g:{$key}"] = new AgentDescriptor(
                key: "g2g:{$key}",
                name: $name,
                product: 'people_competency',
                domain: 'lms',
                module: 'lms',
                source: 'course_team',
                agentType: 'domain',
                purpose: $purpose . ' Works for g2g:course_builder; writes nothing itself.',
                runnerClass: \App\Services\Lms\Builder\G2gCourseBuilderAgent::class,
                capabilities: $caps,
                keywords: [],
                entities: ['course', 'module', 'lesson', 'quiz'],
                tools: [],
                dependencies: ['g2g:course_builder'],
                produces: $caps,
                maxVerb: 'recommend',
                mayExecuteActions: false,
                allowedRoles: ['admin', 'administrator', 'hr'],
                roleMatchIgnoresCase: true,
                available: class_exists(\App\Services\Lms\Builder\G2gCourseBuilderAgent::class),
                knowledgeSources: $tables === [] ? [] : ['tables' => $tables],
            );
        }

        // QA tester: opens the application's own read APIs as the signed-in person and files the bugs after permission.
        $descriptors['g2g:qa_tester'] = new AgentDescriptor(
            key: 'g2g:qa_tester',
            name: 'QA Tester Agent',
            product: 'people_competency',
            domain: 'support',
            module: 'support',
            source: 'qa_tester',
            agentType: 'domain',
            purpose: 'Tests the application\'s screens (their read APIs) with the signed-in person\'s login, and after permission files one support ticket per bug for the development team.',
            runnerClass: \App\Domain\AI\ModuleAutomation\G2gQaTester::class,
            capabilities: ['qa_testing', 'bug_reporting'],
            keywords: ['test the application', 'report bugs', 'qa tester'],
            entities: ['bug', 'ticket', 'screen'],
            tools: [],
            dependencies: [],
            produces: ['bug_report'],
            maxVerb: 'recommend',
            mayExecuteActions: true,
            allowedRoles: ['admin', 'administrator', 'hr'],
            roleMatchIgnoresCase: true,
            available: class_exists(\App\Domain\AI\ModuleAutomation\G2gQaTester::class),
            knowledgeSources: ['tables' => ['crm_tickets']],
        );

        // 3c-4. Course autopilots: one agent per module whose records can each become a draft course (competencies, skills, ...).
        // They coordinate the course team above (outline -> lesson writer -> quiz writer) and never publish; a person reviews every draft.
        foreach (\App\Services\Lms\Builder\CourseSources\CourseSources::all() as $src) {
            $descriptors['g2g:course_autopilot:' . $src->key()] = new AgentDescriptor(
                key: 'g2g:course_autopilot:' . $src->key(),
                name: 'Course Autopilot - ' . $src->label(),
                product: 'people_competency',
                domain: 'lms',
                module: 'lms',
                source: 'course_autopilot',
                agentType: 'pipeline',
                purpose: 'Makes one draft course for each of the organisation\'s ' . strtolower($src->label()) . ' that has none, one after another on a schedule, using the course team. '
                    . ($src->key() === 'competency' ? 'Works on every competency once switched on.' : 'Works only on what a requirement asks for (for example one department).') . ' Never publishes.',
                runnerClass: \App\Services\Lms\Builder\G2gCompetencyAutopilot::class,
                capabilities: ['course_creation', 'course_autopilot', $src->key() . '_courses'],
                keywords: ['course for every ' . $src->noun(), 'courses from ' . strtolower($src->label()), 'generate courses ' . $src->noun()],
                entities: ['course', $src->noun(), 'department', 'jobrole'],
                tools: [],
                dependencies: ['g2g:course_builder', 'g2g:course_outline', 'g2g:course_lesson_writer', 'g2g:course_quiz_writer'],
                produces: ['draft_course'],
                maxVerb: 'recommend',
                mayExecuteActions: true,
                allowedRoles: ['admin', 'administrator', 'hr'],
                roleMatchIgnoresCase: true,
                available: class_exists(\App\Services\Lms\Builder\G2gCourseBuilderAgent::class),
                knowledgeSources: ['tables' => $src->tables()],
            );
        }

        // 3d. Read-only automations an administrator generated and activated for THIS institute (see G2gAutomationService).
        if ($subInstituteId !== null) {
            try {
                foreach (app(\App\Domain\AI\ModuleAutomation\G2gAutomationStore::class)->active($subInstituteId) as $auto) {
                    $module = (string) $auto['module'];
                    $bp = (array) $auto['blueprint'];
                    $reads = [];
                    foreach ((array) ($bp['agents'] ?? []) as $a) {
                        $reads = array_merge($reads, (array) ($a['reads'] ?? []));
                    }
                    $label = ucwords(str_replace(['_', '-'], ' ', $module));
                    $descriptors['generated:' . $module] = new AgentDescriptor(
                        key: 'generated:' . $module,
                        name: $label . ' Report Automation (generated)',
                        product: 'people_competency',
                        domain: $module,
                        module: $module,
                        source: 'generated_automation',
                        agentType: 'pipeline',
                        purpose: 'Read-only report generated from the ' . $label . ' module: ' . (string) ($bp['instruction'] ?? ''),
                        runnerClass: \App\Domain\AI\ModuleAutomation\G2gReadOnlyRunner::class,
                        capabilities: ['generated_module_automation', 'read_only_report'],
                        keywords: array_merge([$module], \App\Domain\AI\ModuleAutomation\BlueprintPlanner::tokens((string) ($bp['instruction'] ?? ''))),
                        entities: [],
                        tools: [],
                        dependencies: [],
                        produces: ['report'],
                        maxVerb: 'recommend',
                        mayExecuteActions: false,
                        allowedRoles: ['admin', 'administrator', 'hr'],
                        roleMatchIgnoresCase: true,
                        available: true,
                        metadata: ['generated' => true, 'proposal' => $auto['id'], 'read_only' => true],
                        knowledgeSources: ['tables' => array_values(array_unique($reads))],
                    );
                }
            } catch (Throwable) {
                // A damaged automation file must never break the agent list.
            }
        }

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
                    if (in_array($slug, self::GTM_SLUGS, true) || $slug === CentralAgentRegistry::MASTER_AGENT_KEY) {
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
                roleMatchIgnoresCase: true,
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

        return array_values($descriptors);
    }
}
