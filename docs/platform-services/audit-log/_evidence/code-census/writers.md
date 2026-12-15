# P1-B writers: who writes the audit-ish tables, and how

Snapshot: 14 Dec 2026, about 18:19 IST, hp_erp branch `Milan-2`, HEAD `9c9155b6`, **working tree** (other sessions were editing it while I read). No database was touched. Every claim is tagged **verified** (I ran it and saw the output), **read in source** (`file:line`), **inferred** or **unverified**.

Re-runnable evidence in this folder: `P1B_callsites.php` (AST census, writes `P1B_callsites.tsv`), `P1B_writers.php` (writes `P1B_writers.tsv`), `P1B_tables.py` (the table list). Method: **the whole app is parsed with nikic/php-parser (verified: runs, 457 call-site rows), not regex; I then read samples by hand** (listed below). I did NOT manually read all 6 biggest folders end to end (see "Not done").

Excluded on purpose: the Audit Log session's own new, untracked files (`app/Domain/Audit/**`, `app/Console/Commands/Audit*.php`, `routes/audit.php`, `tests/Unit/Audit/**`). They contain the only two recorder calls in the tree that pass `actingForId` (`AuditEntry.php`, `AuditSpoolDrain.php`); they are not legacy callers.

---

## 1a. Every write on `g2g_event` and `g2g_audit_log`

Scan: 803 mentions of the two names in `app/ tests/ database/ routes/ docs/**/_evidence` (verified, `P1B_scan2.py`), 68 with a write verb in the statement, each checked by reading, plus the constant-table case that a literal scan misses (`ReplayRunner`).

### Production code (`app/`, `database/`, `routes/`)

| file:line | operation | note |
|---|---|---|
| `app/Services/Events/EventRecorder.php:57` (HEAD; the working copy was edited by the Audit session after I started, the insert is now about `:82`) | **INSERT `g2g_event`** (`insertGetId`) | read in source. The ONLY insert on `g2g_event` in `app/`, `routes/`, `database/`. Default connection, no connection argument (the HRIT script says so: `q8-mirror-live-events.php:7-22`). |
| `app/Services/Events/AuditLogProjector.php:45` | UPDATE-or-INSERT `g2g_audit_log` (`updateOrInsert`, keyed on `event_id`; target can be a `_shadow` table) | read in source |
| `app/Services/Events/AuditLogProjector.php:63` | UPDATE-or-INSERT `g2g_event_delivery` | read in source |
| `app/Services/Events/AuditLogProjector.php:99` | **TRUNCATE `g2g_audit_log`** (`rebuild()`) | read in source. No caller of `rebuild()` found in `app/` (my grep of `ReplayRunner\|AuditLogProjector`). |
| `app/Services/Events/ReplayRunner.php:107` | **TRUNCATE `g2g_audit_log`** through the constant map `TABLES` (`:41-44`); `:58-59` DROP/CREATE `g2g_audit_log_shadow`; `:108` DELETE from `g2g_event_delivery` | read in source. A literal-name scan misses it. Only docs and `docs/phase3/_evidence/slice4-acceptance.php` call it; no artisan command and no route. |
| `app/Http/Controllers/Platform/EventBusController.php:123-163` -> `EventBusReader::replay` -> `AuditLogProjector::project` | UPDATE-or-INSERT `g2g_audit_log` for ONE event | read in source. Reachable by HTTP: `POST /api/platform/events/replay` (`routes/platform.php:113`) although the comment at `routes/platform.php:93` still says "no replay route". |
| `AuditLogProjector::catchUp()` is called by: `app/Console/Commands/ProjectEvents.php:87` (scheduler, `routes/console.php:115`), `app/Services/Lms/LmsAudit.php:48`, `app/Services/Lms/CourseVersions.php:751`, `app/Http/Controllers/Api/LmsGovernanceController.php:295` | projection run **inside a web request** in 3 places | read in source. A synchronous projection already exists for LMS. |
| `database/migrations/2026_08_31_220000_suppress_fabricated_certification_event.php:91,111` | INSERT/DELETE `g2g_event_delivery` only | read in source. Its docblock (`:32-36`) refuses to delete from `g2g_event`: "a migration that deletes from it teaches the next person that history is editable". |
| `database/migrations/2026_09_07_110000_canonicalise_payroll_month.php:103` | records an event through `EventRecorder` (inside a transaction) | read in source |

