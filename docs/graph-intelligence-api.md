# Universal Graph Intelligence API — G2G's slice

The canonical contract (response shape, decided semantics) lives in `next_lms_erp/docs/intelligence-api/openapi.yaml`
and `mapping.md` §11 — this file does not restate it, only maps it onto this repo's real classes and routes.
See also `docs/graph-intelligence-mcp-tools.md` in this same `docs/` folder for the MCP-tool side (`g2gv0`).

## Routes

New, additive, versioned prefix `api/ai/v1` (`routes/ai_graph_intelligence_v1.php`, registered bare in
`bootstrap/app.php` beside `routes/ai.php`). Deliberately **not** `api/intelligence/*` — that prefix was
already live and unrelated (`routes/intelligence.php`, `IntelligenceController`, rule-based signal
detectors). The existing unversioned `/api/ai/*` surface is untouched.

| Capability | Route | Gate |
|---|---|---|
| `graph.search` | `GET /api/ai/v1/graph/search` | `platformright:/ai/knowledge-graph,view` |
| `graph.traverse` | `GET /api/ai/v1/graph/traverse` | `platformright:/ai/knowledge-graph,view` |
| `entity.resolve` | `POST /api/ai/v1/entities/resolve` | base `AiAuth` only — this is a proxy, Enterprise Brain gates its own side |
| `evidence.retrieve` | `GET /api/ai/v1/evidence` | `platformright:/ai/knowledge-graph,view` |
| `recommend` | `GET /api/ai/v1/recommendations` | `platformright:/ai/knowledge-graph,view` |

All five are read-only on this side (GET except `entities/resolve`, which takes a nested `candidate` object
that doesn't fit a query string). Request field names, by capability:

- `graph.search`: `q` (string), `labels[]` (optional), `limit` (optional, max 100, default 30).
- `graph.traverse`: `from_label`, `from_uid`, `to_label`, `to_uid` (all required), `max_depth` (optional,
  max 6), `relationship_types[]` (optional), `templated` (optional boolean — when true, validates against a
  known legal relationship template instead of an unconstrained walk).
- `entities/resolve`: `label` (required), `candidate: { name (required), external_id?, domain_context?, attributes? }`.
- `evidence`: `user_id?`, `competency_id?`, `kind?`, `limit?` (max 200, default 50).
- `recommendations`: `status?`, `limit?` (max 200, default 50).

## What each capability reuses

All five are thin wrappers over `App\Services\GraphIntelligence\GraphIntelligenceService` (new) — both these
REST controllers (`app/Http/Controllers/AI/V1/*`) and this repo's half of the cross-product flow call this
one class, so nothing is duplicated between them.

- **`search`/`traverse`** → `App\Domain\KnowledgeGraph\GraphModuleBrowser::search()`/`findPath()`/`findTemplatedPath()`
  — the same engine `GraphBrowserController`'s existing `/api/ai/knowledge-graph/*` routes already use. Always
  calls it with `$includeCrossReference = false`: this new surface never sees Enterprise Brain's 4
  cross-reference labels by default (the safe default, not a widening — a caller that needs them already has
  the existing routes, which enforce that gate explicitly).
- **`entities/resolve`** → `App\Services\Integrations\EbGraphQueryClient` (new), which mints a `CrossProductJwt`
  (`iss: 'G2G'`) and calls Enterprise Brain's `POST /api/v1/graph-intelligence/{tenantId}/entities/resolve`
  directly — the real resolver lives there, not in this repo.
- **`evidence`** → reads `competency_evidence` directly (there is no reader class yet; `EvidenceRecorder` is
  write-only). **This table has no native `confidence` column** — every item returns `confidence: null` and
  surfaces the real `verification` enum value in `explanation` instead. A known, real gap in this product,
  not papered over with an invented number.
- **`recommendations`** → `App\Domain\AI\Recommendations\RecommendationRepository`, the same resolver
  `RecommendationController` already reads from. Adds a deterministic `explanation`; changes nothing it
  already computes, including its real `confidence`.

## Required bug fix shipped alongside this contract

`GraphModuleBrowser::search()`/`findPath()` (and 4 sibling methods) used to leak `$exception->getMessage()`
raw into a `200` response on a Neo4j outage, with no `confidence`/`provenance` fields at all. Fixed by
porting the `graphFailure()` pattern `next_lms_erp`'s own copy of this class already used: the real message
goes to `Log::warning`; the response gets a safe `'graph_unavailable'` code and an `unavailable: true`
marker, which `GraphBrowserController`'s overridden `success()` (and this feature's own controllers) turn
into a `502`, never a `200`. Regression-tested in `tests/Unit/Graph/GraphModuleBrowserSearchSafetyTest.php`.

## Cross-product: calling Enterprise Brain

`EbGraphQueryClient` mirrors the existing `EbEnrichmentIngestClient`'s construction exactly: `CrossProductJwt::mint()`
(60s TTL, `iss: 'G2G'`), `Http::withToken(...)->acceptJson()->post(...)`, and the same `{ok, source, status,
data, error}` return shape — `ok: false` never leaks a raw exception message; the real one goes to the log.

## Tests

`tests/Unit/Graph/GraphModuleBrowserSearchSafetyTest.php` (3) and
`tests/Feature/Intelligence/GraphIntelligenceEndpointsTest.php` (20, happy-path/bounds/unauthorized per
endpoint). Full regression sample across everything that imports `GraphModuleBrowser`/`GraphBrowserController`:
157/157 passing, 0 regressions.
