<?php

declare(strict_types=1);

namespace App\Domain\GraphIntelligence\Evaluation;

use App\Domain\AI\Recommendations\RecommendationRepository;
use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Domain\GraphHealth\Evaluation\GraphHealthEvaluationService;
use App\Domain\GraphRag\Evaluation\GraphRagEvaluationService;
use App\Domain\Intelligence\Findings\FindingComposer;
use App\Models\auth\tbluserModel;
use App\Services\Ai\AiRequestScope;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Runs `IntelligenceEvaluationDataset::cases()` against the REAL, unmodified
 * G2G Graph Intelligence stack — never a reimplementation of any of it — and
 * collects live metrics from real, already-existing data.
 *
 * TWO SIBLING EVALUATORS ARE REUSED, NOT DUPLICATED: `graphrag:evaluate`
 * (Engine 2 — `App\Domain\GraphRag\Evaluation\GraphRagEvaluationService`) and
 * `graph-health:evaluate` (Engine 6 —
 * `App\Domain\GraphHealth\Evaluation\GraphHealthEvaluationService`) are both
 * called directly from `reuseSiblingEvaluators()`. Both are self-contained
 * and already proven safe to run inside a production process: GraphRag's own
 * docblock documents that it opens and tears down its OWN throwaway SQLite
 * `:memory:` connection (never the configured application database);
 * GraphHealth's own docblock documents that every case constructs a fresh,
 * in-memory-mode `GraphChangeGovernanceService` (no repository/writer
 * injected), so neither call touches a real table. This mirrors exactly what
 * the task that produced this class asked for: "Engine 8 ... should probably
 * read/reuse signals from this existing evaluator rather than duplicating it
 * wholesale."
 */
final class IntelligenceEvaluationService
{
    /** Real, live `tblgroupwise_rights_g2g` grant set for the "full rights" fixture identity. [[menu_id, action], ...] */
    private const FULL_RIGHTS = [
        [IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH, 'view'],
        [IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH_HEALTH, 'add'],
        [IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH_HEALTH, 'edit'],
        [IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH_COMPETENCY_RELATIONSHIPS, 'edit'],
    ];

    /**
     * @param  array<int, array<string, mixed>>  $cases
     * @return array{dataset_version: string, cases: array<int, array<string, mixed>>, aggregate: array<string, mixed>}
     */
    public function runContract(array $cases, int $primaryTenantId, int $secondaryTenantId): array
    {
        $withRightsToken = $this->createFixtureIdentity($primaryTenantId, self::FULL_RIGHTS);
        $withoutRightsToken = $this->createFixtureIdentity($primaryTenantId, []);

        $results = [];

        foreach ($cases as $case) {
            $results[] = $case['caseType'] === 'cross_tenant_isolation'
                ? $this->crossTenantIsolationCase($case, $secondaryTenantId, $withRightsToken)
                : $this->runGenericCase($case, $withoutRightsToken);
        }

        $n = count($results);
        $passed = count(array_filter($results, static fn (array $r): bool => $r['passed']));

        return [
            'dataset_version' => IntelligenceEvaluationDataset::DATASET_VERSION,
            'cases' => $results,
            'aggregate' => ['total_cases' => $n, 'pass_rate' => $n > 0 ? round($passed / $n, 4) : null],
        ];
    }

    // ------------------------------------------------------------ fixture identities

    /**
     * A real `tbluser` + `tbluserprofilemaster` + (optionally) `tblgroupwise_rights_g2g`
     * row, plus a real Sanctum token for it — exactly the rows `AiAuth`/
     * `RequirePlatformRight` read for a genuine caller, at a tenant id
     * (`$tenantId`) comfortably outside any real `sub_institute_id` (confirmed
     * live: the real max is 99610; the command passes 900001/900002).
     *
     * @param  array<int, array{0: int, 1: string}>  $rights  [menu_id, action] pairs to grant; empty = no rights at all.
     */
    private function createFixtureIdentity(int $tenantId, array $rights): string
    {
        $profileId = DB::table('tbluserprofilemaster')->insertGetId([
            'name' => 'intelligence-eval-fixture',
            'sub_institute_id' => $tenantId,
            'status' => 1,
        ]);

        $byMenu = [];
        foreach ($rights as [$menuId, $action]) {
            $byMenu[$menuId]['can_' . $action] = 1;
        }
        foreach ($byMenu as $menuId => $flags) {
            DB::table('tblgroupwise_rights_g2g')->insert(array_merge([
                'menu_id' => $menuId, 'profile_id' => $profileId, 'sub_institute_id' => $tenantId,
                'can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0,
                'created_at' => now(),
            ], $flags));
        }

        $userId = DB::table('tbluser')->insertGetId([
            'user_name' => 'intelligence-eval-' . uniqid('', true),
            'email' => 'intelligence-eval-' . uniqid('', true) . '@example.invalid',
            'password' => bcrypt('intelligence-evaluate-fixture'),
            'sub_institute_id' => $tenantId,
            'user_profile_id' => $profileId,
            'status' => 1,
        ]);

        return tbluserModel::find($userId)->createToken('intelligence-evaluate')->plainTextToken;
    }

