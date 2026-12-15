# Coverage matrix: the mutation universe of the dev route table (Audit Log, track P1-C)

Generated `2026-12-15T06:27:55+00:00` by `docs/platform-services/audit-log/_evidence/coverage/au_route_universe.php` (seed `20261214`, 97.7 s). Repo HEAD `969fc9f005`. Source is the WORKING TREE, not HEAD (uncommitted changes under `routes/`, `bootstrap/` or in an analysed file: 20 listed in the meta file). Tags: every number below is `verified` (the script ran and printed it) unless a line says otherwise; what the script *infers* is named as such.

**Re-run:** `php docs/platform-services/audit-log/_evidence/coverage/au_route_universe.php` (add `--seed=20261214` to get the same 10 validation picks).

## 1. What was counted

- Route table: `Route::getRoutes()`, **3003** routes registered, **1486** with POST, PUT, PATCH or DELETE (by method: DELETE 283, GET 3, PATCH 132, POST 868, PUT 296; a `match()` route counts once and shows in each method). Action kinds: controller 1485, closure 1, vendor-controller 0, other 0.
- For each route the method body was read with php-parser (file and lines from Reflection). **Raw write** = `DB::table(..)->insert|insertOrIgnore|insertGetId|insertUsing|update|updateOrInsert|upsert|delete|truncate|increment|decrement`, `DB::insert|update|delete|statement|unprepared`, `Schema::create|table|drop|dropIfExists|rename` (the brief lists the first seven and `statement`; the rest are additions of this track). **Eloquent write** = `->save|create|update|delete|forceDelete|restore|sync|attach` (brief) plus `updateOrCreate|firstOrCreate|forceCreate|destroy|insert|upsert|detach|syncWithoutDetaching|toggle|saveQuietly|createMany|increment|decrement|touch|push` and others (see the meta file) on a receiver that is a model, or whose type could not be worked out (those are counted too and flagged `uncertain`: **37** of the 1889 write sites).
- **Recorder call** = `EventRecorder->record`, `GtmAudit::record`, `LmsAudit::record`, `Automation Audit::record`, `TaskAuditService` (taskCreated, taskChanged, configChanged), `RoleRightsService` (replace, recordRole), `$this->recordCrmAudit`, `$this->logCompetencyActivity`, `$this->logPerformanceActivity`, `$this->logOnboardingActivity`. The first six (and `recordCrmAudit`) write `g2g_event` (the platform store); the three `log*Activity` helpers write their own tables. A **direct write to an audit table** (g2g_event, g2g_audit_log, s_competency_activity_log, s_performance_activity_log, talent_onboarding_activity_log, task_management_audit_logs, task_status_history, document_library_history, group_switch_audit, ai_audit_logs, tbl_user_journey_logs, g2g_connector_setting_audits, document_history) also counts as a recorder (`direct-insert`); the strict column in section 5 shows the answer without that credit.
- **Classes.** `recorded`: a recorder call in the method body or in a same-class helper it calls (followed to depth 4). `delegated`: no recorder there, but ONE call into another application class (`$this->svc->m()`, `app(X::class)->m()`, `X::m()`) reaches a method whose own body (or its same-class helpers) has a recorder. `unrecorded-writes`: writes found (in the body, its helpers, or the one-level callees) and no recorder anywhere on that path. `no-writes-found`: nothing found; this is NOT proof of no write (see limits). `method-missing` (added): the route names a class or method that does not exist, so it cannot dispatch.
- "recorded" means at least ONE recorder call on the path; it does not prove every write in the method is covered, and it does not say the call runs on every branch. `unverified`.

## 2. Totals

| class (primary, depth 1, audit-table credit) | routes | share |
| --- | --- | --- |
| recorded | 391 | 26.3% |
| delegated | 107 | 7.2% |
| unrecorded-writes | 767 | 51.6% |
| no-writes-found | 174 | 11.7% |
| method-missing | 47 | 3.2% |

Write sites found in method bodies and same-class helpers: **1189 raw**, **700 Eloquent** (37 of them with an unknown receiver type), plus writes reached only through one-level callees in **351** routes. Routes with any write found: **1261**. Routes writing ONLY through raw `DB::` calls: **701**; ONLY through Eloquent: **313**; both: **42**.

