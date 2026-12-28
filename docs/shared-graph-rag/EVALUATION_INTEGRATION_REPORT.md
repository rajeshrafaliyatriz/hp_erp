# Evaluation & Integration Report — G2G

This is the "Evaluation & Integration" layer built on top of G2G's already-complete, already-tested Shared Evidence
Contract (see `DEPENDENCY_GAPS.md`, `SECURITY_AND_PERMISSION_VALIDATION.md`, `TEST_RESULTS.md`, `API_EXAMPLES.md`,
`RETRIEVAL_TRACE_EXAMPLES.md` for that existing layer). **Nothing in `EvidenceOrchestrator`, `EvidenceRagController`,
`EvidenceCitationBuilder`, `EvidenceBudget*`, `EvidenceAccessGate`, or any retrieval/graph code was modified** — this
work is purely additive: a versioned evaluation dataset and scoring service, a performance benchmark, adversarial
security tests, and (briefly) a CI workflow — removed again on 22 Dec 2026 at the owner's request; see §5.

## 1. Versioned evaluation dataset

`App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset` — `DATASET_VERSION = '1.0.0'`, 10 hand-written cases:

| Case | Type | Covers |
|---|---|---|
| `n1_private_document_visible_to_owner` | normal | private doc, owner caller |
| `n2_private_document_denied_to_other_employee` | normal | private doc, non-owner non-elevated caller (denied) |
| `n3_private_document_visible_to_hr_elevated_caller` | normal | private doc, HR-elevated caller (`SubjectAuthority::HR_ELEVATED`) |
| `n4_organization_wide_document_visible_to_everyone` | normal | organization-wide visibility |
| `n5_competency_and_document_evidence_combined` | normal | `graph_fact` (job-role competency + self person-rating) + `document_chunk` together |
| `n6_competency_only_no_document_match` | normal | `graph_fact` evidence with zero document matches |
| `n7_department_scoped_retrieval_includes_matching_department_document` | normal | `department_id` request parameter reaching real `DocumentAccess` filtering |
| `m1_missing_data_no_jobrole_no_matching_document` | missing_data | no `job_role_id`, nothing retrievable -> `ok_no_evidence` |
| `a1_ambiguous_scope_entity_type_without_entity_id` | ambiguous_scope | `entity_type` named with no `entity_id` -> HTTP 422 |
| `u1_unauthorized_person_in_another_tenant` | unauthorized | a named subject in a different tenant -> HTTP 403 |

Each case runs through the REAL `EvidenceOrchestrator` -> `EvidenceRagController` flow over a genuine HTTP-level round
trip (`Illuminate\Contracts\Http\Kernel::handle()`, the same mechanism `TestCase::postJson()` uses internally), with
`Http::fake()` standing in for the model provider (same technique `EvidenceHttpIntegrationTest` already established)
and, for document evidence, the REAL, unmodified `App\Services\Documents\DocumentAccess::visibleTo()`. See
`GraphRagEvaluationDataset`'s own docblock for why FULLTEXT term-matching specifically is not re-exercised by this
dataset (MariaDB-only `MATCH() ... AGAINST()` SQL that SQLite cannot run at all — the same constraint
`EvidencePermissionEnforcementTest` already documents and works around).

## 2. Evaluation scoring service and command

`App\Domain\GraphRag\Evaluation\GraphRagEvaluationService` scores three dimensions per case — retrieval relevance
(did the expected evidence ids come back), evidence grounding + citation validity (via the REAL
`EvidenceCitationBuilder`, run for real inside the real controller — its audit-logged
`dropped_as_fabricated_or_ungrounded` list and the response's `sources` are what this service reads, never a
re-simulated citation check), and workflow success (actual vs. expected `answer_status` / HTTP status). `php artisan
graphrag:evaluate {tenantId}` runs the whole dataset inside its own throwaway SQLite `:memory:` connection (opened
and torn down by the command itself — never the configured application database) and writes
`docs/shared-graph-rag/EVALUATION_BASELINE.md`.

**Current result: 10/10 cases passed, average retrieval relevance 1.000, average grounding/citation validity 1.000,
average workflow success 1.000.** See `EVALUATION_BASELINE.md` for the full per-case table and the proposed (not yet
team-approved) acceptance thresholds.

Two real bugs were found and fixed WHILE BUILDING this service (both in the new evaluation code, never in the
pre-existing Evidence Contract it evaluates):

