<?php

use App\Http\Controllers\AI\ActionRequestController;
use App\Http\Controllers\AI\AiChatUsageController;
use App\Http\Controllers\AI\AiConfigurationController;
use App\Http\Controllers\AI\AiGenerationController;
use App\Http\Controllers\AI\AiModuleController;
use App\Http\Controllers\AI\AiModuleExampleController;
use App\Http\Controllers\AI\AiModuleModelController;
use App\Http\Controllers\AI\AiReportController;
use App\Http\Controllers\AI\AiToolAgentController;
use App\Http\Controllers\AI\AiPolicyController;
use App\Http\Controllers\AI\AiTemplateController;
use App\Http\Controllers\AI\AiDesignTemplateController;
use App\Http\Controllers\AI\AiModuleRegistryController;
use App\Http\Controllers\AI\AskController;
use App\Http\Controllers\AI\CapabilityController;
use App\Http\Controllers\AI\ChatArtifactsController;
use App\Http\Controllers\AI\CompetencyRelationshipAnalyticsController;
use App\Http\Controllers\AI\CompetencyRelationshipGovernanceController;
use App\Http\Controllers\AI\EvaluationController;
use App\Http\Controllers\AI\EvidenceRagController;
use App\Http\Controllers\AI\GraphBrowserController;
use App\Http\Controllers\AI\GraphHealthController;
use App\Http\Controllers\AI\GraphIntelligenceQualityController;
use App\Http\Controllers\AI\ContextGraphController;
use App\Http\Controllers\AI\RecommendationController;
use App\Http\Controllers\AI\SharedContextController;
use App\Http\Controllers\AI\UsageController;
use App\Http\Controllers\AI\WorkspaceController;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use App\Http\Middleware\AiRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| AI & Intelligence API
|--------------------------------------------------------------------------
|
| Every route here sits behind the same middleware stack, in this order and for
| these reasons:
|
|   AiAuth              validates the Sanctum token and resolves who is calling.
|   AiRateLimit         throttles per user, which is only possible after AiAuth.
|   AiContextHydrator   turns that identity into the scope the controllers read.
|
| Controllers read the organisation from that scope and never from request input,
| so an authenticated caller cannot name someone else's organisation. A route
| added to this file without the stack would have no scope at all and fail loudly
| rather than quietly reading a tenant from a query string.
|
| Mirrors LMS K-12's `routes/ai.php` deliberately: same prefix, same paths, same
| response envelope. What differs is what is behind them — G2G's own tables — and
| which capabilities exist, because the generation, workspace and agent-execution
| routes LMS also serves have no G2G implementation and are therefore not
| declared. A route that 500s is worse than a route that is honestly absent.
|
| Registered in bootstrap/app.php beside the other route files, so no existing
| route file is touched.
|
| ── WHY THIS FILE IS NO LONGER ONE BLANKET `profile:admin` GROUP ────────────
|
| It used to be. That meant the twelve capabilities behind the central AI &
| Intelligence console (the second section of the avatar-icon dropdown menu,
| alongside Platform Services) could never be opened by anyone but a literal
| `administrator` — an admin screen meant to let an admin decide who reaches
| these consoles was itself hardcoded to admins-only, the identical defect
| `routes/platform.php` had and was fixed for the same reason. Real
| `tblmenumaster_g2g` rows now exist for eleven of the twelve (Agent Management
| rides its own pre-existing real row instead — see below); an admin grants
| access to any of them through Role & Permissions like any other screen.
|
| Below, the twelve-capability console (Set A) moves onto `platformright` —
| the same middleware and mechanism `routes/platform.php` uses, generalized
| slightly (see RequirePlatformRight's own docblock) to read a capability
| slug from a ROUTE parameter rather than a query string, and to accept an
| "any of N" list for the two endpoints that genuinely serve more than one
| capability at once.
|
| A SEPARATE set of routes in this same file (Set B, clearly marked below) —
| the decentralised, per-business-module "AI Stack" embedded inside each
| module's own UI (HRMS/Talent/etc.'s own AI Stack tab), not reached from the
| central console at all — is NOT part of this change. Nobody asked for it to
| be decentralised and it stays exactly `profile:admin`, unchanged, in its
| own explicit group below, specifically so restructuring the rest of this
| file cannot accidentally leave it ungated.
|
*/

/*
| The twelve AI & Intelligence capability slugs (`CapabilityController::TABLES`'s
| own keys, confirmed to match `AI_CAPABILITIES`'s `slug` field on the frontend
| exactly) mapped to the real `tblmenumaster_g2g` access_link each rides.
| `agents` is the one exception — it reuses a real, pre-existing menu row
| (Agentic AI's own module screen) rather than a new one, the same reuse
| pattern Platform Services uses for RBAC/Onboarding/Mobile App Rights.
*/
$aiCapabilityLinks = [
    'providers' => '/ai/providers',
    'models' => '/ai/models',
    'prompts' => '/ai/prompts',
    'policies' => '/ai/policies',
    'agents' => '/module/agentic-ai/agentic-library',
    'conversational-ai' => '/ai/conversational-ai',
    'knowledge-rag' => '/ai/knowledge-rag',
    'recommendations' => '/ai/recommendations',
    'knowledge-graph' => '/ai/knowledge-graph',
    'evaluation' => '/ai/evaluation',
    'usage-cost' => '/ai/usage-cost',
    'audit' => '/ai/audit',
];
$anyAiCapability = implode('|', $aiCapabilityLinks);
$allAiCapabilitySlugs = implode('|', array_keys($aiCapabilityLinks));

