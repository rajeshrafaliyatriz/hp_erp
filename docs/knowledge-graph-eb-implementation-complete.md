# Enterprise Brain Knowledge Graph Integration — Consolidated Implementation Reference

Status key used throughout: **IMPLEMENTED & TESTED** / **IMPLEMENTED, NOT LIVE-EXECUTED** (code+tests exist, never run against live Neo4j) / **PARTIALLY IMPLEMENTED** / **BLOCKED** (needs external access/approval) / **NOT IMPLEMENTED**.

## 1. Architecture

G2G's own knowledge graph (`app/Services/Graph/GraphSchema.php`, 32 labels / 48 trigger-fed SQL tables) is the canonical shared ontology. This integration adds a **bounded, read-only cross-reference layer**, not an ingestion of Enterprise Brain's own domain model (which is not accessible — see §2). Enterprise Brain's own backend (`hpbrain_backend`) is a separate codebase not present in this environment; only 4 of its MySQL tables are reachable, on the SAME physical database as G2G's own tables. **Status: IMPLEMENTED & TESTED.**

## 2. Source tables and field mappings

| Touchpoint | Confirmed real columns (live `information_schema`, 2026-12-08) | Row count | Eligible (real G2G tenant) |
|---|---|---|---|
| `hpbrain_signals` | `id`(UUID), `tenant_id`, `dedupe_key`, `org_id`, `source`, `classification`, `rule_key`, `priority`, `severity`, `confidence`, `related_entity_type`, `related_entity_id`, `status`, `metadata`(JSON), `created_by`, `created_date`, `updated_date`, `department_id` | 5 | 5 (100%) |
| `hpbrain_evidence` | `id`, `tenant_id`, `signal_id`, `source`, `evidence_type`, `content`(JSON), `provenance`(JSON), `confidence`, `hash`, `version`, `status`, `created_by`, `created_date`, `observed_date`, `ledger_sequence` | 25,953 | 413 (1.6%) |
| `hpbrain_reasoning_steps` | `id`, `tenant_id`, `case_id`, `signal_id`, `mental_model_id`, `step_order`, `description`, `confidence_score`, `created_by`, `created_date` | 41 | 34 (83%) |
| `hpbrain_entity_mappings` | `id`, `tenant_id`(string, `'*'` wildcard supported), `source_system`, `source_entity`, `source_field`, `universal_entity`, `universal_field`, `mapping_type`, `transform_expression`, `lookup_table`, `is_active`, `created_by`, `created_date`, `updated_date` | 1,083 | 843 (78%) |

No migration for any of these 4 tables exists in `hp_erp` — they are owned by Enterprise Brain's own, inaccessible codebase. **Status: IMPLEMENTED & TESTED** (schema verified live; mapping logic tested in `EnterpriseBrainGraphAdapterTest`).

**Native G2G entities** (Organization/Department/Role/Capability-Competency/Task) were already fully mapped in `GraphSchema.php` before this work — unaffected, untouched. **Status: IMPLEMENTED & TESTED (pre-existing).**

**Fully mapped**: `hpbrain_signals` (100%).
**Partially mapped**: `hpbrain_evidence`, `hpbrain_reasoning_steps`, `hpbrain_entity_mappings` — a real G2G tenant exists, but a majority of `hpbrain_evidence` rows (98.4%) belong to Enterprise Brain's own standalone pilot tenants with no corresponding `school_setup` row here.
**Unsupported / cannot be mapped safely**: any row whose `tenant_id` doesn't resolve to a real `school_setup.id` — these are SKIPPED, never synced, never fabricated (25,787 rows total, §"Phase 2" below).
**Dangling references**: 408 evidence + 25 reasoning-step rows whose `signal_id` doesn't match any `hpbrain_signals` row — these STILL sync as real nodes, only the edge is omitted. Full IDs in `docs/knowledge-graph-eb-dangling-{evidence,reasoning-steps}-2026-12-08.csv`.

## 3. Canonical UID rules

`eb:<Label>:<tenant|global>:<pk>` — product-scoped prefix, reserved specifically so it can never collide with G2G's own `g2g:<Label>:<tenant>:<pk>` scheme, confirmed by a live `SHOW CONSTRAINTS` check: the existing `g2g_node_uid_unique` constraint is declared on the `:G2gNode` *label itself*, so it already enforces uniqueness for `eb:`-prefixed uids too, at the database level — not just application discipline. **Status: IMPLEMENTED & TESTED** (deterministic-formula unit test + live constraint confirmation).