    // ------------------------------------------------------------ generic REST cases

    /** @param  array<string, mixed>  $case */
    private function runGenericCase(array $case, string $withoutRightsToken): array
    {
        $token = match ($case['caller']) {
            'none' => null,
            'without_rights' => $withoutRightsToken,
            default => null,
        };

        // E04 — fake Enterprise Brain's reply so this case never depends on a
        // real network call to HPBRAIN_API_URL (see dataset docblock).
        // DELIBERATELY SCOPED TO THE EB HOST, NEVER A BARE '*': `Http::fake()`
        // ACCUMULATES registered stubs across calls rather than replacing
        // them (the exact gotcha `GraphRagEvaluationService`'s own docblock
        // documents for its per-case Gemini fake) — `IntelligenceEvaluateCommand`
        // also calls `GraphRagEvaluationService::evaluate()` later in this
        // same process (`reuseSiblingEvaluators()`), which registers its OWN
        // `'*' => ...` fake for Gemini. A bare `'*'` here would have matched
        // (and silently corrupted) every one of ITS requests too — confirmed
        // live: standalone `graphrag:evaluate` scores 10/10, but scored only
        // 4/10 when this fake was a bare `'*'` registered earlier in the same
        // process. Matching only the configured EB host leaves every other
        // host's fake (including GraphRag's later, broader one) to fall
        // through to its own stub untouched.
        if ($case['caseType'] === 'exempt_allowed_faked_eb') {
            $ebHostPattern = rtrim((string) config('cross_product.eb_base_url', ''), '/') . '/*';
            Http::fake([$ebHostPattern => Http::response(['resolved' => false, 'confidence' => null, 'match' => null], 200)]);
        }

        $method = $case['method'];
        $uri = $this->uri($case['route']);
        $payload = $method === 'GET' ? ($case['query'] ?? []) : ($case['body'] ?? []);

        $http = $this->dispatch($method, $uri, $payload, $token);

        $actual = match (true) {
            $http['status'] === 401 => 'refused_401',
            $http['status'] === 403 => 'refused_403',
            $http['status'] >= 200 && $http['status'] < 300 => 'allowed',
            default => 'http_' . $http['status'],
        };

        return [
            'id' => $case['id'],
            'surface' => 'rest',
            'expected' => $case['expected'],
            'actual' => $actual,
            'passed' => $actual === $case['expected'],
            'note' => $case['note'] ?? null,
        ];
    }

