<!-- verbatim final report of a read-only sub-agent, saved 2026-12-21 by the Master Setup session; agent-read until re-checked -->

# Cold review of the Master Setup plan

I found 17 problems. The first six should change the plan's shape. I read the working tree as-is and queried no database. Six of the plan's claims held and four did not; the ledger is at the end of section A.

## A. Verified claims

**Held (read in source):**
- `carry_forward` has no behavioural reader. Its only readers are `LeaveTypeApiController.php:66,121,163,174`, `Catalogue/Adoption.php:142,152` and `HritSources.php:37`.
- `LeaveAnalyticsService.php:24` caps entitlement at 180, and `:135-136,:177-189` special-case `LTY001` and `LTY009`.
- `PayrollController.php:4020-4057` treats `pending` as paid, has no `deleted_at` filter, interpolates raw SQL and ignores leave type. It also has no `sub_institute_id` predicate on the leave query.
- `OrganizationSettingsController.php:96-97` reports `calendar` as not enforced, and nothing else reads `org.working_days` or `org.financial_year_start_month`.
- `leaveAuthorisationStore` updates by id only and returns inside its loop (`LeaveAuthorisationController.php:153-166`). For `type=API` it also takes the tenant from request input (`:116-117`).
- Legacy `leave-apply` writes no `chargeable_days` (`ApplyLeaveController.php:214-232`), so legacy leave counts as 0 days (`LeaveAnalyticsService.php:101`).
- Encashment divides by 31, matches pay heads by name and has the `user_id <=` bug (`leaveEncashmentController.php:224,293`).
- The launcher test pins seven rows per column (`platform-launcher-panel.test.tsx:134`). `sections.ts` has 7 services and 7 setup entries.
- No test references `LeaveAnalyticsService`, `LeaveDayCounter` or `getTotalDays`.
- The next `DB-CHANGELOG` row is 132.

**Did not hold, or only partly:**
- **"PayrollController gets one call site in `getTotalDays`" is wrong.** Leave days are computed in at least three independent places:
  - The payslip at `:2179-2200` recomputes loss of pay as `daysInMonth - getTotalDays` (`:2199`). Last month's payslip therefore changes if `getTotalDays` changes.
  - The monthly report at `:2413` and `:2438-2449` uses its own calendar-day `countDays`.
  - `getTotalDays` itself.
- **"db3 is a rehearsal clone, nothing on live" is wrong.** `DB-RULES.md:5,71` says db3 is live. It is MariaDB 10.1 and "there is no separate rehearsal copy". A `zz_probe_` scratch table is created on production after the owner's go. D1 in Part 9 misdescribes this to the owner.
- **The plan's calendar claim is incomplete.** `org.timezone` is read by Workflows (`RunExecutor.php:471`, `AutomationService.php:502`). More importantly, the plan's holiday finding (`:3932-3937`) is understated. `:3936` uses `FIND_IN_SET` on a blank `department`, so org-wide holidays are dropped entirely. `LeaveDayCounter.php:186-191` treats a blank department as org-wide.
- **The launcher line cite is wrong.** `:162` is the AI-capability switch. The service switch default is `:141`. The substance holds.
- **Part 9 says "three questions" but lists ten (D1-D10).** Only D2, D5 and D6, and arguably D3, are business decisions. D1 is already set by `DB-RULES`. D8, D9 and D10 are engineering choices.

## B. Findings, ranked

**1. The calendar unification breaks "legacy byte-identical" and "don't break valid configs".**
- Section 4.5 wires `WorkCalendar` into leave, attendance and payroll for every tenant.
- Today there are at least four working-week stores. `hrms_weekdays` supports half days. `org.working_days` is a 7-character mask with no half day and no stored rows. `tbluser` per-employee flags are unset for 88% of employees, per the `2026_10_07_120000` migration docblock. `hrms_department_schedules` is a template.
- `LeaveDayCounter.php:138-160` gives an unconfigured tenant (tenant 6) seven chargeable days. Making `org.working_days` ('1111100') the authority changes their numbers. It also loses tenant 3's half Saturday.
- The Leave Configuration holiday tab already edits `hrms_weekdays`, so a Master Setup calendar writing `org.*` is a third editor.
- **Change:** the Master Setup calendar adapter targets `hrms_weekdays` and `hrms_holidays`. Retire `org.working_days` or derive it from them. Read `org.financial_year_start_month` in `leaveYearBounds`, which is safe because the default of 4 matches today. Defer payroll and attendance calendar unification to a separate owner-approved change, because it changes pay.

