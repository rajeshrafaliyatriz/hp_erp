# Golden master BEFORE the payroll change (S2 / F1, recorded 30 Dec 2026, before any edit of PayrollController.php)

Tags: **[verified]** I ran it. Read-only: the harness refuses every statement that is not SELECT/SHOW/EXPLAIN in PHP (self-tested at start), the session is `READ ONLY`, and the run's own tally says `{"SELECT":22603}` (9 forbidden statements were refused by the wrapper's self-test). Ids and numbers only.

## What is pinned
| Thing | Value |
|---|---|
| Engine under test | `app/Http/Controllers/Payroll/PayrollController.php`, git blob `1139c22440e1dda7b0b67e4c334042e5bc56a32a` (working tree = HEAD, `git hash-object` equal) |
| Repository HEAD | `972cfe8a1` on `Milan-2` |
| Host | dev (`202.47.117.220`, MariaDB 10.11), database `hp_erp` |
| Harness | `Docs/platform-services/shift-schedule/_evidence/parity/ss_t1_parity.php dev --out-dir=<this folder>/run1` (unchanged, 121 s) |
| Inputs | the frozen 22 Dec 2026 months Jul to Nov 2026 plus today's data; December 2026 is excluded (the open month uses `now()` as its end date) |
| Output | `run1/T1-recompute-dev.csv`, 2,036 user-months, sha256 `bbb94f14b83738398269cab74b59c0a807e6362cb58a162575e1c5104ce93de1` |
| Log | `T1-before-run-1.txt` (sha256 in `SHA256SUMS.txt`) |

## Result [verified]
- **The recompute is BYTE-IDENTICAL to the 22 Dec baseline `B-recompute-dev.csv`** (sha256 equal, 2,036 rows, 0 differences). So (a) the engine did not change between 22 Dec and now (the controller blob differs from the baseline's `db9e73bc`, but the diff touches only lines before 2300), and (b) no baseline input moved: check 3 of the harness reports every frozen table identical in the frozen window (new rows only for tenants 19 and 20, reported as information).
- The harness prints `T1 RESULT: FAIL` only because its check 2 compares the controller blob with the 22 Dec one (`db9e73bc`), which is expected after any payroll commit between those dates and is replaced here by the pin above.
- 250 of the 2,036 user-months have payable days above 0 (tenants 19: 5, 1: 4, 20: 3, 21: 6, 3: 30, 6: 108, 7: 94). The other 1,786 are people with no attendance and no leave, which the engine forces to 0.

## How the AFTER run is compared
Same harness, same inputs, run again after the payroll change; the two CSVs are joined on (tenant, month, user) and every difference gets a reason code from its components (`weekoff_plus`, `att_plus`, `holidays_plus`, `sandwich_minus`, `sat_late_minus`, ...). `payroll-diff.md` (in the folder above) holds the table. Sunday-only people and people with no roster must be byte-identical; "other" must be 0.