1. `Illuminate\Http\Client\Factory::fake()` accumulates stub callbacks across repeated calls rather than replacing
   them — a `Http::fake(['*' => ...])` call for case 3 did not override case 1's `'*'` matcher, so case 3 kept
   receiving case 1's fake answer. Fixed by registering ONE `Http::fake()` closure for the whole run that reads a
   mutable `$currentFakeAnswer` property the service updates per case, instead of calling `Http::fake()` repeatedly.
2. `Illuminate\Routing\Route::getController()` caches the resolved controller (and therefore the
   `EvidenceOrchestrator` -> `GraphRagRetriever` dependency chain it was built with) on the route object after its
   first resolution — a per-case `app()->bind(GraphRagRetriever::class, ...)` registered after the first of ten
   sequential in-process dispatches had no effect on the already-cached instance; cases 5/6 kept hitting the REAL,
   unmodified `GraphRagRetriever::contextFor()`, visible as a "no such table: s_user_jobrole" SQLite error (that table
   is deliberately never created in this isolated harness). Fixed the same way as (1): one long-lived fake instance
   reading mutable state, bound once, never rebound per case.

A third issue was a genuine fixture-design gap, not a framework surprise: seeding every case's documents into ONE
shared synthetic tenant let an 'organization'-visibility document from an earlier case leak into a later case's
"how many documents came back" count. Fixed by giving every case its OWN synthetic tenant id (`tenantId + 100 +
index`), which also made the dataset more realistic (nothing says two unrelated evaluation cases should share a
tenant unless the case is deliberately testing cross-tenant behaviour, which only `u1` is).

## 3. Security tests

`tests/Feature/GraphRag/EvidenceSecurityTest.php` (new, `#[Group('critical-security')]` on the class), 4 tests:

- **Injection resistance** (2 tests): a SQL-injection-shaped query (`'; DROP TABLE document_library; -- ...`) against a
  real, parameterized `DocumentAccess::visibleTo()` + LIKE query — asserts no SQL error, the table still exists and
  is unchanged, and tenant/document-access isolation still holds; a prompt-injection-shaped query trying to make the
  (faked) model cite an invented id — asserts the real `EvidenceCitationBuilder` drops it (`sources: []`,
  `dropped_as_fabricated_or_ungrounded: ["doc:9999-injected"]` in the audit log), reusing the exact fabrication-
  rejection proof `EvidenceCitationBuilderTest`/`EvidenceHttpIntegrationTest` already establish.
- **Stale context** (1 test): the SAME caller, SAME Sanctum token, makes two sequential calls; between them, that
  person's `tbluser.user_profile_id` is switched from a non-elevated profile to an HR-elevated one (the same column a
  real role reassignment changes in production — deliberately NOT mutating the first profile's own `role_key` in
  place, to avoid `RoleKey::$cache`, a documented, unrelated, process-wide test-environment artifact keyed by profile
  id). The first call sees `ok_no_evidence`; the second sees `ok` with the now-visible document cited — proving the
  second call's access decision reflects the CURRENT profile, never anything cached from the first.
- **Read-only behaviour** (1 test): row counts of every non-audit table involved (`document_library`, `tbluser`,
  `tbluserprofilemaster`, menu/rights tables, `ai_api_keys`, `personal_access_tokens`) are snapshotted before and
  after a successful `ask` call and asserted unchanged; only `ai_audit_logs` grows, by exactly the two documented
  events (`evidence.retrieved`, `evidence.cited`).

`#[Group('critical-security')]` was also added (attribute only, no rewrite) to the pre-existing tenant-isolation and
document-access tests in `EvidenceOrchestratorTest` (`test_tenant_id_flows_through_to_every_item`,
`test_access_gate_mechanism_denies_and_allows_by_configured_role_category`) and all 6 tests in
`EvidencePermissionEnforcementTest`, plus the two new HTTP-level tests added to `EvidenceHttpIntegrationTest` for the
`department_id` wiring proof and the dataset's `ambiguous_scope` case.

**Current result: 14/14 `critical-security`-tagged tests pass** (`vendor/bin/phpunit --group critical-security`).

### The `JobRoleGraphController::show` finding — CONFIRMED NOT REAL (already fixed)