**2. A stored accrual ledger is the wrong default.**
- Balance is derived on read by design. `LeaveRequestApiController.php:905-908` says cancellation needs "no compensating write, nothing to get out of step".
- Apply allows any request when entitlement is 0 (`:347`, `if ($entitled > 0 && …)`). If the accrual job has not run, or is "scheduled only with your word", the ledger total is 0 and balance enforcement silently turns off.
- **Change:** use a hybrid.
  - Compute open-period accruals on read, as a pure function of append-only policy versions and employee dates.
  - Persist only decisions: opening, carry-in, expire, encash and adjust. Write them lazily, once, at period close, with a NOT NULL deterministic `ref_key`. A nullable column in a unique index lets duplicates through.
  - That removes the cron, the dry-run machinery, the staleness failure and the reconciliation report. It also means a changed past policy cannot rewrite history, because versions are append-only.

**3. The opening-balance and switch semantics are missing.**
- The plan says nothing about orgs that already have `hrms_leave_allocation` rows.
- Real data is stale. Tenant 6 allocated for 2025 and has not rolled forward (`MeDashboardService.php:673-682`). Entitlement 0 means unlimited today.
- Switching an org to the engine can therefore start enforcement for people who are unrestricted today.
- Switching off can revert to a stale allocation grid, or to "unlimited", so "off restores today's behaviour" is not guaranteed.
- If opening equals the remaining balance and used days are still summed over the cycle, days get deducted twice.
- **Change:** specify an `opening` row stamped at the cutover date, and which requests count against it. Add a read-only shadow comparison (legacy balance versus engine balance per person) that must show zero unexplained differences before switching.
- Make the engine project its annual total back into `hrms_leave_allocation`, so legacy readers keep working and rollback is real. Make the allocation grid read-only for engine orgs. Otherwise it becomes an inert control.

**4. Shared-file reach is badly underestimated.** The patch list omits these, all verified in source:
- `ResolvesLeaveContext.php:119-120,140` hardcodes April-March for every Leave API controller. Calendar-year and anniversary cycles need this trait changed, plus `LeaveAnalyticsService.php:32,81-82`. Leaves that straddle the boundary fall out of both years. `store()` also refuses leave outside the leave year (`:264`).
- Allocation is written by `LeaveTypeApiController::syncAllocation` (`:345`), `LeaveAllocationApiController` and the legacy `HrmsLeaveController`.
- Balance or entitlement is read by `MeDashboardService.php:678-727`, `HritSources.php:94`, `leaveEncashmentController`, `LeaveSummaryReportController` and `LeaveReportApiController`.
- `DepartmentMergeService.php` and `DepartmentsDedupe.php:62` have hard-coded table lists for department repointing. Polymorphic department `scope_id` rows in `g2g_ms_assignment` are not on those lists. After a department merge, those employees silently fall back to the org default.
- **Change:** cut Stage A cycles to the financial year only. Register the new tables in the merge lists. Decide the writer lock-down explicitly.

**5. Concurrency is unaddressed, and PHPUnit cannot test it.**
- `store()` checks overlap and balance (`:297-360`) and inserts at `:445` with no transaction or lock.
- `applyDecision` updates with no `status='pending'` predicate (`:1099-1102`). For requests with no approval chain, two simultaneous decisions race.
- `phpunit.xml:32-33` runs on in-memory SQLite. SQLite has no `FIND_IN_SET`, which `LeaveDayCounter` and `getTotalDays` use. It also has no row locks, no 10.1 index-prefix limit and no non-strict truncation.
- **Change:**
  - Use the employee's `tbluser` row as the mutex, taken with `FOR UPDATE` in apply, decide and period-close.
  - Add `AND status='pending'` plus an affected-rows check to `applyDecision`.
  - Prove it with a two-process script on dev MariaDB. Label every SQLite result as not proving MariaDB behaviour. Dev is 10.11 and strict, live is 10.1 and non-strict.

