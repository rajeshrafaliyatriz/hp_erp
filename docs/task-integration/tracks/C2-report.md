# Track C2 report - the CRM mirror: ongoing organization owner, lean descriptions, safe actor, visibility, school year, deleted records, 7-day event window

Tags: verified = I ran it; source = read in source; inferred; unverified. 9 Dec 2026 session (clock 8 Dec). No server, no commit, no sub-agent, DB reads only (read-only runner), no writes except sqlite tests.

## Final result (verified)
`php -d max_execution_time=0 vendor/bin/phpunit --no-progress --colors=never --filter CrmAssignmentMirror` -> OK, 175 tests, 2192 assertions (10 files; 22 PHPUnit deprecation notices, cause not investigated). Neighbours run once after the last code change: LinkedTaskServiceTest 35, CalendarFeedLinkedEventsTest 8, SupportQueueAndProjectLinkTest 28, SchedulerHardeningTest 10: all OK (verified). `php -l` clean on every PHP file I touched (verified). Mutation batch: 50 of 51 mutations went red with named tests and "restored identical" (1 did not apply, M56); sources byte-identical to my saved copies afterwards (verified, cmp).

## Files changed (all inside my list)
- config/task_link_sources.php - rewritten: `organization` = the one ongoing entry (`nature`, `owner`, `ends_when`, `changed_via`, `replaces`), `org_account` removed, lean description for every entry, `visibility` + `create_window` on calendar_event.
- app/Services/TaskManagement/CrmMirror/CrmAssignmentMirror.php - rewritten around runType (actions) and runOngoingType (responsibilities); new: repointLegacyLinks, endGoneRecords/goneQuery, selection/windowSelection, active-actor rule, counters. MirrorTemplate.php and TenantSyear.php unchanged.
- app/Console/Commands/SyncCrmAssignmentTasks.php - summary lines, no-year line. app/Http/Middleware/MirrorCrmAssignments.php - reports no-year once per run.
- Tests: CrmAssignmentMirrorTest, RegistryTest, CommandTest edited (old behaviour -> new); CrmAssignmentMirrorOrgAccountTest rewritten (old-link folding, owner-edit path); NEW CrmAssignmentMirrorOngoingTest (27), LeanTest (13), RecordGoneTest (17), EventWindowTest (13). CrmAssignmentMirrorFixtures.php NOT edited (outside my pattern).

## Work items
1 One responsibility per customer - DONE. Key = CRM organization id; holder = 360 owner else CRM assigned_to; either change moves the SAME task; both empty (or archived 360 account, or organization deleted/gone) -> completed through moveTaskStatus + `source_completed_at`, last holder kept; owner back -> same task reopened and moved; 360 account with no CRM organization -> nothing; two accounts -> one task; title "Look after customer: X" when the account's lifecycle is customer else "Look after organization: X", renamed on change. Old `org_account` links: re-pointed (same task) when the organization has none, completed as duplicate when it has one, completed when no CRM organization (tested, idempotent, dry run predicts it).
2 Ongoing hygiene - DONE: `restamp_syear` every pass (also found by the window when nobody edited the record), `revive`, stale `task_date`/`planned_start_date` cleared, deleted/archived ends it.
3 Lean descriptions - DONE for every entry + census test (token denylist incl. address/excerpt, resolves `extra` SQL and `lookups`) + behavioural test with markers in every personal/amount column of 18 record types.
4 Active actor - DONE (`status=1`, `deleted_at IS NULL`, same tenant; creator else assignee). 5 Visibility - DONE (PRIVATE both ways, dry run predicts it).
6 School year - DONE: `skipped_no_academic_year` in the run result, command warning + summary line, middleware `report()` once per run. Not deduplicated across requests (a CRM write on such a tenant reports each time).
7 Deleted records - DONE: soft/hard-deleted (anti-join, not windowed, so it needs no `updated_at`), deleted event, CANCELLED event -> open action task completed + marked, counted `ended_record_gone`; a person-deleted action task stays deleted (SKIP_TASK_GONE, in dry run too); finished tasks untouched; restored record reopens the mirror-ended task.
8 Counters - DONE: `ongoing_created, ongoing_moved, ongoing_ended, ongoing_reopened, ongoing_repointed, skipped_no_academic_year, ended_record_gone, event_window` at top level (sums) and per type.
9 Everything else kept (one task per record, close/reopen, nothing sends, switch off = inert) (verified by the existing 45 mirror tests).
Lead's extra item (7-day window) - DONE: calendar_event gets a task only if start date <= today+7 (past+open included); second selection finds unlinked/open/owned/CRM-linked events with start in [today, today+7] without an edit; `event_window` counted; daily series of 10 -> 7, clock moved -> the next 3, re-run changes nothing; tenantsWithWork includes tenants with such events.