## 4. Node and relationship ontology

4 new labels (`EbSignal`, `EbEvidence`, `EbReasoningStep`, `EbEntityMapping`) under a 7th `GraphSchema` family, `FAMILY_ENTERPRISE_BRAIN` — deliberately kept out of `nodes()`/`edges()` (the 48-table trigger universe). 4 relationship types: `ABOUT` (EbSignal→Person/Department), `IN_DEPARTMENT` (EbSignal→Department, a genuinely separate column/edge from `ABOUT`), `EVIDENCE_FOR`, `REASONING_FOR`. Every node AND relationship carries `source_product`/`source_schema_version`/`source_table` (relationships were missing this stamp until this session — found and fixed). **Status: IMPLEMENTED & TESTED.**

## 5. Tenant isolation

`EnterpriseBrainGraphAdapter::resolveTenant()` validates every row's `tenant_id` against a live `school_setup` snapshot; a non-matching numeric tenant is skipped (never synced), `'*'` is treated as global (null `sub_institute_id`, entity_mappings only) — confirmed 0 of 1,083 live rows actually use `'*'` today, so this path is defensively implemented but currently untriggered by real data. G2G endpoint nodes (`ON CREATE SET` guard) are never modified when they already exist. Cross-module/cross-tenant HTTP access is gated by a second, independent permission (`/ai/knowledge-graph/enterprise-brain`), tested across all 4 requested categories (authorized/unauthorized/general-KG-without-EB/cross-tenant) in `EnterpriseBrainGraphAuthorizationTest` (10 passing tests). **Status: IMPLEMENTED & TESTED.**

## 6. Ingestion pipeline

A resumable, bounded-batch POLL (`g2g:eb-crossref-sync`), not a trigger drain — hp_erp doesn't own `hpbrain_*`, so no trigger can exist there. Checkpointed in `eb_crossref_sync_state` (migrated, live). Failure-map retry discipline identical to `GraphBackfillCommand`'s own proven fix. **Newly tested this session** (`EbCrossRefSyncCommandTest`, 7 tests): dry-run writes nothing (to Neo4j or the checkpoint), `--execute` syncs eligible rows only, a second no-op run issues zero extra Cypher, a failed row is recorded and retried without reprocessing successes, a simulated mid-batch-crash resume is safe and idempotent, a foreign-tenant row never reaches Neo4j, and a missing-migration run fails with a clear message rather than a raw SQL error. **A real bug was found and fixed while writing these tests**: `checkpointTableExists()` used a raw MySQL-only `information_schema` query that silently returned `false` under any non-MySQL connection (including the test suite), which had made this entire command's write path untestable until now — switched to `Schema::hasTable()` (confirmed safe on both sqlite and this estate's live MariaDB 10.1; re-verified live afterward, no behavior change on production). **Status: IMPLEMENTED & TESTED.**

## 7. API endpoints and request/response examples

`/ai/knowledge-graph/modules/enterprise_brain/graph`, `/sync-health`, `/search` (with `labels[]=EbSignal` or blanket), `/labels/{label}/graph`, `/nodes/{label}/{uid}`, `/path` (generic), `/path/organization-role-capability` (new, templated — validates the resolved path is a legal Organization→Department→Person→JobRole→Competency chain, not just that labels/relationship-types are known). All EB-labeled traffic through every one of these is gated by the second permission. **Status: IMPLEMENTED & TESTED** for the authorization layer (10 tests); the templated-path endpoint's own logic is unit-tested (`GraphPathTemplates`) but has no dedicated controller-level HTTP test — a disclosed, minor gap, not closed this session.

## 8. Permissions

Second, independently-grantable right `/ai/knowledge-graph/enterprise-brain`, seeded administrator-only (20 real profiles, verified against the live grant count after migration), default-deny for everyone else. Checked per-request inside `GraphBrowserController` (not pure route middleware, since EB labels are reachable through several routes shared with 6 other families) via `RequirePlatformRight` called directly — zero duplicated authorization logic. **Status: IMPLEMENTED & TESTED, EXECUTED LIVE** (the menu-entry migration has actually run against the live database).

## 9. Retry and failure handling

