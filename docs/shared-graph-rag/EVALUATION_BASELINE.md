# Evaluation Baseline — G2G

**Generated, not hand-typed** — by `php artisan graphrag:evaluate 900001` on 2026-12-25T04:43:37+00:00.

Dataset version: `1.0.0` (`App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset::DATASET_VERSION`).

Every case runs through the real `EvidenceOrchestrator` -> `EvidenceRagController` flow over an HTTP-level round trip 
(`Illuminate\Contracts\Http\Kernel::handle()`, the same mechanism `TestCase::postJson()` uses), with a deterministic fake 
Gemini response (`Http::fake()`, same technique as `EvidenceHttpIntegrationTest`) and, for document evidence, the REAL, 
unmodified `App\Services\Documents\DocumentAccess::visibleTo()` — see `GraphRagEvaluationDataset`'s own docblock for why 
FULLTEXT term-matching itself is not exercised a second time here (MariaDB-only SQL that SQLite cannot run at all).

## Aggregate scores

- **Pass rate**: 10/10 cases (100%)
- **Average retrieval relevance**: 1.000
- **Average grounding/citation validity**: 1.000
- **Average workflow success**: 1.000

### By case type

| Case type | Passed | Total |
|---|---|---|
| normal | 7 | 7 |
| missing_data | 1 | 1 |
| ambiguous_scope | 1 | 1 |
| unauthorized | 1 | 1 |

## Per-case results

| Case | Type | Workflow category | Retrieval | Grounding | Workflow | Passed |
|---|---|---|---|---|---|---|
| `n1_private_document_visible_to_owner` | normal | document_knowledge | 1.00 | 1.00 | 1.00 | YES |
| `n2_private_document_denied_to_other_employee` | normal | document_knowledge | 1.00 | 1.00 | 1.00 | YES |
| `n3_private_document_visible_to_hr_elevated_caller` | normal | document_knowledge | 1.00 | 1.00 | 1.00 | YES |
| `n4_organization_wide_document_visible_to_everyone` | normal | document_knowledge | 1.00 | 1.00 | 1.00 | YES |
| `n5_competency_and_document_evidence_combined` | normal | competency_gap_explanation | 1.00 | 1.00 | 1.00 | YES |
| `n6_competency_only_no_document_match` | normal | competency_gap_explanation | 1.00 | 1.00 | 1.00 | YES |
| `n7_department_scoped_retrieval_includes_matching_department_document` | normal | department_scoped_retrieval | 1.00 | 1.00 | 1.00 | YES |
| `m1_missing_data_no_jobrole_no_matching_document` | missing_data | missing_data_handling | 1.00 | 1.00 | 1.00 | YES |
| `a1_ambiguous_scope_entity_type_without_entity_id` | ambiguous_scope | scope_resolution | n/a | n/a | 1.00 | YES |
| `u1_unauthorized_person_in_another_tenant` | unauthorized | scope_resolution | n/a | n/a | 1.00 | YES |

## Proposed acceptance thresholds (pending team sign-off)

Not final — a starting proposal for whoever owns the go/no-go decision on this dataset, not a gate this repository
enforces anywhere today (no CI step fails a build on these numbers):

- Pass rate >= 90% of cases (currently 100%).
- Average retrieval relevance >= 0.95 on cases where it applies.
- Average grounding/citation validity >= 0.95 on cases where it applies — this one arguably deserves a HIGHER bar than
  retrieval relevance, since a fabricated or ungrounded citation is a worse failure mode than a merely incomplete answer.
- Workflow success (answer_status / HTTP status matches expectation) = 1.0 on every `ambiguous_scope`/`unauthorized` case —
  these are fail-closed security boundaries, not a tunable quality metric, so no threshold below 100% is proposed for them.
- Any proposed threshold here failing twice in a row on an unchanged dataset version should block a release, not just be noted.

## What this does NOT claim

- This is 10 hand-written cases, not a statistically powered sample — a low pass rate is diagnostic, a high one is not a
  guarantee of production quality.
- No real AI provider is called (`Http::fake()`, deterministic) — this measures the RETRIEVAL/CITATION/WORKFLOW pipeline's
  own correctness, never a real model's answer quality.
- Document evidence here is permission-filtered by the real `DocumentAccess::visibleTo()`, but matched without the real
  FULLTEXT term-matching SQL (SQLite cannot run it) — see `GraphRagEvaluationDataset`'s docblock.