**6. The payroll bridge is the riskiest item, and the "paid/LOP split" is under-specified.**
- Payroll iterates per date adding `day_type`, and `totalDays` is an additive formula (`:4137`). An LOP day with no attendance is simply not added.
- A request-level `lop_days` has no defined mapping onto dates.
- `approved_lwp` is a decision-time status that payroll already understands (`:4057-4062`, `:2179`).
- Stamping the split at submit goes stale, because the balance changes before approval.
- Per-employee payroll already took 28-66s at 122 employees against a 60s PHP limit (`:3966-3988`). A per-employee resolver call makes it worse.
- **Change:**
  - Express LOP through existing `approved_lwp` rows. This avoids the new columns on the hot table and any payroll patch.
  - Add a bulk "resolve all employees as of a date" path.
  - Defer encashment payroll lines. Payroll has no encashment head, so a screen that writes only a ledger row would be a decorative setting.

**7. The design is over-engineered for one use case.**
- A generic registry, policy, version and assignment model across about 35 areas is built from leave alone.
- "Generated flip tests" are not generic. Each reader needs bespoke fixtures.
- Named policy plus version plus assignment is three entities where one scope-keyed, effective-dated row set meets every stated requirement. Presets can write scope rows directly.
- **Change:** build leave and the calendar concretely. Extract the registry only when the second area lands. Keep the "no setting without a reader" test, which is cheap and valuable.

**8. The "employee category" scope has no verified column.**
- I found no category column on `tbluser`. `employment_type` appears only on talent jobs and applications.
- The goal card "make contract staff follow a different policy" depends on an attribute that may not exist.
- **Change:** verify the column read-only first. Otherwise cut the scope to department and employee, or carry the attribute via Field Settings.

**9. Timezone and date semantics are missing.**
- `config/app.php:86` sets `'timezone' => 'UTC'`. `ResolvesLeaveContext.php:140` (`date('n')`) and the cancel check `:954` therefore use UTC. An IST user at 03:00 on 1 April is still in the previous leave year.
- **Change:**
  - Compute accrual per tenant using `org.timezone`.
  - Run the job daily, catching up all missed periods.
  - Store amounts as integer hundredths, not floats.
  - Decide up front: no retroactive effective dates, accrual for active employees only, no exit proration.
  - Add leap-year and rehire test rows.

**10. Legacy side doors are an API contract, not just a security bug.**
- `leave-apply` and `leave-authorisation-store` serve `type=API` clients through `is_mobile` response shapes.
- Adding a tenant predicate to `leave-authorisation-store` can break group-delegate approvals. `applyDecision` itself notes that approvers are "not necessarily a member" of the institute (`:1067-1070`).
- Group hierarchy (institutes under a parent tenant) is never mentioned in the plan. It does not say whether policies inherit from a group.
- **Change:** get an owner decision on the mobile and group contract before touching these endpoints.

**11. The `db3`/live confusion should be fixed in D1.**
- `DB-RULES.md:45-46` adds hazards for new tables. A column over 191 characters in a unique index breaks on 10.1's 767-byte prefix limit. A first `NOT NULL DEFAULT CURRENT_TIMESTAMP` column gets `ON UPDATE` and rewrites timestamps on live.
- **Change:** add both to the plan's 10.1 safety test.
- Data (the menu row, backfills) belongs in artisan commands, not migrations (`DB-RULES.md:24`). The plan puts a data row in a migration.

**12. Security, with a concrete cross-tenant hole.**
- `assignment.scope_id` and the leave-type ids embedded in the payload JSON are polymorphic with no foreign key, so a client could name another tenant's ids.
- The repo has precedent for exactly this bug (F-101, `LeaveRequestApiController.php:192-197`).
- **Change:**
  - Validate every referenced id against the token's tenant.
  - Validate the payload against the registry schema with a size cap and a strict key allowlist. Live is non-strict and truncates silently.
  - Throttle the preview with `AiRateLimit:platform`, as `routes/fields.php` does.
  - Make guessing another tenant's policy id return 404.
  - Strip HTML from names and notes.

**13. Contradictions with the user's rules.**
- Two entitlement stores coexist (allocation versus policy), along with two carry-forward homes (the `hrms_leave_types.carry_forward` boolean versus the payload).
- The 4.4 payload promises about 25 knobs (notice days, gender eligibility, documents, back-dating, sandwich rule). Each needs an enforcement reader or it is a decorative setting.
- A module rail with seven empty modules is placeholder UI.
- **Change:** show only areas that are DONE. Keep the NOT REACHED list in the checklist file.

