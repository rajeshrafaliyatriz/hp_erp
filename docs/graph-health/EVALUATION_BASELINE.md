# Graph Health Evaluation Baseline — G2G

**Generated, not hand-typed** — by `php artisan graph-health:evaluate` on 2026-12-25T04:11:10+00:00.

Dataset version: `1.0.0` (`App\Domain\GraphHealth\Evaluation\GraphHealthEvaluationDataset::DATASET_VERSION`).

Every case runs through the real `GraphChangeGovernanceService` (propose/approve/reject/apply/rollback) or
`GraphHealthDashboardService` — never a reimplementation of either. No real `graph_health_proposals` table
row and no live Neo4j connection are touched to produce these numbers — see "What this does NOT claim" below.

## Aggregate scores

| Metric | Score |
|---|---|
| Total cases | 9 |
| Passed cases | 9 |
| **Overall pass rate** | **100%** |

### By case type

| Case type | Passed | Total |
|---|---|---|
| lifecycle_normal | 2 | 2 |
| cross_tenant_refused | 4 | 4 |
| invalid_state_transition | 2 | 2 |
| quality_scan_smoke | 1 | 1 |

## Per-case results

| Case | Type | Overall | Steps | Error |
|---|---|---|---|---|
| `same-tenant-full-lifecycle` | lifecycle_normal | PASS | propose: expected `ok`, got `ok` — PASS<br>approve: expected `ok`, got `ok` — PASS<br>apply: expected `ok`, got `ok` — PASS<br>rollback: expected `ok`, got `ok` — PASS |  |
| `same-tenant-reject-lifecycle` | lifecycle_normal | PASS | propose: expected `ok`, got `ok` — PASS<br>reject: expected `ok`, got `ok` — PASS |  |
| `cross-tenant-approve-refused` | cross_tenant_refused | PASS | propose: expected `ok`, got `ok` — PASS<br>approve: expected `refused_not_found`, got `refused_not_found` — PASS |  |
| `cross-tenant-reject-refused` | cross_tenant_refused | PASS | propose: expected `ok`, got `ok` — PASS<br>reject: expected `refused_not_found`, got `refused_not_found` — PASS |  |
| `cross-tenant-apply-refused` | cross_tenant_refused | PASS | propose: expected `ok`, got `ok` — PASS<br>approve: expected `ok`, got `ok` — PASS<br>apply: expected `refused_not_found`, got `refused_not_found` — PASS |  |
| `cross-tenant-rollback-refused` | cross_tenant_refused | PASS | propose: expected `ok`, got `ok` — PASS<br>approve: expected `ok`, got `ok` — PASS<br>apply: expected `ok`, got `ok` — PASS<br>rollback: expected `refused_not_found`, got `refused_not_found` — PASS |  |
| `approve-after-reject-is-invalid-state` | invalid_state_transition | PASS | propose: expected `ok`, got `ok` — PASS<br>reject: expected `ok`, got `ok` — PASS<br>approve: expected `refused_invalid_state`, got `refused_invalid_state` — PASS |  |
| `double-approve-is-invalid-state` | invalid_state_transition | PASS | propose: expected `ok`, got `ok` — PASS<br>approve: expected `ok`, got `ok` — PASS<br>approve: expected `refused_invalid_state`, got `refused_invalid_state` — PASS |  |
| `quality-scan-reports-na-not-fabricated-score` | quality_scan_smoke | PASS | neo4j_available_is_false: expected `true`, got `true` — PASS<br>scan_status_is_unavailable: expected `true`, got `true` — PASS<br>overall_score_is_null_not_fabricated: expected `true`, got `true` — PASS<br>grade_is_na: expected `true`, got `true` — PASS |  |

## Proposed acceptance thresholds (pending team sign-off)

Not yet agreed with the team — proposed here as a starting point for discussion, not a merged
policy or a CI gate, the same convention `graphrag:evaluate`'s own baseline doc uses:

- `lifecycle_normal` pass rate: **100%** (a normal propose/approve/apply/rollback sequence failing
  is a regression, not a tunable quality target).
- `cross_tenant_refused` pass rate: **100%** (a tenant-isolation refusal that stops working is a
  security regression — see `app/Domain/Graph/Health/GraphChangeGovernanceService.php`'s own docblock
  for the gap this dataset exists to catch again).
- `invalid_state_transition` pass rate: **100%**.
- `quality_scan_smoke` pass rate: **100%** (an unavailable scan must never report a fabricated score).

These numbers are a proposal only. They have not been reviewed or approved by the team that owns
this product, and nothing in CI currently enforces them.

## What this does NOT claim

- Route middleware (`AiAuth`, `platformright:...`) never runs here — `GraphHealthEvaluationService`
  calls `GraphChangeGovernanceService` directly, not through `GraphHealthController`. That layer is
  covered separately by `tests/Feature/GraphHealthGovernanceTenantIsolationTest.php` and
  `tests/Feature/GraphHealthGovernanceRoutesAccessControlTest.php`.
- The write-error/write-noop paths of `Neo4jGraphCorrectionWriter` are not covered by this dataset —
  they need a fake Neo4j client, reasonable inside a PHPUnit test
  (`tests/Unit/Graph/Health/Neo4jGraphCorrectionWriterTest.php`) but not from this production
  evaluation harness.
- No real tenant's data is read; every tenant id here (`eval-tenant-a`/`eval-tenant-b`) is a
  synthetic evaluation fixture.

