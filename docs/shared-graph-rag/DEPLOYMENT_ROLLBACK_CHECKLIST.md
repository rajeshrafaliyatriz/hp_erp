# Deployment / Rollback Checklist — G2G

Covers this workstream's additions only (the Evaluation & Integration layer on top of the already-implemented
Shared Evidence Contract — see `docs/shared-graph-rag/TEST_RESULTS.md`).

## Before merging

- [ ] `php artisan test --filter=GraphRag` (or `vendor/bin/phpunit --filter GraphRag`) green — last known:
  40/40, 153 assertions.
- [ ] `vendor/bin/phpunit --group critical-security` green on its own — last known: 14/14.
- [ ] Regression check on adjacent suites (`SharedContext|CapabilityController`) — last known: 26/26,
  unaffected.
- [ ] `php artisan graphrag:evaluate {tenantId}` runs clean; check `docs/shared-graph-rag/EVALUATION_BASELINE.md`
  for last captured scores (10/10 cases, avg 1.00 on all three dimensions as of this workstream).
- [ ] **Review the two doc corrections** in `DEPENDENCY_GAPS.md` and `SECURITY_AND_PERMISSION_VALIDATION.md`
  (struck-through, not deleted) before merging — they correct two claims that were stale, not code behavior:
  `JobRoleGraphController::show`'s tenant check was already fixed (commit `b3dd0bdea`, predates this
  workstream) and `departmentId` was already wired from `EvidenceRagController::ask()`. If reverting this
  workstream's commit(s), don't accidentally revert these doc corrections back to the stale claims — they're
  independently true regardless of this workstream's other additions.

## CI workflow — added, then removed

`.github/workflows/backend.yml` was created from scratch for this repo (none existed before): a single
`phpunit` job plus a separate `--group critical-security` step that fails the build on its own. **It no longer
exists.** It ran the whole suite on every PR/push (about 41–44 minutes each time) and was never a required
check (main has no branch protection or rulesets); it was switched off in GitHub on 22 Dec 2026, then the file
itself was deleted the same day at the owner's request (commit `344e9f49e`). Tests still run exactly as that
workflow did — just by hand: `vendor/bin/phpunit` (or `vendor/bin/phpunit --group critical-security` for the
security-tagged subset).

- [x] ~~Confirm the first real CI run passes end to end~~ — moot; the workflow was removed before this was
  checked off.

## Config to verify

- `config/graph_rag.php` — same shape as EB's/K-12's; no new environment variables introduced by this
  workstream specifically.

## Rollback

- No destructive migrations were added — rollback is a plain `git revert`.
- `.github/workflows/backend.yml` is already gone (removed 22 Dec 2026, commit `344e9f49e`) — nothing to remove
  on rollback.
- See the doc-correction note above before reverting `DEPENDENCY_GAPS.md`/`SECURITY_AND_PERMISSION_VALIDATION.md`.

## Known, disclosed limitations

- The benchmark's "FULLTEXT query" metric is a portable `LIKE`-based stand-in (SQLite can't run MariaDB's
  `MATCH() ... AGAINST()`), clearly labeled as such — never presented as a real MariaDB timing.
- Permission-flavored evaluation dataset cases use a document-search fake that calls the real, unmodified
  `DocumentAccess::visibleTo()` but skips FULLTEXT term-matching, for the same SQLite-compatibility reason.
- Acceptance thresholds in `EVALUATION_BASELINE.md` are proposed, not yet team-agreed.
- No semantic/vector document search exists in this product (`document_library` has no embedding column) —
  pre-existing, deliberate, not revisited by this workstream.