**14. Human gates are not agent-runnable.** Five unaided testers and the owner's walkthrough must be reported as NOT RUN until a person does them.

**15. Parallel-session hazards.**
- `routes/api.php` is dirty with Talent edits and CRLF/LF warnings.
- `docs/agentic-crm/DB-CHANGELOG.md` is dirty, and an untracked talent migration (`2026_12_21_100000_add_hiring_manager_to_talent_job_postings.php`) will likely claim row 132.
- The real git index holds 4 staged deletions of `Docs/platform-services/field-settings/_evidence/...`, which would sweep into any commit that uses it.
- `core.ignorecase=true`, and both `docs/` and `Docs/` are tracked.
- In g2gv0, `components/shared/scaffolds/page-tabs.tsx` is dirty, and the plan wants to build on `PageTabs`.
- **Change:** use a private index. Give DB-CHANGELOG rows an `MS-n` label. Do not build on `page-tabs.tsx` until its owner commits.

**16. The Phase 4 parallelism is weaker than it looks.** The payroll bridge depends on the data model, and the front end depends on the API contract. Only the golden master, the engine as a pure function and the shell run truly in parallel.

**17. The launcher fix is real but small.** An eighth row makes `heights(platform)` [7,8] and fails `:134`. Updating the test is fine, but it is a deliberate shared-file patch.

## C. Top three riskiest Stage A items, and the cheapest proof

1. **Payroll bridge.** Capture `getTotalDays` (the `json` and `totalDays` outputs) for sentinel employees over three months on dev before any edit, and pin it as a golden master. Prove NULL-stamped leave is byte-identical, and that one stamped case matches a hand calculation.
2. **Calendar unification.** Record per-tenant chargeable-day counts before and after for every tenant with no engine switch. They must be identical. Otherwise scope the calendar to engine orgs only.
3. **Balance, opening and concurrency.** Build a pure accrual function with about 20 hand-worked table cases (monthly, joiner, leap year, mid-month change, carry cap, rehire). Add a read-only shadow diff of legacy versus derived balances per tenant. Add a two-process race script on dev MariaDB.

## D. Minimum-conflict sequencing

1. Golden master and read-only evidence first. No shared files.
2. New domain files plus one provider line in `bootstrap/providers.php`, and the menu-row artisan command.
3. Leave patches behind the per-tenant switch, one commit per file, with DB-CHANGELOG last and labelled `MS-n`.
4. Frontend `registry.ts`, `icons.tsx` and the launcher as a single small commit, rebased on the Workflows and Field Settings commits.
5. Payroll last, or not at all.

## E. Five changes to make first

1. Correct the db3 framing. Db3 is live, so every "rehearsal" is a production write that needs the owner's go. Reduce Part 9 to the real business decisions, which are D2, D5 and D6.
2. Replace the stored accrual ledger with compute-on-read accrual plus lazily persisted decisions. Specify opening balance, switch and rollback, and the per-employee row lock.
3. Make the calendar adapter target `hrms_weekdays` and `hrms_holidays`. Do not touch payroll or attendance counting, so legacy stays byte-identical.
4. Cut Stage A to leave plus the calendar. Use the financial-year cycle only, ship only settings that have a reader, and express LOP through `approved_lwp`. Defer encashment payroll lines and the generic registry for the other areas.
5. Add a complete leave-reader inventory (item 4) and a cross-tenant id validation plan (item 12). Add a real-MariaDB test lane, because the PHPUnit suite on SQLite proves nothing about concurrency, `FIND_IN_SET` or 10.1.

### Critical Files for Implementation
- C:\Users\MILAN\Downloads\hp_erp\app\Services\Leave\LeaveAnalyticsService.php
- C:\Users\MILAN\Downloads\hp_erp\app\Http\Controllers\Api\Leave\LeaveRequestApiController.php
- C:\Users\MILAN\Downloads\hp_erp\app\Http\Controllers\Payroll\PayrollController.php
- C:\Users\MILAN\Downloads\hp_erp\app\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveContext.php
- C:\Users\MILAN\Downloads\hp_erp\docs\agentic-crm\DB-RULES.md
