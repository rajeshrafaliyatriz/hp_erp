# T1 pay parity harness (Track C, 22 Dec 2026)

Proves the shift / attendance / schedule merge did not move anyone's pay. READ-ONLY on every database. Credentials are read from `hp_erp/.env` at run time (`DB_*` = dev, `DB3_*` = db3) and are never printed.

## Run it

From any folder, PHP 8.2 CLI with `pdo_mysql`, `vendor/` installed (the harness boots only Illuminate's database layer, not the application):

```
C:\xampp\php\php.exe ss_t1_parity.php dev      # about 2 min
C:\xampp\php\php.exe ss_t1_parity.php db3      # 2 to 10 min (remote latency; run 0 took 9 min)
C:\xampp\php\php.exe ss_t1_parity.php both     # dev, then db3, never in parallel
```
Options: `--out-dir=DIR` (default `run/`: the recomputed CSVs land here), `--frozen-dir=DIR` (default `../stage0`), `--skip-inputs`, `--skip-recompute`, `--only-tenant=N`, `--only-ym=YYYY-MM` (a partial run is not a verdict).
Offline helpers (no database): `--check-frozen` (check 1 only) and `--diff EXPECTED.csv ACTUAL.csv`.
Exit code 0 = every hard check passed, 1 = a check failed, 2 = a guard or setup problem. Save the output: `... both > T1-run-N-after.txt`.

## What it checks (all must pass)

1. **Frozen files**: every `B-*.csv` in `_evidence/stage0` still has the sha256 written in `B-baseline-manifest.md`.
2. **Payroll code**: `PayrollController.php` has the git blob the baseline ran (`db9e73bc...`). Contract D2(a): payroll code does not change.
3. **Live inputs**: the rows payroll reads on the host (`hrms_attendances`, `tbluser.status / department_id / saturday_in_date`, leaves, holidays, weekdays, settings) are re-read with the manifest's own SELECTs and compared with the frozen files: the exact sha256, a hash over the frozen window only (baseline tenants, months before Dec 2026), and a row-by-row list (removed / changed / added in window). New tenants, new users and the open month are reported as information, not failure.
4. **Recompute**: the EXISTING `PayrollController::getTotalDays` and `getSaturdayLateCount` are run for every frozen tenant-month (screen and PDF call shapes) and the CSV is compared with `B-recompute-<host>.csv`. PASS = byte-identical, or every one of the baseline rows identical with the only differences being rows of tenants/users that did not exist at the freeze (listed by class).

## Read-only guards (all printed in the run output)

- The connection class refuses, in PHP and before any network traffic, everything that is not SELECT/SHOW/EXPLAIN (and `FOR UPDATE`, `INTO OUTFILE`); insert, update, delete, affectingStatement and unprepared are refused unconditionally. A self-test sends nine forbidden statements through it at start and requires all nine to be refused.
- The PDO session starts with `SET SESSION TRANSACTION READ ONLY` (an init command, so it is re-applied on a reconnect); `@@session.tx_read_only = 1` is asserted before and after.
- The statement tally printed at the end counts only what was sent, and must be SELECT only.
- The DB facade that `PayrollController` uses is asserted to be the connection of the host under test (see the defect below).

## Defect found in the first attempt (kept for the record)

`T1-run-0-first-attempt-FLAWED-harness.txt` / `run0-first-attempt-FLAWED/`: in a `both` run the DB facade kept the FIRST host's connection, so db3's payroll recompute silently read dev's rows and showed 14 false differences (tenants 19, 20, 3, 6, November 2026) although db3's inputs were identical. The same run also counted its own refused self-test statements in the verb tally. Both are fixed (`Facade::clearResolvedInstances()`, same-object assertion, tally after the guard). A db3-only rerun with the old code was byte-identical, which is how the cause was found. **Do not use the flawed files as evidence.** `T1-run-0-before.txt` (+ `run0/`) is the valid run 0.

## Files

| File | What |
|---|---|
| `ss_t1_parity.php` | the harness |
| `T1-run-0-before.txt`, `run0/` | run 0, before any merge code touches payroll: the baseline is stable |
| `ss_t1_mutation_proof.py`, `T1-mutation-proof.txt` | proof the harness catches a changed value (on COPIES of the frozen files; no production code, no database write) |
| `ss_mutate_c.py`, `ss_mutation_proof_c.txt` | mutation proof of Track C's unit and feature tests (on COPIES of the classes) |
| `ss_gen_compliance_config.php` | writes `config/shift_compliance.php` from `D-compliance-rules.json` (`--check` = drift check) |

## How a payroll-read column flip breaks T1 (the mutation, described; production code is not touched)

Payroll reads only `tbluser.status`, `department_id`, `saturday_in_date` and `hrms_attendances`. The one rule that reads a roster time is `getSaturdayLateCount`: `TIME(punchin_time) > TIME(tbluser.saturday_in_date)` on the 2nd Saturday. Only two user-months in the data exercise it (tenant 3, user 6: Saturday 2025-12-13 09:30:44 and 2026-02-07 12:03:32; their `saturday_in_date` is 09:00:00, `saturday_out_date` 13:01:00), so:
- Flipping the compared column to `saturday_out_date` makes both punches "not late": `B-recompute-db3.csv` rows `db3|3|2025-12|6` and `db3|3|2026-02|6` change `sat_late_count` 1 -> 0 and nothing else (proved on a copy: M3 in `T1-mutation-proof.txt`).
- Flipping it to `monday_in_date` changes NOTHING on this data (Monday 09:00:00 = Saturday 09:00:00): an equivalent mutant. Do not use it as a proof.
- Changing one user's `saturday_in_date`, or one punch time, in the frozen copy (M1, M2) fails check 1 (sha256 differs from the manifest) and check 3 names the user/row and the column.
- Changing a roster column payroll does not read (M4) fails only check 1 (the file changed); check 3 correctly stays green.

## Limits (stated, not hidden)

- The harness runs the code in THIS working tree; whether the code deployed on dev and db3 is the same is unverified.
- Dec 2026 is excluded (the screen uses `now()` as the end date of the current month), as in the baseline. A re-baseline after month end is the lead's call.
- Live data keeps moving: tenant 6 on db3 punches daily (the open month, ignored), and on dev another effort writes sentinel tenants 99801-99804 (reported as new data, never as a failure). If a frozen-window row changes, that is a real difference and the run fails.
