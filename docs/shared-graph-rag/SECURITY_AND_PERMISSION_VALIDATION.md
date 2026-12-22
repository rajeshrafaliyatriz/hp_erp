# Security and Permission Validation — G2G

## 1. The audit finding

`EvidenceAccessGate` ships with an **empty** `min_role_category` map by design (see that class's own docblock) — not because permission enforcement is missing, but because an audit of the actual retrieval paths found it already handled, correctly, by existing, trusted services this initiative does not modify:

| Evidence type | Enforcement | Where |
|---|---|---|
| `document_chunk` (`DocumentSearchService`) | Owner-only for `visibility='private'`; department-match for `'department'`; tenant-wide for `'organization'`; **`SubjectAuthority::HR_ELEVATED`** (`administrator`, `hr_manager`, `hr_executive`, `executive`, `auditor`) reads organisation-wide regardless of visibility — a deliberate, documented design (`DocumentAccess::visibleTo()`'s own docblock: "HR/admin reads organisation-wide... role gate already proven correct by `EmployeeDocumentController::readableDocument()`") | `App\Services\Documents\DocumentAccess::visibleTo()`, called by `DocumentSearchService::search()`, called unmodified by `EvidenceOrchestrator` |
| `graph_fact` (competency/KASBA, `GraphRagRetriever`) | Self-access only — `EvidenceOrchestrator` always passes the **caller's own** id as the person, never a named third party, closing the one cross-person gap `GraphRagRetriever::contextFor()` itself does not check | `App\Domain\GraphRag\EvidenceOrchestrator::coherenceItems()`'s design, not a runtime check — there is no "other person" parameter to misuse |
| Tenant | Every query filtered by `sub_institute_id` | `DocumentAccess`, `GraphRagRetriever`'s own SQL ownership re-check |
| Named subject (`entity_type`/`entity_id`) | Fail-closed via the existing `ContextAssembler` (`SharedContext` phase) | `EvidenceRagController::ask()` |

**No new permission mechanism was invented.** `RoleKey`/`SubjectAuthority`/`DocumentAccess` are reused exactly as every other caller in this codebase uses them.

## 2. Proof: unauthorized evidence cannot reach the AI model

`tests/Feature/GraphRag/EvidencePermissionEnforcementTest.php` — 6 tests, all passing, run against the REAL `DocumentSearchService` (not faked, unlike every other test in this directory):

```
php artisan test --filter=EvidencePermissionEnforcementTest
```
```
PASS  Tests\Feature\GraphRag\EvidencePermissionEnforcementTest
✓ a private document is invisible to a non owner non elevated caller
✓ a private document is visible to its own owner
✓ a private document is visible to an hr elevated caller
✓ an organization wide document is visible to everyone in the tenant
✓ unauthorized evidence content never appears in the model facing document list
✓ tenant isolation holds even for an organization wide document

Tests: 6 passed (6 assertions)
```

The fourth test is the direct proof the task asked for: it builds the exact `{id, content}` shape `EvidenceRagController::toPromptDocuments()` feeds into the model prompt, from a caller who may not see a private document, and asserts the document's marker string is **absent from it entirely** — not merely excluded from a count, but genuinely never assembled into what would be sent to the model.

`tests/Feature/GraphRag/EvidenceHttpIntegrationTest.php` extends this proof through the real HTTP → `AiModelClient` → (faked) provider round trip: `Http::assertSent()` confirms the actual outbound request body contains only authorized evidence, and the budget-truncation test proves a citation naming a trimmed-away (never-shown) id is dropped by `EvidenceCitationBuilder`, never substituted.

## 3. A real finding during this audit (disclosed, not hidden)

`RoleKey::$cache` is a process-wide static cache keyed by `tbluserprofilemaster.id` (`RoleKey::forProfileId()`). Under this product's isolated sqlite test database, profile ids restart at 1 on every test method's fresh schema, so a role resolved and cached in one test can be silently replayed for a numerically-reused id in a later test within the same PHPUnit process — purely a test-environment artifact (production profile ids are never recycled this way), but it produced one real false failure while writing `EvidencePermissionEnforcementTest`. Fixed by calling the framework's own `RoleKey::flushCache()` ("only for tests that need to observe a profile change within one process" — exactly this case) in `setUp()`. No production code was touched.

## 4. What this explicitly does not claim

- **A general role-based ACL inside `EvidenceAccessGate`.** The map stays empty. If a genuinely new sensitivity axis is identified later (e.g. a document category only `RECORD_OWNERS` may see), it is configured there without a code change — the mechanism exists, tested via `EvidenceOrchestratorTest::test_access_gate_mechanism_denies_and_allows_by_configured_role_category`, but ships inert today because nothing currently needs it beyond what `DocumentAccess` already does.

**Correction (found while building the Evaluation & Integration layer):** an earlier version of this section claimed `EvidenceRagController::ask()` did not derive `department_id` from the request. Re-reading the controller shows that is incorrect — it already reads `$request->input('department_id')` into `$options['departmentId']` and `EvidenceOrchestrator::documentItems()` already forwards it to `DocumentSearchService::search()`. There was no gap to wire; see `DEPENDENCY_GAPS.md`'s own corrected entry and `EvidenceHttpIntegrationTest::test_department_id_from_the_request_reaches_real_document_access_filtering` for the live, end-to-end proof.

## 5. What this does NOT claim beyond §4 above

- Every scoring/evaluation and benchmark result added alongside this file (`EVALUATION_BASELINE.md`, `BENCHMARK_RESULTS.md`) is produced inside an isolated, synthetic, in-memory database — never against this product's real, shared dev database. See those files' own "what this does NOT claim" sections.
