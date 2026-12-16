# API Examples — G2G

`POST /api/ai/evidence/ask`, gated on the `knowledge-rag` AI capability right. Real captures from `tests/Feature/GraphRag/EvidenceHttpIntegrationTest.php`, run through the REAL `AiModelClient` with `Http::fake()` intercepting the one outbound call (no provider code changed — see `SECURITY_AND_PERMISSION_VALIDATION.md` for why this is a faithful HTTP-level proof, not a unit-test substitute).

## Request

```json
{ "query": "fire safety" }
```

## Response — evidence found and validly cited

From `test_a_real_http_round_trip_answers_with_valid_citations`:

```json
{
    "success": true,
    "message": "Answered from retrieved evidence.",
    "data": {
        "query": "fire safety",
        "documents_found": 1,
        "answer": "Evacuate via the marked exits.",
        "answer_status": "ok",
        "sources": [
            { "id": "doc:501", "type": "DocumentLibrary", "score": 1, "excerpt": "Fire Safety Policy" }
        ],
        "truncated": false,
        "truncation_reasons": [],
        "conflicts": [],
        "retrieval_trace_id": "3d2392f1-ad54-465c-9059-471199a3eb46"
    },
    "errors": null
}
```

Verified via `Http::assertSent()` that the actual outbound request body contained the real evidence id (`doc:501`) and content (`Fire Safety Policy`) — i.e. the model was genuinely shown this evidence, not a stand-in.

## Response — a fabricated citation is dropped, not substituted

From `test_a_fabricated_citation_is_dropped_not_substituted_over_real_http` — the (faked) model's answer cited `"doc:999-never-shown"`, an id it was never shown:

```json
{ "answer_status": "ok", "sources": [] }
```

## Response — insufficient evidence (no model call made)

From `test_insufficient_evidence_never_calls_the_model_at_all` — confirmed via `Http::assertNothingSent()`:

```json
{ "query": "no-such-term-anywhere", "documents_found": 0, "answer": null, "answer_status": "ok_no_evidence", "truncated": false, "truncation_reasons": [] }
```

## Response — budget truncation before generation

From `test_budget_truncation_survives_the_real_http_round_trip` — two retrievable documents, `GRAPH_RAG_MAX_EVIDENCE_ITEMS=1`; the (faked) model tried to cite both surviving-item-id and a trimmed-away id:

```json
{
    "documents_found": 1,
    "truncated": true,
    "truncation_reasons": ["max_items_exceeded"],
    "sources": [{ "...": "only the one surviving id — the trimmed-away id's citation was dropped as ungrounded" }]
}
```

## Response — ambiguous/unauthorized subject (fail-closed)

From `EvidenceRagControllerTest`:

```json
// entity_type without entity_id → HTTP 422
{ "success": false, "message": "entity_type and entity_id must both be given, or neither.", "data": null, "errors": null }

// a student/person in another tenant → HTTP 403
{ "success": false, "message": "You do not have access to this subject.", "data": null, "errors": null }
```

## Response — no AI provider configured

```json
{ "answer": null, "answer_status": "ai_not_configured", "documents_found": 1, "truncated": false, "truncation_reasons": [] }
```
