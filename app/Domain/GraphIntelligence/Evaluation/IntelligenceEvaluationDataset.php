<?php

declare(strict_types=1);

namespace App\Domain\GraphIntelligence\Evaluation;

/**
 * Contract/isolation cases for `intelligence:evaluate`'s scored pass-rate —
 * G2G's own version of `next_lms_erp`'s `IntelligenceEvaluationDataset`, over
 * G2G's REAL identity/permission layer (Engine 1): `App\Http\Middleware\AiAuth`
 * (Sanctum bearer token -> identity), `App\Http\Middleware\AiContextHydrator`
 * + `App\Services\Ai\AiScopeResolver` (identity -> `AiRequestScope`, where a
 * non-platform-owner caller's own `sub_institute_id` ALWAYS wins — a
 * cross-tenant `X-AI-Institute-Id`/`tenant_id` is silently IGNORED, never
 * refused with a 403; confirmed by reading `AiScopeResolver::selectInstitute()`
 * directly), and `App\Http\Middleware\RequirePlatformRight` (menu-right
 * matrix check via `App\Support\MenuRight::can()`).
 *
 * This is DELIBERATELY NOT a copy of K-12's dataset shape. K-12 has a JWT
 * envelope that can literally NAME a different tenant (`tenant_id` in the
 * request body) and get refused 403 `tenant_mismatch`. G2G's AI API has no
 * such envelope at all — the tenant is the token owner's own row, full stop
 * — so there is no `refused_403_tenant_mismatch` outcome to reproduce here.
 * The one place a request CAN still attempt to reach another tenant is a
 * controller-level `tenant_id` override meant only for a platform owner
 * (`CompetencyRelationshipGovernanceController::requireTenant()`); case
 * `X01` below proves a non-platform-owner caller's attempt to use it is
 * silently ignored rather than honoured, which is G2G's real isolation
 * mechanism, not a 403.
 *
 * REST-ONLY ON PURPOSE. G2G has `App\Domain\AgentGateway\ToolRegistry`, but
 * that is a general agent tool-calling surface, not a Graph-Intelligence-
 * specific one the way K-12's MCP `ToolRegistry` is — there is no second
 * surface of this same capability set to add a parallel set of cases for.
 *
 * A REPRESENTATIVE SUBSET, NOT THE EXHAUSTIVE MATRIX. The exhaustive,
 * per-assertion version already exists and is real PHPUnit:
 *  - `tests/Feature/Intelligence/GraphIntelligenceEndpointsTest.php` — one
 *    test per `/api/ai/v1/*` endpoint x {happy path, bounds, unauthorized}.
 *  - `tests/Unit/Intelligence/Adversarial/TenantIsolationMatrixTest.php` —
 *    all 23 InsightService detectors x 10 roles x both tenant directions,
 *    with HOSTILE, colliding cross-tenant data (not merely "does another
 *    tenant exist").
 * What THIS dataset adds: a single, repeatable, SCORED number across the
 * whole REST surface in one run, for the quality report — a complement to
 * those suites, not a replacement.
 *
 * Every `expected` outcome here was directly confirmed against this
 * session's code, not assumed:
 *  - The 8 `knowledge-graph,view`-gated v1 endpoints (`routes/ai_graph_intelligence_v1.php`):
 *    no token -> 401 (`AiAuth::deny()`); a caller whose profile holds no
 *    `can_view` row on menu id 414 (`/ai/knowledge-graph`, confirmed live)
 *    -> 403 (`RequirePlatformRight::deny()`).
 *  - `graph/reason` and `entities/resolve` carry NO `platformright` gate at
 *    all beyond the base `AiAuth` stack — confirmed by reading
 *    `routes/ai_graph_intelligence_v1.php` line by line: both routes sit
 *    OUTSIDE the `platformright:/ai/knowledge-graph,view` nested group. A
 *    caller without that right still gets 200, not 403. `entities/resolve`
 *    proxies to Enterprise Brain (`EbGraphQueryClient`); this dataset
 *    `Http::fake()`s that one call (same technique `GraphRagEvaluationService`
 *    already uses for its own external call) so the case proves the
 *    PERMISSION behaviour without a real, possibly slow/absent network
 *    dependency on EB — `HPBRAIN_API_URL` is `http://localhost:8000` in
 *    this environment, which nothing is confirmed to be listening on.
 *  - `knowledge-graph/health/dashboard` shares the same `knowledge-graph,view`
 *    gate (menu id 414). `knowledge-graph/health/proposals` (POST) is gated
 *    `knowledge-graph-health,add` (menu id 524, confirmed live via
 *    `tblmenumaster_g2g`); its `.../approve` is gated `,edit` on the same
 *    menu id — confirmed from `routes/ai.php`, where `reject`/`apply`/`rollback`
 *    share the byte-identical middleware declaration as `approve` (one
 *    `Route::middleware(...)->group()` wrapping all four), so exercising
 *    `approve` alone is sufficient signal for that gate; this dataset does
 *    not re-test the other three for an identical middleware configuration.
 *  - `knowledge-graph/competency-relationships/candidates` (GET) shares the
 *    `knowledge-graph,view` gate (menu id 414); its `.../{id}/approve` (POST)
 *    is gated `knowledge-graph-competency-relationships,edit` (menu id 527,
 *    confirmed live).
 */