**Result (verified by the scan above): in production code `g2g_event` is insert-only. There is no UPDATE, DELETE or TRUNCATE on it. `g2g_audit_log` is UPDATE-or-INSERTed by the projector, TRUNCATEd by two code paths, and has shadow tables created and dropped.**

### Tests (PHPUnit runs on in-memory sqlite, which has no MariaDB triggers)

INSERT `g2g_event`: `tests/Feature/BackfillExtensionDatesTest.php:59`, `CapabilityEventDispatchTest.php:100`, `CrmOrganizationPeopleIncludeTest.php:77`, `DeadlineExtensionApiTest.php:435`, `EvidenceProjectorTest.php:41`, `NotifyEmailValveTest.php:62`, `PlanOverdueScanTest.php:170`, `ProductHistoryApiTest.php:250,303`, `SchedulerPreflightTest.php:181`, `TaskManagementTimesOnTheWireTest.php:217`, `tests/Intelligence/Fixtures/PlatformTables.php:158`, `tests/Support/BuildsTaskEvidenceWorld.php:134`, `tests/Unit/Intelligence/Adversarial/QueryCountBoundsTest.php:144` (through the `bulk()` helper `:27-32`).
DELETE `g2g_event`: `tests/Feature/PlanOverdueScanTest.php:201`; `tests/Integration/Gtm/browser/verify-gap-closure-wave6.cjs:199` (a node browser script that runs PHP through tinker; not PHPUnit, **inferred** to hit the dev MariaDB).
INSERT `g2g_audit_log`: `CrmOrganizationPeopleIncludeTest.php:80`, `ProductHistoryApiTest.php:50`, `ProductWritePathDefectsTest.php:297`, `RolePermissionsApiTest.php:107`, `TaskManagementTimesOnTheWireTest.php:230`.
INSERT `g2g_event_delivery` (not the two tables, listed for completeness): `LinkedTaskServiceTest.php:603`, `tests/Integration/Gtm/crmmeeting.php:209`.
DDL: 15 test files `Schema::create('g2g_event')` a private cut-down sqlite copy, 3 do the same for `g2g_audit_log`, only 8 load the real migration (`create_g2g_event_store`), 15 test classes extend `EventRecorder` as fakes (verified by grep counts). **Most tests never see the real table shape, indexes or column limits.**

### Cleanup and probe scripts of other sessions (`docs/**/_evidence`; none is application code)

| session | file:line | operation |
|---|---|---|
| Roles | `docs/platform-services/roles-permissions/_evidence/rp_e2e_cleanup.php:44,47-49` | DELETE `g2g_event_delivery`, `g2g_audit_log`, `g2g_event` for sentinel orgs 99001/99002 |
| Roles | `.../rp_e2e_project.php:19-24` | projects sentinel events (UPDATE-or-INSERT `g2g_audit_log`) |
| Workflows | `docs/platform-services/workflows-schedules/_evidence/e2e/sentinel_cleanup.php:62-73` | DELETE all three, sentinel orgs |
| Audit (this session) | `docs/platform-services/audit-log/_evidence/oracle/au_cleanup.php:43-51` | DELETE `g2g_event`, `g2g_audit_log`, `g2g_audit_change`, sentinel orgs |
| Phase 3 | `docs/phase3/_evidence/phase3-smoke.php:198,200,214`; `slice4-acceptance.php:157-158`; `x06-notification-proof.php:140,182,198,229` (INSERT) and `:266` (DELETE); `x11-x12-loop-proof.php:334` | DELETE own rows; the x06 and x11 scripts say they run on the "shared remote database" |
| HRIT | `docs/hrit-audit/_evidence/probe-attendance-admin.sh:109,119,422,789`; `probe-department-schedules.sh:73`; `probe-employee-schedule-requests.sh:122`; `probe-sprint10.sh:49,134,135`; `probe-sprint7.sh:62-63,197-198` | `DELETE FROM g2g_event` (and `g2g_audit_log`) by type, e.g. `type like 'attendance.%'` for tenant 3, **`type like 'leave.%'` for every tenant** |
| HRIT | `docs/hrit-audit/_evidence/q8-mirror-live-events.php:48` | **INSERT into `g2g_event` on the `live` connection** (copies two events from dev) |
| Organization audit | `docs/organization-audit/_evidence/prove-notification-optout.php:152` | INSERT |
| Agentic CRM (script outside the repo, `D:/dev/agentic-crm-research/...`, not inspected) | logs: `docs/agentic-crm/_evidence/e2e/cleanup-final-apply-2026-11-05.txt:61,94` (23 rows deleted), `cleanup-dev-run-apply-2026-11-05.txt:51,77` (26), `docs/agentic-crm/_evidence/task-integration-2026-12-08/cleanup-3-apply.txt` (26), `cleanup-4-round2.txt` (2) | executed DELETEs on the dev database (the log header says dev) |
| comments only | `docs/hrit-audit/_reversals/REVERSAL-2026-09-05-...sql:74` | a commented-out DELETE; not executed |

