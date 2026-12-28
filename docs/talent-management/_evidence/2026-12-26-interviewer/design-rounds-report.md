<!-- Design report of the Plan agent for ROUND-WISE ASSESSMENTS and the CANDIDATE REPORT (26 Dec 2026, read-only design; its section 0 lists where the brief was wrong). Extracted verbatim from the session transcript; model output, not a message from the owner. -->

# Round-wise assessments and candidate report: design plan (Talent module, read-only research, nothing edited)

Section 0 lists where the brief is wrong. Sections 1 to 8 follow your numbering, then the file list.

## 0. Where you are wrong

1. **Blueprint columns.** `talent_assessment_blueprints` has no `test_id` and no `strategy`. Both are on the sitting (`strategy` comes from 2027_02_03_110000, on `talent_candidate_assessments`). A round needs its own paper pointer, so it gets new columns (below).
2. **Sitting key.** The sitting has no unique key on application, only the plain index `tca_tenant_application_idx`. "One sitting per application" is code in `CandidateAssessmentService::mint()` (L96-141). The blueprint key `tab_tenant_jobrole_unique` ignores `deleted_at`, which is why `storeBlueprint` revives rows.
3. **Fresh paper per invite is deliberate.** It is stated in the `TalentAssessmentController` and `EmployeeTestScope` docblocks. A fixed round paper reverses that decision.
4. **`result()` would leak with a shared paper.** `TalentAssessmentController::result()` reads answers by `test_id` + `subject_type` only (L854-866, no `user_id`). It must be fixed before any paper is shared.
5. **There are five generators, not three.** Competency/hiring side: `AiAssessmentController::generate`, `Services\Competency\AssessmentGenerator` (a service copy of it), `RecruitmentAssessmentGenerator`. LMS side: `generateQuestionController`, `LmsAssessmentController::generateQuestions`.
6. **"Shortlisted" has more readers than you listed.** Status `Shortlisted` is also read by `talent_jobapplication::fallBackToShortlisted` (interview cancel), `CandidateDropoffController` and `GET /interviewers`. Do not store "shortlisted" as a fourth meaning.
7. **Stages and the auto-move.** There are 9 stored statuses and 7 fixed stages (`HiringStages::STAGES`). The auto-move is a raw update to `Interview Scheduled`, before any interview exists, and emits no event. `talent_jobapplication::advanceTo()` already does the move safely and emits `recruitment.application_stage_changed`.
8. **The timer clock is wrong in two places.** The attempt clock starts at the first saved answer (`openAttempt`), and `show()` returns `invited_at` as `started_at`.
9. **Screen and audit locations.**
   - `cm-candidate-assessments.tsx` is lazy-loaded by `recruitment-center.tsx:86`, not rendered in the Competency module.
   - The result block is `components/domain/talent/recruitment/candidate-assessment-block.tsx`.
   - The invite route is audited in `Routes/TalentGeneral.php`.
   - Blueprint edits are logged as "created" (`create => true` on one route).
10. **Found in passing, not in scope.** `AiAssessmentController::mayTake` has no `EmployeeTestScope` check, so an employee of the same role can start a hiring paper. `myResult` has no `subject_type` filter. Each is a one-line fix, which I would do in slice B1.

## 1. Round model

**Unit is the role, not the posting.** Reasons:
- `blueprintFor()` already resolves posting -> `jobrole_id`.
- `jobroles()` lists per role.
- Ranking is per posting regardless.

A per-posting override would be a later nullable column; it is not built.

**A blueprint row is one round.** No new plan or template table. Migration `2027_02_04_100000_add_rounds_to_talent_assessments.php`, raw DDL plus Blueprint twin, probed through `RecordSchema`, new class `RoundSchema` for the unmigrated host.

- **Blueprint columns:**
  - `round_no` (SMALLINT UNSIGNED, default 1)
  - `kind` (`simple` or `competency`)
  - `pass_percent` DECIMAL(5,2)
  - `weight` DECIMAL(5,2) default 1
  - `auto_advance` TINYINT(1) default 1
  - `valid_days` default 7
  - `paper_test_id`
  - `paper_strategy`
  - `title` stays as the round name.
