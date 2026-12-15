<?php

namespace App\Domain\SharedContext;

use App\Domain\AI\Recommendations\RecommendationRepository;
use App\Services\Ai\AiRequestScope;
use App\Services\Ai\KgAnchorResolver;
use App\Services\Events\EventRecorder;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * G2G's one implementation of `ContextAssemblyContract`
 * (`CONTEXT_LAYER_DESIGN.md` §2's G2G row): a wrapper over
 * `AiContextHydrator`/`AiScopeResolver`'s already-resolved output, scoped —
 * per that section's own note — to the same `/api/ai/*` route group those
 * run on. Nothing it calls is modified; it only composes existing,
 * unmodified services:
 *
 *   - `App\Services\Ai\AiRequestScope` — identity and tenant. The ONLY
 *     source for `tenantId`/`userId`/role in the returned `ContextObject`.
 *     Never read from the raw `$scope` array a caller could shape — see
 *     `assemble()`'s first check.
 *   - `App\Domain\AI\Recommendations\RecommendationRepository::explain()` —
 *     decision/evidence context when `$scope['task_id']` names a
 *     recommendation. Called, not reimplemented.
 *   - `App\Services\Ai\KgAnchorResolver` — the knowledge-graph anchor for a
 *     `Person`/`Department` named by `$scope['entity_type']`/`entity_id'`,
 *     via the exact rule `ContextGraphController` already uses for its own
 *     signal-based anchor (extracted there, reused here).
 *   - `App\Support\RoleKey` — the native role_key, plus a `platform_owners`
 *     check, for `role`/`roleCategory`.
 *
 * SECURITY MODEL (`SHARED_CONTEXT_MODEL.md` §6): the tenant check happens
 * INSIDE assembly, not assumed from the caller, and a cross-tenant or
 * unresolvable entity degrades to a `Rejected` — never a partial object —
 * before any Neo4j call is made. An entity existing in a different tenant
 * and an entity not existing at all are told apart only internally (as
 * distinct `Rejected` reasons for this class's own tests); the point of the
 * check itself is identical either way: nothing about another tenant's data
 * is observable through this endpoint.
 */
final class ContextAssembler implements ContextAssemblyContract
{
    public const SCOPE_KEY = 'ai_request_scope';

    /** Person/Department: the only two entity types this assembler resolves, each with its own tenant-bearing SQL table. */
    private const SUPPORTED_ENTITY_TYPES = [
        'Person' => ['tbluser', 'id', 'sub_institute_id'],
        'Department' => ['hrms_departments', 'id', 'sub_institute_id'],
    ];

    public function __construct(
        private readonly RecommendationRepository $recommendations,
        private readonly KgAnchorResolver $kgAnchorResolver,
        private readonly EventRecorder $events,
    ) {
    }

    public function assemble(array $scope, array $hints = []): ContextObject|Rejected
    {
        $requestScope = $scope[self::SCOPE_KEY] ?? null;

        if (! $requestScope instanceof AiRequestScope) {
            // A programming-contract violation, not a caller-facing failure:
            // every route that reaches this class does so through
            // `AiController::scope($request)`, exactly as `AiContextHydrator`
            // guarantees for every other AI controller. Raising loudly here
            // is what stops a future call site quietly building a scope from
            // request input instead.
            throw new InvalidArgumentException(
                "ContextAssembler::assemble() requires scope['" . self::SCOPE_KEY . "'] to be a resolved AiRequestScope — "
                . 'identity is never read from raw scope values.'
            );
        }

        $tenantId = $requestScope->selectedInstituteId;
        $userId = $requestScope->userId;

        $entityType = $this->stringOrNull($scope['entity_type'] ?? null);
        $entityIdRaw = $scope['entity_id'] ?? null;
        $hasEntityId = $entityIdRaw !== null && $entityIdRaw !== '';

        if (($entityType !== null) !== $hasEntityId) {
            return new Rejected(Rejected::AMBIGUOUS_SCOPE);
        }

        $resolvedEntityType = null;
        $resolvedEntityId = null;
        $knowledgeRefs = [];
        $situation = null;

        if ($entityType !== null) {
            $resolution = $this->resolveEntity($entityType, $entityIdRaw, $requestScope);

            if ($resolution instanceof Rejected) {
                return $resolution;
            }

            [$resolvedEntityType, $resolvedEntityId, $knowledgeRefs, $situation] = $resolution;
        }

        $taskId = $this->stringOrNull($scope['task_id'] ?? null);
        [$decisionId, $decisionType, $evidenceRefs, $confidence, $explanation] = $this->resolveDecision($taskId, $tenantId);

        $roleKey = RoleKey::forUserId($userId) ?? $requestScope->role;

        $context = new ContextObject(
            contextSchemaVersion: 1,
            tenantId: $tenantId,
            userId: $userId,
            sessionId: $this->stringOrNull($scope['session_id'] ?? null),
            taskId: $taskId,
            intentHint: $this->stringOrNull($scope['intent_hint'] ?? null),
            role: $roleKey,
            roleCategory: $this->roleCategoryFor($roleKey, $requestScope->isPlatformOwner),
            module: $this->stringOrNull($scope['module'] ?? null),
            authorizationScope: $requestScope->toArray(),
            entityType: $resolvedEntityType,
            entityId: $resolvedEntityId,
            knowledgeRefs: $knowledgeRefs,
            knowledgeGraphSource: $this->aggregateKnowledgeGraphSource($knowledgeRefs),
            situation: $situation,
            decisionId: $decisionId,
            decisionType: $decisionType,
            evidenceRefs: $evidenceRefs,
            confidence: $confidence,
            explanation: $explanation,
            traceId: (string) Str::uuid(),
            assemblyTimestamp: now()->toIso8601String(),
            accessControlResult: 'authorized',
        );

        $this->recordAssembled($context);

        return $context;
    }

    /**
     * Thin pass-through to G2G's own decision-history record for a
     * recommendation — the same `ai_audit_logs` rows
     * `ContextGraphController::decisionHistory()` reads, in the same shape.
     * No business logic of its own: it reads what
     * `RecommendationController::decide()` already wrote.
     *
     * TENANT-GATED BEFORE THE `ai_audit_logs` READ. That table has no tenant
     * column to filter by directly, so this verifies the recommendation
     * itself belongs to `$tenantId` first (`RecommendationRepository::find()`
     * returns null otherwise) and returns `[]` without reading
     * `ai_audit_logs` at all if it doesn't — the same safe call-order
     * `ContextGraphController::show()` already uses (it calls `explain()`,
     * itself gated by `find()`, before its own `decisionHistory()` read).
     *
     * @return array<int, array<string, mixed>>
     */
    public function historyFor(string $decisionId, int $tenantId): array
    {
        if ($this->recommendations->find($decisionId, $tenantId) === null) {
            return [];
        }

        return DB::table('ai_audit_logs')
            ->where('event_type', 'like', 'ai.recommendation.%')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.recommendation_id')) = ?", [$decisionId])
            ->orderBy('created_at')
            ->get(['event_type', 'actor_id', 'message', 'payload', 'created_at'])
            ->map(function ($row) {
                $payload = json_decode((string) $row->payload, true) ?: [];

                return [
                    'decision' => str_replace('ai.recommendation.', '', (string) $row->event_type),
                    'by' => $row->actor_id,
                    'at' => (string) $row->created_at,
                    'message' => $row->message,
                    'from' => $payload['from'] ?? null,
                    'to' => $payload['to'] ?? null,
                    'note' => $payload['note'] ?? null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Resolves `entity_type`/`entity_id` to a tenant-authorized SQL row,
     * then (only once authorized) asks `KgAnchorResolver` for the same kind
     * of anchor `ContextGraphController` already resolves for a signal.
     *
     * The SQL tenant check runs FIRST and alone decides `unauthorized`/
     * `not_found` — the Neo4j-touching call that follows only ever runs for
     * an already-authorized caller, which is what makes "403 before any
     * Neo4j call" true here the same way it's true for the existing EB
     * graph-authorization gate.
     *
     * TENANT PREDICATE IS NOW IN THE SQL ITSELF (defense in depth), for a
     * non-platform-owner caller — not only the PHP comparison. Because a
     * tenant-scoped query returns null for BOTH "doesn't exist anywhere" and
     * "exists, for another tenant", a second, unscoped `exists()` check (no
     * data read, just a boolean) runs ONLY when the first query finds
     * nothing, solely to preserve the existing `unauthorized`-vs-`not_found`
     * distinction this class's own tests already rely on. A platform owner
     * may act on any tenant — "any tenant" cannot be expressed as a single
     * SQL predicate — so that path stays a plain fetch-then-compare.
     *
     * @return array{0: string, 1: int|string, 2: array<int, array<string, mixed>>, 3: ?string}|Rejected
     */
    private function resolveEntity(string $entityType, mixed $entityId, AiRequestScope $scope): array|Rejected
    {
        if (! isset(self::SUPPORTED_ENTITY_TYPES[$entityType])) {
            return new Rejected(Rejected::NOT_FOUND);
        }

        [$table, $pk, $tenantColumn] = self::SUPPORTED_ENTITY_TYPES[$entityType];

        if ($scope->isPlatformOwner) {
            $row = DB::table($table)->where($pk, $entityId)->first([$pk, $tenantColumn]);

            if ($row === null) {
                return new Rejected(Rejected::NOT_FOUND);
            }

            $resolvedEntityId = (int) $row->{$pk};
            $resolvedTenant = (int) $row->{$tenantColumn};
        } else {
            $row = DB::table($table)
                ->where($pk, $entityId)
                ->where($tenantColumn, $scope->selectedInstituteId)
                ->first([$pk, $tenantColumn]);

            if ($row === null) {
                $existsElsewhere = DB::table($table)->where($pk, $entityId)->exists();

                return new Rejected($existsElsewhere ? Rejected::UNAUTHORIZED : Rejected::NOT_FOUND);
            }

            $resolvedEntityId = (int) $row->{$pk};
            $resolvedTenant = $scope->selectedInstituteId;
        }

        [$kgContext, $kgReason, $kgSource] = $this->kgAnchorResolver->resolveForEntity($entityType, $resolvedEntityId, $resolvedTenant);

        // Never a copied subgraph (SHARED_CONTEXT_MODEL.md §2.4) — only a
        // reference, carrying its own provenance. Always one entry once an
        // entity was actually looked up — even on degrade — so a consumer
        // can tell "we tried and it's unavailable/not synced" apart from
        // "no entity was named at all" (empty knowledge_refs).
        $knowledgeRefs = [[
            'entity_key' => $entityType,
            'entity_id' => $resolvedEntityId,
            'tenant_id' => $resolvedTenant,
            'source' => $kgSource,
            'verified' => $kgSource === 'neo4j_live',
        ]];

        $situation = $kgReason ?? sprintf(
            '%s #%s is present in the knowledge graph with %d relationship(s).',
            $entityType,
            (string) $resolvedEntityId,
            count($kgContext['relationships'] ?? [])
        );

        return [$entityType, $resolvedEntityId, $knowledgeRefs, $situation];
    }

    /**
     * Decision context from `RecommendationRepository::explain()` — called,
     * not duplicated. A `task_id` that does not name a recommendation this
     * tenant can see is not an assembly error: `explain()`/`find()` already
     * return null for it silently (the same "return no entity, not a
     * partial/best-guess one" rule `CONTEXT_LAYER_DESIGN.md` §2 asks for),
     * so this just leaves the decision fields unset rather than rejecting
     * the whole context — an entity-only scope with an unrelated/garbage
     * task_id is still a valid sparse context.
     *
     * @return array{0: ?string, 1: ?string, 2: array<int, array<string, mixed>>, 3: ?float, 4: ?string}
     */
    private function resolveDecision(?string $taskId, int $tenantId): array
    {
        if ($taskId === null) {
            return [null, null, [], null, null];
        }

        $chain = $this->recommendations->explain($taskId, $tenantId);
        $recommendation = $chain['recommendation'];

        if ($recommendation === null) {
            return [null, null, [], null, null];
        }

        return [
            $recommendation['id'],
            $this->stringOrNull($recommendation['category'] ?? null),
            $chain['evidence'],
            $recommendation['confidence'],
            $this->stringOrNull($recommendation['description'] ?? null),
        ];
    }

    private function roleCategoryFor(?string $roleKey, bool $isPlatformOwner): ?string
    {
        if ($isPlatformOwner) {
            return 'platform_admin';
        }

        return match ($roleKey) {
            'administrator', 'executive' => 'admin',
            'hr_manager', 'hr_executive', 'reporting_manager', 'department_head', 'employee', 'auditor', 'recruiter' => 'staff',
            default => null,
        };
    }

    /**
     * The single value every `knowledge_refs` entry shares, or `'mixed'`
     * when they don't. `'mixed'` must never be read as verified — see
     * `ContextObject::$knowledgeGraphSource`'s docblock.
     *
     * @param  array<int, array{source: string}>  $knowledgeRefs
     */
    private function aggregateKnowledgeGraphSource(array $knowledgeRefs): ?string
    {
        if ($knowledgeRefs === []) {
            return null;
        }

        $sources = array_values(array_unique(array_column($knowledgeRefs, 'source')));

        return count($sources) === 1 ? $sources[0] : 'mixed';
    }

    /**
     * Writes the one new, genuinely-additive event this initiative
     * introduces — `context.assembled` — as an ordinary `g2g_event` row via
     * the existing `EventRecorder`, reusing `correlation_id` for the trace
     * id. Deliberately NOT registered in `EventCatalogue::SHIPPED`:
     * `EventRecorder::record()` does not require catalogue membership, and
     * this is additive telemetry about the assembly itself, not a derived
     * read being turned into an event — the exact anti-pattern
     * `G2G_IMPLEMENTATION.md` documents this codebase's own architects
     * already rejected for recomputed values.
     *
     * Best-effort: a failure to log the assembly must never fail the
     * assembly itself (`CONTEXT_LAYER_DESIGN.md` §6's "SQL remains
     * authoritative when a secondary concern is unavailable" rule, applied
     * here to this secondary write rather than to graph retrieval).
     */
    private function recordAssembled(ContextObject $context): void
    {
        try {
            $this->events->record(
                type: 'context.assembled',
                subInstituteId: $context->tenantId,
                entityType: $context->entityType ?? 'ContextObject',
                entityId: is_numeric($context->entityId) ? (int) $context->entityId : null,
                actorId: $context->userId,
                payload: [
                    'trace_id' => $context->traceId,
                    'task_id' => $context->taskId,
                    'entity_type' => $context->entityType,
                    'entity_id' => $context->entityId,
                    'module' => $context->module,
                    'role' => $context->role,
                    'role_category' => $context->roleCategory,
                    'decision_id' => $context->decisionId,
                ],
                correlationId: $context->traceId,
            );
        } catch (Throwable) {
            // Optional, additive telemetry only — see this method's docblock.
        }
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
