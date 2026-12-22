# Test Results — G2G

## Verification commands

```bash
cd C:\xampp\htdocs\hp_erp

# The whole Shared Evidence Contract suite
php artisan test --filter=GraphRag

# Individually:
php artisan test --filter=EvidenceBudgetEnforcerTest          # pure, no DB
php artisan test --filter=EvidenceCitationBuilderTest         # pure, no DB
php artisan test --filter=EvidenceOrchestratorTest             # fakes DocumentSearchService/GraphRagRetriever
php artisan test --filter=EvidencePermissionEnforcementTest    # REAL DocumentAccess, no fakes
php artisan test --filter=EvidenceRagControllerTest             # HTTP, no AI provider configured
php artisan test --filter=EvidenceHttpIntegrationTest           # HTTP, real AiModelClient + Http::fake()
```

## Actual output (captured, not hand-typed)

```
PASS  Tests\Feature\GraphRag\EvidenceBudgetEnforcerTest
✓ under budget is a no op
✓ item count trim preserves original relative order
✓ fair share protects a small bucket from being starved by a large one
✓ token budget stops before exceeding the cap
✓ initial reasons from the caller are always disclosed
✓ estimate tokens uses the four chars per token heuristic

PASS  Tests\Feature\GraphRag\EvidenceCitationBuilderTest
✓ a real evidence id is kept
✓ a fabricated id is dropped not substituted
✓ duplicate claimed refs are deduped
✓ a mix of real and fabricated keeps only the real one

PASS  Tests\Feature\GraphRag\EvidenceHttpIntegrationTest
✓ a real http round trip answers with valid citations
✓ a fabricated citation is dropped not substituted over real http
✓ insufficient evidence never calls the model at all
✓ budget truncation survives the real http round trip

PASS  Tests\Feature\GraphRag\EvidenceOrchestratorTest
✓ documents and competency evidence are combined
✓ without a jobrole option no graph rag retriever call is made
✓ tenant id flows through to every item
✓ an evidence retrieved audit row is written
✓ access gate mechanism denies and allows by configured role category
✓ a tiny item budget trims the result and flags truncation
✓ under the default budget nothing is truncated

PASS  Tests\Feature\GraphRag\EvidencePermissionEnforcementTest
✓ a private document is invisible to a non owner non elevated caller
✓ a private document is visible to its own owner
✓ a private document is visible to an hr elevated caller
✓ an organization wide document is visible to everyone in the tenant
✓ unauthorized evidence content never appears in the model facing document list
✓ tenant isolation holds even for an organization wide document

PASS  Tests\Feature\GraphRag\EvidenceRagControllerTest
✓ an unauthenticated request is refused
✓ ai not configured full pipeline smoke test
✓ ok no evidence when nothing is retrieved
✓ entity type without entity id is an explicit ambiguous scope rejection
✓ a person in another tenant is rejected outright never falling back to general retrieval
✓ a nonexistent person falls through to general retrieval same as no subject at all

Tests:    33 passed (112 assertions)
Duration: 32.01s
```

## Regression checks (pre-existing suites, unmodified by this work)

```bash
php artisan test --filter="SharedContext|CapabilityController"
```
26 tests passing (`ContractConformanceTest`, `G2gContextAssemblerTest`) — unaffected by `EvidenceAccessGate`/`EvidenceBudgetEnforcer`/`EvidenceRagController` being added, since `ContextAssembler` itself was not modified.

`tests/Unit/AiConfigurationResolverTest.php`, `tests/Feature/AI/ModuleModelBindingIsolationTest.php` pass; `tests/Unit/AiProviderChainTest.php` has pre-existing failures (model-catalogue/provider-order drift on the shared dev database, e.g. expected `gemini-flash-latest` vs actual `gemini-3-flash-preview`) — confirmed via `git stash` on the `AiModuleRegistry` diff that these failures are present with or without this initiative's one additive registry entry.

## What is NOT claimed

No test here makes a real network call to Gemini/OpenRouter/etc. — `EvidenceHttpIntegrationTest` uses `Http::fake()`, a response substitution at the transport layer, not a change to any provider class. The retrieval → generation → citation pipeline, `ai_api_keys` resolution precedence, and `AiModelClient` itself are all real and unmodified.
