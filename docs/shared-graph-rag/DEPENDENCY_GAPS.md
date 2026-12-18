# Dependency Gaps — G2G

Honest statuses only — nothing here is marked COMPLETE without code, test, and (where applicable) live-HTTP evidence.

## What is genuinely COMPLETE

- Shared Evidence Contract (`RagEvidenceItem`/`RagEvidenceResult`/`RagEvidenceConflict`), `EvidenceOrchestrator` (wrapping unmodified `DocumentSearchService`/`GraphRagRetriever`), `EvidenceCitationBuilder`, `EvidenceAccessGate`, `EvidenceBudget*` — implemented, unit- and integration-tested.
- `POST /api/ai/evidence/ask`, wired through `ContextAssembler` (fail-closed), `AiModelClient` (the real provider-control layer, not a parallel one), and `EvidenceCitationBuilder`.
- Document-evidence permission enforcement — audited and proven against the real `DocumentAccess`/`SubjectAuthority` system (`EvidencePermissionEnforcementTest`, 6 tests).
- Full HTTP round-trip verification with a deterministic test provider (`Http::fake()`, no production provider code touched) — `EvidenceHttpIntegrationTest`, now 7 tests: valid citations, fabricated citation dropped, insufficient evidence (zero model calls, `Http::assertNothingSent()`), budget truncation surviving the real round trip, `department_id` wiring (see the corrected row below), and the evaluation dataset's `missing_data`/`ambiguous_scope` cases run end to end.
- Evaluation & Integration layer (added on top of the above, nothing below touched): a versioned evaluation dataset (`GraphRagEvaluationDataset`, 10 cases) and scoring service (`GraphRagEvaluationService`, `php artisan graphrag:evaluate {tenantId}`) — see `EVALUATION_BASELINE.md`; a performance benchmark (`php artisan graphrag:benchmark {tenantId}`) — see `BENCHMARK_RESULTS.md`; adversarial security tests (`tests/Feature/GraphRag/EvidenceSecurityTest.php`, `#[Group('critical-security')]`) covering injection resistance, stale-context resistance, and read-only behaviour; a CI workflow (`.github/workflows/backend.yml`) running the full suite plus a dedicated `--group critical-security` pass. See `EVALUATION_INTEGRATION_REPORT.md` for the full summary.
- 40/40 tests passing in `tests/Feature/GraphRag/` as of this layer's addition (`php artisan test --filter=GraphRag`). See `TEST_RESULTS.md` and `EVALUATION_INTEGRATION_REPORT.md`.

## What is explicitly NOT done, and why

| Gap | Status | Why not addressed |
|---|---|---|
| A live role-category rule in `EvidenceAccessGate` | **NOT SHIPPED — audited, found unnecessary today** | Document evidence is already role/visibility-filtered by `DocumentAccess`; competency evidence is self-access-only by design. Inventing a rule with no real sensitivity behind it would be security theatre, not a control — see `SECURITY_AND_PERMISSION_VALIDATION.md` §1. |
| Semantic/vector document search | **NOT AVAILABLE** | `document_library` has no embedding column and `DocumentSearchService` is keyword/FULLTEXT only — a pre-existing, deliberate architecture choice this initiative does not revisit. `document_chunk` evidence therefore carries a positional `relevance_score`, not a computed similarity. |
| A live AI provider round trip (real Gemini/OpenRouter/etc., not `Http::fake()`) | **NOT EXERCISED, DELIBERATELY** | The task explicitly asks for a deterministic test provider without changing production provider behaviour — a real network call in an automated test would be non-deterministic, costly, and is exactly what `Http::fake()` exists to avoid. The HTTP-layer wiring (`AiModelClient`, `ProviderCatalog`, `AiConfigurationResolver`) itself is real and unmodified; only the network response is substituted. |
| Cross-product (K-12/EB) evidence in one answer | **NOT IMPLEMENTED, OUT OF SCOPE** | Each product's Evidence Contract is hand-copied and in-process per `CONTEXT_LAYER_DESIGN.md`'s own precedent — no cross-product network boundary exists or is proposed. |

## Corrected (this was stale, not a real gap)

**~~Department-scoped retrieval from the `/evidence/ask` endpoint — PARAMETER EXISTS, NO CALLER SUPPLIES IT~~.** Re-read while building the
Evaluation & Integration layer on top of this: `EvidenceRagController::ask()` already reads `$request->input('department_id')` into
`$options['departmentId']` whenever it is filled (and has done so since this controller's very first commit — `git log -p` shows no
separate change adding it), and `EvidenceOrchestrator::documentItems()` already forwards it to `DocumentSearchService::search()`'s
`$departmentId` parameter. This row described a gap that was never actually present in the code — only in this doc. Now proven live, end
to end, by `EvidenceHttpIntegrationTest::test_department_id_from_the_request_reaches_real_document_access_filtering` (the same document,
for the same non-elevated caller, becomes visible ONLY once a matching `department_id` is supplied) and by
`GraphRagEvaluationDataset`'s `n7_department_scoped_retrieval_includes_matching_department_document` case.

## Carried over, unrelated to this initiative

- 8/10 of this product's admin-configurable AI modules remain cosmetic (`wired: false` in `AiModuleRegistry`) — pre-existing, documented in that class's own docblocks, unaffected by `evidence_rag` (shipped `wired: true`, genuinely resolved through `AiConfigurationResolver`).