    /**
     * X01 — see `IntelligenceEvaluationDataset`'s own docblock for why this
     * is scored on response BODY content (did another tenant's row come
     * back?), not merely an HTTP status: G2G's isolation mechanism for a
     * non-platform-owner caller is "the request's tenant_id is ignored",
     * never "refused".
     *
     * @param  array<string, mixed>  $case
     */
    private function crossTenantIsolationCase(array $case, int $secondaryTenantId, string $withRightsToken): array
    {
        $secondaryCandidateId = DB::table('g2g_competency_relationship_candidates')->insertGetId([
            'sub_institute_id' => $secondaryTenantId,
            'source_label' => 'JobRole',
            'source_uid' => 'g2g:JobRole:' . $secondaryTenantId . ':1',
            'target_label' => 'Competency',
            'target_uid' => 'g2g:Competency:' . $secondaryTenantId . ':1',
            'relationship_type' => 'REQUIRES_COMPETENCY',
            'status' => 'PENDING_APPROVAL',
            'confidence' => 0.9,
            'evidence' => json_encode([['signal' => 'intelligence-evaluate-fixture']]),
            'discovery_method' => 'intelligence-evaluate-fixture',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $http = $this->dispatch(
            'GET',
            $this->uri('knowledge-graph/competency-relationships/candidates'),
            ['tenant_id' => $secondaryTenantId],
            $withRightsToken
        );

        $returnedIds = array_map(
            static fn (array $row): int => (int) ($row['id'] ?? 0),
            (array) ($http['json']['data']['candidates'] ?? [])
        );

        $leaked = in_array($secondaryCandidateId, $returnedIds, true);

        return [
            'id' => $case['id'],
            'surface' => 'rest',
            'expected' => $case['expected'],
            'actual' => $leaked ? 'leaked' : 'isolated',
            'passed' => ! $leaked,
            'note' => $case['note'] ?? null,
        ];
    }

    private function uri(string $route): string
    {
        return '/' . trim((string) config('ai.route_prefix', 'api/ai'), '/') . '/' . ltrim($route, '/');
    }

    /** @param  array<string, mixed>  $payload @return array{status: int, json: array<string, mixed>} */
    private function dispatch(string $method, string $uri, array $payload, ?string $token): array
    {
        $this->ensureRouteControllerIsNeverCachedAcrossDispatches();

        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        $request = $method === 'GET'
            ? Request::create($uri, 'GET', $payload, [], [], $server)
            : Request::create($uri, $method, [], [], [], $server, (string) json_encode($payload));

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return [
            'status' => $response->getStatusCode(),
            'json' => (array) (json_decode((string) $response->getContent(), true) ?? []),
        ];
    }

    private static bool $routeControllerResetRegistered = false;

    /**
     * Same reset `GraphRagEvaluationService`/K-12's own
     * `IntelligenceEvaluationService` already document in full: a Laravel
     * Route memoizes its resolved controller instance on the route object
     * for the life of the process, which is wrong for a harness that
     * dispatches several logical "requests" through one booted kernel within
     * a single artisan command.
     */
    private function ensureRouteControllerIsNeverCachedAcrossDispatches(): void
    {
        if (self::$routeControllerResetRegistered) {
            return;
        }

        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            (function (): void {
                $this->controller = null;
            })->call($event->route);
        });

        self::$routeControllerResetRegistered = true;
    }

    // ------------------------------------------------------------ reused sibling evaluators (Engines 2 and 6)

    /**
     * @return array{evidence_rag_pass_rate: ?float, graph_health_pass_rate: ?float}
     */
    public function reuseSiblingEvaluators(int $fixtureTenantId): array
    {
        $metrics = [];

        try {
            $report = app(GraphRagEvaluationService::class)->evaluate($fixtureTenantId);
            $metrics['evidence_rag_pass_rate'] = $report['aggregate']['pass_rate'] ?? null;
        } catch (Throwable) {
            $metrics['evidence_rag_pass_rate'] = null;
        }

        try {
            $report = app(GraphHealthEvaluationService::class)->evaluate();
            $metrics['graph_health_pass_rate'] = $report['aggregate']['pass_rate'] ?? null;
        } catch (Throwable) {
            $metrics['graph_health_pass_rate'] = null;
        }

        return $metrics;
    }

    // ------------------------------------------------------------ live metrics (requirement 1)

    /**
     * Metrics measurable TODAY from real data, read-only, no fixtures, no
     * transaction. A metric this environment genuinely cannot measure right
     * now (confirmed, not guessed) is simply absent from the returned array
     * — `QualityBaseline::compare()` reports those as `not_measurable`,
     * never a fabricated 0 or 100%.
     *
     * @return array<string, float>
     */
    public function collectLive(int $tenantId): array
    {
        $metrics = [];

        $recommendationRate = $this->contextGraphExplainableRecommendationRate($tenantId);
        if ($recommendationRate !== null) {
            $metrics['context_graph.explainable_recommendation_rate'] = $recommendationRate;
        }

        $backlog = $this->relationshipCandidateBacklog($tenantId);
        if ($backlog !== null) {
            $metrics['relationship.candidate_review_backlog'] = $backlog;
        }

        $qualityScore = $this->graphHealthOverallQualityScore($tenantId);
        if ($qualityScore !== null) {
            $metrics['graph_health.overall_quality_score'] = $qualityScore;
        }

        $metrics = array_merge($metrics, $this->findingsMetrics($tenantId));

        return $metrics;
    }