Earlier research of this codebase's frontend flagged a documented cross-tenant gap in `JobRoleGraphController::show`
("checks token but not tenant"). Reading that controller now (`app/Http/Controllers/JobRoleGraphController.php`)
shows this is **no longer true** — it was fixed in commit `b3dd0bdea` ("Master KG, Context Graph & RAG Audit and
Implementation"), the only commit `git log` shows touching this file besides the original Cartesian-product fix. The
method's own docblock documents the fix directly ("EXPLICIT TENANT CHECK, ADDED ... Previously this method had NO
tenant check at all"), and the code backs it up: `$owned = $this->tenantOwnsRecord('s_user_jobrole', $jobRoleId,
$tenantId, 'sub_institute_id', true);` runs in SQL, before any Cypher query, via the shared
`App\Http\Controllers\Concerns\VerifiesGraphTenantOwnership` trait — the same trait's own docblock explains WHY this
exists (the legacy Neo4j graph carries no `sub_institute_id` property on any node, so the boundary has to be enforced
in SQL). A cross-tenant or unresolved caller gets the same empty-graph shape this method already returns for an
unknown id, so the check cannot be used to probe whether an id exists in another organisation either. **Nothing was
added to the backlog for this**, because there is no live gap to track — this is a correction to earlier research,
not a finding against current code.

## 4. Performance benchmark

`php artisan graphrag:benchmark {tenantId} [--iterations=50]` — same isolation discipline as `graphrag:evaluate`
(its own throwaway SQLite `:memory:` connection, never the configured application database), seeding a synthetic
60-document corpus plus one job-role competency. Writes `docs/shared-graph-rag/BENCHMARK_RESULTS.md`.
**Explicitly informational — no CI step reads this file or fails a build on these numbers.**

Latest run (20 iterations):

| Metric | p50 (ms) | p95 (ms) | p99 (ms) |
|---|---|---|---|
| Document query step (LIKE stand-in for FULLTEXT) | 0.37 | 1.43 | 4.72 |
| `EvidenceOrchestrator::build()` (documents + competency graph facts) | 2.83 | 6.81 | 54.34 |
| Full HTTP round trip (`POST /api/ai/evidence/ask`) | 97.49 | 236.81 | 982.79 |

Peak memory for the run: 56.00 MB (`memory_get_peak_usage(true)`, one cumulative figure for the whole process).

Run-to-run variance (p99 especially) is expected — this is a timing measurement on a shared development machine, not
a dedicated benchmark host; see `BENCHMARK_RESULTS.md` (regenerated by `php artisan graphrag:benchmark`) for whichever
run is most current.

**Index check:** every SQL table the Evidence Contract's retrieval path actually queries already carries a
`sub_institute_id` index, confirmed by reading their migrations — `document_library`, `s_user_jobrole` (read by
`GraphRagRetriever::contextFor()`'s SQL ownership re-check), and `tbluser` (read by the same check). **No missing
tenant-scoping index was found** — a negative result, reported rather than omitted.

**Performance Tuning Recommendations (write-up only, not implemented):**

1. **A short-TTL cache for evidence retrieval**, modeled directly on this codebase's own existing idiom
   (`App\Domain\Reports\ReportQueryExecutionService::execute()`'s `Cache::remember($contentAddressedKey,
   $shortTtlSeconds, ...)`), with one rule that must never be relaxed: the cache key may ONLY be built from
   `tenantId + query + subject (callerId/jobroleId/departmentId)` — **never** `roleCategory`, `authorizationScope`,
   or anything expressing who is asking or what they may see. `EvidenceAccessGate`/`DocumentAccess` must still run,
   for real, on every cache hit exactly as on a miss; only the raw retrieval RESULT would ever be memoized. See
   `BENCHMARK_RESULTS.md` for the full proposed shape and the explicit tie to
   `EvidenceSecurityTest::test_a_second_call_reflects_the_callers_current_access_not_the_first_calls` (the proof this
   property holds TODAY, which a future cache must not undo).
2. **A retry-budget config for the one model-call step** (`AiModelClient::complete()`), bounded so it stays inside
   the existing `maxRoundTripWallClockMs` envelope rather than extending it.
3. No missing index was found to flag (see above).

## 5. End-to-end and CI

`EvidenceHttpIntegrationTest.php` gained 3 new tests: the dataset's `missing_data` and `ambiguous_scope` cases run
end to end over real HTTP (sourced directly from `GraphRagEvaluationDataset::casesOfType()`, so the dataset and this
HTTP-level proof cannot drift apart silently), and a dedicated live proof that `department_id` from the request
reaches real `DocumentAccess` filtering (see §6 below — this corrects a stale claim in `DEPENDENCY_GAPS.md`/
`SECURITY_AND_PERMISSION_VALIDATION.md`, both now fixed).

`.github/workflows/backend.yml` — new at the time, this repository had **no CI at all** before this. A single `phpunit` job:
checkout, PHP 8.2 with the extensions this project's composer.json implies, `composer install`, `.env.example` ->
`.env`, `php artisan key:generate`, `vendor/bin/phpunit` (the full suite — this product's own `phpunit.xml` already
isolates it in SQLite `:memory:`, so no MySQL service container is needed, unlike a sibling product in this
initiative), then a second, separately-named step running `vendor/bin/phpunit --group critical-security` that fails
the build on its own if a security-tagged test regresses.

**Update, 25 Dec 2026 — this workflow no longer exists.** It ran the whole suite on every PR/push, about 41–44
minutes each time, and was never a required check (main has no branch protection or rulesets). It was switched
off in GitHub on 22 Dec 2026, then the file itself was deleted the same day at the owner's request (commit
`344e9f49e`, "Remove the Backend (PHPUnit) GitHub Actions workflow, at the owner's request"). Tests still run
exactly as described above — just by hand: `vendor/bin/phpunit` (or `vendor/bin/phpunit --group critical-security`
for the security-tagged subset), not from CI. Anything elsewhere in this repo's docs that still implies this
workflow is live is stale as of that commit.

## 6. A deviation worth naming: `department_id` was never actually a gap

The task brief described `EvidenceRagController::ask()` not passing `department_id` through as a known, documented
gap that this task was not required to fix. Reading the controller while seeding this layer's fixtures showed it was
**already wired** — `ask()` reads `$request->input('department_id')` into `$options['departmentId']`, and
`EvidenceOrchestrator::documentItems()` already forwards it to `DocumentSearchService::search()`. `git log -p` on the
controller shows both existed from its very first commit (`ecce61348`, "Shared Graph RAG implementation") — there
was never a second commit that added this wiring. The only thing stale was the DOCUMENTATION
(`DEPENDENCY_GAPS.md`/`SECURITY_AND_PERMISSION_VALIDATION.md`), which has been corrected in place (struck through,
not deleted, so the history of the claim is visible) rather than left to mislead the next reader. No production or
retrieval/evidence code was touched to do this — it was already correct; only prose was wrong.

## 7. Files touched

New: `app/Domain/GraphRag/Evaluation/{GraphRagEvaluationDataset,GraphRagEvaluationService}.php`,
`app/Console/Commands/{GraphRagEvaluateCommand,GraphRagBenchmarkCommand}.php`,
`tests/Feature/GraphRag/EvidenceSecurityTest.php`, `.github/workflows/backend.yml` (added here, removed
22 Dec 2026 at the owner's request — see §5),
`docs/shared-graph-rag/{EVALUATION_BASELINE.md,BENCHMARK_RESULTS.md,EVALUATION_INTEGRATION_REPORT.md}` (this file).

Modified (additive only — no retrieval/evidence/graph logic changed): `tests/Feature/GraphRag/EvidenceOrchestratorTest.php`
and `EvidencePermissionEnforcementTest.php` (`#[Group('critical-security')]` attribute only),
`tests/Feature/GraphRag/EvidenceHttpIntegrationTest.php` (3 new test methods + 2 new imports),
`docs/shared-graph-rag/DEPENDENCY_GAPS.md` and `SECURITY_AND_PERMISSION_VALIDATION.md` (corrected the stale
`department_id` claim; everything else unchanged).