Route::prefix(config('ai.route_prefix', 'api/ai'))
    ->middleware(['api', AiAuth::class, AiRateLimit::class, AiContextHydrator::class])
    ->group(function () use ($aiCapabilityLinks, $allAiCapabilitySlugs, $anyAiCapability) {

        /*
        | ════════════════════════════════════════════════════════════════
        | SET A — the twelve-capability AI & Intelligence console
        | ════════════════════════════════════════════════════════════════
        */

        /*
        | The AI & Intelligence console index — every capability, summarised.
        |
        | Genuinely serves all twelve at once (it's the table the console index
        | renders), so the gate is "any of the twelve" rather than one capability —
        | the same shape Platform Services' own `/registry` uses.
        */
        Route::middleware('platformright:' . $anyAiCapability . ',view')->group(function () {
            Route::get('/capabilities', [CapabilityController::class, 'index']);
        });

        /*
        | One capability's own summary. `agents` needs an EXCEPTION, not a
        | second route: Laravel keys a route by its URI template alone, so
        | two `Route::get('/capabilities/{capability}', ...)` calls differing
        | only by `where()` do not coexist as tried-in-order alternatives —
        | confirmed directly, the second silently discarded the first with no
        | error. `!agents=...` (see RequirePlatformRight's own docblock)
        | overrides just that one value's resolved link to the real Agentic
        | AI Library screen instead of the generic `/ai/agents` pattern,
        | which doesn't exist as its own row.
        */
        Route::middleware('platformright:/ai/{capability}!agents=' . $aiCapabilityLinks['agents'] . ',view')->group(function () use ($allAiCapabilitySlugs) {
            Route::get('/capabilities/{capability}', [CapabilityController::class, 'show'])
                ->where('capability', $allAiCapabilitySlugs);
        });

        /*
        | AI Providers & Model Management — the write half of the console.
        |
        | `configuration/options` is the one call the Add/Edit form makes to
        | populate its three dropdowns (module → provider → model) — it serves
        | BOTH the Providers and Model Management screens at once, so it's
        | gated on either, not just one. The rest are the CRUD behind each
        | screen individually. Writes are stamped with the organisation from
        | the caller's token, never from input.
        |
        | Model Management writes to the same catalogue the provider screen's model
        | dropdown reads, so a model added here is immediately selectable there —
        | one list, not two.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['providers'] . '|' . $aiCapabilityLinks['models'] . ',view')->group(function () {
            Route::get('/configuration/options', [AiConfigurationController::class, 'options']);
        });

        Route::middleware('platformright:' . $aiCapabilityLinks['providers'] . ',view')->group(function () {
            Route::get('/configuration', [AiConfigurationController::class, 'index']);
            Route::post('/configuration', [AiConfigurationController::class, 'store']);
            Route::put('/configuration/{id}', [AiConfigurationController::class, 'update'])
                ->where('id', '[0-9]+');
            Route::delete('/configuration/{id}', [AiConfigurationController::class, 'destroy'])
                ->where('id', '[0-9]+');
        });

        Route::middleware('platformright:' . $aiCapabilityLinks['models'] . ',view')->group(function () {
            Route::get('/configuration-models', [AiConfigurationController::class, 'models']);
            Route::post('/configuration-models', [AiConfigurationController::class, 'storeModel']);
            Route::put('/configuration-models/{id}', [AiConfigurationController::class, 'updateModel'])
                ->where('id', '[0-9]+');
        });

        /*
        | Template Management — module-wise AI templates, managed centrally.
        |
        | One set of routes for every module. `index` filters by `module_key` and
        | nothing here mentions a module at all, because the module is a field
        | on the record rather than a branch in the code — which is what lets a
        | module in `ai_modules` show up in the selector without a route, a
        | controller or a screen of its own.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['prompts'] . ',view')->group(function () {
            Route::get('/templates/options', [AiTemplateController::class, 'options']);
            // Before `/{id}`, or "preview" is matched as an id and rejected by the
            // numeric constraint rather than reaching the handler.
            Route::post('/templates/preview', [AiTemplateController::class, 'preview']);
            Route::get('/templates', [AiTemplateController::class, 'index']);
            Route::post('/templates', [AiTemplateController::class, 'store']);
            Route::get('/templates/{id}', [AiTemplateController::class, 'show'])
                ->where('id', '[0-9]+');
            Route::put('/templates/{id}', [AiTemplateController::class, 'update'])
                ->where('id', '[0-9]+');
            Route::delete('/templates/{id}', [AiTemplateController::class, 'destroy'])
                ->where('id', '[0-9]+');
            // Design templates (visual Craft.js documents) — same capability, same screen:
            // a tab on Template Management. Literal `/design-templates` never collides with `/templates/{id}`.
            Route::get('/design-templates', [AiDesignTemplateController::class, 'index']);
            Route::post('/design-templates', [AiDesignTemplateController::class, 'store']);
            Route::get('/design-templates/merge-fields', [AiDesignTemplateController::class, 'mergeFields']);
            Route::get('/design-templates/merge-data', [AiDesignTemplateController::class, 'mergeData']);
            Route::get('/design-templates/people', [AiDesignTemplateController::class, 'people']);
            Route::post('/design-templates/ai-edit', [AiDesignTemplateController::class, 'aiEdit'])->middleware('throttle:20,1');
            // E-mail templates are a category of the same gallery (31 Dec 2026): the pictures of every template, a live preview of the one being edited, and which one Outreach uses (administrators only).
            Route::get('/design-templates/email/previews', [AiDesignTemplateController::class, 'emailPreviews']);
            Route::post('/design-templates/email/preview', [AiDesignTemplateController::class, 'emailPreview'])->middleware('throttle:60,1');
            Route::put('/design-templates/email/default', [AiDesignTemplateController::class, 'setEmailDefault']);
            Route::get('/design-templates/{id}', [AiDesignTemplateController::class, 'show'])->whereNumber('id');
            Route::get('/design-templates/{id}/versions', [AiDesignTemplateController::class, 'versions'])->whereNumber('id');
            Route::post('/design-templates/{id}/duplicate', [AiDesignTemplateController::class, 'duplicate'])->whereNumber('id');
            Route::post('/design-templates/{id}/restore/{version}', [AiDesignTemplateController::class, 'restore'])->whereNumber(['id', 'version']);
            Route::put('/design-templates/{id}', [AiDesignTemplateController::class, 'update'])->whereNumber('id');
            Route::delete('/design-templates/{id}', [AiDesignTemplateController::class, 'destroy'])->whereNumber('id');
        });

        /*
        | Conversational AI — the assistant.
        |
        | `ask` is the only route here that spends money, and the only one that
        | writes a transcript. `conversations` and `conversations/{id}` are the
        | reads behind the capability screen, and `grounding-context` shows what
        | the assistant was actually told about this organisation — so the claim
        | that it is grounded can be checked rather than taken on trust.
        |
        | There is deliberately no `/ask/stream`. See AskController.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['conversational-ai'] . ',view')->group(function () {
            Route::post('/ask', [AskController::class, 'ask']);
            // The page the chat is opened on: its module and the questions worth asking there.
            // GET for a bare page; POST when the browser also sends what it read off the page.
            Route::match(['get', 'post'], '/workspace/context', [WorkspaceController::class, 'context']);
            // Approval ledger for actions proposed from a page. The browser performs the action;
            // these routes hold the decision and the lifecycle.
            Route::get('/action-requests', [ActionRequestController::class, 'index']);
            Route::post('/action-requests', [ActionRequestController::class, 'store']);
            Route::get('/action-requests/{actionRequest}', [ActionRequestController::class, 'show'])->whereNumber('actionRequest');
            Route::post('/action-requests/{actionRequest}/resolve', [ActionRequestController::class, 'resolve'])->whereNumber('actionRequest');
            Route::post('/action-requests/{actionRequest}/claim', [ActionRequestController::class, 'claim'])->whereNumber('actionRequest');
            Route::post('/action-requests/{actionRequest}/complete', [ActionRequestController::class, 'complete'])->whereNumber('actionRequest');
            Route::post('/action-requests/{actionRequest}/cancel', [ActionRequestController::class, 'cancel'])->whereNumber('actionRequest');
            // Reports and templates the chat can offer or build for the module it is open in.
            Route::get('/chat/report-suggestions', [ChatArtifactsController::class, 'reportSuggestions']);
            Route::post('/chat/report', [ChatArtifactsController::class, 'report']);
            Route::get('/chat/template-suggestions', [ChatArtifactsController::class, 'templateSuggestions']);
            Route::get('/chat/templates/{id}/preview', [ChatArtifactsController::class, 'templatePreview'])->whereNumber('id');
            // Send a saved report to real people of the tenant (mail gate + admin only), and its history.
            Route::get('/chat/reports', [\App\Http\Controllers\AI\ReportDeliveryController::class, 'recent']);
            Route::get('/chat/report-recipients', [\App\Http\Controllers\AI\ReportDeliveryController::class, 'recipients']);
            Route::post('/chat/reports/{id}/send', [\App\Http\Controllers\AI\ReportDeliveryController::class, 'send'])->whereNumber('id');
            Route::get('/chat/reports/{id}/deliveries', [\App\Http\Controllers\AI\ReportDeliveryController::class, 'history'])->whereNumber('id');
            Route::get('/grounding-context', [AskController::class, 'groundingContext']);
            Route::get('/conversations', [AskController::class, 'conversations']);
            Route::get('/conversations/{conversation}', [AskController::class, 'conversation'])
                ->whereNumber('conversation');
        });

        /*
        | Shared Evidence Contract — the evidence-backed "ask" endpoint.
        |
        | Retrieves over DocumentSearchService (+ GraphRagRetriever when
        | job_role_id is given), wraps the result in the shared
        | RagEvidenceItem contract, and answers only from what was actually
        | retrieved, with citations validated against it. Gated on the same
        | capability as the AI & Intelligence console's "Knowledge & RAG"
        | row — this is that capability's feature surface, not its
        | reporting view (CapabilityController::show('knowledge-rag')).
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['knowledge-rag'] . ',view')->group(function () {
            Route::post('/evidence/ask', [EvidenceRagController::class, 'ask']);
        });

        /*
        | Recommendation Engine — the approval gate.
        |
        | `pending` is the work queue; `show` returns the reasoning step and the
        | evidence behind one recommendation, because a recommendation without its
        | explanation is an instruction from nowhere.
        |
        | Ids are UUIDs, so the constraint is a uuid shape rather than a number.
        | Without it `/recommendations/pending` would be matched as an id.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['recommendations'] . ',view')->group(function () {
            Route::get('/recommendations/pending', [RecommendationController::class, 'pending']);
            Route::get('/recommendations', [RecommendationController::class, 'index']);
            Route::get('/recommendations/{recommendation}', [RecommendationController::class, 'show'])
                ->where('recommendation', '[0-9a-fA-F\-]{36}');
            Route::post('/recommendations/{recommendation}/approve', [RecommendationController::class, 'approve'])
                ->where('recommendation', '[0-9a-fA-F\-]{36}');
            Route::post('/recommendations/{recommendation}/reject', [RecommendationController::class, 'reject'])
                ->where('recommendation', '[0-9a-fA-F\-]{36}');
            Route::post('/recommendations/{recommendation}/defer', [RecommendationController::class, 'defer'])
                ->where('recommendation', '[0-9a-fA-F\-]{36}');
        });

        /*
        | Knowledge Graph — real, synchronized Neo4j data, browsable by family
        | (GraphSchema's 6-family taxonomy) and by individual label. Backs
        | both the Centralized Explorer here (/ai/knowledge-graph) and the
        | Decentralized Module Graphs under Platform Services — one engine,
        | gated by the same existing capability link, no new menu row needed.
        |
        | `uid` route params allow a permissive shape (`g2g:<Label>:<tenant>:<pk>`,
        | colons included) since GraphSchema::key() always returns 'uid'.
        |
        | A SECOND gate, for Enterprise Brain's 4 cross-reference labels only,
        | is NOT expressed here as middleware — those labels are reachable via
        | several of these same generic routes (/search, /labels/{label}/graph,
        | /path, /nodes/{label}/{uid}), not a route of their own this prefix
        | group could middleware-gate without affecting every other label too.
        | See GraphBrowserController's class docblock: it checks
        | `/ai/knowledge-graph/enterprise-brain,view` itself, per request, only
        | when the resolved label(s) actually are one of the 4.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['knowledge-graph'] . ',view')
            ->prefix('knowledge-graph')
            ->group(function () {
                Route::get('/health', [GraphBrowserController::class, 'health']);
                Route::get('/inventory', [GraphBrowserController::class, 'inventory']);
                Route::get('/modules', [GraphBrowserController::class, 'modules']);
                Route::get('/modules/{family}/submodules', [GraphBrowserController::class, 'submodules'])->where('family', '[a-z_]+');
                Route::get('/modules/{family}/graph', [GraphBrowserController::class, 'familyGraph'])->where('family', '[a-z_]+');
                Route::get('/modules/{family}/sync-health', [GraphBrowserController::class, 'syncHealth'])->where('family', '[a-z_]+');
                Route::get('/labels/{label}/graph', [GraphBrowserController::class, 'graph'])->where('label', '[A-Za-z]+');
                Route::get('/labels-graph', [GraphBrowserController::class, 'labelsGraph']);
                Route::get('/search', [GraphBrowserController::class, 'search']);
                Route::get('/path', [GraphBrowserController::class, 'path']);
                // Validates the resolved path is a legal organization-to-role-to-capability
                // chain (GraphPathTemplates), not merely a path between two known labels —
                // the literal "validate organization-to-role-to-capability paths" requirement
                // the generic /path above does not enforce on its own.
                Route::get('/path/organization-role-capability', [GraphBrowserController::class, 'templatedPath']);
                Route::get('/nodes/{label}/{uid}', [GraphBrowserController::class, 'nodeDetail'])
                    ->where('label', '[A-Za-z]+')
                    ->where('uid', '[^/]+');

                /*
                | Epic 5 — Intelligent Relationship Discovery & Graph Analytics. Same
                | capability gate as the rest of this group: analysing the graph is this
                | console's own feature, not a separate right. Every underlying service
                | returns an honest {available:false,...} shape on a Neo4j failure rather
                | than throwing, so these routes need no special error handling of their own.
                */
                Route::get('/analytics/competency-relationships', [CompetencyRelationshipAnalyticsController::class, 'discover']);
                Route::get('/analytics/competency-centrality', [CompetencyRelationshipAnalyticsController::class, 'centrality']);
                Route::get('/analytics/capability-probe', [CompetencyRelationshipAnalyticsController::class, 'capabilities']);

                /*
                | Self-Evolving KG phase 2 — reading the PERSISTED candidate
                | queue `g2g:discover-competency-relationships` writes to,
                | distinct from the live, nothing-persisted `/analytics/
                | competency-relationships` discovery read above. Read-only,
                | same capability gate as the rest of this group.
                */
                Route::get('/competency-relationships/candidates', [CompetencyRelationshipGovernanceController::class, 'index']);
                Route::get('/competency-relationships/candidates/{id}', [CompetencyRelationshipGovernanceController::class, 'show'])->whereNumber('id');
            });

        /*
        | Self-Evolving KG phase 2 — approve/reject/rollback for competency-
        | relationship candidates. Same reasoning as Epic 6's health
        | governance immediately below: a correction that will be written
        | back to the live graph is a materially bigger permission than
        | being allowed to browse it, so it rides its own access_link
        | (`/ai/knowledge-graph-competency-relationships`, seeded by
        | `2026_12_22_000001_add_knowledge_graph_competency_relationships_menu_entries.php`,
        | run on dev 2026-12-22 — menu row id=527)
        | rather than borrowing `knowledge-graph,view`'s link at a different
        | action tier.
        */
        Route::prefix('knowledge-graph/competency-relationships/candidates')
            ->middleware('platformright:/ai/knowledge-graph-competency-relationships,edit')
            ->group(function () {
                Route::post('/{id}/approve', [CompetencyRelationshipGovernanceController::class, 'approve'])->whereNumber('id');
                Route::post('/{id}/reject', [CompetencyRelationshipGovernanceController::class, 'reject'])->whereNumber('id');
                Route::post('/{id}/rollback', [CompetencyRelationshipGovernanceController::class, 'rollback'])->whereNumber('id');
            });

        /*
        | Epic 6 — Knowledge Graph Health Monitoring & Self-Improvement.
        |
        | The dashboard is a read, gated the same as every other Knowledge Graph
        | read above. Governance writes (propose/approve/reject/apply/rollback)
        | are deliberately NOT behind that same `,view` right — approving a
        | correction to the live graph is a materially bigger permission than
        | being allowed to browse it, so it rides its own access_link
        | (`/ai/knowledge-graph-health`, seeded by
        | `2026_12_21_000004_add_knowledge_graph_health_menu_entries.php`) at the
        | `add`/`edit` action tiers rather than borrowing `,view`'s link at a
        | different action — a caller who only has `knowledge-graph,view` must
        | NOT be able to approve/apply/rollback a correction just because they
        | can browse the graph.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['knowledge-graph'] . ',view')
            ->prefix('knowledge-graph/health')
            ->group(function () {
                Route::get('/dashboard', [GraphHealthController::class, 'dashboard']);
            });

        /*
         * Engine 8 ("Graph Intelligence Evaluation and Controlled Self-Improvement") — read-only, same
         * `knowledge-graph,view` right as every other read screen on this tile. There is no write side:
         * the underlying evaluation only ever runs as a dedicated Artisan process (see
         * `GraphIntelligenceQualityController`'s own docblock), never from a request.
         */
        Route::middleware('platformright:' . $aiCapabilityLinks['knowledge-graph'] . ',view')
            ->prefix('knowledge-graph/quality')
            ->group(function () {
                Route::get('/dashboard', [GraphIntelligenceQualityController::class, 'dashboard']);
            });

        Route::prefix('knowledge-graph/health')->group(function () {
            Route::middleware('platformright:/ai/knowledge-graph-health,add')->group(function () {
                Route::post('/proposals', [GraphHealthController::class, 'propose']);
            });

            Route::middleware('platformright:/ai/knowledge-graph-health,edit')->group(function () {
                Route::post('/proposals/{proposalId}/approve', [GraphHealthController::class, 'approve']);
                Route::post('/proposals/{proposalId}/reject', [GraphHealthController::class, 'reject']);
                Route::post('/proposals/{proposalId}/apply', [GraphHealthController::class, 'apply']);
                Route::post('/proposals/{proposalId}/rollback', [GraphHealthController::class, 'rollback']);
            });
        });

        /*
        | Context Graph — decision/recommendation evidence provenance.
        | Assembles RecommendationRepository::explain(), the real decision
        | history already written by RecommendationController::decide(), and
        | (when resolvable) a genuine Neo4j anchor — never a guess. Same
        | capability gate as Knowledge Graph: this is its second facet, not a
        | separate capability.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['knowledge-graph'] . ',view')->group(function () {
            Route::get('/context-graph/{recommendation}', [ContextGraphController::class, 'show'])
                ->where('recommendation', '[0-9a-fA-F\-]{36}');
        });

        /*
        | Shared Context — the cross-product `ContextAssemblyContract`
        | (next_lms_erp/docs/context-graph/CONTEXT_LAYER_DESIGN.md §5),
        | assembled by `App\Domain\SharedContext\ContextAssembler`. Third
        | facet of the same `knowledge-graph` capability: Knowledge Graph
        | browses the graph itself, Context Graph shows one recommendation's
        | evidence provenance, and this assembles the bounded Context Object
        | for a named Person/Department (optionally narrowed by a task_id
        | naming a recommendation) — same gate, same identity discipline.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['knowledge-graph'] . ',view')->group(function () {
            Route::get('/shared-context/{entityType}/{entityId}', [SharedContextController::class, 'show'])
                ->where('entityType', '[A-Za-z]+')
                ->where('entityId', '[0-9]+');
        });

        /*
        | AI Evaluation — test sets and scores.
        |
        | `run` is the expensive one: one provider call per case, synchronously.
        | See EvaluationController for why it is bounded rather than queued.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['evaluation'] . ',view')->group(function () {
            Route::get('/evaluations/options', [EvaluationController::class, 'options']);
            Route::get('/evaluations', [EvaluationController::class, 'index']);
            Route::post('/evaluations', [EvaluationController::class, 'store']);
            Route::get('/evaluations/{evaluation}', [EvaluationController::class, 'show'])
                ->whereNumber('evaluation');
            Route::post('/evaluations/{evaluation}/run', [EvaluationController::class, 'run'])
                ->whereNumber('evaluation');
            Route::delete('/evaluations/{evaluation}', [EvaluationController::class, 'destroy'])
                ->whereNumber('evaluation');
        });

        /*
        | Usage & Cost — what the AI spent, and the quota that bounds it.
        |
        | All reads except the quota write. Metering itself is not a route: it
        | happens inside AiModelClient, which is the only place a model call is
        | made, so nothing can spend without being counted.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['usage-cost'] . ',view')->group(function () {
            Route::get('/usage/options', [UsageController::class, 'options']);
            Route::get('/usage', [UsageController::class, 'summary']);
            Route::get('/usage/events', [UsageController::class, 'events']);
            Route::post('/usage/quota', [UsageController::class, 'saveQuota']);
        });

        /*
        | AI Policies — what the AI is permitted to do, and where.
        */
        Route::middleware('platformright:' . $aiCapabilityLinks['policies'] . ',view')->group(function () {
            Route::get('/policies/options', [AiPolicyController::class, 'options']);
            Route::get('/policies', [AiPolicyController::class, 'index']);
            Route::post('/policies', [AiPolicyController::class, 'store']);
            Route::put('/policies/{id}', [AiPolicyController::class, 'update'])
                ->where('id', '[0-9]+');
            Route::delete('/policies/{id}', [AiPolicyController::class, 'destroy'])
                ->where('id', '[0-9]+');
        });

        /*
        | Centralized AI Orchestration (Master Agent, Central Registry, Neo4j, DAG execution).
        */
        // An agent doing an assigned task from its Published ESO: the assignee or an administrator, checked in the controller.
        Route::get('/eso-agent/tasks/{taskId}', [\App\Http\Controllers\AI\EsoTaskController::class, 'show'])->whereNumber('taskId');
        Route::post('/eso-agent/tasks/{taskId}', [\App\Http\Controllers\AI\EsoTaskController::class, 'run'])->whereNumber('taskId')->middleware('throttle:20,1');
        Route::post('/eso-agent/tasks/{taskId}/submitted', [\App\Http\Controllers\AI\EsoTaskController::class, 'submitted'])->whereNumber('taskId');

        // A person's own agent: open to every signed-in user; the controller decides who may give it work.
        Route::get('/personal-agents', [\App\Http\Controllers\AI\PersonalAgentController::class, 'handleStep']);
        Route::post('/personal-agents/{step}', [\App\Http\Controllers\AI\PersonalAgentController::class, 'handleStep'])->where('step', 'design|create|skip|ask');

        // The universal agent: any requirement, with this product's tools (administrators only, checked in the controller).
        Route::get('/agent/tools', [\App\Http\Controllers\AI\UniversalAgentController::class, 'tools']);
        Route::post('/agent', [\App\Http\Controllers\AI\UniversalAgentController::class, 'start'])->middleware('throttle:30,1');
        Route::post('/agent/{id}/{step}', [\App\Http\Controllers\AI\UniversalAgentController::class, 'step'])
            ->where(['id' => 'run-[a-f0-9]+', 'step' => 'continue|answer|decide|resume|feedback']);

        // Agent improvement: test cases, versions, meta agent, approval (administrators only, checked in the controller).
        Route::middleware('platformright:' . $aiCapabilityLinks['evaluation'] . ',view')->group(function () {
            Route::get('/improvement', [\App\Http\Controllers\AI\ImprovementController::class, 'index']);
            Route::post('/improvement/{action}', [\App\Http\Controllers\AI\ImprovementController::class, 'act'])
                ->where('action', '[a-z\-]+')->middleware('throttle:60,1');
        });

        Route::prefix('orchestration')->group(function () use ($aiCapabilityLinks) {
            Route::middleware('platformright:' . $aiCapabilityLinks['agents'] . ',view')->group(function () {
                Route::get('/agents', [\App\Http\Controllers\AI\OrchestrationController::class, 'agents']);
                Route::get('/content/pending', [\App\Http\Controllers\AI\OrchestrationController::class, 'contentPending']);
                Route::get('/automation/modules', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'modules']);
                Route::get('/automation/analyze', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'analyze']);
                Route::get('/automation', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'index']);
                Route::post('/plan', [\App\Http\Controllers\AI\OrchestrationController::class, 'plan']);
                Route::get('/runs', [\App\Http\Controllers\AI\OrchestrationController::class, 'runs']);
                Route::get('/runs/{runReference}', [\App\Http\Controllers\AI\OrchestrationController::class, 'show'])
                    ->where('runReference', '[A-Za-z0-9_\-]+');
            });

            Route::middleware('platformright:' . $aiCapabilityLinks['agents'] . ',edit')->group(function () {
                Route::post('/content/run', [\App\Http\Controllers\AI\OrchestrationController::class, 'contentRun']);
                Route::post('/agent/run', [\App\Http\Controllers\AI\OrchestrationController::class, 'runAgent']);
                Route::get('/competency-autopilot', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'autopilotStatus']);
                Route::post('/competency-autopilot', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'autopilotConfigure']);
                Route::post('/competency-autopilot/run', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'autopilotRun']);
                Route::get('/course-automation/sources', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'courseSources']);
                Route::post('/engine/course-automation', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'engineCourseApprove']);
                Route::post('/engine/qa/{id}/file', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'engineFileBugs'])->where('id', 'qa-[a-f0-9]+');
                Route::get('/task-review', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'taskReview']);
                Route::post('/task-review/{step}', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'taskReview'])->where('step', 'preview|activate|approve|auto');
                Route::get('/daily-agents', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'dailyAgents']);
                Route::post('/daily-agents/{step}', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'dailyAgents'])->where('step', 'add|run|switch');
                Route::get('/task-mapping', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'taskMapping']);
                Route::post('/task-mapping/{step}', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'taskMapping'])->where('step', 'suggest|activate|apply|undo|auto|old');
                Route::get('/task/agents', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'taskAgents']);
                Route::post('/task', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'taskStart']);
                foreach (['continue' => 'taskContinue', 'answer' => 'taskAnswer', 'decide' => 'taskDecide', 'resume' => 'taskResume', 'feedback' => 'taskFeedback'] as $step => $method) {
                    Route::post('/task/{id}/' . $step, [\App\Http\Controllers\AI\ModuleAutomationController::class, $method])->where('id', '(task|run)-[a-f0-9]+'); // run-: the shared engine, task-: the older agent
                }
                Route::post('/engine/role-tasks/{id}/continue', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'roleTasksContinue'])->where('id', 'roletask-[a-f0-9]+');
                Route::get('/engine/role-tasks/{id}', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'roleTasksShow'])->where('id', 'roletask-[a-f0-9]+');
                Route::get('/engine/role-agents', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'engineRoleAgents']);
                Route::post('/engine/role-agent/{id}/status', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'roleAgentStatus'])->where('id', '[0-9]+');
                Route::get('/engine/role-agent/{id}/runs', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'roleAgentRuns'])->where('id', '[0-9]+');
                Route::post('/engine/role-agent/{id}/tasks', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'roleAgentTasks'])->where('id', '[0-9]+');
                Route::post('/engine/role-agent/{id}/work', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'roleAgentWork'])->where('id', '[0-9]+');
                Route::post('/engine/role-agent', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'engineRoleAgent']);
                Route::post('/engine/run', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'engineRun']);
                Route::post('/engine/{id}/approve', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'engineApprove'])->where('id', '[A-Za-z0-9_\-]+');
                Route::post('/automation/ask', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'ask']);
                Route::post('/automation/propose', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'propose']);
                Route::post('/automation/{id}/preview', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'preview'])->where('id', '[A-Za-z0-9_\-]+');
                Route::post('/automation/{id}/approve', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'approve'])->where('id', '[A-Za-z0-9_\-]+');
                Route::post('/automation/{id}/activate', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'activate'])->where('id', '[A-Za-z0-9_\-]+');
                Route::post('/automation/{id}/pause', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'pause'])->where('id', '[A-Za-z0-9_\-]+');
                Route::post('/automation/{id}/resume', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'resume'])->where('id', '[A-Za-z0-9_\-]+');
                Route::post('/automation/{id}/change', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'proposeChange'])->where('id', '[A-Za-z0-9_\-]+');
                Route::post('/automation/{id}/change/{change}/preview', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'previewChange'])->where(['id' => '[A-Za-z0-9_\-]+', 'change' => '[A-Za-z0-9_\-]+']);
                Route::post('/automation/{id}/change/{change}/approve', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'approveChange'])->where(['id' => '[A-Za-z0-9_\-]+', 'change' => '[A-Za-z0-9_\-]+']);
                Route::post('/automation/{id}/change/{change}/apply', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'applyChange'])->where(['id' => '[A-Za-z0-9_\-]+', 'change' => '[A-Za-z0-9_\-]+']);
                Route::post('/automation/{id}/change/{change}/undo', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'undoChange'])->where(['id' => '[A-Za-z0-9_\-]+', 'change' => '[A-Za-z0-9_\-]+']);
                Route::delete('/automation/{id}', [\App\Http\Controllers\AI\ModuleAutomationController::class, 'destroy'])->where('id', '[A-Za-z0-9_\-]+');
                Route::post('/execute', [\App\Http\Controllers\AI\OrchestrationController::class, 'execute']);
                Route::post('/stream', [\App\Http\Controllers\AI\OrchestrationController::class, 'stream']);
                Route::post('/graph/sync', [\App\Http\Controllers\AI\OrchestrationController::class, 'syncGraph']);
            });
        });

        /*
        | ════════════════════════════════════════════════════════════════
        | SET B — decentralised, per-module "AI Stack" screens.
        | ════════════════════════════════════════════════════════════════
        |
        | Reached from WITHIN each business module's own UI (its "AI Stack"
        | tab) — not from the central AI & Intelligence console, not linked
        | from the avatar-icon dropdown at all. Explicitly not part of the
        | centralization work this file's own header comment describes:
        | nobody asked for these to be decentralised, and this group keeps
        | them exactly `profile:admin`, unchanged, so restructuring
        | everything above cannot accidentally leave them ungated.
        */
        Route::middleware('profile:admin')->group(function () {

            /*
            | One module's own AI Stack — the decentralised, LMS_K12-universal screens
            | embedded inside a G2G submodule. Same paths and envelopes as LMS_K12's,
            | answered from G2G's tables, scoped to one `ai_modules` key.
            */
            // Which module a menu row is, registered on first sight, with its readable sources and its limits.
            Route::get('/modules/resolve', [AiModuleRegistryController::class, 'resolve']);
            Route::get('/modules/{module}/usage', [AiModuleController::class, 'usage'])
                ->where('module', '[a-z0-9_\-]+');
            Route::get('/modules/{module}/guardrails', [AiModuleController::class, 'guardrails'])
                ->where('module', '[a-z0-9_\-]+');
            Route::get('/modules/{module}/activity', [AiModuleController::class, 'activity'])
                ->where('module', '[a-z0-9_\-]+');
            Route::post('/modules/{module}/activity', [AiModuleController::class, 'recordActivity'])
                ->where('module', '[a-z0-9_\-]+');
            // The worked "Example" shown at the top of each AI Stack tab, built live, and the
            // guardrail check it runs (records an audit row for the caller).
            Route::get('/modules/{module}/examples', [AiModuleExampleController::class, 'index'])
                ->where('module', '[a-z0-9_\-]+');
            Route::get('/modules/{module}/page-examples', [AiModuleExampleController::class, 'pages'])
                ->where('module', '[a-z0-9_\-]+');
            Route::post('/modules/{module}/examples/guardrail-check', [AiModuleExampleController::class, 'guardrailCheck'])
                ->where('module', '[a-z0-9_\-]+');
            Route::get('/modules/{module}/models', [AiModuleModelController::class, 'index'])
                ->where('module', '[a-z0-9_\-]+');
            Route::put('/modules/{module}/models', [AiModuleModelController::class, 'update'])
                ->where('module', '[a-z0-9_\-]+');
            Route::delete('/modules/{module}/models', [AiModuleModelController::class, 'destroy'])
                ->where('module', '[a-z0-9_\-]+');
            Route::post('/modules/{module}/models/credentials', [AiModuleModelController::class, 'storeCredential'])
                ->where('module', '[a-z0-9_\-]+');
            Route::put('/modules/{module}/models/credentials/{credential}', [AiModuleModelController::class, 'updateCredential'])
                ->where(['module' => '[a-z0-9_\-]+', 'credential' => '[0-9]+']);

            /*
            | Reports built from a module's AI Stack Templates tab, and the read-only data
            | sources they (and the Knowledge Base "Check", and Automations agents) run.
            */
            Route::post('/workspace/report', [AiReportController::class, 'build']);
            Route::get('/reports/{id}', [AiReportController::class, 'show'])->where('id', '[0-9]+');
            Route::put('/reports/{id}', [AiReportController::class, 'update'])->where('id', '[0-9]+');
            Route::post('/reports/{id}/regenerate', [AiReportController::class, 'regenerate'])->where('id', '[0-9]+');
            Route::post('/data-sources/{name}/run', [AiReportController::class, 'runSource'])
                ->where('name', '[a-z0-9_.\-]+');

            /*
            | Tool agents for a module's AI Stack Automations tab, stored in G2G's own
            | Agentic AI tables (agentic_agents / agentic_agent_runs).
            */
            Route::get('/tool-agents', [AiToolAgentController::class, 'index']);
            Route::post('/tool-agents', [AiToolAgentController::class, 'store']);
            Route::patch('/tool-agents/{id}', [AiToolAgentController::class, 'setStatus'])->where('id', '[0-9]+');
            Route::post('/tool-agents/{id}/run', [AiToolAgentController::class, 'run'])->where('id', '[0-9]+');
            Route::get('/tool-agent-runs', [AiToolAgentController::class, 'runs']);

            /*
            | Render one published prompt template and return what the model wrote — the
            | AI Stack field assistant's backend. Goes through AiModelClient, so it is
            | resolved, quota-checked and metered like every other call.
            */
            Route::post('/generate', [AiGenerationController::class, 'generate']);
        });
    });

/*
| What the frontend chat route (g2gv0 app/api/ai/chat) needs from the AI layer: report its
| usage so the Usage panel sees it, and learn which Gemini model an administrator has
| explicitly chosen. Open to any signed-in user (every chat user produces usage); tenant and
| user come from the token, never the body. Same authentication, rate limit and scope stack
| as the rest of /api/ai.
*/
Route::prefix(config('ai.route_prefix', 'api/ai'))
    ->middleware(['api', AiAuth::class, AiRateLimit::class, AiContextHydrator::class])
    ->group(function () {
        Route::post('/chat-usage', [AiChatUsageController::class, 'report']);
        Route::get('/chat-model', [AiChatUsageController::class, 'model']);
    });