Where a `recorded` route's trail goes: event store (`g2g_event`) **221** routes, a bespoke `*_activity_log` helper **171**, a direct insert into some other audit table **25** (a route can be in more than one). `delegated` routes: 107.

## 3. Module matrix (module = controller namespace under `App\Http\Controllers`)

Raw/Eloquent columns are write SITES in the route's own method and same-class helpers, summed over the module's routes (a method serving two routes counts twice).

| module | mutating routes | raw writes | Eloquent writes | recorded | delegated | unrecorded-writes | no-writes-found | method-missing |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Api\Crm | 166 | 216 | 0 | 41 | 16 | 109 | 0 | 0 |
| Api\Competency | 139 | 167 | 6 | 109 | 8 | 22 | 0 | 0 |
| lms | 114 | 14 | 64 | 0 | 0 | 52 | 51 | 11 |
| Api\TaskManagement | 107 | 104 | 1 | 26 | 3 | 77 | 1 | 0 |
| HRMS | 87 | 138 | 35 | 18 | 2 | 63 | 4 | 0 |
| Api | 86 | 86 | 18 | 15 | 7 | 60 | 4 | 0 |
| Api\Signals | 64 | 5 | 40 | 2 | 1 | 50 | 11 | 0 |
| Api\Gtm | 53 | 28 | 30 | 39 | 11 | 1 | 2 | 0 |
| AI | 43 | 38 | 0 | 0 | 29 | 8 | 6 | 0 |
| Platform | 42 | 28 | 0 | 1 | 6 | 23 | 12 | 0 |
| libraries | 41 | 24 | 201 | 7 | 0 | 31 | 0 | 3 |
| Api\Performance | 41 | 6 | 53 | 41 | 0 | 0 | 0 | 0 |
| user | 38 | 20 | 24 | 4 | 0 | 15 | 9 | 10 |
| talent | 29 | 19 | 25 | 0 | 1 | 26 | 2 | 0 |
| Api\Onboarding | 28 | 13 | 27 | 23 | 2 | 3 | 0 | 0 |
| Documents | 25 | 36 | 0 | 10 | 3 | 12 | 0 | 0 |
| Api\Agentic | 25 | 44 | 0 | 0 | 0 | 25 | 0 | 0 |
| leave | 24 | 10 | 5 | 0 | 0 | 11 | 8 | 5 |
| Payroll | 20 | 15 | 9 | 1 | 0 | 12 | 7 | 0 |
| lms\assignment | 18 | 4 | 6 | 4 | 0 | 6 | 6 | 2 |
| Api\Organization | 17 | 24 | 0 | 2 | 0 | 12 | 3 | 0 |
| Api\Leave | 16 | 24 | 4 | 11 | 1 | 4 | 0 | 0 |
| Api\Mobility | 16 | 8 | 20 | 6 | 0 | 10 | 0 | 0 |
| Api\Reports | 15 | 9 | 0 | 0 | 0 | 11 | 4 | 0 |
| Api\ProductMaster | 14 | 0 | 0 | 0 | 3 | 10 | 1 | 0 |
| Api\Account | 13 | 11 | 0 | 9 | 0 | 4 | 0 | 0 |
| lms\counselling | 13 | 0 | 16 | 0 | 0 | 6 | 5 | 2 |
| Api\Attendance | 12 | 17 | 4 | 6 | 0 | 6 | 0 | 0 |
| (root) | 11 | 2 | 1 | 0 | 0 | 2 | 6 | 3 |
| Api\Offboarding | 10 | 1 | 11 | 0 | 0 | 10 | 0 | 0 |
| Idms | 10 | 0 | 10 | 0 | 9 | 0 | 1 | 0 |
| settings | 9 | 3 | 10 | 1 | 1 | 5 | 2 | 0 |
| school_setup | 8 | 1 | 7 | 0 | 0 | 5 | 0 | 3 |
| front_desk | 7 | 3 | 8 | 4 | 0 | 2 | 0 | 1 |
| Api\Portfolio | 6 | 2 | 5 | 0 | 0 | 6 | 0 | 0 |
| dashboards | 6 | 0 | 0 | 0 | 0 | 0 | 3 | 3 |
| custom_module | 6 | 7 | 6 | 0 | 0 | 6 | 0 | 0 |
| lms\library | 6 | 0 | 0 | 0 | 0 | 0 | 6 | 0 |
| lms\reports | 6 | 0 | 0 | 0 | 0 | 0 | 6 | 0 |
| Api\Agent | 6 | 0 | 0 | 0 | 0 | 5 | 1 | 0 |
| auth | 5 | 8 | 1 | 2 | 0 | 3 | 0 | 0 |
| talent\TalentAcquisition | 4 | 0 | 0 | 0 | 0 | 0 | 4 | 0 |
| Api\signup_api | 4 | 2 | 10 | 4 | 0 | 0 | 0 | 0 |
| HRTemplates | 4 | 0 | 7 | 0 | 0 | 4 | 0 | 0 |
| Import | 4 | 21 | 0 | 0 | 0 | 4 | 0 | 0 |
| Api\OrgAccounts | 4 | 2 | 2 | 0 | 0 | 4 | 0 | 0 |
| Api\Talent | 3 | 3 | 0 | 0 | 0 | 3 | 0 | 0 |
| lms_course_enroll | 3 | 0 | 3 | 3 | 0 | 0 | 0 | 0 |
| talent\interview_panel | 3 | 0 | 4 | 0 | 0 | 3 | 0 | 0 |
| talent\feedback | 3 | 0 | 5 | 0 | 0 | 3 | 0 | 0 |
| Api\Gemini | 3 | 8 | 0 | 0 | 0 | 3 | 0 | 0 |
| Api\Notifications | 3 | 3 | 0 | 0 | 0 | 3 | 0 | 0 |
| Api\Org | 3 | 3 | 0 | 2 | 0 | 1 | 0 | 0 |
| front_desk\syllabus | 3 | 2 | 0 | 0 | 0 | 2 | 1 | 0 |
| lms\pal | 3 | 0 | 0 | 0 | 0 | 0 | 3 | 0 |
| lms\leaderboard | 3 | 0 | 3 | 0 | 0 | 3 | 0 | 0 |
| lms\lessonplan | 3 | 0 | 3 | 0 | 0 | 1 | 0 | 2 |
| lms\teacher_resource | 3 | 0 | 3 | 0 | 0 | 3 | 0 | 0 |
| lms\flashcard | 3 | 0 | 3 | 0 | 0 | 3 | 0 | 0 |
| lms\content_library | 3 | 6 | 3 | 0 | 0 | 3 | 0 | 0 |
| lms\curriculum | 3 | 1 | 0 | 0 | 0 | 1 | 0 | 2 |
| ai_generated_assessment | 2 | 0 | 6 | 0 | 0 | 2 | 0 | 0 |
| Api\Auth | 2 | 2 | 0 | 0 | 0 | 2 | 0 | 0 |
| Api\Platform | 2 | 1 | 0 | 0 | 0 | 2 | 0 | 0 |
| leave\leave_report | 2 | 0 | 0 | 0 | 0 | 0 | 2 | 0 |
| leave\leave_summary_report | 2 | 0 | 0 | 0 | 0 | 0 | 2 | 0 |
| Api\Group | 2 | 0 | 0 | 0 | 2 | 0 | 0 | 0 |
| Api\Facts | 2 | 0 | 0 | 0 | 0 | 2 | 0 | 0 |
| Api\Outreach | 2 | 0 | 0 | 0 | 2 | 0 | 0 | 0 |
| build_with_AI | 1 | 0 | 1 | 0 | 0 | 1 | 0 | 0 |
| Api\Readiness | 1 | 0 | 0 | 0 | 0 | 1 | 0 | 0 |
| (framework closure) | 1 | 0 | 0 | 0 | 0 | 0 | 1 | 0 |
| **TOTAL** | **1486** | **1189** | **700** | **391** | **107** | **767** | **174** | **47** |