### What this means for append-only triggers

- **`g2g_event`: possible for application code** (one insert site; zero UPDATE/DELETE/TRUNCATE) **but it will break about 15 maintenance and cleanup scripts of other sessions** (above), which delete by sentinel organisation or by event type on the shared dev database. Those need a documented privileged path. MariaDB triggers do not fire on `TRUNCATE`. Dev history is already known to have lost rows to these scripts (the cleanup logs above), so dev counts are not an immutable history (inferred).
- **`g2g_audit_log`: not possible.** The frozen projector UPDATE-or-INSERTs and TRUNCATEs it (`AuditLogProjector.php:45,99`, `ReplayRunner.php:107`). The brief's plan (triggers on the record table only) is consistent with this.
- `g2g_event_delivery` is written by 10 consumers' `ledger()` methods, 3 projectors, `ReplayRunner.php:108` and one migration (25 sites, `P1B_writers.tsv`).

---

## 1b. Writers of every other audit-ish table

Table list: `P1B_tables.py` finds **37** names in `database/migrations` matching the pattern (verified). **5 are false positives from the pattern** (domain data, not trails): `calendar_events`, `task_management_calendar_events`, `g2g_terminology` ("termino**log**y"), `task_management_backlog_items` ("back**log**"), `career_journey` (only deleted by `JobRoleMergeService.php:924,934`). `talent_onboarding_journeys` and `talent_onboarding_journey_stages` are domain tables too (matched on "journey").

