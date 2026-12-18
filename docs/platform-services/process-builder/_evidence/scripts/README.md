# Helper scripts of the 15 Dec 2026 session (copies, kept so a fresh session can reuse them)

Copied from the session scratchpad at the end of the day. None holds a secret (checked with a pattern grep). Every one points at the OLD session's scratchpad folder or at `pb_session.json`, which is NOT in the repository (it holds 3-hour Sanctum tokens): before running a script, change its `S=` / `SP=` / `SESSION` path to your own scratchpad, and make a fresh session file with
`php docs/platform-services/process-builder/_evidence/e2e/sentinel_seed.php <session-file OUTSIDE the repository>` (run `sentinel_cleanup.php` first if the sentinel organisations 99401/99402 still exist).

| Script | What it does | Notes |
|---|---|---|
| `pu.sh <phpunit args>` | one PHPUnit run under ONE hold of the shared lock `D:/g2g-wpa1-work/phpunit.lock` (20-minute stale rule); prints the tail (`PU_TAIL=n`) | the lock's `trap ... rmdir` is set only AFTER the lock is won, so stopping a script that is still waiting never removes somebody else's lock. Use `--filter '(A\|B)'`, never `'/(A\|B)/'` (Git Bash turns a leading slash into a path and runs nothing, exit 0) |
| `verify_all.sh` | the whole Process builder back-end set + the baseline files that share code, under one lock hold | prints the MUTANT-marker count before and after |
| `verify_A.sh`, `verify_B.sh` | the same for Track A and Track B alone | |
| `verify_FE.sh` | front end: `node --import tsx --test` on `lib/process` and `lib/platform`, eslint with the repo's own binary, `tsc --noEmit` (baseline: 13 errors in other sessions' files, none in ours) | run from anywhere; never `npx eslint` |
| `final_e2e.sh` | the independent real-stack end-to-end (`_evidence/e2e/pb_e2e_api.py`), linked tasks OFF on :8050 then ON on :8051 | needs both back-end servers up and a fresh session file; one after the other (`artisan serve` is single-threaded); last result 100/100 and 101/101 at 17:55-17:59 on 15 Dec, BEFORE the review fixes |
| `live_migrations_check.php` | read-only `migrations`-table check of a host | |
| `head_check.cjs`, `dept390_check.cjs` | small Playwright checks (head persona; Department tab at 390 px) | |
| `fe_each.sh` | runs EVERY `lib/process` test file on its own with a 300 s cap and prints one line per file (a red screen test can spin for minutes inside a wait loop, so the whole folder is never run at once) | logs go to `scratchpad/fe/` |
| `final_e2e_16dec.sh`, `e2e_fresh.sh` | the extended end-to-end (adds journey J12) with fresh sentinels: `e2e_fresh.sh` = `sentinel_cleanup.php` + `sentinel_seed.php` + `final_e2e_16dec.sh`; the ids of the people, departments and profiles now come from the session file, never from the script. NEVER start two runs at once (a TaskStop kills the shell, not the python child: look for `pb_e2e_api` processes) | needs the servers on :8050 (links off) and :8051 (`TASK_LINKS_ENABLED=true`) |
| `make_manifest.py`, `compare_manifest.py` | write (and compare with) the manifest of this task's files per repository, and copy them to `D:/dev/pb-backup-2026-12-15` | `compare_manifest.py` only reads |
| `patch_migrator.py` | the patch that added the read-back to `LegacyMigrator::apply` (already applied; kept as a record) | |
| `commit_private.py` | commits EXACTLY a list of paths through a private index (`<repo> <branch> <message file> <paths file> [--blob PATH=BLOBFILE] [--plan]`); compare-and-swap on the branch tip; refuses a directory; never pushes | use `--plan` first. DB-CHANGELOG is committed as a blob: HEAD's file + only row 124 (see the handover) |

The mutation harnesses are in `../mutation/` (one per track: `python -I mutate_track_x.py`; one lock hold; a byte-for-byte restore is part of the result).
