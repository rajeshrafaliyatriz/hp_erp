# Benchmark Results — G2G

**Generated, not hand-typed** — by `php artisan graphrag:benchmark 301 --iterations=20` on 2026-12-16T06:33:03+00:00.

**INFORMATIONAL ONLY — NOT A CI GATE.** No CI workflow exists in this repo at all (one briefly did; removed
22 Dec 2026 at the owner's request — see `DEPLOYMENT_ROLLBACK_CHECKLIST.md`), so nothing automated reads this
file or fails a build on these numbers. This is a point-in-time measurement against a synthetic, isolated in-memory database (60 seeded
documents, one job-role competency, one HTTP round trip shape) — useful for relative comparison between runs and for spotting a
step that is unexpectedly slow, never as an absolute production SLA.

## Results

| Metric | p50 (ms) | p95 (ms) | p99 (ms) |
|---|---|---|---|
| Document query step (LIKE stand-in for FULLTEXT) | 0.37 | 1.43 | 4.72 |
| `EvidenceOrchestrator::build()` (documents + competency graph facts) | 2.83 | 6.81 | 54.34 |
| Full HTTP round trip (`POST /api/ai/evidence/ask`, fake model provider) | 97.49 | 236.81 | 982.79 |

Peak memory for the whole run: **56.00 MB** (`memory_get_peak_usage(true)`, cumulative
for the process — PHP does not support resetting this counter mid-run, so this is one figure for everything above, not per-metric).

## Index check

Every SQL table the Evidence Contract's retrieval path actually queries already carries a `sub_institute_id` (or equivalent
tenant-scoping) index, confirmed by reading their migrations, not assumed:

- `document_library.sub_institute_id` — indexed (`database/migrations/2026_10_05_120000_create_document_library_table.php`).
- `s_user_jobrole.sub_institute_id` — indexed (`database/migrations/2025_06_12_070052_create_s_user_jobrole_table.php`), read by
  `GraphRagRetriever::contextFor()`'s SQL ownership re-check.
- `tbluser.sub_institute_id` — indexed (`database/migrations/2025_04_30_083830_create_tbluser_table.php`), read by the same check.

**No missing tenant-scoping index was found.** This is a negative result, reported honestly rather than omitted.

## Performance Tuning Recommendations (write-up only — not implemented here)

### 1. A short-TTL cache for evidence retrieval

This codebase already has a precedent for exactly this shape: `App\Domain\Reports\ReportQueryExecutionService::execute()`
wraps an expensive, side-effect-free query in `Cache::remember($key, self::CACHE_TTL_SECONDS, fn () => ...)`, where `$key` is a
content-addressed hash of the query's own inputs (report type + module + definition + tenant) and the TTL is a short, fixed
180 seconds — "long enough to absorb a page's own double-fetch ... short enough that nobody reasonably calls the data stale".

The same shape applies to `EvidenceOrchestrator::build()`'s retrieval phase, with one rule that must never be relaxed: **the cache
key may ONLY be built from `tenantId + query + subject (callerId / jobroleId / departmentId)` — never from `roleCategory`,
`authorizationScope`, or anything else that expresses WHO is asking or WHAT they are allowed to see.** A cache keyed on the
retrieval inputs alone is safe because `EvidenceAccessGate`/`DocumentAccess` still run, for real, on every cache HIT exactly as
on a MISS — only the raw `DocumentSearchService`/`GraphRagRetriever` result would ever be memoized, never the authorization
decision over it. Caching a role or an access decision is precisely the mistake that turns a stale cache into a privilege-escalation
bug the next time someone's access changes (see `EvidenceSecurityTest::
test_a_second_call_reflects_the_callers_current_access_not_the_first_calls` for the proof that this does NOT happen today — a
future cache must preserve that, not quietly undo it).

Proposed shape (not implemented):
```php
$key = 'graphrag.retrieval.' . md5(json_encode([$tenantId, $query, $callerId, $options['jobroleId'] ?? null, $options['departmentId'] ?? null]));
$items = Cache::remember($key, 30, fn () => $this->documentItems(...) + $this->competencyItems(...)); // pre-access-gate, pre-budget
// EvidenceAccessGate::apply() and EvidenceBudgetEnforcer::apply() still run on every call, hit or miss.
```
A 20-30 second TTL (shorter than the Reports example's 180s, since evidence retrieval backs a conversational "ask" flow where a
document uploaded seconds ago should become findable quickly) is a reasonable starting point, pending real traffic data.

### 2. A retry-budget config for the one model-call step

`AiModelClient::complete()` is the one network call in this whole pipeline (`EvidenceRagController::ask()`'s `$this->ai->complete(...)`
call) and today it is a single attempt — any transient failure (timeout, 503, rate limit) surfaces immediately as `ai_call_failed`
rather than being retried. Proposed: a small, bounded retry budget alongside the existing `graph_rag.budgets` config —
`config('graph_rag.budgets.model_call_max_attempts', 2)` and `config('graph_rag.budgets.model_call_retry_backoff_ms', 250)` — used
only for the specific transient-failure class Laravel's HTTP client already distinguishes (`ConnectionException`, a 429/5xx
response), never for a 4xx configuration error (wrong key, bad request shape) where retrying cannot help and only adds latency.
The existing `maxRoundTripWallClockMs` budget (`EvidenceBudget`) already bounds the END-TO-END request, so a retry budget must stay
inside that envelope, not alongside it — e.g. at most one retry, with its backoff small enough that two attempts plus retrieval
still fits inside the existing 15-second default.

## What this does NOT claim

- The "document query step" number above is a portable LIKE-based stand-in, never a real MariaDB `MATCH() ... AGAINST()` FULLTEXT
  timing — that SQL is not valid SQLite grammar at all, and running it for real would mean benchmarking against this product's
  shared dev database, which this command is explicitly designed never to touch.
- This is a synthetic 60-document corpus, not production-scale data — these numbers describe relative cost between
  the three steps, not an absolute latency guarantee at real document-library volume.
- No real AI provider is called (`Http::fake()`) — the HTTP round-trip number measures this pipeline's own overhead, never a real
  model's response latency.