- **Key change:** one ALTER does the column adds, `DROP INDEX tab_tenant_jobrole_unique` and `ADD UNIQUE tab_tenant_jobrole_round_unique (sub_institute_id, jobrole_id, round_no)`.
- **Sitting columns:**
  - `round_no` NULL (NULL means made before rounds)
  - `attempt_no` default 1
  - `superseded_at`
  - frozen `pass_percent`, `weight`, `time_limit_minutes`
  - `deadline_at`
  - `UNIQUE tca_round_attempt_uq (sub_institute_id, application_id, round_no, attempt_no)`
- **Independence:** nothing depends on `strategy` or `fit_percent`. Reads and writes still guard them as today.
- **No "mixed" kind.** Two tests with weights cover it.

**One pass mark: percent.**
- It lives on the round and is frozen on the sitting at invite.
- Hand-written papers have no fixed total, and percent compares rounds and feeds the composite.
- `qualification_marks` becomes `ceil(pass_percent x total_marks / 100)`, written by `storeBlueprint` for the old screen only. Nothing branches on it.
- The paper's `pass_percent` stays NULL (see `RecruitmentAssessmentGenerator::store` L696-702).
- `fit_percent` and the composite never decide anything.

**Engine key, one change.** For a sitting with `round_no` set, the engine `user_id` (subject `candidate`) is the sitting's own id, through one helper `CandidateAssessmentService::engineKey()`.
- The `candidate_id ?: $applicationId` fallback (controller L477) goes away.
- Engine uniques are `(test_id, user_id, subject_type)` and `(question_id, user_id, subject_type)`. Using the sitting id lets many candidates, and a retake, sit one paper without collisions or paper cloning.
- Legacy sittings (`round_no` NULL) keep `candidate_id`, so existing fixtures and dev rows still work.

**Invite, resend, retake.** New `CandidateInvitations` is extracted from `TalentAssessmentController::invite` (L423-536), so HR and the automatic path share one code path.
- *Resend* (invited or started): new token on the same row; progress and deadline are kept.
- *Retake* (submitted or graded): needs `retake=1`. The old row gets `superseded_at`, a new row gets `attempt_no+1`, and `resolve()` treats a superseded row as used.
- Round 2 never touches round 1.

**`finaliseAndShortlist` (same signature; tests subclass it).**
1. Unchanged: AI-mark short answers, then `finalise` the attempt.
2. Rule = the sitting's frozen percent. Fallback for legacy rows: the blueprint's marks, as today.
3. `awaiting > 0` or no rule: hold at `submitted`, `qualified = NULL`, as today.
4. Decide on `score/max*100 >= pass_percent` (unrounded). One transaction writes the sitting, then the `candidate.assessment.graded` event (extended payload).
5. After commit, new `afterDecision()`:
   - A fail changes nothing, and nothing is ever rejected. The queue is derived.
   - A pass is automatic only if `auto_advance`, no answer was `scored_by='ai'`, and the margin is at least 5 points.
     - Next round exists: `CandidateInvitations::invite(..., origin 'rule')`, errors swallowed and logged.
     - Last round, all current sittings passed, application in `Assessment`: `ShortlistVerdict` writes `advance`, then `advanceTo('Interview Scheduled')`. This emits the missing stage event, and I recommend yes.
6. `redecideForAttempt` skips superseded sittings.

Changed methods: `mint`, `resolve`, `finaliseAndShortlist`, `redecideForAttempt`, plus new `engineKey` and `afterDecision`. In the controllers: `invite`, `blueprints`, `storeBlueprint` (key `(role, round_no)`, revive per round), `destroyBlueprint` (refuse if sittings exist; pause instead), `blueprintFor`, `candidates`, `applications` (group in PHP, not joins; today it would multiply rows), `result`. `CareersController` tracking (L410) reads current sittings only.

