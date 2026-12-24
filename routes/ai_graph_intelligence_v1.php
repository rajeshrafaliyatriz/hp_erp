<?php

use App\Http\Controllers\AI\V1\EntityResolveController;
use App\Http\Controllers\AI\V1\EvidenceRetrieveController;
use App\Http\Controllers\AI\V1\FindingsRetrieveController;
use App\Http\Controllers\AI\V1\GraphPatternsController;
use App\Http\Controllers\AI\V1\GraphReasonController;
use App\Http\Controllers\AI\V1\GraphRiskIndicatorsController;
use App\Http\Controllers\AI\V1\GraphRootCauseController;
use App\Http\Controllers\AI\V1\GraphSearchController;
use App\Http\Controllers\AI\V1\GraphTraverseController;
use App\Http\Controllers\AI\V1\RecommendController;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use App\Http\Middleware\AiRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Universal Graph Intelligence API — G2G's backend slice (v1)
|--------------------------------------------------------------------------
|
| The G2G half of the approved, cross-product "Universal Graph Intelligence
| API and MCP Tools" feature: one versioned contract for 5 capabilities
| (`graph.search`, `graph.traverse`, `entity.resolve`, `evidence.retrieve`,
| `recommend`), each a thin REST wrapper over `GraphIntelligenceService`,
| which in turn wraps this repo's OWN existing engines
| (`GraphModuleBrowser`, `EbGraphQueryClient`, `RecommendationRepository`,
| `competency_evidence`) — nothing new is invented underneath.
|
| DELIBERATELY `api/ai/v1`, NOT `api/intelligence/*` — that prefix is already
| taken by `routes/intelligence.php` (IntelligenceController, the rule-based
| signal detectors), a real, confirmed collision risk. Also deliberately NOT
| folded into `routes/ai.php` itself (which has no version segment and whose
| existing `/knowledge-graph/*` paths this feature's contract does not
| replace) — this is an additive, versioned sibling.
|
| Same middleware stack as `routes/ai.php`, in the same order, for the same
| reasons (see that file's own header comment): AiAuth validates the token
| and resolves identity, AiRateLimit throttles per caller (only possible
| after AiAuth), AiContextHydrator turns identity into the `AiRequestScope`
| every controller reads via `AiController::scope()`. A route added here
| without this stack would have no scope and fail loudly rather than quietly
| reading a tenant from input — identical discipline to `routes/ai.php`.
|
| Registered bare in bootstrap/app.php beside `routes/ai.php` (same
| reasoning: reached by the token-authenticated frontend, so no session/web
| group).
|
| `graph.search`, `graph.traverse`, `evidence.retrieve` and `recommend` sit
| behind the SAME existing `platformright:/ai/knowledge-graph,view` gate
| `GraphBrowserController`'s own routes already use in routes/ai.php — this
| is that capability's contract-shaped surface, not a new right. `entity.resolve`
| carries NO extra gate beyond the base AiAuth stack above: it proxies to
| Enterprise Brain, which gates its own side (per the feature's design doc).
|
| NOTE: this contract's search()/traverse() do NOT carry the second,
| Enterprise-Brain-only gate `GraphBrowserController::search()`/`path()` apply
| to the 4 cross-reference labels (see that controller's own class docblock).
| `GraphIntelligenceService` always calls `GraphModuleBrowser` with
| `$includeCrossReference = false` for this reason — this new surface never
| sees Enterprise Brain data by default, which is the safe default rather
| than a silent widening. A caller that needs that data already has the
| existing `/api/ai/knowledge-graph/*` routes, which enforce it.
*/
Route::prefix(config('ai.route_prefix', 'api/ai') . '/v1')
    ->middleware(['api', AiAuth::class, AiRateLimit::class, AiContextHydrator::class])
    ->group(function () {
        Route::middleware('platformright:/ai/knowledge-graph,view')->group(function () {
            Route::get('/graph/search', GraphSearchController::class);
            Route::get('/graph/traverse', GraphTraverseController::class);
            Route::get('/evidence', EvidenceRetrieveController::class);
            Route::get('/recommendations', RecommendController::class);
            // findings.retrieve — the Finding contract (VALIDATED_FACT/HYPOTHESIS/
            // PREDICTION classification), deliberately separate from graph.reason
            // below, which returns unclassified, ungoverned InsightService findings.
            Route::get('/findings/retrieve', FindingsRetrieveController::class);
            // B2 presets — same gate, same composer, different source filter.
            Route::get('/graph/patterns', GraphPatternsController::class);
            Route::get('/graph/root-cause', GraphRootCauseController::class);
            Route::get('/graph/risk-indicators', GraphRiskIndicatorsController::class);
        });

        Route::post('/entities/resolve', EntityResolveController::class);

        // graph.reason — no extra gate beyond the base AiAuth stack above, same as
        // entity.resolve: it wraps App\Domain\Intelligence\InsightService, which is
        // not a knowledge-graph capability at all (it is HR/Commercial/Platform/Cross
        // rule-based insight, authorised per detector by InsightService::run() itself).
        // Gating it behind `platformright:/ai/knowledge-graph,view` would be a category
        // mismatch — a caller with no reason to hold that right can still legitimately
        // ask for their own HR insights.
        Route::get('/graph/reason', GraphReasonController::class);
    });
