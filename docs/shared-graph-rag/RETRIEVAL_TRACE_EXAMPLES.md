# Retrieval Trace Examples — G2G

Real output, from actual `EvidenceOrchestrator::build()` and `POST /api/ai/evidence/ask` calls against seeded fixtures in this session (not production data — captured by running the real test suite and copying its actual output, never hand-typed). Mirrors `hpbrain_backend`'s own `docs/shared-graph-rag/RETRIEVAL_TRACE_EXAMPLES.md` structure.

## A competency query, combining document + graph evidence

From `tests/Feature/GraphRag/EvidenceOrchestratorTest.php::test_documents_and_competency_evidence_are_combined`: one document (keyword-matched, `DocumentSearchService`) plus two graph facts from `GraphRagRetriever::contextFor()` — a job-role competency requirement and the caller's own KASBA rating.

```json
{
    "items": [
        {
            "evidence_id": "doc:501",
            "evidence_type": "document_chunk",
            "product_id": "g2g",
            "tenant_id": 301,
            "source_type": "document_library",
            "source_id": "501",
            "source_reference": null,
            "source_version": null,
            "source_timestamp": null,
            "graph_node_ids": [],
            "graph_relationship_ids": [],
            "graph_path": null,
            "document_id": "501",
            "document_chunk_id": null,
            "document_reference": null,
            "evidence_content": "Fire Safety Policy. evacuate via exit route",
            "relevance_score": 1,
            "retrieval_method": "keyword",
            "permission_validation_status": "tenant_scope_checked",
            "authorization_checks_performed": ["tenant_scope"],
            "provenance_metadata": { "original_id": "501", "original_type": "DocumentLibrary", "category": "policy", "owner_name": "Alice" }
        },
        {
            "evidence_id": "graph:JobRoleCompetency:77:10",
            "evidence_type": "graph_fact",
            "product_id": "g2g",
            "tenant_id": 301,
            "source_type": "GraphRagRetriever::contextFor",
            "source_id": "10",
            "graph_node_ids": ["77", "10"],
            "graph_path": {
                "origin": { "label": "JobRole", "id": "77" },
                "steps": [
                    { "step": 0, "label": "JobRole", "id": "77", "relationship": null },
                    { "step": 1, "label": "Competency", "id": "10", "relationship": "REQUIRES_COMPETENCY" }
                ]
            },
            "evidence_content": "Job role #77 requires competency \"Safety Awareness\" at proficiency level 3 (mandatory).",
            "relevance_score": 1,
            "retrieval_method": "graph_traversal",
            "authorization_checks_performed": ["tenant_scope"],
            "provenance_metadata": { "original_id": "10", "original_type": "JobRoleCompetency", "jobrole_id": 77 }
        },
        {
            "evidence_id": "graph:PersonRating:9001:55",
            "evidence_type": "graph_fact",
            "product_id": "g2g",
            "tenant_id": 301,
            "source_type": "GraphRagRetriever::contextFor",
            "source_id": "55",
            "graph_node_ids": ["9001", "55"],
            "graph_path": {
                "origin": { "label": "Person", "id": "9001" },
                "steps": [
                    { "step": 0, "label": "Person", "id": "9001", "relationship": null },
                    { "step": 1, "label": "KasbaItem", "id": "55", "relationship": "RATED" }
                ]
            },
            "evidence_content": "Rated 4 on KASBA item #55 (knowledge), recorded by manager on 2026-12-01.",
            "relevance_score": 1,
            "retrieval_method": "graph_traversal",
            "authorization_checks_performed": ["tenant_scope"],
            "provenance_metadata": { "original_id": "55", "original_type": "PersonRating" }
        }
    ],
    "conflicts": [],
    "retrieval_trace_id": "6b9c5857-fd76-4fbe-a594-58810243edbb",
    "truncated": false,
    "truncation_reasons": []
}
```

Notes on what this shows honestly: `graph_path` for the competency item is a genuine two-step walk (`JobRole` → `Competency` via `REQUIRES_COMPETENCY`) reconstructed from the exact Cypher `GraphRagRetriever::contextFor()` already runs — never a fabricated path. The `PersonRating` item's origin is always the **caller's own** person id (`9001` here), never a third party — see `EvidenceOrchestrator`'s own docblock on why competency evidence is self-access only. `document_chunk`'s `relevance_score` is a positional value (always `1` for the first/only result here), not a computed similarity — `document_library` carries no score column of its own; see `RagEvidenceItem`'s docblock.

## A truncated result (budget enforcement)

From `tests/Feature/GraphRag/EvidencePermissionEnforcementTest.php` and `EvidenceOrchestratorTest::test_a_tiny_item_budget_trims_the_result_and_flags_truncation` — two genuinely retrievable items, `GRAPH_RAG_MAX_EVIDENCE_ITEMS=1`:

```json
{ "truncated": true, "truncation_reasons": ["max_items_exceeded"] }
```

## A denied private document — permission enforcement proof

From `tests/Feature/GraphRag/EvidencePermissionEnforcementTest.php::test_unauthorized_evidence_content_never_appears_in_the_model_facing_document_list`: a document with `visibility='private'`, owned by a different user, retrieved by a non-elevated caller in the same tenant:

```json
{ "items": [], "conflicts": [], "truncated": false, "truncation_reasons": [] }
```

The same document, retrieved by its own owner or by an `hr_manager` (`SubjectAuthority::HR_ELEVATED`), returns exactly one item — proving `DocumentAccess::visibleTo()`'s existing, unmodified visibility rules flow through `EvidenceOrchestrator` unchanged. See `SECURITY_AND_PERMISSION_VALIDATION.md` for the full audit.