**Timer (slice E).**
- `POST /api/candidate-assessment/{token}/start` (public, throttled) calls `openAttempt` and sets `deadline_at` once.
- `show()` returns the real `started_at` and `seconds_remaining`.
- `saveAnswer` refuses after `deadline_at` + 30 s.
- `submit` is always accepted.
- The page passes `secondsLeft` to `AssessmentPaper` (page L187 passes `null`) and submits at 0. The component's copy already promises this.
- A shared `AssessmentClock` replaces the private `AiAssessmentController::secondsRemaining`.
- Extending time is a logged `POST /sittings/{id}/extend`.
- Integrity counters (`focus_losses`, `pastes`) and reminders go later, in migration `2027_02_04_110000`. They are flags only, never auto-fail.

The stage vocabulary is unchanged, and `Assessment` holds through every test.

## 2. Authoring: one engine, two kinds

**Storage.** Papers live in `competency_assessment_test` / `_question` with `scope_type='recruitment'` and `kasba_item_id` NULL. The column is already nullable, so no schema change.

**Simple kind.**
- Endpoints nest under blueprints, so the existing menu-rights pattern `blueprints/*` covers them: `GET|POST talent/assessment/blueprints/{id}/paper` and `POST .../paper/publish`.
- The question rules in `AiAssessmentController::author` (L282-346) are extracted into a shared validator, `Services\Competency\HandAuthoredQuestions`. Both `author` and the new endpoint call it. Nothing is copied.
- MCQ only, marks per question.
- CSV or paste is parsed in the browser (a new `assessment-paste.ts`), and the server validates by question number.
- A new `RoundPapers` service handles save, copy and publish. A paper is immutable once any sitting references its `test_id`. Editing it means copy, edit as draft, publish, which repoints `paper_test_id`; old sittings keep theirs.
- A plan copied to another role copies the papers; it never shares them.

**Competency kind.**
- `generateForBlueprint` is unchanged. The paper is generated once, stored as the round's `paper_test_id`, and every candidate gets that same paper.
- Fallback: a round with no paper generates and publishes on first invite.
- HR can pre-generate and review it in the editor.

**AI aptitude.** v1 is hand-written only. Later, add a third strategy `general` to `RecruitmentAssessmentGenerator`, saved as a draft and reviewed before publish. Never a new generator.

**Fairness.** A shuffle of question order per sitting is a SHOULD, stored as `question_order` in migration `2027_02_04_110000`.

## 3. Front end (extend, no sidebar twin)

All in `components/domain/competency/cm-candidate-assessments.tsx` plus small files in `components/domain/talent/recruitment/`:
- **Exam templates view:** one card per role listing its tests (new `assessment-plan-card.tsx`) with move up/down (locked once sittings exist), pause/remove, "Add a test" and "Copy plan to another role".
- **`TemplateDialog` (L1047)** becomes "Test details". New fields: test number, type (Simple or Competency), pass mark in % (marks shown beside it), weight, link validity in days, "move on automatically" with one plain sentence, and a paper section.
  - Simple opens `assessment-paper-editor.tsx`, which reuses `lib/competency/assessment-author.ts` with `itemId` made optional.
  - Competency keeps today's strategy guidance and adds "Generate paper".
- **`AssessmentRolePicker`:** a role that has tests stays selectable and says "N tests set up".
- **Results:**
  - A "Test 2 of 2 · attempt 2" column.
  - The pass tick comes from `pass_percent`.
  - A row action: Invite to test N, Retake or Resend.
  - Three new filters (Test, Queue, Decision) go in the "More filters" popover, so the pinned row stays Stage/Outcome/Position.
  - Tiles gain "Needs a decision".
- **Ranking:** a third inner view (Results | Ranking | Exam templates).
  - It requires one posting.
  - Tick 2-5 candidates to open a compare dialog.
  - CSV export uses `lib/export-csv.ts`, paging up to 2,000 rows like the Offboarding export.
- **`CandidateAssessmentBlock`:** shows rounds, a verdict control (new `candidate-verdict-control.tsx`) and Print.
- **Candidate page** (`app/assessment/[token]/page.tsx`, `lib/careers-api.ts`): "Test 2 of 2" header, a Start screen, countdown, DPDP notice, and restore of the saved MCQ pick (the FE already seeds it; `show()` plucks `answer_text` only).