Not in migrations but real: `task_management_audit_logs` (6 rows per the migration comment `2026_08_10_140000...:15`; **nothing has written it since amendment A1**, `TaskAuditService.php:15-18`), `hpbrain_audit_logs` (another product's table, 342 rows, no longer written: `LmsGovernanceController.php:236-258`). Audit trails the name pattern misses: `g2g_agent_tool_calls` (`AgentAudit.php:49`), `hrms_attendance_edits`, `hrms_employee_roster_provenance`, `g2g_platform_task_runs` (`TaskRunLedger.php:78,123`).

"txn" below is the AST answer for "inside a `DB::transaction` closure" (verified for the sampled rows, `inferred` for the rest). Actor and tenant: I opened the code only where a note says so.

| table | writers (file:line, function) | actor / tenant | txn |
|---|---|---|---|
| `s_competency_activity_log` | `Api/Competency/Concerns/ResolvesCompetencyContext.php:265` `logCompetencyActivity` (90 call sites); also `Console/Commands/CapabilityApproveExistingCommand.php:203`, `CapabilityEngineRolloutCommand.php:309`, `Services/Competency/CompetencyTaxonomySeed.php:546`, `LegacySkillMigrator.php:572`, `RoleSkillPromoter.php:206`, `Controllers/libraries/skillLibraryController.php:1780` | read in source (`:245-275`): actor id and tenant are PARAMETERS from the caller's resolved identity; `actor_name` is looked up in `tbluser` and stored at write time; `changes` column is `varchar(50)` (see swallowed-failures.md) | 8 of 90 yes, 5 swallowed, 77 bare |
| `s_performance_activity_log` | `Api/Performance/Concerns/ResolvesPerformanceContext.php:270` (41 call sites) | same pattern, read in source `:258-285` | 9 of 41 |
| `talent_onboarding_activity_log` | `Api/Onboarding/Concerns/ResolvesOnboardingContext.php:228` (24 call sites) | same pattern, read in source `:217-240` | 3 of 24 |
| `crm_opportunity_stage_history` | `Domain/Crm/Sales/OpportunityStageHistory.php:25`; `Api/Gtm/DealController.php:412`; `Domain/Gtm/Workflows/WorkflowActions.php:459` | AST only | 2 of 3 |
| `crm_quote_` / `sales_order_` / `invoice_` / `ticket_` `status_history` | `CrmQuoteController.php:688`, `WorkflowActions.php:527`; `CrmSalesOrderController.php:674`; `CrmInvoiceController.php:853`; `Domain/Crm/Support/TicketStatusLedger.php:75` | AST only | no |
| `crm_purchase_order_status_history` | `CrmPurchaseOrderController.php:325` | the table is dropped by `database/migrations/2026_12_27_090300_drop_crm_purchase_orders_and_vendors_tables.php` (read in source, list from `P1B_tables.py`); writer still in the tree | no |
| `crm_sms_log` | `CrmSmsController.php:323`; `CrmWhatsappController.php:70,165` (silent catch) | AST only | no |
| `crm_inbound_events`, `gtm_inbound_events` | `LeadReplyProcessor.php:48-87`, `LeadReplyAi.php:128`, `ReplyBounceProcessor.php:61-97` | AST only | no |
| `gtm_deal_stage_history` | `Api/Gtm/DealController.php:197,284` | AST only | yes |
| `document_library_history` | 11 writers: `Documents/DocumentLibraryController.php:1025,1201,1320` (`recordAudit`: try/catch + `report()`), `Jobs/ProcessDocumentPipelineJob.php:135`, `Services/Documents/DocumentDuplicator.php:80`, `DocumentFolderCascadeService.php:75`, `Domain/ProductMaster/Kit/ProductKit.php:241,336`, `Api/Crm/Concerns/HasCrmDocuments.php:183`, `ProductKitController.php:300`, `ProductKitPublicController.php:89` | read in source (`:1317-1331`): `created_by` = identity user; **the table has NO `sub_institute_id` column** and its `document_id` foreign key is `ON DELETE CASCADE` (`2026_10_05_120001_create_document_library_history_table.php:27-50`): deleting the document row deletes its history | 4 of 11 |
| `document_history` (IDMS) | `Services/Idms/DocumentAuditService.php:14,35` (Eloquent `DocumentHistory::create`) | AST only | no |
| `group_switch_audit` | `Services/Group/GroupDelegates.php:121` INSERT; `:139,185,282` UPDATE `ended_at` | read in source: home user id, parent and child tenant, delegate id, token id, ip, user agent | no. UPDATE exists, so "append-only by convention" only (`2026_12_31_090400...:14-16`) |
| `ai_audit_logs` | `Domain/AI/Support/AiAuditLogger.php:81` | read in source (`:60-86`): tenant from the AI scope; on failure the row is written to `laravel.log` (`:142-145`) | no |
| `ai_usage_events` | `Domain/AI/Support/AiUsageMeter.php:128` | AST only; swallowed, logs | no |
| `g2g_connector_setting_audits` | `Api/Signals/ConnectorSettingsController.php:385` | read in source: tenant and actor passed in | no |
| `g2g_agent_tool_calls` | `Domain/AgentGateway/AgentAudit.php:49` | read in source | no |
| `g2g_opportunity_events` (8 writers), `g2g_signal_scan_log` (2), `g2g_offer_readiness_log` (1) | `Api/Signals/OpportunityController.php:1435`, `MarketImporter.php:60,765`, `OpportunityResearcher.php:211,3049`, `SignalDateCorrection.php:150`, 2 console commands; `Api/Portfolio/PortfolioController.php:237` | AST only | mixed |
| `competency_rating_history` | `Services/Competency/RatingWriter.php:428,608` | AST only | yes |
| `task_status_history` | `Services/Events/TaskStatusProjector.php` (projection, `updateOrInsert` on a `$target`) | read in source `:61,96` | no |
| `hrms_attendance_edits` | `Api/Attendance/AttendanceAdminController.php:174` (yes), `AttendanceRegularisationApiController.php:579` (no) | AST only | 1 of 2 |
| `tbl_user_journey_logs` | `Api/UserJourneyLogController.php:143` | read in source (`:60-110`): **`storeBulk` takes `user_id` and `sub_institute_id` from the request body** (single `store` takes `user_id` from the body too). It is client-supplied telemetry, not evidence | no |
| `menu_right_shadow_log` | `Support/MenuRightsEnforcement.php:299,318` | counters (new, untracked, Roles session) | no |
| `department_process_run_events` | `HRMS/DepartmentProcessRunController.php:754`, `Console/Commands/ScanDepartmentProcessDueSteps.php:105` | AST only | no |

---

## 1c. Callers of `EventRecorder::record` and its wrappers

Method: AST (verified), samples read by hand (below). Classes, in the order the brief gave: **in-transaction** (inside a `DB::transaction` closure or between `beginTransaction` and `commit`), **after-commit** (`DB::afterCommit`, or after a transaction block in the same method), **swallowed** (inside a try/catch that does not rethrow, **or** inside a wrapper that swallows: GtmAudit, LmsAudit, Automation Audit, TaskAuditService), **bare**. Precedence: swallowed, then in-transaction, then after-commit, then bare. Wrapper-internal calls are not counted twice.

### Totals (443 call sites outside the wrappers themselves)

| group | sites | in-txn | after-commit | swallowed | bare |
|---|---|---|---|---|---|
| **writes to `g2g_event`** (direct 102 + wrappers 186) | **288** | **13 (4.5%)** | 14 | **165 (57%)** | 96 |
| parallel trails (`logCompetencyActivity` 90, `logPerformanceActivity` 41, `logOnboardingActivity` 24) | 155 | 20 | 3 | 5 | 127 |

| kind | sites | in-txn | after-commit | swallowed | bare |
|---|---|---|---|---|---|
| `EventRecorder::record` direct (outside wrappers) | 102 | 11 | 9 | 28 | 54 |
| `GtmAudit::record` | 89 | 0 | 0 | 89 | 0 |
| `HasCrmAuditTrail::recordCrmAudit` | 44 | 0 | 5 | 0 | 39 |
| `TaskAuditService::taskChanged / configChanged / taskCreated` | 20 / 6 / 2 | 0 | 0 | 28 | 0 |
| `Automation Audit::record` | 12 | 0 | 0 | 12 | 0 |
| `LmsAudit::record` | 8 | 0 | 0 | 8 | 0 |
| `RoleRightsService::record` / `recordRole` | 1 / 3 | 2 | 0 | 0 | 2 |
| `SignalAudit::record` | 1 | 0 | 0 | 0 | 1 |

Wrapper behaviour, read in source: `GtmAudit.php:35-47` catches `QueryException` (a repeated idempotency key returns the existing id) and `Throwable` (warning only); `LmsAudit.php:25-51` swallows with `report()` and **returns silently when the tenant is 0** (`:26-28`) and calls `AuditLogProjector::catchUp()` inline; `Automation/Support/Audit.php:27-44` swallows and does not even log a unique-key repeat; `TaskAuditService.php:117-129,152-163` swallows with a warning; `HasCrmAuditTrail.php:99-116` has **no try/catch** and its docblock says it must run after the host's write commits (`:31-37`), so a failing insert returns HTTP 500 after the change is already saved.

### Per module folder

| module folder | sites | in-txn | after-commit | swallowed | bare | uncertain |
|---|---|---|---|---|---|---|
| Api/Competency | 118 | 10 | 7 | 7 | 94 | 4 |
| Api/Crm | 44 | 0 | 5 | 0 | 39 | 1 |
| Api/Performance | 43 | 9 | 0 | 0 | 34 | 1 |
| Api/Gtm | 42 | 0 | 0 | 42 | 0 | 0 |
| Domain/Crm | 27 | 0 | 0 | 24 | 3 | 3 |
| Domain/Gtm | 25 | 0 | 0 | 23 | 2 | 2 |
| Api/Onboarding | 23 | 2 | 3 | 0 | 18 | 1 |
| Api/TaskManagement | 23 | 1 | 0 | 22 | 0 | 0 |
| Controllers/HRMS | 15 | 3 | 1 | 1 | 10 | 1 |
| Domain/Automation | 12 | 0 | 0 | 12 | 0 | 0 |
| Services/Lms | 7 | 0 | 0 | 7 | 0 | 0 |
| Console / Api/Attendance / Api (root) / Api/Mobility | 5 each | 0 | 0 | 0/5/5/0 | 5/0/0/5 | 3 / 0 / 0 / 3 |
| Controllers/front_desk, Services/Events, Services/TaskManagement | 4 each | 0 | 0 | 4 / 0 / 2 | 0 / 4 / 2 | 0 / 4 / 2 |
| 25 other folders | 1-3 each (full list in `P1B_callsites.tsv`) | 8 | 1 | 14 | 10 | 7 |

The 6 biggest folders are Api/Competency, Api/Crm, Api/Performance, Api/Gtm, Domain/Crm, Domain/Gtm.

### Two examples per class (all read in source by hand)

- **in-transaction:** `Services/Rbac/RoleRightsService.php:241` calls `record()` (`:333`) inside `DB::transaction` opened at `:210`: a rollback leaves no `rights.changed` row. `Api/Competency/CourseCompetencyMapController.php:260` inside the transaction closure (a failing insert rolls the mapping back).
- **after-commit:** `Api/Competency/CompetencyLibraryCrudController.php:832` ("Graph projection, after commit", `:826`). `Api/Crm/CrmContactController.php:164`: the `DB::transaction` at `:154-161` has ended, then `recordCrmAudit`.
- **swallowed:** `Controllers/Payroll/PayrollController.php:3601` is inside a transaction closure **and** inside a catch that only logs a warning (`:3622-3625`): "the event is the trace, not the transaction". `Api/LmsGovernanceController.php:277-282`: the catch is empty ("swallowed, as before"), no log.
- **bare:** `Api/Crm/CrmCampaignController.php:206` right after an autocommit `DB::table()->update()` at `:205`, no try/catch. `Api/Competency/CompetencyTaxonomyController.php:139` is the contrast: in-transaction.

### Uncertain (flagged)

26 of the 288 event-writing sites sit in a service, private helper or command method whose transaction context is set by the caller (the AST sees only its own method); I classified them `bare` or `after-commit` and they could be inside a caller's transaction: e.g. `Services/Competency/RatingWriter.php:636,677`, `Services/TaskManagement/TaskStatusWriter.php:153,174`, `Domain/Crm/Leads/LeadActivity.php:58`, `HRMS/DepartmentProcessRunController.php:759` (10 callers), 4 parallel-trail sites in `Api/Competency/LibraryController.php:810,916,1115` and `OnboardingProbationController.php:319`. Private helpers behind one direct site: `AgentEvents::record` (4 callers), `FactEvents::record` (2), `TwoFactorController::record` (3), `DepartmentProcessRunController::emit` (10), `RatingWriter::emitRatingChanged` (5), so the effective number of event-writing places is higher than 288.
Own try/catch with **no log at all** (silent): 4 (`LmsGovernanceController.php:277`, `Platform/SchedulerController.php:300`, `libraries/jobroletexonomycontroller.php:172`, `lms_course_enroll/LmsCourseEnrollController.php:614`); `CrmWhatsappController.php:70,165` (the `crm_sms_log` write) is also silent.

---

## 1d. Named versus positional, and `actingForId`

- `EventRecorder::record` has 12 parameters; `actingForId` is the **11th** (`EventRecorder.php:45` HEAD, read in source).
- Direct calls: **105 positional, 9 named** (verified; the named ones are `Automation/Support/Audit.php:28`, `TicketSlaEscalator.php:103`, `LmsGovernanceController.php:277`, `SchedulerController.php:300`, `LmsAudit.php:30`, `ApprovalEngine.php:132`, `CandidateAssessmentService.php:246`, `TaskAuditService.php:118,153`). Positional calls pass 6 (74), 7 (4), 8 (26) or 9 (1) arguments; none uses the 10th, 11th or 12th.
- **No legacy caller passes `actingForId` / `acting_for_id`.** Verified three ways: AST (0 of 113 direct calls, 0 with 11 or more positional arguments), a text grep of the whole repo (`app/`, `routes/`, `database/`, `tests/`, `docs/**/*.php|sql|sh|py`: the name appears only in `EventRecorder.php:45,64`, `AuditLogProjector.php:53`, the two create-table migrations, test fakes that copy the signature, and the Audit session's new files), and the wrappers have no parameter for it (`GtmAudit`, `LmsAudit`, `Audit`, `TaskAuditService`, `recordCrmAudit`).
- `g2g_event.acting_for_id` and `g2g_audit_log.acting_for_id` are therefore NULL in every row written by application code (inferred from the code; **not checked in the database**, P1-A measures that).

---

## Not done (honest gaps)

- I read by hand: the 24 non-bare Competency sites in the list, 2 sites per class as above, the three parallel-trail helpers, all wrappers. I did **not** manually read the remaining bare sites of the 6 biggest folders; their class comes from the AST only.
- `tests/` calls that write through the real `EventRecorder` are not counted.
- Scripts outside the repo (`D:/dev/agentic-crm-research/...`) not inspected; whether other cleanups ran on live is unknown.
- 1b: actor and tenant derivation is read only for the rows that say "read in source"; the rest is AST-level.
- The numbers move while other sessions edit: rerun `php P1B_callsites.php`. Between my first and last run 6 call sites changed (a new `platform.approval.chain_voided` recorder in `ApprovalEngine.php:132`, line shifts in `EmployeeDirectoryController`, `SchedulerController`).
