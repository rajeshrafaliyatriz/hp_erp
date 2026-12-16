# Dependency Gaps — G2G

Honest statuses only — nothing here is marked COMPLETE without code, test, and (where applicable) live-HTTP evidence.

## What is genuinely COMPLETE

- Shared Evidence Contract (`RagEvidenceItem`/`RagEvidenceResult`/`RagEvidenceConflict`), `EvidenceOrchestrator` (wrapping unmodified `DocumentSearchService`/`GraphRagRetriever`), `EvidenceCitationBuilder`, `EvidenceAccessGate`, `EvidenceBudget*` — implemented, unit- and integration-tested.
- `POST /api/ai/evidence/ask`, wired through `ContextAssembler` (fail-closed), `AiModelClient` (the real provider-control layer, not a parallel one), and `EvidenceCitationBuilder`.
- Document-evidence permission enforcement — audited and proven against the real `DocumentAccess`/`SubjectAuthority` system (`EvidencePermissionEnforcementTest`, 6 tests).
- Full HTTP round-trip verification with a deterministic test provider (`Http::fake()`, no production provider code touched) — `EvidenceHttpIntegrationTest`, 4 tests: valid citations, fabricated citation dropped, insufficient evidence (zero model calls, `Http::assertNothingSent()`), budget truncation surviving the real round trip.
- 33/33 tests passing in `tests/Feature/GraphRag/` (112 assertions). See `TEST_RESULTS.md`.

## What is explicitly NOT done, and why

| Gap | Status | Why not addressed |
|---|---|---|
| A live role-category rule in `EvidenceAccessGate` | **NOT SHIPPED — audited, found unnecessary today** | Document evidence is already role/visibility-filtered by `DocumentAccess`; competency evidence is self-access-only by design. Inventing a rule with no real sensitivity behind it would be security theatre, not a control — see `SECURITY_AND_PERMISSION_VALIDATION.md` §1. |
| Semantic/vector document search | **NOT AVAILABLE** | `document_library` has no embedding column and `DocumentSearchService` is keyword/FULLTEXT only — a pre-existing, deliberate architecture choice this initiative does not revisit. `document_chunk` evidence therefore carries a positional `relevance_score`, not a computed similarity. |
| Department-scoped retrieval from the `/evidence/ask` endpoint | **PARAMETER EXISTS, NO CALLER SUPPLIES IT** | `EvidenceOrchestrator::build()` accepts `departmentId`; `EvidenceRagController::ask()` does not yet derive one from the request. |
| A live AI provider round trip (real Gemini/OpenRouter/etc., not `Http::fake()`) | **NOT EXERCISED, DELIBERATELY** | The task explicitly asks for a deterministic test provider without changing production provider behaviour — a real network call in an automated test would be non-deterministic, costly, and is exactly what `Http::fake()` exists to avoid. The HTTP-layer wiring (`AiModelClient`, `ProviderCatalog`, `AiConfigurationResolver`) itself is real and unmodified; only the network response is substituted. |
| Cross-product (K-12/EB) evidence in one answer | **NOT IMPLEMENTED, OUT OF SCOPE** | Each product's Evidence Contract is hand-copied and in-process per `CONTEXT_LAYER_DESIGN.md`'s own precedent — no cross-product network boundary exists or is proposed. |

## Carried over, unrelated to this initiative

- 8/10 of this product's admin-configurable AI modules remain cosmetic (`wired: false` in `AiModuleRegistry`) — pre-existing, documented in that class's own docblocks, unaffected by `evidence_rag` (shipped `wired: true`, genuinely resolved through `AiConfigurationResolver`).