**Pins:**
- **Changed:**
  - `lib/talent/finish-r2-assessment-screen.test.tsx` (the disabled "Already has a template. Edit that one." option, and the one-template-per-role and fresh-paper copy).
  - `ClosureBe5AssessmentLinkTest` (MCQ pick returns).
  - `TalentAssessmentRolesTest` L202 and L233.
  - `TalentAssessmentResultTest` L343 (re-invite keeps history on a migrated host; the unmigrated-world test keeps the reset).
- **Kept:**
  - `cmB-candidate-assessments-home` (tab order and role gating; no new tab).
  - `cmB-assessment-workspace` (nothing imports the screen).
  - `finish-r2-filters-f1b`.
  - `Finish9RecruitmentCatalogueTest`. No new `recruitment.*` workflow type, and `EventCatalogue.php` is also uncommitted in the other session.

## 4. Report, verdict, contract

**Verdict.** Migration `2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php` adds `shortlist_verdict` (`advance|hold|decline`, NULL = pending), `shortlist_source` (`rule|person`), `shortlist_by`, `shortlist_at`, `shortlist_reason` VARCHAR(500) to `talent_job_applications`.
- No table. History is the audit ledger, and the columns are not in `$fillable`.
- The word "shortlisted" is avoided in stored values. The screen can still say "Shortlist decision: move to interview / hold / do not move forward".
- Reconciliation:
  - Status = board place (unchanged).
  - `qualified` = one test against its frozen bar.
  - Verdict = the decision after the tests.
  - The auto-move = a consequence of `advance`, via `advanceTo`, only from `Assessment`.
- The rule writes only `advance`. A person writes any value, including clearing it. `decline` does not reject; Reject stays on the board.
- "Needs a decision" is derived, with no column: a current failed sitting, or all tests passed but not auto-eligible, with verdict NULL.
- Route: `POST /api/talent/applications/{id}/shortlist {decision, reason}`.
- Composite = sum(percent x frozen weight) / sum(weight) over decided rounds. The formula is shown and missing rounds are listed, never imputed. Rank counts complete candidates only, within one posting; ties share a rank.

**Contract.** `app/Services/Talent/CandidatePack.php`. The audience argument is required and has no default. The caller authorises (assignment check); the pack only scopes by tenant and returns null, which becomes a 404.

`GET /api/talent/applications/{id}/report`, gate `profile:admin,hr,recruiter`. The interviewer audience is the same builder with an allow-list, called with `CandidatePack::for($id, $tenant, 'interviewer', $viewerUserId)`. The `[H]` keys are HR-only; the unmarked keys are what the interviewer receives.

```
{ pack_version:1, audience, generated_at,
 application:{ id,name,job_title,applied_on,stage, [H]reference,email,mobile,expected_salary,job_id,jobrole_id,recruiter,candidate_id,consent },
 resume:{ has_file, [H]url },
 screening:{ summary:{strengths[<=3],gaps[<=3]}, [H]ai:{...}, [H]review:{...} },
 assessment:{ rounds_total, complete,
  rounds:[{ round_no,name,kind,state, band:"strong|meets|borderline|below|pending",
    competencies:[{name,required_level,level|null,gap|null,mandatory}],
    probes:[{competency,topics[<=3]}],
    [H]sitting_id,attempt_no,attempts[],score,max_score,percent,pass_percent,margin,weight,fit_percent,
    [H]invited_at,submitted_at,graded_at,time_taken_s,overtime_s,marked_by{auto,ai,manual},awaiting,flags[] }],
  [H]composite:{percent|null,formula,parts[],missing[],complete} },
 verdict:{ value,label,reason, [H]source,by,at,needs_decision,why[] },
 interviews:[{ interview_no,date,time,status,is_mine, [H]interviewers[],feedback_count }],
 [H]scorecards:{available,count}, [H]offer:{id,status}|null, [H]history[] }
```