## Registry (type | nature | assignee | open | due | description fields | address)
lead | action | assigned_to | not converted, not Lost/Junk | follow_up_due_date | status, company, source, next action | /module/crm/marketing/leads/{id}
contact | action | assigned_to | not suppressed/opted out | none | organization, role | .../marketing/contacts/{id}
organization | ONGOING | 360 owner_user_id else assigned_to | always; ends: no holder, archived account, record gone | none (NULL) | type, industry, lifecycle, fixed sentence | .../marketing/organizations/{id}
opportunity | action | assigned_to | stage not Closed Won/Lost | closing_date | stage, org, next step, expected close | /module/crm/sales/opportunities/{id}
quote | assigned_to | stage not Accepted/Rejected/Expired | valid_till | stage, org, valid till | .../sales/quotes/{id}
sales_order | assigned_to | stage not Completed/Cancelled | due_date | stage, org, due | .../sales/sales-orders/{id}
invoice | assigned_to | stage not Paid/Credit/Cancelled | due_date | stage, org, due | .../sales/invoices/{id}
campaign | assigned_to | not Completed/Cancelled/Inactive | closing_date | status, type, audience, closes | .../marketing/campaigns/{id}
email | assigned_to | outbound Draft, or inbound unanswered | none | status | none (describeLink resolves the record)
ticket (follow) | assigned_to | status <> Closed | none | ticketFields without the ticket's free text | .../support/tickets/{id}
faq | assigned_to | Draft | none | category, status | .../support/faq/{id}
service_contract | assigned_to | not Complete/Archived | due_date, end_date | status, org, type, due | .../support/service-contracts/{id}
asset | assigned_to | Under Repair | none | asset no, org, status | .../support/assets/{id}
signal_inbox | assigned_to | pending/accepted | none | source, status | /module/crm/marketing/signal-inbox
signal_contact | assigned_to | no lead, reachable | none | company, role | /signals/outreach?view=people&person={id}
signal_company | assigned_to | no lead | none | type, industry, location | /signals/outreach/{id}
gtm_deal | owner_user_id | not won/lost/closed | next_step_due, expected_close_date | stage, next step, expected close | /gtm/deals (list)
gtm_renewal | owner_user_id | upcoming/in_progress | renewal_date | status, renewal date | /gtm/customers (list)
gtm_campaign | owner_user_id | draft/active/paused | ends_on | status, kind, goal | /gtm/campaigns (list)
calendar_event (follow) | owner_id | Planned; 7-day create window; Cancelled/deleted ends it | event date + times | event's own description, location | opens the linked record
Addresses unchanged from Track C (their front-end page test still passes).

## Dry-run output shape (derived from the command code; tested by line)
`CRM assignment mirror: DRY RUN ...` / `Window: ...` / per organisation `Organisation N (school year Y)`, notes, `Skipped: no academic year for this organisation xN` (only if >0), table Type|Would create|Would update|Unchanged|Skipped|Examined, `Skipped, and why:` reasons, then ALWAYS: `Total: ...`, `Ongoing responsibilities: N would be created, N would be moved to a new owner, N would be ended (nobody owns the organization), N would be reopened, N old org_account link(s) would be re-pointed.`, `Records gone: N open task(s) would be ended ... (ended_record_gone).`, `Events brought in by the next-7-days window: N (event_window).`, `Skipped, no academic year ...: N (skipped_no_academic_year).`, per-person load, largest load. `--apply` prints the same with "created/moved/ended" and is idempotent (second run: all zero).

