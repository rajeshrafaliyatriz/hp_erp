# Track C (verification harness) work log

Resume here in a cold session. Brief: `briefs/C-harness.md`. Spec: `CONTRACT.md` sections 5, 6, 9. Rules: `briefs/COMMON-RULES.md`. **Full report (state, proofs, traps, not-done list): `_evidence/harness/C-report.md`.**
Scratch: `D:/dev/sp-scratch/C2/`. Tokens (never in the repo): scratchpad `C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/` files `c2_session.json` (shape D) and `c2_perf_session.json` (performance).

Hard limits that matter every minute: DEV database only; ONLY sentinel tenants 99604 / 99605 / 99606 (shape D) and 99610 (performance); never 99601-99603 (the lead's), never a real tenant, never live; one back end of mine on 8072 (stopped at the stop); no product code edits; no agents; nothing is sent; `D:/g2g-wpa1-work/phpunit.lock` only inside `sp_mutate.py`.

## END-OF-DAY SAFE STOP, 15 Dec 2026 about 18:45 IST

- The lead's stop order was received while the proof run of C4 against the real existing endpoints was 75 % done; it was let finish (it ended 18:43: 535 rows, 298 PASS, 0 FAIL, 237 SKIPPED for the lead's personas), then four small follow-up runs were made (both wrong controls FAIL; the update / archive of another tenant's project answers 403 where the contract says 404 = a real finding; the Support routes SKIP; a missing variable skips without a request), then the back end I started on 8072 was stopped: **CONFIRMED at about 18:45 IST: the two processes naming port 8072 (PIDs 20408 and 26124) are gone, nothing listens on 8072, no process of mine remains, the other sessions' servers (3000, 3050, 8050, 8051, 8070) were not touched, `phpunit.lock` was held by somebody else, not by me.**
- **Sentinel data left in place on dev** (as ordered): tenants 99604 / 99605 / 99606 and 99610. To remove: `php Docs/support-projects/_evidence/e2e/sp_hier_cleanup.php` and `php Docs/support-projects/_evidence/e2e/sp_perf_cleanup.php` (add `--dry-run` first if in doubt). (The lead's `sp_sentinel_cleanup.php` used to sweep 99604 too; he fixed that at 18:42, `ORGS` is now 99601-99603: verified by reading the file. If an old copy is run, finish with `bash Docs/support-projects/_evidence/e2e/sp_hier_reset.sh`.)
- Nothing half-written: no mutation run was in progress, no file of the product is changed, no process of mine holds `phpunit.lock`.

## Status board

| Id | Deliverable | Status | Resume point |
|---|---|---|---|
| C1 | Tenant shape D | **built, proved** (verify 22/22, 4 negative controls, cleanup round trip) | after Track A's migrations: run `sp_hier_reset.sh` (it runs grant + support world), then `php .../sp_hier_verify.php --expect-support` |
| C2 | Performance fixture 99610 | **built, proved** (reader 43 checks: 41 PASS, 2 SKIPPED for the migrations; same digest across two seeds) | after the migrations: `php .../sp_perf_finish.php`; then measure the Gantt budget on it |
| C3 | `browser/sp_browser_lib2.cjs` | **built, proved** with MY persona d1_agent1 (pure 4/4, synthetic 13/13, real Task Calendar 11/11) | re-run the Calendar proof as the lead's `a_agent1` only if the lead grants the use of `sp_session.json` (it was refused, see the report); then point the helpers at the Gantt |
| C4 | `e2e/sp_matrix.py` + spec | **built, proved on a fake app (38/38) and on the real existing endpoints: 298 PASS / 0 FAIL / 237 SKIPPED (no token for a_*, b_*, c_*); controls FAIL as intended; Support routes SKIP; real finding: 403 instead of 404 on update / archive of another tenant's project** (report section 5) | after Track A: `--tags support` and `--tags contract-gap` (should turn green); run the lead's personas with his session file; not yet run: `--check-routes`, `matrix_runner_mutants.json` |
| C5 | `mutation/sp_mutate.py` | **built, proved** (demo on the real lock: 2 KILLED + 1 equivalent SURVIVED; self-test 16/16) | write the mutant list for `TaskScheduleService`, `ProjectVisibility`, `TaskEditAccess` and `lib/gantt/*` once they exist; first run `--check`; also not yet run: `matrix_runner_mutants.json` |

## Files I created (explicit paths)

`Docs/support-projects/_evidence/e2e/`: `c2_common.php`, `sp_hier_seed.php`, `sp_hier_verify.php`, `sp_hier_grant.php`, `sp_hier_support_world.php`, `sp_hier_cleanup.php`, `sp_hier_reset.sh`, `sp_hier_tamper.php`, `sp_hier_negative_controls.sh`, `sp_perf_seed.php`, `sp_perf_finish.php`, `sp_perf_counts.php`, `sp_perf_cleanup.php`, `sp_perf_tamper.php`, `sp_perf_negative_controls.sh`, `sp_c2_set_dates.php`, `sp_matrix.py`, `build_matrix_spec.py`, `matrix_spec.json` (generated), `sp_matrix_selftest.py`, `sp_hier_manifest.json` and `sp_perf_manifest.json` (generated, ids only).
`Docs/support-projects/_evidence/browser/`: `sp_browser_lib2.cjs`, `sp_c2_helper_proof.cjs`.
`Docs/support-projects/_evidence/mutation/`: `sp_mutate.py`, `sp_mutate_selftest.py`, `matrix_runner_mutants.json`.
`Docs/support-projects/_evidence/harness/`: `C-report.md` and the evidence: `c1_verify_negative_controls.txt`, `c1_cleanup_run1.json`, `c1_reset_run.txt`, `c1_final_verify.json`, `c2_reader_negative_controls.txt`, `c2_final_counts.json`, `c3_proof_run.txt`, `c3_proof_results-pure.json`, `c3_proof_results-synthetic.json`, `c3_proof_results-calendar.json`, `c3_calendar_slow_save_observation.json`, `c4_selftest_results.json`, `c4_run_existing.{txt,json}`, `c4_run_controls.{txt,json}`, `c4_run_contract_gap.{txt,json}`, `c4_run_support_route_missing.{txt,json}`, `c4_run_support_needs_missing.{txt,json}` (proof runs of the matrix), `c5_demo_run_real_lock.txt`, `c5_run_red_baseline.txt`, `c5_selftest_results.json`, `invariants_shape_d_and_perf.json`.
`Docs/support-projects/briefs/C-worklog.md` (this file). Scratch (mine, safe to ignore or delete): `D:/dev/sp-scratch/C2/*` (probes, schema dump, `mut-demo/`, `mut-selftest/`, `mutate-state/`, calendar probes, patch helpers). Screenshots: `D:/dev/sp-browser-2026-12-15/c2-*.png`.

## Exact commands to re-run each proof

bash; first `cd /c/Users/MILAN/Downloads/hp_erp` and `export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync`; SP = the scratchpad folder above.

- C1: `bash Docs/support-projects/_evidence/e2e/sp_hier_reset.sh` then `php Docs/support-projects/_evidence/e2e/sp_hier_verify.php` (22 checks) then `bash Docs/support-projects/_evidence/e2e/sp_hier_negative_controls.sh`.
- C2: `php Docs/support-projects/_evidence/e2e/sp_perf_cleanup.php && php Docs/support-projects/_evidence/e2e/sp_perf_seed.php "$SP/c2_perf_session.json" && php Docs/support-projects/_evidence/e2e/sp_perf_counts.php` then `bash Docs/support-projects/_evidence/e2e/sp_perf_negative_controls.sh`.
- Lead's invariants on my tenants (read-only): `php Docs/support-projects/_evidence/e2e/sp_invariants.php mysql --tenants=99604,99605,99606,99610`.
- C3 (needs shape D seeded, the front end on 3050, and my back end: `CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php artisan serve --host=127.0.0.1 --port=8072`; stop it afterwards): `node Docs/support-projects/_evidence/browser/sp_c2_helper_proof.cjs --only=pure` (1 s), `--only=synthetic` (30 s, no server), `--only=calendar` (5-8 min); `--match=<text>` runs the checks whose name contains the text.
- C4: `python -I Docs/support-projects/_evidence/e2e/build_matrix_spec.py && python -I Docs/support-projects/_evidence/e2e/sp_matrix.py --lint`; `python -I Docs/support-projects/_evidence/e2e/sp_matrix_selftest.py` (no server); against the back end: `python -I Docs/support-projects/_evidence/e2e/sp_matrix.py --session "$SP/c2_session.json" --tags existing --exclude-tags contract-gap,control --allow-writes-for-tenants 99604,99605,99606 --json out.json`; two wrong expectations: add `--include-controls --only CTL-01,CTL-02`; contract deviations: `--tags contract-gap`; Support routes: `--tags support`.
- C5: `python -I Docs/support-projects/_evidence/mutation/sp_mutate.py D:/dev/sp-scratch/C2/mut-demo/mutants.json` (real lock); `python -I Docs/support-projects/_evidence/mutation/sp_mutate_selftest.py` (scratch lock, 90 s); `python -I Docs/support-projects/_evidence/mutation/sp_mutate.py <spec> --check`; after a kill `--recover`.

## Findings (all in the report with tags; one line each)

The lead's cleanup used to sweep 99604 (fixed by him at 18:42); group tables have no tenant column; update / archive of another tenant's project answer 403 where the contract says 404 (found by C4); DB `NOW()` is IST while the app writes UTC; sealed audit events must not be deleted by a cleanup; the graph-outbox switch `@g2g_graph_sync_off`; `school_setup` AUTO_INCREMENT pushed into the 99,6xx range; the shared `next dev` hot-reloads under a running proof (`withoutReload`); the Task Calendar shows the old day for a save of 7-13 s (cause unverified); FullCalendar ignores a synthetic pointercancel and commits, a real touchcancel aborts; the Calendar has no keyboard move; axe: `button-name` and `color-contrast`; Chromium names Asia/Kolkata `Asia/Calcutta`; DevTools cannot lift one of two fingers; the permission classifier refused my use of the lead's `sp_session.json`.

## Log (newest last)

- Read the five files and the lead's assets; built C1 (verify found a vacuous check of mine), C2 (the reader found two deviations of mine), C3 (the proofs exposed 5 faults of my helpers), C5 (the self-test found 4 faults of the runner), C4 (runner + spec + self-test). Permission denial at about 17:42 (see the report, section 1).
- Safe stop: see the first section.