- **Bands:** strong at the bar +15 or more; meets from the bar; borderline within 10 below; below otherwise.
- **Probes:** deterministic, from the cited KASBA item labels the candidate lost marks on, with fixed phrases per type. No AI.
- **Interviewer never gets:** salary, email, mobile, offer, notes, scores or percents, pass mark, composite, rank, answers, the answer key, other candidates, or other interviewers' scorecards.
- **Naming:** assessment rounds sit under `assessment.rounds`; interviews use `interview_no`.
- **Unmigrated host:** `rounds` has at most one element and the verdict is `null`.
- **`history` (inferred):** from the existing audit read layer, limited to 20 lines.

**`result()`** becomes a thin wrapper over the same builder. Ranking, compare and export are `GET talent/assessment/candidates?view=applications&job_id=&sort=composite&with=competencies`. It is paged, and ranks are computed in PHP, with no window functions.

**Print** is `window.print()` with `print:hidden` and one `@media print` block on `data-print-root`, the existing attendance-tab pattern. dompdf exists but is not needed yet.

**Opens from** the Candidates row action "Report" (opens the existing drawer on its Assessments tab), the Results row, and the drawer itself.

**Privacy.**
- HR tier is the current gate.
- A DPDP notice goes on the test page and in the invite mail.
- An HR "re-evaluate" action (new `POST talent/assessment/sittings/{id}/re-evaluate`, audited) covers correction requests.
- Erasure is a hand-run artisan command (slice F).
- HR reads are not logged; guest-link reads belong to the interviewer planner.

## 5. Tests and rollout

**BE (scoped):**
- New `tests/Feature/Talent/`: `TalentRoundsPlanTest`, `TalentRoundInviteTest`, `TalentRoundChainTest`, `CandidatePackTest`, `ShortlistVerdictTest`, `CandidateClockTest`.
- New `RoundsMigrationTest`: runs twice, down, and a PREPARE syntax check for MariaDB 10.1.
- New `tests/Unit/Audit/AuditTalentRoundsRoutesTest`.

Required behaviours:
- Two candidates on one paper must never see each other's answers, including through `result()`.
- A frozen pass mark survives a template edit.
- Mail goes through the overridable `CandidateInvitations::deliver()` seam, so no test touches `MailSender`, and tests use fake generators.
- The pack's interviewer shape is deep-compared to the allow-list and sentinel-checked.
- `BuildsTalentAssessmentWorld` gets an opt-in `rounds` flag.

**FE:** `lib/talent/rounds-*.test.tsx`, `candidate-report.test.tsx`, `paper-editor.test.tsx`, `assessment-paste.test.ts`, and a candidate-page test.

**Audit and rights.**
- Declarations in `Routes/Recruitment.php` and types in `Catalogue/Recruitment.php` for: shortlist decided, re-evaluated, paper saved, paper published, plan reordered, plan copied, time extended.
- `config/menu_rights_enforcement.php` gets two paths: `api/talent/applications/*/shortlist` and `api/talent/assessment/sittings/*`.

**Routes.** `routes/api.php` has the other session's hunks. Create `routes/talent_assessment.php`, with `Route::prefix('api')->middleware('api')` and `profile:` on each route, and add one line to `bootstrap/app.php` (clean) next to `portal.php`. The public `/start` route also lives there; update the menu-rights comment that lists public links.

**Rollout.**
1. Owner applies the two pending migrations first (step 0).
2. Merge FE first (it tolerates an old server), then BE.
3. Per migration:
   - Save `SHOW CREATE TABLE` before images and confirm 0 rows.
   - Rehearse the raw ALTER on `zz_probe_*` copies with PREPARE.
   - Wait for the owner's word, then `migrate --force --path=...`.
   - Save the after image and drop the probe tables.
4. Smoke on a test role with `MailGate` off, copying the link.
5. `down()` is safe only while no round above 1 exists.

## 6. Phases (each shippable)

| Slice | Size | Content |
|---|---|---|
| A | M | `CandidatePack` v1 (works with a single sitting), verdict migration, report, verdict control, print, and the `result()` fix. **First thing the owner sees**, and what the interviewer planner needs before their brief. |
| B1 | M | Rounds migration, engine key, history, frozen percent, `advanceTo`, `CandidateInvitations`, MCQ restore, the `mayTake` and `myResult` fixes. Still one round per role in code. |
| B2 | M | Multi-round plan editor, chain, auto-advance, queue, Invite to test N, "Test 2 of 2". |
| C | M | Simple papers, fixed papers, versioning, paste import. |
| D | M | Composite, rank, compare, export. Needs C, otherwise rank compares different papers. |
| E | S/M | Timer, reminders, integrity counters, expired-sitting sweeper. |
| F | S | Retention and erasure command, optional server PDF. |