## Mutation proofs (verified; label -> red tests, each "restored identical")
Ongoing: 360 owner outranks CRM -> 5 tests; stale date cleared; school-year re-stamp; revive; mark on end; ends when nobody owns; reopens on return; archived ends; window sees 360-only change; window sees year/deleted task; 360-only owner counts; open-task row still read; moved counted; dry run writes nothing; gone org counted as ongoing_ended; title by lifecycle. Old links: re-point; duplicate ends; dry run reads virtual link; command finds old-link-only org. Lean: registry e-mail leak; amount leak; ticket text; title e-mail fallback. Actor active; PRIVATE copied; public again; dry-run predicts visibility and year. Gone: gone-ends (all 8 tests), hard-delete anti-join, soft-delete, person-deleted kept, unassigned counted, command finds gone-only org. Cancelled: resume wins, mark cleared on replan, counted. No year: count, middleware report, command line. Window: gate, last-day boundary, second selection, lower bound, upper bound (via `examined`), command finds window-only org, registry days. Command lines: ongoing summary, records-gone line.
NOT mutation-proven: M56 (cancelled event reads as 'done' in sourceBucket: the pattern did not apply, so unproven on its own; the cancelled-completes behaviour is proven through M57/M59 only); SKIP_NO_ACTOR path; SKIP_NOT_A_USER/DISABLED for ongoing holders; the `skipLater` reason text; `ongoing_created` load figure; the skipped-line formatting in the command for tenants without a year; `event_window` count line when >0 (only the window counts are proven).

## Decisions the lead should know (please confirm)
1. Cancelled event now COMPLETES its open task (brief 7a), no longer ON HOLD: CONTRACT C2 text ("Cancelled -> ON HOLD") and the old test were changed. A person who resumes it wins; replanning clears the mark.
2. Title wording is "Look after organization" (brief), the old org_account code said "organisation".
3. 360 account semantics: an ARCHIVED live account ends the responsibility even if the CRM still names a person; a SOFT-DELETED account is treated as not there (CRM assigned_to keeps it alive). Brief said "soft-deleted or archived ends it": I read it for the record and the archived account only. A 360 owner who is disabled is skipped, never replaced by the CRM assignee.
4. Ticket description: the mirror drops the ticket's free text (lean). `SupportQueueController` claim still writes `ticketFields()` with the body (LinkedTaskService.php ticketFields, `$body` ~line 226), the next sweep rewrites it lean. Suggest dropping the body in ticketFields too (not my file).
5. Titles no longer fall back to an e-mail address (lead, contact, outreach person). Calendar event descriptions still carry the event's own text/location (the event owns them, C2).
6. Ending a task whose record is gone credits its holder (record unavailable), else creator/giver, else nothing (SKIP_NO_ACTOR).
7. endGone is not windowed (each handled row leaves the set), so every scheduled run runs one join per type per organisation; the command now also visits organisations that hold ongoing links, old org_account links, gone-record tasks or window events.

## Found outside my files / hooks
- No controller hook needed: PATCH api/org-accounts/{id} is already in the middleware path list, `OrgAccountsController::update` saves the model (`updated_at` bumps, no `$timestamps=false`, source), and the window looks at the CRM organization through `changed_via` (tested through the middleware).
- `LinkedTaskService::describeTarget` still supports `url_column`; no registry entry uses it now (harmless). An old `org_account` link left unfolded would show label "Org account", no url.
- audit rows closed on the mirror side: AU1 items 5,6 (+F4), 9 (uses `nature`); AU3 F1, F7, F9 (mirror part), F18, F5 (record/event/ongoing part), 2.4, 4.4; AU2 section 4 organization duplicate. Not mine / open: AU3 F10 (claim returns a dead/other link), F12 recurrence clones, F20 describeMany N+1, S8 assignment-day due dates for actions (lead's D12), AU1 item 7 is the foundation's.

## Not verified
- Failing-test-first was NOT followed for the new tests: I wrote the implementation, then the tests, and proved each rule red by mutation instead; against the new code 22 existing tests did go red first (description, cancelled, deleted-record, org_account), which is the only red-before-green I observed.
- Real MariaDB 10.1 / dev strict 10.11: the new registry SQL (correlated scalar subqueries with ORDER BY..LIMIT 1, EXISTS, COALESCE, CASE) passes the sqlite portability test only; not executed on MariaDB (unverified). Column names were checked against REAL_COLUMNS (read from both hosts earlier) and g2g_org_accounts schema/unique index `g2g_oa_tenant_crm` (verified with the read-only runner on dev and live).
- Dev's real data was not touched; no `--apply`/`--all` anywhere but sqlite.