## 4. The 15 largest `unrecorded-writes` modules

| module | unrecorded-writes routes | share of module | module routes | raw | Eloquent | top controllers (routes) | menu guess (top level, routes) |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Api\Crm | 109 | 65.7% | 166 | 216 | 0 | CrmCampaignController (9), CrmProductController (8), CrmOrganizationController (7) | Sales & Marketing Intelligence (80), Support (29) |
| Api\TaskManagement | 77 | 72.0% | 107 | 104 | 1 | WorkstreamRecordController (18), CalendarController (9), ProjectController (7) | Task Management (77) |
| HRMS | 63 | 72.4% | 87 | 138 | 35 | ExpenseClaimController (8), DepartmentProcessController (8), HrmsController (8) | Organizational Management (4) |
| Api | 60 | 69.8% | 86 | 86 | 18 | LmsLearningController (13), LmsPartnerController (9), LmsSimulationController (8) | LMS (41), Capability Intelligence (7) |
| lms | 52 | 45.6% | 114 | 14 | 64 | chapterController (7), questionpaperController (5), contentController (4) | LMS (51) |
| Api\Signals | 50 | 78.1% | 64 | 5 | 40 | SignalOutreachController (10), AiSignalConnectorController (10), DataConnectorController (9) | Sales & Marketing Intelligence (50) |
| libraries | 31 | 75.6% | 41 | 24 | 201 | skillLibraryController (21), jobroletaskcontroller (3), jobroleLibraryController (3) | unmapped |
| talent | 26 | 89.7% | 29 | 19 | 25 | TalentOfferController (5), talent_jobpostingcontroller (4), talent_interviewschedulescontroller (3) | Talent Management (3) |
| Api\Agentic | 25 | 100.0% | 25 | 44 | 0 | WorkflowController (9), AgentController (5), RunController (5) | Sales & Marketing Intelligence (16), Agentic AI (2) |
| Platform | 23 | 54.8% | 42 | 28 | 0 | ProcessController (4), WorkflowController (3), FieldConfigController (3) | Organizational Management (22) |
| Api\Competency | 22 | 15.8% | 139 | 167 | 6 | AiAssessmentController (6), AssessmentReviewController (3), CompetencyLibraryCrudController (3) | Capability Intelligence (4) |
| user | 15 | 39.5% | 38 | 20 | 24 | tbluserController (5), tbluserprofilemasterController (3), tblmobileAppMenuRightsController (2) | unmapped |
| Documents | 12 | 48.0% | 25 | 36 | 0 | DocumentFolderController (6), DocumentShareController (2), DocumentFolderShareController (2) | Organizational Management (12) |
| Payroll | 12 | 60.0% | 20 | 15 | 9 | PayrollController (12) | HRIT Management (5) |
| Api\Organization | 12 | 70.6% | 17 | 24 | 0 | DeliveryController (9), OrganizationSetupController (1), OrganizationSettingsController (1) | Organizational Management (1) |

