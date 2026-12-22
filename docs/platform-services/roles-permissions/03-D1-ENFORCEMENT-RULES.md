# D1: menu rights on the API write routes, phase 1 (shadow mode)

14 Dec 2026. Owner's word: "haa aa krvu che" (phased: the most sensitive modules first, two weeks of shadow, then enforce). Written for the engineers who will read the log and flip the switch.

## What it does

`App\Http\Middleware\EnforceMenuRights` (global, registered in `bootstrap/app.php`) looks at every WRITE request (POST, PUT, PATCH, DELETE) whose path a rule in `config/menu_rights_enforcement.php` names. It asks the same question every other gate asks (`MenuRight::can`: the organisation's own row first, then individual deny > group deny > individual allow > group allow > deny) whether the caller's role holds the right the request needs on the screen it belongs to.

| Mode | What happens | How |
|---|---|---|
| **shadow** (the default) | nothing changes for anybody. A refusal that WOULD have happened is counted in `menu_right_shadow_log` after the response has gone out | nothing to set |
| **enforce** | the request is answered `403 {"code":"menu_right_denied","rule":"..."}` before the controller runs; counted as `enforced` | `MENU_RIGHTS_MODE=enforce` (all rules) or `MENU_RIGHTS_ENFORCE_RULES=leave-configuration,recruitment` (just these) |
| **off** | nothing is read, written or refused | `MENU_RIGHTS_MODE=off` (the kill switch; beats everything) |
| brake | keep one rule in shadow while the rest enforce | `MENU_RIGHTS_HOLD_RULES=performance` |

Order of precedence: off > hold list > enforce list > the rule's own pinned `mode` > the global mode. A mistyped mode is shadow, never enforce. After editing `.env`: `php artisan config:clear`.

**What it never does:** judge a GET; judge a person without a usable token (the route's own gate answers as before); refuse an administrator (`administrator_bypass`, on); refuse because a menu row is missing on a host; refuse because of an internal error (shadow ignores it, enforce lets the request through; reported once). A POST needs Add OR Edit unless the rule says which (`actions`, `action_paths`); PUT and PATCH need Edit; DELETE needs Delete.

**Reading the log:** `php artisan rights:shadow-report --days=14` (`--rule=`, `--tenant=`, `--connection=live`, `--json`). Per rule it prints how many writes were EVALUATED (so "nobody would be refused" is evidence and not silence), how many would have been refused, by how many roles of how many organisations, and who (organisation, role, route, right needed, hits, last seen). Only requests that SUCCEEDED are counted as refusals: enforcing would not have changed what a person saw when the route failed anyway.

## The 24 rules (205 of the 1,566 write route-methods; the rest are other modules, or deliberately not judged)

Menu rows are named by `access_link`, never by id (ids differ between hosts). Counts are write route-methods the rule judges today (`MenuRightsEnforcementRulesTest` fails if a pattern stops matching a real route, or a route is judged twice).

| Rule | Screen (menu row) | Routes | Judges |
|---|---|---|---|
| employee-directory | Employee Directory (22) | 9 | create (Add); status, transfer, invite, bulk centre, documents, `shifts/assign` (Edit) |
| payroll-types / salary-structure / payroll-deductions / monthly-payroll | Payroll Type 105, Salary Structure 106, Payroll Deduction 108, Monthly Payroll 140 | 2 / 2 / 2 / 3 | the `store` upserts (Add or Edit), rollover (Add), orphan resolve and lock (Edit), the two POST-as-delete routes (Delete) |
| employee-ledger | Employee Ledger (498) | 2 | record a salary payment (Add), reverse it (Delete) |
| performance-compensation | Performance (49) or Compensation (50), hidden rows | 15 | appraisals, bonus, compensation: create, bulk, edit, decision, delete |
| performance | Performance (49), hidden row | 17 | cycles, goals, calibration sessions, review bulk / delete / advance / reminder |
| leave-configuration | Leave Configuration (165) | 11 | leave types, holidays, weekly off, entitlements, approval workflow, roles |
| expense-categories / expense-claim-payment / expense-advance-payment | Expense Categories 493; Unpaid Claims 497 **or** Expense Approvals 492; Employee Advances 495 | 3 / 1 / 1 | categories; paying a claim or an advance |
| attendance-admin | Manage Employee Attendance (433) | 3 | corrections, the weekly template, applying it to people (a payroll input) |
| department-management | Department Management (13) | 35 | departments, and the processes, SOPs, policies and rules of a department, run cancel / skip |
| department-employees | Department Management (13) **or** Employee Directory (22) | 2 | putting people into or taking them out of a department (the route's own gate lets either screen's View do it today) |
| shift-master / centers / organization-profile | Shift Master 489, Centers 502, Organization Profile 12 | 3 / 3 / 1 | the screen's own saves |
| disciplinary-library | Disciplinary Library (207) | 4 | records |
| recruitment / hiring-team | Recruitment 47, Administration 178 | 30 / 3 | postings, applications, interviews, offers, screening, assessments; the hiring-team panel |
| onboarding / offboarding / mobility | Onboarding 48, Offboarding 171, Mobility and Succession 52 | 27 / 10 / 16 | journeys and tasks, cases, moves |

## Deliberately NOT judged (a rule on these would count honest work as a refusal, or protect nothing)

- **The caller's own records** (the controller already answers "your own"): leave apply / withdraw / cancel, expense claims and advances, punches, regularisations, office-hours requests, one's own review self-rating (`PUT api/performance/reviews/{id}` is the subject, the manager and HR in one route, field by field), notes, attachments, saved views, process-step claim and complete, onboarding next steps, travel visits.
- **The approval chain**: leave and expense decisions, attendance regularisation and office-hours decisions, the requisition decision. They are decided by who the item was routed to (`hrms_leave_role_permissions`, `ExpenseRoles`), not by a screen right: a reporting manager approves without being HR.
- **POSTs that only READ**: report filters in payroll, leave and recruitment analytics, the attendance schedule preview (18 routes).
- **The public candidate links** (careers apply, assessment answer, offer response): the candidate is not a user.
- **The document stores** (`api/account/documents`, `api/documents/folders`: owner/ACL in the controller, one endpoint for four screens), the report builder (owner-scoped saved reports), and the IDMS API of `/documents_new` (no menu row).
- **The Compliance Library**: `settings/institute_detail` is one URL for four forms; only `formName=complaince_library` is this screen, and the engine does not read bodies.
- **Misfiled routes**: `PUT employees-management/{id}/task-card-color` is the Task Calendar's, and restoring an employee document is done from the Document Library.

## What the mapping found that is bigger than D1 (reported, not changed here)

1. **25 department writes had no route gate at all** (processes, SOPs, policies, rules, runs), and the run start / cancel / skip have no role check in the controller either: only the buttons were hidden. Today's shadow log will show who edits department content; enforce is what closes it.
2. `api/departments-management/*` and `api/job-postings*` use `anyaccess:admin+hr,<screen>@view`: **anyone holding View on the screen already passes every write**. Enforce is what narrows this.
3. Legacy writes with no or a too-wide gate and no React caller (RP-029): `user/add_user` (the controller's own gate from this review covers it), `hrms/update_user_att` (no role gate), `hrms-in-time/store`, `hrms-out-time/store`, `hrms-general-setting/store` (open to the read-only `executive` and `auditor` roles), and four orphan library routes (`api/job-role-tasks`, `api/jobroletexonomies`, `api/skills`, `api/jobrole-skill/store`) with no middleware. The full route-by-route research is `_evidence/d1-route-mapping-report.md` (produced by a read-only sub-agent; its `[verified]` and `[inferred]` tags are its own, I re-checked the rules against the real route table, not each controller).

## Is it safe to enforce yet? (read-only, `_evidence/rp_d1_rules_check.php`, `d1-rules-check-*.txt`)

- **Not the two performance rules, whatever the log says.** Rows 49 and 50 are hidden (status 0) and **no role on dev or db3 holds Add, Edit or Delete on them** (0 roles). Enforcing today would refuse every non-administrator, HR included. The rights have to be given first (or the Performance Center has to follow the visible Talent rows): an owner decision.
- **Most HR-facing rules:** on db3 only 4 to 5 roles hold any write right on the payroll, leave, recruitment, onboarding, offboarding, mobility, disciplinary and shift screens, and **HR managers (3 roles, 14 people), HR executives (1/1), department heads (2/15), reporting managers (1/1) and recruiters (1/1) hold none**. These roles pass the route's own `profile:admin,hr` gate today, so enforcing now would newly refuse them. That is exactly what the two weeks of shadow are for: the report names who really writes, and the owner either gives those roles the right in Role and Permissions or accepts the refusal.
- Broad already: employee ledger and expense categories (33 roles), expense payment (41, 59), attendance admin (30), centres (44).

## Flip procedure (two weeks after the code is deployed)

1. `php artisan rights:shadow-report --days=14 --connection=live`. A rule is ready when it was evaluated on at least ten days and the report says `clean: ready to enforce`, or every role it names is a role whose missing right the owner has decided is intended.
2. For a rule with "review": give the named roles the right in Role and Permissions (no deploy), wait, re-read the report.
3. Enforce one rule: `MENU_RIGHTS_ENFORCE_RULES=<rule>` + `php artisan config:clear`. Watch `rights:shadow-report` for `enforced` rows for a day. Roll back with `MENU_RIGHTS_HOLD_RULES=<rule>` or `MENU_RIGHTS_MODE=off`.
4. Only then the next rule. Ask the owner to remind: the first report is due about two weeks after the deploy.

## Deployment prerequisites

The table `menu_right_shadow_log` must exist before the code runs: **created on dev and on db3 on 14 Dec** (`_evidence/shadow-log-table-dev-20261214.md`, `shadow-log-table-db3-20261214.md`, rehearsal on a scratch table first: `shadow-log-rehearsal-db3-20261214.txt`). On any other host: `php artisan migrate --path=database/migrations/2027_01_13_090000_create_menu_right_shadow_log_table.php`. Without the table nothing breaks: the count fails quietly (one warning per process) and requests go on.

## Verification (14 Dec 2026)

- `tests/Feature/MenuRightsEnforcementTest.php` (24 tests: shadow, enforce, off, the phased flip and the brake, administrator bypass, self-service, every method, any-of-several-screens, method-led patterns, a dead log table, an internal error, the report) and `tests/Feature/MenuRightsEnforcementRulesTest.php` (7 tests: the REAL rule list against the REAL route table; no dead pattern, no route judged twice, the never-judged list, shadow by default).
- Mutation proof `_evidence/mutate_d1_backend.py`: 30 deliberate breakages of the engine and of the rule list, each expected to turn a test red.
- The real stack, `_evidence/rp_d1_realstack_probe.cjs` (a real `php -S` server, real Sanctum tokens, the DEV database, throwaway people of two throwaway organisations): **shadow 10 of 10** (HR without the right is not refused and is counted once, the second call is the same row with hits 2, an administrator is not counted, an employee is refused by the route's own gate as before and that failed call is not counted, once the role holds Edit the call is allowed and not counted again), **enforce one rule 7 of 7** (403 `menu_right_denied`, the controller did not run, the refusal is counted, an administrator passes, the right takes effect at once without a restart), **kill switch 3 of 3** (the write goes through and nothing is written to the log).
