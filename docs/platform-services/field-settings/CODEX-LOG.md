# Codex log (Field settings): one line per finished step

`date | step | what changed | check command | result`

I understand this is one sequential ownership task across hp_erp and g2gv0.
The first repository is Laravel on Milan-2 and the second is Next.js on milan1.
The field engine is tenant-scoped and the organisation must come from the token.
One resolver decides field visibility for forms, lists, filters, exports and reports.
Every answer goes through ValueStore::persist, with validation, roles and audit there.
CustomFieldsGuard validates before host routes and saves only after a successful host response.
Database work must be additive, MariaDB 10.1-safe, and never use runtime DDL or JSON columns.
I first read the handover and named contract documents before changing product code.
I then verify both worktrees, the read-only database state, and the required field test suites.
After S1, I take only the first eligible TODO step, red-test it, prove it, record it, and commit explicitly.

2026-12-16 | handover written by Claude | CODEX-HANDOVER.md, CODEX-PROMPT.md, this log, `_evidence/tools/fs_commit_private_index.sh` | none (docs) | nothing for Codex has run yet: start at S0
2026-12-16 | S0 | read the named handover, progress, contract, checklist and decisions documents; recorded 10-line orientation | read-only document review and top-of-log check | verified: orientation recorded; no product code changed
2026-12-16 | S1 | verified both branches, commit objects, staged state, other-session paths, read-only dev/db3 state and required suites; saved `_evidence/s0-s1-20261216.md` and refreshed step-0 DB snapshots | `git status`; `git log`; `git cat-file -t`; `git diff --cached --name-only`; `fs_db_check.php mysql/live step0-20261216`; locked PHP batch; `node --import tsx --test "lib/fields/**/*.test.ts" "lib/fields/**/*.test.tsx"` | verified: PHP 560 tests/7097 assertions; front end 736 tests/60 suites; both exit 0
2026-12-16 | S2 | ran the confirming real-browser pass for Add Employee, Edit employee, Directory CSV and searched Suspend; committed evidence redacts session-bearing request details | `STEPS=3,4,5,6 node docs/platform-services/field-settings/_evidence/browser/fs_review_pass.cjs` | verified: 16 of 16 named checks `ok`; unverified: browser runner recorded two HTTP 500 console responses during step 4

Before S3 commit — senior review:
(a) Organisation scope: no application behaviour changed; the browser evidence exercised organisation 99501 through token-authenticated sentinel sessions, and no new read/write path was added.
(b) MariaDB 10.1 / absent column: no schema or application query changed; the read-only db3 probe ran on MariaDB 10.1.48, and this commit contains evidence only.
(c) Other readers: no table, route or shared application file changed, so no caller surface was altered.
(d) Failed test before change: none for S3; S3 records S0-S2 evidence only. S2's named browser checks were green on the confirming run.
(e) Not run: no full regression, no mutation harness, and no diagnosis of the two unverified HTTP 500 console responses.
(f) Files outside the step: none; only hp_erp field-settings log/evidence paths are staged by the private-index script. Other-session paths remain untouched.
2026-12-16 | S3 | committed the explicit hp_erp field-settings log and evidence paths as `b5152d8b`; first shell attempt failed because PowerShell had no `bash`, then the installed Git Bash executable succeeded | `C:\Program Files\Git\bin\bash.exe docs/platform-services/field-settings/_evidence/tools/fs_commit_private_index.sh /c/Users/MILAN/Downloads/hp_erp Milan-2 /d/dev/fs-s3-commit-message.txt <six explicit docs paths>` | verified: commit created; unrelated worktree changes remain uncommitted and untouched

Before S4 commit — senior review:
(a) Organisation scope: this step changes progress documentation only; it grants no read or write access to any organisation.
(b) MariaDB 10.1 / absent column: no schema, query or runtime path changed; MariaDB 10.1.48 compatibility is unaffected.
(c) Other readers: no application table or route changed; only documentation readers consume these statements.
(d) Failed test before change: the S4 text check would fail if FS-041, A2/S5 notes or corrected open-state wording were absent; it passed after the edit.
(e) Not run: no PHP, front-end, browser, database, mutation or accessibility suite was run for this documentation-only step.
(f) Files outside the step: none; only `00-PROGRESS.md` and `CODEX-LOG.md` are being committed, and other-session files remain untouched.
2026-12-16 | S4 | added FS-041 as a reported legacy issue; corrected the stale adapter/commit/open-state wording; recorded A2 as read from prior evidence and the S5 test fix with an explicit not-rerun tag | `Select-String` required-term text check against `00-PROGRESS.md` | verified: all required corrections are present; no product code changed

Before S5 commit — senior review:
(a) Organisation scope: no production permission changed; the added characterization test uses token-owned test organisations A/B and asserts that an older-route sensitive answer stays out of audit rows.
(b) MariaDB 10.1 / absent column: no migration or schema query changed; this step mutates/restores PHP source only and runs on the test database abstraction, not db3.
(c) Other readers: the legacy answer route and FieldAudit are exercised by the named tests; no production caller or table definition changed.
(d) Failed test before change: the first new-test baseline failed because the fixture used the older-route administrator to create a field (403 vs expected 201); after changing creation to `fieldsAdmin()`, the baseline was green. Every intentional mutation then made its named tests red.
(e) Not run: no browser pass, full PHP regression, front-end suite, db3 check, mutation harness outside this new server-review harness, or accessibility run.
(f) Files outside the step: none; the modified test, new harness, result JSON, raw-output evidence and this log are all named by S5. No production source or other-session path was touched.
2026-12-16 | S5 | added the legacy adapter sensitive-audit characterization and the server-review mutation harness with result/raw evidence | `C:\Python313\python.exe -u docs/platform-services/field-settings/_evidence/mutation/mutate_fields_server_review.py` | verified: baseline green; 9 of 9 killed; 0 survivors; files restored byte for byte