## 5. How much the definition matters (sensitivity)

| class | primary (depth 1, audit-table credit) | strict: the brief's recorder list only | depth 3 (follow callees of callees) |
| --- | --- | --- | --- |
| recorded | 391 | 366 | 391 |
| delegated | 107 | 60 | 162 |
| unrecorded-writes | 767 | 839 | 731 |
| no-writes-found | 174 | 174 | 155 |
| method-missing | 47 | 47 | 47 |

Routes whose class changes when delegation is followed to depth 3 instead of 1:

| depth 1 -> depth 3 | routes |
| --- | --- |
| unrecorded-writes -> delegated | 48 |
| no-writes-found -> unrecorded-writes | 12 |
| no-writes-found -> delegated | 7 |

## 6. By gate (what the route's middleware says about who can call it)

`token` = `api.token` present; `role-gated` = a profile/subject/anyaccess/capgate/platformright/menuright/task.permission style gate that resolves the caller itself; `session` = `auth` alias (Blade/web session); `none` = none of those (nothing in the middleware list says who the caller is).

| gate | routes | recorded | delegated | unrecorded-writes | no-writes-found | method-missing |
| --- | --- | --- | --- | --- | --- | --- |
| none | 275 | 62 | 14 | 176 | 19 | 4 |
| token | 282 | 74 | 34 | 152 | 22 | 0 |
| role-gated | 647 | 248 | 58 | 300 | 34 | 7 |
| session | 282 | 7 | 1 | 139 | 99 | 36 |

### 6b. Where the actor comes from (first match wins, in the order listed)

| actor source | routes | recorded | delegated | unrecorded-writes | no-writes-found | method-missing |
| --- | --- | --- | --- | --- | --- | --- |
| token (api.token, resolveApiIdentity or a token lookup) | 1146 | 387 | 68 | 632 | 59 | 0 |
| session (session() / auth alias) | 202 | 1 | 0 | 82 | 83 | 36 |
| Auth / request->user() | 0 | 0 | 0 | 0 | 0 | 0 |
| role-gated middleware only | 106 | 1 | 35 | 39 | 24 | 7 |
| none found anywhere | 32 | 2 | 4 | 14 | 8 | 4 |