Each slice leaves out everything in the later rows. For the interviewer planner: A is the contract, and later slices only add keys, so they must ignore unknown keys.

## 7. Risks and owner decisions

**Top risks.**
1. Shared paper: candidates can pass questions around, and a missed `user_id` filter leaks answers.
2. The engine-key switch touches five places in `CandidateAssessmentResponseController`, guarded by one helper and a two-candidate test.
3. The key-swap ALTER and three unapplied migrations: rehearse first.
4. Auto-invite after submit: mail failure or an unset production FRONTEND_URL must degrade to the queue, never fail the submit.
5. Word clash: interviews already say "Round N" and pinned tests expect it. Assessments say "Test N of M".
6. Regulatory (not legal advice): keep every automatic step explained, logged and overridable by a person. Whether fixed-weight marks count as an "automated employment decision tool" is unverified.

**Decisions (default in bold).**
1. Same paper for every candidate of a test, or a fresh AI paper each (today)? Example: Meera and Ravi get the same 20 questions, so their scores compare, but the questions can be passed on. **Fixed paper, with shuffled order.**
2. Pass mark in percent or in marks? **Percent**, with marks shown beside it.
3. How automatic? **Move on automatically only when no answer was AI-marked and the score is at least 5 points above the line.** Anything else waits for a person, and failing never rejects.
4. Words: **"Test 1 of 2"** for assessments, and the three decision labels above.
5. Retention: **keep 12 months after the job closes, erase within 90 days on request.**

## 8. Duplication ledger

| New thing | Existing thing it reuses | Deliberately NOT built |
|---|---|---|
| Round plan | `talent_assessment_blueprints` rows | plan or template table; per-posting copies |
| Round paper | `competency_assessment_test/_question`, scope `recruitment` | question bank; LMS wiring; per-candidate paper |
| Authoring | `AiAssessmentController::author` rules, extracted | fourth generator; AI aptitude is a later strategy of `RecruitmentAssessmentGenerator` |
| Pass mark | `pass_percent` on the round, frozen on the sitting | second mark; paper `pass_percent`; composite or fit cut-off |
| Result | `talent_candidate_assessments` plus `talent_candidate_competency_scores` | results table; report snapshot |
| Person key | `application_id`; engine key = sitting id | new id; the `candidate_id`/application fallback |
| Decider and invite | `finaliseAndShortlist`; `CandidateInvitations` extracted from `invite` | second invite path; chaining scheduler |
| Verdict | columns on `talent_job_applications`; history in the audit ledger | verdict table; new stage; auto-reject |
| Stage move | `talent_jobapplication::advanceTo` | raw update; new workflow event type |
| Read model | `CandidatePack`; `result()` wraps it | second report query |
| Rank, compare, export | `candidates()` endpoint, `DashboardFilters`, `lib/export-csv.ts` | analytics module; sidebar item; server export |
| Timer | attempt `started_at`, `AssessmentPaper secondsLeft`, shared `AssessmentClock` | second clock; proctoring |
| Print | browser print | PDF renderer |
| Scope and word | `recruitment` only; `round_no` only on blueprint and sitting | new scope word; renaming interview rounds |

### Critical Files for Implementation
- C:\Users\MILAN\Downloads\hp_erp\app\Services\Talent\CandidateAssessmentService.php
- C:\Users\MILAN\Downloads\hp_erp\app\Http\Controllers\Api\Talent\TalentAssessmentController.php
- C:\Users\MILAN\Downloads\hp_erp\app\Http\Controllers\talent\CandidateAssessmentResponseController.php
- C:\Users\MILAN\Downloads\g2gv0\components\domain\competency\cm-candidate-assessments.tsx
- C:\Users\MILAN\Downloads\g2gv0\components\domain\talent\recruitment\candidate-assessment-block.tsx