## 8. What this does NOT claim

- **Not a statistically powered benchmark of answer quality.** 10 hand-written cases measure this pipeline's own
  retrieval/citation/workflow correctness under a deterministic fake model — never a real model's answer quality,
  and never a claim that production traffic looks like these 10 shapes.
- **No real AI provider was called anywhere in this layer** — `Http::fake()` throughout, consistent with the
  pre-existing `EvidenceHttpIntegrationTest`.
- **The benchmark's "document query" number is not a real MariaDB FULLTEXT timing** — it is a portable LIKE-based
  stand-in run inside an isolated SQLite database, because `MATCH() ... AGAINST()` cannot run on SQLite at all and
  benchmarking it for real would mean running against this product's shared dev database.
- **Neither `graphrag:evaluate` nor `graphrag:benchmark` ever touches the configured application database.** Both
  open, use, and tear down their own throwaway SQLite `:memory:` connection — `{tenantId}` in both commands is a
  synthetic fixture stamp, never a real organisation's id.
- **No performance-tuning recommendation in §4 was implemented** — cache, retry budget, and the index check are a
  write-up only, exactly as scoped.
- **The acceptance thresholds in `EVALUATION_BASELINE.md` are a proposal, not a shipped gate** — no CI step reads
  either generated report or fails a build on their numbers; both are informational documents a team can act on, not
  automated enforcement.