`identity_hints` per route in the JSON says which: `helper:resolveApiIdentity` (the API trait), `session()`, `auth()`, `Auth::`, `request->user()`, `token-lookup` (PersonalAccessTokenResolver::findToken). A route whose actor cannot be found in the middleware or the method is where a recorder would have to write `actor_id = NULL`.

**Provenance of the code behind the 1486 routes** (git state of the file that holds the method body or the controller): clean 1430, modified 56, added 0, untracked 0. Anything not clean is another session's work in progress (or this project's own) and can change between runs; `source_state` is in the JSON.

**Audit-writer routes:** 2 mutating routes write ONLY to audit tables (they are loggers, for example `UserJourneyLogController@store`); they are counted `recorded` through the direct-insert credit.

## 7. GET routes whose method writes (extra: a capture keyed on the HTTP method would miss them)

**45** of 1517 GET-only routes have a write site in the body, a same-class helper or a one-level callee; **45** of them with at least one certain (not uncertain-receiver) write. Full list: `get-routes-with-writes.json`. The first rows with certain writes:

| methods | uri | action | certain writes in body | via callees | tables | class |
| --- | --- | --- | --- | --- | --- | --- |
| GET | `api/careers/track/{token}` | App\Http\Controllers\talent\CareersController@track | 0 | 1 |  | unrecorded-writes |
| GET | `api/job-postings` | App\Http\Controllers\talent\talent_jobpostingcontroller@index | 1 | 0 | talent_job_postings | unrecorded-writes |
| GET | `api/talent/team-overview` | App\Http\Controllers\talent\talent_jobpostingcontroller@getHiringStatus | 1 | 0 | talent_job_postings | unrecorded-writes |
| GET | `api/leave/workflow` | App\Http\Controllers\Api\Leave\LeaveWorkflowApiController@workflow | 1 | 0 | hrms_leave_workflow_settings | unrecorded-writes |
| GET | `api/leave/roles` | App\Http\Controllers\Api\Leave\LeaveWorkflowApiController@roles | 1 | 0 | hrms_leave_role_permissions | unrecorded-writes |
| GET | `api/lms/courses/{id}/versions` | App\Http\Controllers\Api\LmsCourseVersionController@versions | 0 | 1 |  | unrecorded-writes |
| GET | `api/lms/ai/presentation/{generationId}` | App\Http\Controllers\Api\AiCourseController@generationStatus | 1 | 0 | ai_course_outlines | unrecorded-writes |
| GET | `api/skill_library/competency-export` | App\Http\Controllers\libraries\skillLibraryController@competencyLibraryExport | 1 | 0 | s_competency_activity_log | recorded |
| GET | `api/task-management/calendar/invite/{token}/accept` | App\Http\Controllers\Api\TaskManagement\CalendarController@acceptInvite | 0 | 1 |  | unrecorded-writes |
| GET | `api/account/documents/{id}/download` | App\Http\Controllers\Documents\DocumentLibraryController@download | 1 | 0 | document_library_history | recorded |
| GET | `api/auth/invite/{token}` | App\Http\Controllers\Api\Auth\PasswordController@check | 0 | 1 |  | unrecorded-writes |
| GET | `api/offboarding/cases/{id}` | App\Http\Controllers\Api\Offboarding\OffboardingController@show | 1 | 0 | talent_offboarding_cases | unrecorded-writes |
| GET | `api/my-hr/salary-certificate/{year}` | App\Http\Controllers\Api\MyHrController@salaryCertificate | 0 | 2 |  | unrecorded-writes |
| GET | `api/signals/ingestion/connectors/oauth/{provider}/callback` | App\Http\Controllers\Api\Signals\DataConnectorOAuthController@callback | 9 | 0 | g2g_data_connectors | unrecorded-writes |
| GET | `api/signals/research/status` | App\Http\Controllers\Api\Signals\OpportunityController@status | 0 | 1 |  | unrecorded-writes |

## 8. Unresolved delegation (listed, not guessed)

A call whose receiver's class could not be worked out is listed per route in `route-universe-dev.json` under `delegation.unresolved` (untyped `$this->property`, a variable named like a service with no known type, `app(<string>)`). Method calls on plain variables of unknown type (collections, dates, strings) are only counted (`untyped_variable_calls`), not listed. **23** distinct unresolved receivers across all routes. The most frequent:

| reason \| receiver | occurrences |
| --- | --- |
| same-class-method-not-found \| companyPeopleFor | 23 |
| untyped-variable \| $client->run | 8 |
| container-string-or-variable \| app | 5 |
| same-class-method-not-found \| mapsAsObjects | 4 |
| callee-method-or-class-not-found \| $search->isConfigured | 3 |
| callee-method-or-class-not-found \| $search->name | 3 |
| untyped-variable \| $builder->where | 2 |
| callee-class-not-found \| FormTable::find | 2 |
| untyped-variable \| $service->serialiseInsights | 2 |
| callee-class-not-found \| SignupOtp::updateOrCreate | 1 |
| callee-class-not-found \| SignupOtp::where | 1 |
| callee-class-not-found \| DataTables::of | 1 |
| same-class-method-not-found \| duty | 1 |
| same-class-method-not-found \| notifyAssignee | 1 |
| same-class-method-not-found \| fireWebhook | 1 |

## 9. Facts that shape the design (read in the numbers above)

1. **767 of 1486 mutating routes (51.6%) write and record nothing** (primary definition); 391 are `recorded`, 107 `delegated`; 174 found no write.
2. **Recording is split three ways**: of the 391 `recorded` routes, 221 reach the event store, 171 write a bespoke `*_activity_log` table through a trait helper, 25 insert straight into some other audit table.
3. **Writes are overwhelmingly raw `DB::`** (1189 raw sites against 700 Eloquent; 701 routes use raw only). A model-event or observer approach would see only the Eloquent share.
4. **275 mutating routes carry no gate in their middleware list**; 32 of all 1486 have no actor source anywhere (section 6b). A capture layer cannot read the actor from one place: it is `api.token`, `resolveApiIdentity`, `session()` or `Auth`, depending on the route.
5. **47 routes point at methods that do not exist** (they cannot dispatch; the coverage figure above includes them in the denominator and shows them in their own column).
6. **45 GET routes write** (section 7): method-based capture is not enough.
7. **0 mutating routes are listed but unreachable** (a later route owns the same verb and path; list in the meta file).

## 10. Limits (said plainly)

- Static reading. Dynamic calls (`$this->{$name}()`, `call_user_func`, string container keys), writes through `$model::create()` on a variable class, raw PDO, package-internal writes (for example `createToken()` writes `personal_access_tokens`) and queued jobs are not counted as writes; queue/mail/storage use is listed per route as `side_effects` only.
- Receiver types are inferred (typed parameters and properties, `new`, `app(X::class)`, `Model::`, `DB::table`); a receiver that stays unknown is counted as an `uncertain` write rather than dropped, so the write counts lean high, and `no-writes-found` leans low.
- One level of delegation, as the brief says: a recorder two classes down is not seen at depth 1 (section 5 shows what depth 3 would change).
- Laravel's `RouteCollection::addToCollections()` (vendor/laravel/framework/src/Illuminate/Routing/RouteCollection.php:59-69) keeps one route per exact verb-set+path in `getRoutes()` and one per verb+path in its match table, the LAST registered. A route that lost a verb to a later one is flagged `shadowed_verbs` and counted in fact 7; it stays in the matrix because it is registered.
- **The brief's 10-route validation by hand was NOT done** (the run was stopped on the lead's instruction to hand in early). The 10 routes drawn with seed `20261214` are in `validation-picks-seed20261214.json` and have NOT been read against the code, so there is no measured accuracy rate. Checked instead, during development only: about 30 routes sampled from the output (unrecorded-writes, delegated, recorded) by reading the analyser's own summary of each, and four methods read in source (departmentController@Update, leaveEncashmentController@store, OpportunityController@convertToOpportunity, EventBusController@replay). That found and fixed one miss (a capitalised `->Update(` call) and showed two limits: one level of delegation misses a writer two classes down, and writers reached through a constant class list (`app($class)`) are invisible. `unverified` beyond that.
- Routes it could not classify: 47 point at a class or method that does not exist (class `method-missing`); every other route got one of the four classes, but `no-writes-found` (174) includes empty stubs, report endpoints and AI calls AND any write the heuristic cannot see.
- Parse errors in analysed files: none. Load errors: none.