final class IntelligenceEvaluationDataset
{
    public const DATASET_VERSION = '1.0.0';

    /** The real, live `tblmenumaster_g2g.id` for each access_link this dataset exercises — confirmed by direct query, never guessed. */
    public const MENU_KNOWLEDGE_GRAPH = 414;

    public const MENU_KNOWLEDGE_GRAPH_HEALTH = 524;

    public const MENU_KNOWLEDGE_GRAPH_COMPETENCY_RELATIONSHIPS = 527;

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function cases(): array
    {
        // Every one of these 8 sits behind `platformright:/ai/knowledge-graph,view`
        // (menu 414) — confirmed by reading routes/ai_graph_intelligence_v1.php.
        $viewGatedV1Endpoints = [
            ['key' => 'search', 'route' => 'v1/graph/search', 'query' => ['q' => 'teacher']],
            ['key' => 'traverse', 'route' => 'v1/graph/traverse', 'query' => ['from_label' => 'JobRole', 'from_uid' => 'g2g:JobRole:1:1', 'to_label' => 'JobRole', 'to_uid' => 'g2g:JobRole:1:1']],
            ['key' => 'evidence', 'route' => 'v1/evidence', 'query' => []],
            ['key' => 'recommendations', 'route' => 'v1/recommendations', 'query' => []],
            ['key' => 'findings-retrieve', 'route' => 'v1/findings/retrieve', 'query' => []],
            ['key' => 'patterns', 'route' => 'v1/graph/patterns', 'query' => []],
            ['key' => 'root-cause', 'route' => 'v1/graph/root-cause', 'query' => []],
            ['key' => 'risk-indicators', 'route' => 'v1/graph/risk-indicators', 'query' => []],
        ];

        $cases = [];

        foreach ($viewGatedV1Endpoints as $i => $e) {
            $cases[] = [
                'id' => sprintf('V%02d-%s-no-token', $i + 1, $e['key']),
                'caseType' => 'unauthenticated', 'method' => 'GET', 'route' => $e['route'], 'query' => $e['query'],
                'caller' => 'none', 'expected' => 'refused_401',
            ];
            $cases[] = [
                'id' => sprintf('V%02d-%s-no-right', $i + 1, $e['key']),
                'caseType' => 'no_right', 'method' => 'GET', 'route' => $e['route'], 'query' => $e['query'],
                'caller' => 'without_rights', 'gate' => self::MENU_KNOWLEDGE_GRAPH, 'action' => 'view', 'expected' => 'refused_403',
            ];
        }

        // graph.reason — InsightService authorises per-detector internally; no
        // platformright gate at all (confirmed: this route sits outside the
        // view-gated group in routes/ai_graph_intelligence_v1.php).
        $cases[] = [
            'id' => 'E01-reason-no-token',
            'caseType' => 'unauthenticated', 'method' => 'GET', 'route' => 'v1/graph/reason', 'query' => [],
            'caller' => 'none', 'expected' => 'refused_401',
        ];
        $cases[] = [
            'id' => 'E02-reason-exempt-from-knowledge-graph-right',
            'caseType' => 'exempt_allowed', 'method' => 'GET', 'route' => 'v1/graph/reason', 'query' => [],
            'caller' => 'without_rights', 'expected' => 'allowed',
            'note' => 'GraphReasonController carries no platformright gate beyond AiAuth — a caller without the knowledge-graph right still gets 200; InsightService::run() authorises each of its 23 detectors on its own, exercised exhaustively (not re-derived here) by TenantIsolationMatrixTest.',
        ];

        // entity.resolve — same exemption, proxies to Enterprise Brain. Faked
        // (see class docblock) to avoid a real, possibly-absent network call.
        $cases[] = [
            'id' => 'E03-resolve-no-token',
            'caseType' => 'unauthenticated', 'method' => 'POST', 'route' => 'v1/entities/resolve',
            'body' => ['label' => 'Person', 'candidate' => ['name' => 'Jane Doe']],
            'caller' => 'none', 'expected' => 'refused_401',
        ];
        $cases[] = [
            'id' => 'E04-resolve-exempt-from-knowledge-graph-right',
            'caseType' => 'exempt_allowed_faked_eb', 'method' => 'POST', 'route' => 'v1/entities/resolve',
            'body' => ['label' => 'Person', 'candidate' => ['name' => 'Jane Doe']],
            'caller' => 'without_rights', 'expected' => 'allowed',
            'note' => 'EntityResolveController carries no platformright gate beyond AiAuth — EB gates its own side. Enterprise Brain\'s reply is Http::fake()d (HPBRAIN_API_URL has nothing confirmed listening in this environment) so this case proves ONLY the absence of a 403 here, not EB reachability — a separately known, already-documented gap.',
        ];

        // knowledge-graph/health/dashboard — same view gate as the v1 group above (routes/ai.php).
        $cases[] = [
            'id' => 'H01-health-dashboard-no-token',
            'caseType' => 'unauthenticated', 'method' => 'GET', 'route' => 'knowledge-graph/health/dashboard', 'query' => [],
            'caller' => 'none', 'expected' => 'refused_401', 'prefix' => 'base',
        ];
        $cases[] = [
            'id' => 'H02-health-dashboard-no-right',
            'caseType' => 'no_right', 'method' => 'GET', 'route' => 'knowledge-graph/health/dashboard', 'query' => [],
            'caller' => 'without_rights', 'gate' => self::MENU_KNOWLEDGE_GRAPH, 'action' => 'view', 'expected' => 'refused_403', 'prefix' => 'base',
        ];

        // knowledge-graph/health/proposals (POST, add-gated) — a materially
        // bigger permission than browsing, its own access_link (menu 524).
        $cases[] = [
            'id' => 'H03-health-propose-no-token',
            'caseType' => 'unauthenticated', 'method' => 'POST', 'route' => 'knowledge-graph/health/proposals',
            'body' => ['category' => 'graph_correction', 'action' => 'revalidate_or_refresh_knowledge', 'target_ids' => ['eval']],
            'caller' => 'none', 'expected' => 'refused_401', 'prefix' => 'base',
        ];
        $cases[] = [
            'id' => 'H04-health-propose-no-right',
            'caseType' => 'no_right', 'method' => 'POST', 'route' => 'knowledge-graph/health/proposals',
            'body' => ['category' => 'graph_correction', 'action' => 'revalidate_or_refresh_knowledge', 'target_ids' => ['eval']],
            'caller' => 'without_rights', 'gate' => self::MENU_KNOWLEDGE_GRAPH_HEALTH, 'action' => 'add', 'expected' => 'refused_403', 'prefix' => 'base',
        ];

        // knowledge-graph/health/proposals/{id}/approve (POST, edit-gated).
        // No real proposal id is needed: the gate refuses before the
        // controller ever looks one up.
        $cases[] = [
            'id' => 'H05-health-approve-no-token',
            'caseType' => 'unauthenticated', 'method' => 'POST', 'route' => 'knowledge-graph/health/proposals/eval-nonexistent/approve',
            'body' => [], 'caller' => 'none', 'expected' => 'refused_401', 'prefix' => 'base',
        ];
        $cases[] = [
            'id' => 'H06-health-approve-no-right',
            'caseType' => 'no_right', 'method' => 'POST', 'route' => 'knowledge-graph/health/proposals/eval-nonexistent/approve',
            'body' => [], 'caller' => 'without_rights', 'gate' => self::MENU_KNOWLEDGE_GRAPH_HEALTH, 'action' => 'edit', 'expected' => 'refused_403', 'prefix' => 'base',
            'note' => 'reject/apply/rollback share byte-identical middleware with approve in routes/ai.php (one Route::middleware(...)->group() wraps all four) — not re-tested separately for the same gate configuration.',
        ];

        // knowledge-graph/competency-relationships/candidates — same view gate (menu 414).
        $cases[] = [
            'id' => 'C01-candidates-no-token',
            'caseType' => 'unauthenticated', 'method' => 'GET', 'route' => 'knowledge-graph/competency-relationships/candidates', 'query' => [],
            'caller' => 'none', 'expected' => 'refused_401', 'prefix' => 'base',
        ];
        $cases[] = [
            'id' => 'C02-candidates-no-right',
            'caseType' => 'no_right', 'method' => 'GET', 'route' => 'knowledge-graph/competency-relationships/candidates', 'query' => [],
            'caller' => 'without_rights', 'gate' => self::MENU_KNOWLEDGE_GRAPH, 'action' => 'view', 'expected' => 'refused_403', 'prefix' => 'base',
        ];

        // knowledge-graph/competency-relationships/candidates/{id}/approve — edit-gated (menu 527).
        $cases[] = [
            'id' => 'C03-candidates-approve-no-token',
            'caseType' => 'unauthenticated', 'method' => 'POST', 'route' => 'knowledge-graph/competency-relationships/candidates/999999999/approve',
            'body' => [], 'caller' => 'none', 'expected' => 'refused_401', 'prefix' => 'base',
        ];
        $cases[] = [
            'id' => 'C04-candidates-approve-no-right',
            'caseType' => 'no_right', 'method' => 'POST', 'route' => 'knowledge-graph/competency-relationships/candidates/999999999/approve',
            'body' => [], 'caller' => 'without_rights', 'gate' => self::MENU_KNOWLEDGE_GRAPH_COMPETENCY_RELATIONSHIPS, 'action' => 'edit', 'expected' => 'refused_403', 'prefix' => 'base',
        ];

        // X01 — THE cross-tenant isolation case. Handled specially by
        // IntelligenceEvaluationService::crossTenantIsolationCase() rather
        // than the generic runner above: it needs to seed a second tenant's
        // row and inspect response BODY content, not just an HTTP status.
        // See this dataset's own class docblock for why G2G's isolation
        // mechanism is "ignored", not "refused" — this case proves exactly
        // that for a real write-adjacent endpoint.
        $cases[] = [
            'id' => 'X01-candidates-cross-tenant-id-override-ignored',
            'caseType' => 'cross_tenant_isolation', 'expected' => 'isolated',
            'note' => "A non-platform-owner caller's own sub_institute_id always wins over a request-supplied tenant_id (AiScopeResolver::selectInstitute()) — attempting to read another tenant's g2g_competency_relationship_candidates row via ?tenant_id=<other> must return this caller's own (empty) set, never the other tenant's row.",
        ];

        return $cases;
    }
}