Per-row JSON failure map (`eb_crossref_sync_state.last_error`), retried first on every subsequent run, cursor always advances past a fully-attempted batch regardless of individual row outcome. **Status: IMPLEMENTED & TESTED** (this session's new command tests).

## 10. Dry-run and execution commands

```
php artisan g2g:eb-crossref-sync --batch-size=2000              # dry-run (default), read-only
php artisan g2g:eb-crossref-sync --execute --batch-size=2000    # real sync, all 4 touchpoints
php artisan g2g:eb-crossref-sync --touchpoint=hpbrain_signals --execute   # one touchpoint only
php artisan g2g:eb-crossref-sync --reconcile                     # count-only, read-only
php artisan g2g:eb-crossref-rollback                              # preview, read-only
php artisan g2g:eb-crossref-rollback --execute --confirm          # actually roll back
```
Dry-run empirically confirmed read-only (checkpoint row count 0 before and after a real dry-run invocation against live data). **Status: IMPLEMENTED & TESTED for dry-run and the command's internals; `--execute` has never been run against live Neo4j — BLOCKED on your separate explicit approval.**

## 11. Reconciliation

`docs/knowledge-graph-eb-phase-c-reconciliation-procedure.md` — attribution-based (queries exactly what this integration's own ownership filter identifies), not a global-count delta, specifically because an unrelated, unattributed writer is active on the shared instance. Includes a dedicated query to separately surface that other writer's activity rather than conflating it with Enterprise Brain's own result. The 2 primary attribution queries were run live (read-only) this session and confirmed correct (returned the expected 0/0 pre-sync state). **Status: IMPLEMENTED, NOT LIVE-EXECUTED** (design validated against real data; the actual post-`--execute` reconciliation hasn't run because `--execute` hasn't run).

## 12. Rollback and recovery

`EbCrossRefRollbackCommand`: preview by default (read-only), `--execute --confirm` (both required) to delete, 5-condition ownership filter shared identically between preview and execution (grep-confirmed, zero divergent Cypher), relationships deleted first with plain `DELETE` (never `DETACH`, cannot touch a node), nodes deleted second under the same filter a `g2g:` node structurally cannot satisfy. Tested (`EbCrossRefRollbackCommandTest`, 3 tests: preview never deletes, `--execute` alone is refused, `--execute --confirm` issues exactly the 2 expected statements in the right order with the right filter). **Known limitation, documented**: rolls back everything this integration has ever synced, not just the latest run — no per-run marker exists. Does not touch `eb_crossref_sync_state`. **Status: IMPLEMENTED & TESTED, NOT LIVE-EXECUTED.**

## 13. Known limitations

- Enterprise Brain's own backend/ontology is inaccessible; this is a bounded cross-reference, not a full integration of its domain model.
- 98.4% of `hpbrain_evidence` and 22.2% of `hpbrain_entity_mappings` rows belong to tenants that don't exist in this G2G instance (Enterprise Brain's own pilot data) — by design, skipped, not an adapter defect.
- 408 evidence + 25 reasoning-step rows reference a `signal_id` with no corresponding row — synced edgeless, documented with full IDs, not fabricated.
- **Tenant 22's Organization→Department→Person chain is real and verified; the Role/Capability half is NOT** — confirmed live this session: `s_user_jobrole`, `competency`, and `jobrole_competency_map` all have **zero rows** for tenant 22. The templated organization-role-capability path cannot be demonstrated end-to-end against this tenant's actual data; it would need a tenant with real role/competency data to validate live.
- A shared Neo4j relationship-count drift (112,980→112,988 across 5 observations) remains **UNKNOWN/UNATTRIBUTED** — not caused by this integration (verified: zero writes performed), not explained by either of G2G's own known write pathways, still pending the 3 operations confirmations.
- Rollback has no per-run granularity.
- The templated-path HTTP endpoint lacks a dedicated controller-level test (unit logic + auth pattern are tested; the full request/response round trip is not).

## 14. Remaining dependencies

- **Operations/infrastructure** (blocking live execution's full confidence, not the code itself): the 3 outstanding confirmations about the shared Neo4j instance's other writer.
- **Your separate explicit approval**, twice: once for `--execute`, once (separately) for any rollback `--execute --confirm`.
- **Enterprise Brain team**: no API/webhook/versioned contract exists for the 4 touchpoints; this is a direct-SQL poll against tables hp_erp doesn't own. Whether the 25,787 skipped rows and 433 dangling references represent a real data gap on EB's side is a question for that team, not something resolvable from here.