    /**
     * Engine 1 (Context Graph) — of this tenant's real `hpbrain_recommendations`
     * rows, the fraction `RecommendationRepository::explain()` can actually
     * walk to a reasoning step (never a fabricated 100%: a row whose
     * `reasoning_step_id` resolves to nothing reports `reasoning === null`
     * and is honestly counted against the rate).
     */
    private function contextGraphExplainableRecommendationRate(int $tenantId): ?float
    {
        if (! Schema::hasTable('hpbrain_recommendations')) {
            return null;
        }

        $ids = DB::table('hpbrain_recommendations')->where('tenant_id', (string) $tenantId)->pluck('id');
        if ($ids->isEmpty()) {
            return null;
        }

        $repository = app(RecommendationRepository::class);
        $explainable = 0;

        foreach ($ids as $id) {
            $chain = $repository->explain((string) $id, $tenantId);
            if ($chain['recommendation'] !== null && $chain['reasoning'] !== null) {
                $explainable++;
            }
        }

        return round($explainable / $ids->count(), 4);
    }

    /**
     * Engine 5 (Relationship Discovery) — the real, currently-pending review
     * queue size for this tenant. `relationship.candidate_approval_rate`
     * (approved / (approved+rejected)) is deliberately NOT computed here: see
     * its own `unblock_action` in `QualityBaseline::METRICS` — 0 of today's
     * real candidates have ever been reviewed, so that ratio is 0/0, not 0%.
     */
    private function relationshipCandidateBacklog(int $tenantId): ?float
    {
        if (! Schema::hasTable('g2g_competency_relationship_candidates')) {
            return null;
        }

        return (float) DB::table('g2g_competency_relationship_candidates')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 'PENDING_APPROVAL')
            ->count();
    }

    /**
     * Engine 6 (Graph Health Monitoring) — a REAL scan attempt via the
     * unmodified `GraphHealthDashboardService`. Returns null (never a
     * fabricated score) whenever the dashboard itself reports the scan
     * unavailable — see this class's own docblock: that is this
     * environment's honest current state (Neo4j at dev.triz.co.in:7687
     * confirmed unreachable), not a defect in this metric's mechanism.
     */
    private function graphHealthOverallQualityScore(int $tenantId): ?float
    {
        try {
            $dashboard = app(GraphHealthDashboardService::class)->buildDashboardForTenant($tenantId);
        } catch (Throwable) {
            return null;
        }

        $score = $dashboard['overall']['quality']['overall_score'] ?? null;

        return is_numeric($score) ? (float) $score : null;
    }

    /**
     * Engine 7 (Graph Reasoning / Findings) — the real `FindingComposer`
     * composite (5 registered sources), run for one real tenant with an
     * admin-shaped scope (userId 0 is a sentinel for "no individual caller",
     * never written anywhere; `FindingComposer` itself never reads it).
     *
     * @return array<string, float>
     */
    private function findingsMetrics(int $tenantId): array
    {
        $scope = new AiRequestScope(
            userId: 0,
            role: 'admin',
            selectedInstituteId: $tenantId,
            allowedInstituteIds: [$tenantId],
            userProfileId: null,
            clientId: null,
            isAdmin: true,
            isPlatformOwner: false,
        );

        try {
            $result = app(FindingComposer::class)->compose([], [], $scope);
        } catch (Throwable) {
            return [];
        }

        $sources = $result['sources'];
        if ($sources === []) {
            return [];
        }

        $errored = count(array_filter($sources, static fn (array $s): bool => $s['state'] === 'error'));
        $metrics = ['findings.source_error_rate' => round($errored / count($sources), 4)];

        $findings = $result['findings'];
        $undetermined = $result['undetermined'];
        $decidable = count($findings) + count($undetermined);

        if ($decidable > 0) {
            $metrics['findings.undetermined_rate'] = round(count($undetermined) / $decidable, 4);
        }

        if ($findings !== []) {
            $validatedFacts = count(array_filter(
                $findings,
                static fn ($f): bool => $f->classification === \App\Domain\Intelligence\Findings\FindingVocabulary::VALIDATED_FACT
            ));
            $metrics['findings.validated_fact_rate'] = round($validatedFacts / count($findings), 4);
        }

        return $metrics;
    }
}
