# Leave-accrual oracle (Master Setup, Phase 1)

1. `ms_oracle.py` is an independent reference calculator written from the spec only (Python 3 stdlib, no repo code). `ms_oracle_cases.json` holds 71 hand-worked cases (58 `cycle_summary`, 13 `apply_request`), each with `id`, `description`, `inputs`, `expected`, `workings`.
2. A PHP test loads this SAME JSON file, so PHP and Python see identical inputs. For `kind=cycle_summary` it calls its accrual code with `inputs.policy`, `inputs.employee`, `inputs.usage`, `inputs.as_of`, `inputs.fy_start_month` and asserts every key of `expected` is equal (all amounts are integer hundredths; dates are ISO strings; event lists are chronological objects).
3. For `kind=apply_request` it passes `inputs.policy`, `inputs.state.balance`, `inputs.request_days` (also hundredths) and compares `paid_days`, `lop_days`, `blocked`.
4. Run the oracle on its own with `python -I run_cases.py` (exit 1 on any FAIL); the last run is in `RESULTS.txt` (71 of 71 pass). Twelve deliberately wrong variants of the oracle (floor rounding, overflowing month-add, fresh-days-first, grant on exit day, ...) were each caught by at least one case.
5. A case that disagrees means one side is wrong: re-work the `workings` by hand before touching either; do not edit an expectation just to make code pass.

## Ambiguities resolved (the PHP side must follow these or the spec must be amended)
- **A1 FY start month** is an org-level input (`inputs.fy_start_month`, default 4), not a policy field.
- **A2 "As of D" = close of business on D.** Grants, usage and end-of-day expiries dated D are all included, so as_of on the last day of a cycle already shows the year-end carry/expiry.
- **A3 First-period grant is dated the join date** (not the period start), and eligibility is tested on that date; with `eligibility_after_months` > 0 it is therefore always skipped (never back-filled).
- **A4 "End of the Nth month after the cycle start"** = last day of the Nth calendar month counting the start month as month 1 (FY April, N=3 -> 30 Jun); carried days are still usable on that day.
- **A5 Month-end clamp for service months:** 31 Jan + 1 month = 28/29 Feb (not 3 Mar), so months completed uses a clamped add-months.
- **A6 `by_month` on a monthly policy is invalid** (ValueError); `by_month` counts the join month whole, `by_day` counts join date to period end inclusive, divisor = days in the cycle (365/366) or the month; rounding half-up on integers.
- **A7 Exit suppresses grants only** (dated on or after exit_date). Expiry and year-end carry events keep running on the exited record (EX-04); a rehire is a separate record that sees nothing of the old balance (RH-02).
- **A8 Debt:** a negative balance at cycle end is carried as a negative `carried_in` in every mode (never forgiven); a later grant offsets it first.
- **A9 `max_balance`** clips the grant against the whole balance (carried included), is not applied to carried-in itself, and a fully clipped grant emits no event (only amounts > 0 are listed).
- **A10 Consumption** takes carried-in days before fresh days; usage is not validated against the balance; usage dated before the join date is an error.
- **A11 `apply_request`:** `paid=false` makes every day LOP and never blocks; `block` and `allow_negative` refuse the WHOLE request (no partial pay, no LOP) when it exceeds the room; a negative balance counts as 0 available (room = balance + limit for `allow_negative`).
