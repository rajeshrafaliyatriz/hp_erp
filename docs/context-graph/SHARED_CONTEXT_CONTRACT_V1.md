# Shared Context Graph — Common Contract, v1

G2G's copy of the frozen contract shape `App\Domain\SharedContext\ContextObject`/`Rejected` implement.
Hand-copied per product (K-12: `next_lms_erp/docs/context-graph/`, Enterprise Brain:
`hpbrain_backend/docs/context-graph/`) — no shared package, no network boundary. JSON casing stays native
per product: G2G's `ContextObject::toArray()` returns snake_case.

## Field table (semantics frozen; field names below are the canonical camelCase form — G2G's `toArray()` uses snake_case)

| Field | Type | Required | Nullable | Notes |
|---|---|---|---|---|
| `contextSchemaVersion` | int | yes | no | frozen at `1` |
| `tenantId` | int | yes | no | server-resolved only (`AiRequestScope::selectedInstituteId`) |
| `userId` | int | yes | no | server-resolved only |
| `sessionId` | string | no | yes | |
| `taskId` | string | no | yes | |
| `intentHint` | string | no | yes | caller-supplied, descriptive only, never used for authorization |
| `role` | string | no | yes | native `App\Support\RoleKey` value |
| `roleCategory` | string | no | yes | normalized: `admin\|staff\|platform_admin`; `null` when unmapped — all 9 of `RoleKey::ALL` are mapped |
| `module` | string | no | yes | |
| `authorizationScope` | array | yes | no (`[]` when empty) | server-computed only — `AiRequestScope::toArray()` |
| `entityType` | string | no | yes | caller-supplied, re-authorized server-side before use |
| `entityId` | int | no | yes | caller-supplied, re-authorized server-side before use |
| `knowledgeRefs` | array of object | yes | no (`[]` when no entity) | never a copied subgraph — see shape below |
| `knowledgeGraphSource` | string or `"mixed"` | yes | yes | aggregate — **advisory only, never authoritative** |
| `situation` | string | no | yes | present only when honestly computed |
| `decisionId` | string | no | yes | |
| `decisionType` | string | no | yes | |
| `evidenceRefs` | array | yes | no (`[]`) | |
| `confidence` | float | no | yes | only when calibrated |
| `explanation` | string | no | yes | |
| `assemblyTimestamp` | string (ISO 8601) | yes | no | |
| `accessControlResult` | string | yes | no | e.g. `authorized` |
| `traceId` | string (UUID v4) | yes | no | fresh per call |

G2G has no `sourceRecordRefs`/`relevantConcepts`/`prerequisites` extensions — its 22 fields above are the
complete set.

## `knowledgeRefs[i]` shape (per-reference provenance)

| Field | Type | Notes |
|---|---|---|
| `entityKey` | string | (G2G's own key name for `entityType` inside a ref — kept as-is, matching the existing shipped shape) |
| `entityId` | int | |
| `tenantId` | int | |
| `source` | string | one of `neo4j_live \| not_synced \| graph_unavailable` — G2G has no SQL-projection fallback, so `sql_projection` never appears here (unlike EB) |
| `verified` | bool | `true` only if `source === 'neo4j_live'` |

## Aggregate `knowledgeGraphSource` rule

- `null` when `knowledgeRefs` is empty.
- The single shared value when every entry has the same `source`.
- `"mixed"` when they don't — and `"mixed"` must never be read as verified. A consumer that cares about a
  specific reference's provenance reads that reference's own `source`/`verified` field.

## `Rejected` vocabulary (frozen)

`unauthorized | ambiguous_scope | not_found` — constructor-validated (`InvalidArgumentException` on
anything else).

## Graph-read failure handling (frozen rule, all three products)

A thrown exception from `GraphModuleBrowser::nodeDetail()` (connection/query error) is never silently
presented as an empty, successful result — it's tagged `graph_unavailable`. A clean call that returns
`node: null` is tagged `not_synced`. These two states were previously indistinguishable in
`KgAnchorResolver::lookupAnchor()`'s reason string; they no longer are.

## Tenant isolation (G2G-specific notes)

`ContextAssembler::resolveEntity()` and `KgAnchorResolver::resolveForSignal()` now carry the tenant
predicate directly in their SQL queries (not only a PHP comparison afterward) for non-platform-owner
callers — a platform owner's query stays fetch-then-compare, since "any tenant" cannot be a single SQL
predicate. `historyFor()` takes an explicit `$tenantId` parameter and verifies the recommendation belongs
to that tenant via `RecommendationRepository::find()` before reading any `ai_audit_logs` row — that table
has no tenant column of its own.

## `RecommendationController::decide()` — logging only, not authorization

`decide()` (invoked by `approve()`/`reject()`/`defer()`) resolves a `ContextObject` and stamps
`role`/`role_category`/`trace_id` onto the existing audit payload. **This is observability, not security.**
It does not gate, block, or authorize any decision. Do not describe this endpoint as role-secure or
access-controlled until a separately-approved enforcement policy exists.

## Fail-closed rule for any Graph RAG-shaped consumer

- `Rejected::UNAUTHORIZED` → reject the entity-specific request outright; never fall back to a broader
  retrieval as a substitute answer.
- `Rejected::AMBIGUOUS_SCOPE` → reject with a clarification request; same rule.
- `Rejected::NOT_FOUND` → the entity genuinely doesn't exist; general, non-entity-specific retrieval may
  proceed (the same baseline as when no entity was named at all).
- No entity supplied at all → existing behavior, completely unaffected.

## Caching (deferred)

No caching exists anywhere in this layer. If ever added: `authorizationScope`/`role`/`roleCategory` must
never be cached — always resolved fresh from the current request's verified identity.
