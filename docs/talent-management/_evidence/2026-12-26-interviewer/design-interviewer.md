<!-- Design report of the Plan agent for the INTERVIEWER side (26 Dec 2026, read-only design; its section 0 lists where the brief was wrong). Extracted verbatim from the session transcript; model output, not a message from the owner. -->

# Interviewer portal: design plan (read-only; nothing edited)

## 0. What I verified, and where the brief is wrong or incomplete

Everything in your fact list checked out against source, with these corrections.

1. **There are already two "pending feedback" definitions, not one.**
   - `feedbackController::getPendingFeedback` means "schedule status != 'Completed'". That includes Cancelled and future interviews.
   - `TalentDashboardController::actionItems` (about line 513) means "date <= today and no evaluation row for candidate+job".
   - The FE count (`use-recruitment.ts:398`) rides the first one.
   - The plan collapses all of them into one class.
2. **`InterviewController::recordDecision` writes the hiring decision into the latest feedback row's `status` and `notes`.**
   - It also writes 'Under Review' and 'Completed', which are not members of the `status` enum. On non-strict live that stores an empty string.
   - Per-interviewer scorecards would be overwritten by it, so it must change.
3. **`location` is VARCHAR(50)** according to the baseline migration, which cites SHOW COLUMNS from dev and live.
   - The validator allows 255, and the form says "Room, address or video link". A Meet or Zoom link is therefore silently truncated on live.
   - Verify with SHOW COLUMNS before relying on this.
4. **The self-service rows (My Certifications 401, My Capability 404) are mounted from `hooks/content-map-m2.ts`**, not m3. They were re-parented to Capability Intelligence on 14 Dec. A row under Talent Management (parent 3) goes in `content-map-m3.ts`.
5. **Controller class names are load-bearing.** `AuditScopeTest::test_every_change_route...` maps controllers to audit modules.
   - `Api\Me\MyTalent*` maps to talent, and `Controllers\talent` maps to recruitment.
   - A class named `MyInterviewsController` would fail that test. Use `MyTalentInterviewsController`.
6. **Guest routes are invisible to the audit floor** (no bearer token; the header of `Domain/Audit/Routes/Recruitment.php` says so).
   - "Declare every write route" therefore cannot apply to them.
   - Guest writes record their own typed line, the way `OfferResponseController::auditAnswer` does.
7. **The hiring-team `can_interview` flag decides who may be offered on a panel** (`HiringTeamReader::eligible`). It is not an access rule. Access comes from the per-interview participant row.
8. **Dirty in the shared tree, so do not touch:**
   - `routes/api.php`, `app/Services/Events/EventCatalogue.php`, `SchedulerPreflightCommand.php`, `config/platform_services.php`, `config/fields.php`.
   - The CRM files `app/Domain/Audit/Catalogue/Crm.php` and `app/Domain/Audit/Routes/Crm.php`.
   - **Clean and safe:** `routes/console.php`, `bootstrap/providers.php`, `bootstrap/app.php`, both `Audit/*/Recruitment.php`, all talent controllers and services, and the FE talent files.
9. **Found but not fixed:**
   - `cancel()`'s `interviewHasStarted` compares a naive IST time with UTC `now()`, a 5.5 h skew.
   - `advanceTo('Completed')` lands the candidate in the Hired column (`HiringStages::STATUS_STAGE`).
   - The interviewer-list parser exists twice (`feedbackController::containsUserId`, and the schedule controller's `interviewersOf` at line 792).

## 1. Data model

### (a) Per-interviewer table: yes, `talent_interview_interviewers`

- **Why not stay with the JSON text:**
  - A guest cannot live in a tbluser-id list, and `panelRefusal` forbids it.
  - A token hash needs an indexed column.
  - "My interviews" cannot be a LIKE scan: 12 matches 112, and ids appear as ints, strings and CSV.
  - Reminder counters and did-not-attend need a per-person row.
- **Roles of the two stores:**
  - The JSON stays the input contract for employees, so the three writers and the panel picker are untouched.
  - The table is a derived index for employees, the primary store for guests, and the state holder for both.
- **Sync:** a single class, `App\Services\Talent\InterviewRoster`, becomes the only parser and syncer. Both private parser copies delegate to it.
- **Write-through:**
  - A `booted() { static::saved(...) }` hook on `talent_interviewschedules` catches store, update and customUpdate.
  - `cancel()` and the status flip use `DB::table`, so they get one explicit call.
  - The hook upserts the users in the JSON and marks dropped ones `state='removed'`. It never deletes rows and never touches guests.
  - It is guarded with `RecordSchema::hasTable`.
- **Legacy rows:**
  - Reads take the union of the indexed rows and a PHP match (with a LIKE prefilter) for schedules that have zero rows.
  - `php artisan talent:interviewers-backfill --tenant= --dry-run --grace-days=` is run by hand. Past interviews become `waived` ("before scorecards were tracked"), so the pending list is not flooded. Future interviews become `active`.

```sql
CREATE TABLE `talent_interview_interviewers` (
 `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 `sub_institute_id` BIGINT UNSIGNED NOT NULL,
 `interview_id` BIGINT UNSIGNED NOT NULL,            -- loose pointer, no FK
 `user_id` BIGINT UNSIGNED NULL,                     -- tbluser.id; NULL = guest
 `guest_name` VARCHAR(120) NULL, `guest_email` VARCHAR(191) NULL,
 `token_hash` VARCHAR(64) CHARACTER SET ascii NULL,  -- sha256, guests only
 `token_expires_at` DATETIME NULL, `token_revoked_at` DATETIME NULL,
 `state` VARCHAR(16) NOT NULL DEFAULT 'active',      -- active|did_not_attend|waived|removed
 `state_note` VARCHAR(191) NULL, `state_at` DATETIME NULL, `state_by` BIGINT UNSIGNED NULL,
 `notified_at` DATETIME NULL, `reminders_sent` SMALLINT UNSIGNED NOT NULL DEFAULT 0, `last_reminded_at` DATETIME NULL,
 `created_by` BIGINT UNSIGNED NULL, `created_at` DATETIME NULL, `updated_at` DATETIME NULL,
 PRIMARY KEY (`id`),
 UNIQUE KEY `tii_token_uq` (`token_hash`),           -- 64 B
 UNIQUE KEY `tii_person_uq` (`interview_id`,`user_id`),   -- 16 B (NULLs repeat for guests)
 UNIQUE KEY `tii_guest_uq` (`interview_id`,`guest_email`), -- 8+764 = 772 B total, widest column 764 <= 767
 KEY `tii_user_idx` (`sub_institute_id`,`user_id`)   -- 16 B: the "my interviews" lookup
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

The sqlite twin uses Blueprint, as in `2027_02_03_110000`.

### (b) The feedback row stays the only store

One additive `ALTER` on `talent_evaluation_form` adds:

- `interview_id` BIGINT UNSIGNED NULL, with `KEY tef_interview_idx`.
- `participant_id` BIGINT UNSIGNED NULL, with `UNIQUE tef_participant_uq`. The 124 legacy rows stay NULL, which a unique index allows.
- `entered_by` BIGINT UNSIGNED NULL. This is the tbluser id of a typist who is not the author, for HR on-behalf entry.
- `submitted_at` DATETIME NULL and `edited_at` DATETIME NULL.

Rules that follow:

- `submitted_at` is the truth about submission. The legacy `status` enum is not.
- Legacy rows read "author not recorded" and never count as submitted.
- `interview_id` is backfilled only where exactly one non-cancelled schedule matches (job, applicant, panel).
- New-style rows (those with `participant_id`) cannot be deleted and cannot be PUT by HR.
  - `DELETE /feedback/{id}` and `PUT /feedback/{id}` return 422 for them, with a "send back" message.
  - This keeps the unique key honest and preserves evidence.
- `recordDecision` stops stamping participant rows. It writes to a decision row (`participant_id` NULL) and only uses enum-valid words.
- `storeFeedback` stays the pinned `api.token` route:
  - With `interview_id` it delegates to `InterviewScorecardService`.
  - Without it, it follows the legacy path with the all-schedules-Completed bug fixed: mark only the matched schedule, and call `advanceTo` only when `hasLiveScheduledInterview($schedule->id)` is false.

### (c) Criteria, scale and states

- **Criteria, capped at 5:**
  - Taken from the role's `jobrole_competency_map` through `UsableCompetencies::scope` (the same reader `RoleNeeds` uses).
  - Competencies where the candidate's paper showed a gap come first, then mandatory ones.
  - When the role has no map (all but 188 of about 4,780 roles), a default set applies: Role knowledge, Problem solving, Communication, Ownership and attitude, Team and values fit.
  - The chosen criteria are snapshotted into `evaluation_criteria` at first save, so a later map edit cannot drift a draft. Item shape: `{key, name, level 1..5|null, required_level, note≤300}`.
- **Rating scale:**
  - Reuse the organisation's own five levels: `ProficiencyWords`, with authored anchors from `ProficiencyDescriptions::forCompetencies`.
  - The result is no second scale, and a scorecard level compares directly with the test level.
  - "Not assessed" is allowed on any criterion.
- **Overall recommendation:** a forced four-way choice stored in `recommendation`: `strong_no | no | yes | strong_yes`. The legacy words hire, maybe and no-hire stay readable for old rows.
- **Submit requires:** at least one rated criterion, the overall recommendation, and an overall comment of 10 or more characters (stored in `additional_comments`). `key_strengths` and `areas_of_concern` are optional.
- **States:**
  - Draft is autosaved.
  - Submit sets `submitted_at`.
  - The interviewer may amend for 24 hours, which sets `edited_at`. After that it is locked.
  - HR "send back" clears `submitted_at`.
  - "Did not attend" is a participant state. It never unlocks other people's scorecards.
- **The one pending definition:** `App\Services\Talent\InterviewFeedbackState`.
  - Pending means: the participant is active (and a live, enabled user if an employee), the interview is not Cancelled, the interview has ended in the tenant timezone, and there is no submitted scorecard.
  - "Overdue" is a time tier of the same definition: pending and ended more than 24 hours ago.
  - The HR list, the dashboard tile, the interviewer's flag and the reminders all call it.
  - Where a host has no participant rows, a documented fallback keeps the old tile test green.

### (d) Schedule columns

`ALTER TABLE talent_interview_schedules` adds three columns:

- `mode` VARCHAR(16) NULL (`in_person|video|phone`).
- `meeting_link` VARCHAR(500) NULL (http or https only).
- `instructions` TEXT NULL. This is interviewer-facing.

`additional_notes` stays HR-private and is never projected to interviewers. The controllers set the new fields only when `RecordSchema::hasColumn`. A new `InterviewClock` computes start and end from date, time and duration in `TenantClock::timezone`.

## 2. Two doors, one engine

**Decision: employees do not get the link door.** A forwarded link would let anyone file in an employee's name and would bypass the session and 2FA policy. Employees get a login-gated deep link in their notice instead, `/module/talent-management/my-interviews?interview=ID`, which redirects through login. Tokens are minted only for rows where `user_id IS NULL`, and adding a guest whose e-mail matches a live tbluser is refused with "add them as an employee".

**Entry point: one menu row, not a tab.**
- Add the row "My Interviews", access_link `/module/talent-management/my-interviews`, parent 3. It is a new data migration like 110400, but it grants view rights using the 110500 rule ("every profile that can open Talent Management"). The 110400 precedent used a fixed ID of 404; the newest migrations use the access_link instead.
- Reason: `isTalentEmployeeMode` serves only the employee role, while panelists are also department heads, reporting managers and custom roles.
- It is not a twin of the HR Interviews tab. It is self-scoped and uses the same `InterviewBrief` and `ScorecardForm` components.
- `me/talent/summary` gains `interviews:{upcoming,feedback_due}`, and MyTalent shows one linked row only when the count is greater than 0.

**Routes.** Put them in `routes/talent_interviews.php`, loaded by a new `TalentInterviewsServiceProvider`. Add one line to `bootstrap/providers.php`, following `EmployeeRecordServiceProvider`. Do not touch `routes/api.php`.

| Door | Route | Middleware |
|---|---|---|
| Employee | `GET api/me/talent/interviews` and `GET .../interviews/{id}` | `api.token` only |
| Employee | `POST .../{id}/resume-link` | `api.token` + `ThrottleByTokenOwner:interview-resume,20,10` |
| Employee | `PUT .../{id}/scorecard` | `api.token` + `ThrottleByTokenOwner:interview-scorecard,120,1` |
| Employee | `POST .../{id}/scorecard/submit` and `.../attendance` | `api.token` + `ThrottleByTokenOwner:interview-submit,10,10` |
| Guest | `POST api/interview-guest/{brief,resume-link,scorecard,scorecard/submit,attendance}` | `throttle:30,1` + `ThrottleByGuestLink:guest,60,1` |
| HR | `GET api/interview-schedules/{id}/brief` | `profile:admin,hr,recruiter` |
| HR | `POST .../{id}/guests` | `profile:admin,hr,recruiter` |
| HR | `POST .../{id}/participants/{pid}/{resend,revoke,resolve,send-back}` | `profile:admin,hr,recruiter` |

- Employee routes address the interview id. The participant is resolved as (id, token owner), and anything not yours is the same 404 as a missing one. The tenant comes from the token.
- `MyTalentRoutesTest` pins only the six existing routes, so a separate controller does not break it.

**Guest token.**
- Format: `Str::random(64)`, stored as sha256 (the `OfferLinkService` pattern).
- Expiry: end of interview plus 3 days. It is extended on a reschedule. Resend re-mints and kills the old link. Revoke sets `token_revoked_at`.
- Unknown, expired, revoked and malformed all return the same 410 with one sentence, with no reason code. This is stricter than the precedent.
- All guest calls are POST with the token in the body, so tokens never appear in API URLs or logs, and e-mail scanners cannot trigger anything.
- The page `app/interview/[token]/page.tsx` makes no API call until the person clicks "Open the brief". It does not mount GtgAppShell.
- Add `/interview/:path*` to `PUBLIC_LINK_PAGE_HEADERS` in `next.config.mjs`. That already gives no-store, no-referrer, noindex and a frame deny. `proxy.ts` needs no change because `/interview` is not a protected prefix.
- `ThrottleByGuestLink` is modelled on `ThrottleByTokenOwner`, keyed on sha256(token) plus name. Ten misses per IP in ten minutes returns 429.

**What a guest may do:** read the brief of exactly one interview, open the resume through a short-lived signed URL, save a draft, submit, amend within 24 hours, and declare "did not attend". Nothing else.
- **Pipeline:** no guest call touches the pipeline. Interview and application settlement after a guest submit is left to the sweep, so "guests must not change pipeline status" holds.
- **Audit and identity:** guest writes record a typed audit line themselves, with the name and never the e-mail. The scorecard identity is `participant_id` (the e-mail-bound guest row).

**One FE component set:**
- Components live in `components/domain/talent/interviews/`: `interview-brief.tsx`, `interview-scorecard-form.tsx` and `scorecard-matrix.tsx` (the HR debrief).
- They are transport-agnostic through an `InterviewTransport` interface.
- Employee calls live in `services/talent/me.ts` (`myInterviewsService`), reusing `unwrap` and `describeMyTalentFailure`. HR calls go in `recruitmentService`. The guest client is a new `lib/interview-guest-api.ts`, a sibling of `lib/careers-api.ts`.

**Drawer migration (nothing pinned breaks):**
- `InterviewToolsDrawer` keeps its file, props, panels mode, "View Feedback" tab and decision mode, and its two destructive-red class strings.
- `validScore` stays exported.
- Only the "Submit Feedback" tab body is replaced:
  - It renders the shared form when given an `interviewId`.
  - Otherwise it shows a picker of interviews that have pending interviewers.
- `getFeedback` treats 404 as empty, which fixes the `Promise.all` break.
- The row menu gets an "Open brief and scorecards" item. No new Recruitment tab, because that tab list is pinned.

## 3. The brief and the blind rule

**Sections:**
1. Interview facts: time with timezone label, mode, link, instructions, panel names, round.
2. Candidate summary.
3. Resume through `POST .../resume-link`. This derives the storage key from the application row only, never from client input, and returns `Storage::disk('digitalocean')->temporaryUrl(key, 5 min)` (precedent: `DocumentStorageService`). The stored public URL is never sent.
4. Screening summary, labelled "AI estimate", with no score and no recommendation.
5. Each assessment round, with a band, per-competency level against required level, and suggested probes. Probes are `ProficiencyDescriptions` descriptors and indicators, never invented text.
6. Shortlist verdict and date.
7. My scorecard.
8. Others' scorecards, when allowed.

**Band words:** from percent against pass percent: Well above, Above, Close to, Below the pass mark, or Not marked yet. The exact marks are shown only if the policy `assessment_detail=full`.

**Allow-list projection:** a new `InterviewerProjection::apply()`, owned by me. It copies named keys only, so a new pack key is invisible until added.
- **Never shown:** email, expected salary, offer, `additional_notes`, tags and recruiter, consent, other candidates, demographics, the composite fit percent, rank, and the AI match and recommendation.
- **Mobile number:** shown only for `mode=phone` and only within plus or minus 2 hours of the interview.
- **Gated until the viewer's own scorecard is submitted:** the shortlist reason and the decider's name.
- **The brief and any future export, PDF or AI summary must call the same projection.**

**Blind rule, server-side** (`InterviewBrief::scorecards($viewer)`):
- Visibility is Never / After own / Always, default After own.
- Employee interviewers see others only once their own `submitted_at` is set. Others' submission shows as a count only.
- Guests never see others.
- Did-not-attend, waived and removed participants never unlock anything, which closes the JOIN-style skip leak.
- Amendment after viewing is flagged with `edited_at`.
- HR, admin and recruiter are exempt (the Workable norm). `GET /feedback` stays HR-tier.
- Audience is decided by the door, not by role. An HR person who is also a panelist stays blind in their own brief.

**HR debrief:** `GET interview-schedules/{id}/brief` returns the full pack, the participant states and all scorecards. `scorecard-matrix.tsx` shows criteria down the side and interviewers across the top, plus recommendation and comments. The existing Hiring decision dialog gets a soft warning: "2 of 3 scorecards in".

### CONTRACT ASKS

1. `candidate.profile`: experience, education, skills, certifications, current_location, employment_type.
2. Per competency: `competency_id`, `name`, `required_level`, `level`, `is_mandatory`.
3. Per round: `percent` and `pass_percent`, because `passed` alone cannot make a band.
4. `job: {job_id, title, department, jobrole_id}`.
5. The pack delegates the interviewer audience to `InterviewerProjection::apply($hrPack, $viewer)`, so there is one allow-list.
6. `AssessmentCompetencyBars` gains optional props: `names`, `detail='band'` and `hideFit`. It calls an authenticated hook today, and a guest has no context.

## 4. Notices and reminders

**Employees (in-app):**
- Two new event types, `talent.interview_panel_notice` (change = assigned, rescheduled, cancelled or removed) and `talent.interview_feedback_due`. Both use the `talent.` prefix, so `Finish9RecruitmentCatalogueTest` (exactly seven `recruitment.*` events, none notified) is untouched. I recommend this over changing that test, which would reverse decision D11.
- Wire-up: a `RecipientResolver::interviewPanel()` modelled on `hireTeam` (live and enabled users only), plus `NotificationDispatcher::NOTIFIES`, an `EventCatalogue::SHIPPED` block, and in-app templates seeded by a data migration.
- The model hook emits after the response, fail-open, with idempotency keys. `cancel()` gets one explicit call.
- `ClosureBe2NoticeConsistencyTest` and `EventCatalogue::assertInvariants()` must pass.
- E-mail follows the existing valve (`events:react --email=off`).

**Guests (mail):**
- Use `CandidateLink::to('interview', $token)`, `MailGate::allowedForTenant`, and `MailSender::mailer($sid, 'talent_recruitment')->raw(...)`, exactly as the assessment invite does.
- HR gets the link back once, with an `email_sent` flag.
- If `CandidateLink::unreachableForCandidates()` is set (FRONTEND_URL unset on prod), the mail is held back and HR copies the link.
- Mails never contain the candidate's name or any score.

**Sweep:**
- `talent:interview-sweep` runs every 15 minutes: `TaskRunLedger::track(Schedule::command(...)->everyFifteenMinutes()->withoutOverlapping(10)->onOneServer()->runInBackground(), 'talent.interview_sweep')`, appended to the clean `routes/console.php`. It never touches `SchedulerPreflightCommand`.
- Cadence: first reminder 60 minutes after the end, then every 24 hours, capped at 7, within 08:00 to 20:00 tenant time.
- It stops once the participant leaves the pending state.
- Guest reminders go out only when the notification valve is not off. Counters are bumped only after a real send.
- The sweep also settles interviews and purges guest tokens 30 days after expiry.
- HR "resend" is the manual nudge. It re-mints for guests and issues a notice for employees, limited to once per 6 hours.

**Tests never send:**
- Leave the gates off.
- To exercise the sent branch, set `outbound_email_enabled` on a sentinel tenant and use the `array` mailer.
- Assert on event rows and notification rows only.

## 5. HR-side changes (all inside the existing Interviews tab)

- `GET /interview-details` gains `participants[]` (id, name, kind, feedback status, overdue). The FE shows a tick, a dot or a clock on each interviewer's initials.
- The schedule form gains mode, meeting link and "Instructions for the panel (shown to interviewers)".
- The "Add guest" action and the revoke, resend, waive and send-back actions come from section 2.
- `getPendingFeedback` keeps its response shape (one row per interview with pending interviewers). The dashboard tile calls the same class.
- Audit declarations go in `Routes/Recruitment.php` (clean): guests as a create, plus the four participant actions.
  - The employee draft route is declared against `$interview`, tracking only `status`, so the floor writes nothing for autosaves.
  - Submit, amend, attendance and guest-opened lines are typed events written by the controller.
  - Nine new types go in `Catalogue/Recruitment.php`.

## 6. Rights and privacy

- **What the `me` door cannot reach:**
  - Any id it was not a participant of.
  - HR notes, salary and offer data.
  - Other candidates.
  - `GET /feedback`.
  - Stage changes.
  - Token minting.
- **Tenant isolation:** the tenant always comes from the token or the participant row.
- **Menu rows:** one new leaf, "My Interviews". The sweep and the new data migrations are data-only and separate from the schema migrations.
- **Rights-enforcement config:** `config/menu_rights_enforcement.php` needs no edit. New `interview-schedules/*` HR writes are judged by the existing recruitment rule, in shadow mode. Two guest and `me` entries can optionally be added to the `$never` list in `MenuRightsEnforcementRulesTest`.
- **DPDP note** (counsel to confirm):
  - Purpose limitation: access is a grant derived from the panel record, expiring about 3 days after the interview.
  - Data minimisation: no export, no PDF, no contact details.
  - Access logging: every guest open is logged once per day.
  - Retention: tokens are stored as hashes only, and expired links are purged after 30 days.
  - The careers-page notice should say that interviewers, including external ones, see the application.

## 7. Phases (each slice independently shippable)

| # | Slice | Size | Content |
|---|---|---|---|
| 1 | **My interviews, read-only (first visible, no schema)** | M | Roster reader (legacy strategy), `MyTalentInterviewsController` index and show, `InterviewBrief` and projection, `resume-link`, route file and provider, menu and rights migration. FE: `my-interviews.tsx`, content-map-m3, nav constant, summary row. |
| 2 | **Schema, roster, HR status** | M | Migrations A and B, model hook, backfill command, `InterviewFeedbackState`, participants in `/interview-details`, mode/link/instructions fields, pending unified. |
| 3 | **Scorecard engine and blind rule** | L | `InterviewScorecardService`, `ScorecardCriteria`, employee draft/submit/attendance, HR matrix, `storeFeedback` delegation and bug fix, `recordDecision` protection, drawer wrapper, audit types. |
| 4 | **Guest door** | L | `InterviewGuestLinks`, `InterviewGuestController`, `InterviewParticipantsController`, `ThrottleByGuestLink`, FE page and client, headers, abuse tests. |
| 5 | **Notices and reminders** | M | Events, resolver, templates, sweep, nudge. Edits `EventCatalogue.php` as a delimited block, so commit only my hunks. |
| 6 | **Per-organisation policy** | S/M | Master Setup area (precedent: `CredentialRemindersArea`) for visibility, edit window and cadence. Until then these read from `config/talent_interviews.php`, behind one `InterviewPolicy` reader. |

Slices 3 and 4 depend on 2. Slice 5 is independent of 4 for employees.

**Tests per slice (scoped):**
- **Slice 1:**
  - Roster matching for `[12]`, `["12"]` and `"12,15"` JSON/CSV, and 12 not matching 112.
  - Custom role with NULL `role_key` works.
  - Tenant isolation.
  - Allow-list leakage scan, using sentinel texts for salary, e-mail, mobile and notes.
  - Resume URL is signed and never the public URL.
  - Unsigned request returns 401.
  - FE: list, brief, and empty state.
- **Slice 2:**
  - Write-through and backfill (dry-run and apply).
  - A host without the new table or columns still works.
  - `TalentDashboardCenterTest` stays green through the fallback.
- **Slice 3:**
  - Unique key and double-submit race.
  - Blind-rule matrix (own submitted or not, did-not-attend, guest, HR).
  - 24-hour lock, and send-back.
  - Form refused before start.
  - Legacy `storeFeedback` bug fix.
  - `recordDecision` no longer clobbers participant rows.
  - FE drawer tests (the five pinned files) stay green.
- **Slice 4:**
  - Identical 410 for unknown, expired, revoked and malformed tokens.
  - Revoke and resend kill the old link.
  - Throttle returns 429.
  - Response headers.
  - Guest cannot reach `me` or HR routes.
  - No stage change from a guest.
  - Brief JSON never contains email, mobile, salary or notes.
- **Slice 5:**
  - Idempotent reminders and the cap.
  - Counters not bumped when mail is off.
  - `SchedulerHardeningTest` (no duplicate schedule, short overlap expiry).
  - Notice consistency.
- **Slice 6:** Master Setup area and wiring tests.

**Pinned tests:**
- Conscious edits are limited to: `AuditRouteDeclarationTest` (new declarations must be real routes), optionally the `$never` list in `MenuRightsEnforcementRulesTest`, and possibly `TalentDashboardCenterTest`.
- Respected unchanged:
  - `Finish9RecruitmentCatalogueTest`.
  - `InterviewFeedbackRouteSecurityTest` (the route stays `api.token`, same action).
  - Onboarding `CatalogueIntegrityTest` (not touched; run it as a guard).
  - `cmB-candidate-assessments-home.test.tsx` (tab list and the mocked `getPendingFeedback`).
  - The five drawer tests.

## 8. Risks and owner decisions

**Top risks:**
1. **Projection leak.** Mitigation: allow-list only, sentinel-text tests, and one projection for every surface.
2. **Resumes are public-read with predictable names** (`resume_<tenant>_<first>_<middle>_<last>`). A signed URL only hides the hand-out, not the object. A separate hand-run command to make them private should be an owner decision.
3. **Dead links.** FRONTEND_URL is unset on prod, so guest e-mails would not open. The unreachable guard holds the mail and HR copies the link.
4. **Roster drift and legacy flooding.** Mitigation: single syncer, backfill that waives the past, read-time union.
5. **Shared-tree conflicts.** Mitigation: new route file and provider, sweep in `console.php`, `EventCatalogue` only in slice 5 as a delimited hunk, commit by hunk.
6. **Board side effects.** `advanceTo('Completed')` lands in the Hired column, `recordDecision` clobbers, and the UTC/IST skew exists. Mitigation: settle only when no pending participants remain, and use `InterviewClock`.

**Owner decisions (defaults recommended):**
1. **Others' scorecards:** Dr. Rao sees nobody's rating until she files her own. Default: After own.
2. **Guests and others' feedback:** an external subject expert files feedback but never reads the panel's. Default: never.
3. **Test scores shown to interviewers:** "Meera: close to the pass mark; Communication level 2 of 3 required" instead of "62%". Default: band plus gaps.
4. **Edit window:** the interviewer can fix a typo for 24 hours, then HR must send it back. Default: 24 hours.
5. **Missing scorecards at hiring decision:** a warning "2 of 3 scorecards in", not a block. Default: soft warning.

Wording of the five default criteria and the reminder cadence are also open, but I have set defaults and can ship without a decision.

## 9. Duplication ledger

| New thing | Existing thing it reuses | What we deliberately do NOT build |
|---|---|---|
| My Interviews screen | Talent "My X" menu rows, `me/talent` pattern, `DashboardFilters`, shared brief and form components | No second Interviews tab, no sidebar twin of the HR list |
| `talent_interview_interviewers` | Schedule JSON stays the input; same row serves employees and guests | No second roster for employees (derived), no separate guest table |
| Scorecard columns | `talent_evaluation_form` (one row per interviewer per interview) | No second feedback store, no scorecard table |
| Criteria and rating scale | `jobrole_competency_map`, `UsableCompetencies`, `ProficiencyWords`, `ProficiencyDescriptions` | No separate scorecard template table, no second scale |
| Pending feedback | One class replaces `getPendingFeedback` and the dashboard tile | No third definition, no Task Management "give feedback" task |
| Guest token | `OfferLinkService` and `CandidateAssessmentService` pattern | No login for guests, no seat |
| Guest mail and link | `MailGate`, `MailSender`, `CandidateLink` | No new mail path |
| Reminders | Event bus, `NotificationDispatcher`, `TaskRunLedger::track` | No new notification table; no `.ics` yet |
| Signed resume | `DocumentStorageService::temporaryUrl` precedent | No stored public URL in any interviewer payload |
| Audit | `Audit::event`, floor declarations, catalogue | No new log |
| Interviewer parser | One `InterviewRoster` replacing two private copies | No third parser |
| Per-organisation policy | Master Setup areas | No settings table |

### Critical Files for Implementation
- `C:\Users\MILAN\Downloads\hp_erp\app\Http\Controllers\talent\feedback\feedbackController.php`
- `C:\Users\MILAN\Downloads\hp_erp\app\Http\Controllers\talent\talent_interviewschedulescontroller.php`
- `C:\Users\MILAN\Downloads\hp_erp\app\Http\Controllers\talent\InterviewController.php`
- `C:\Users\MILAN\Downloads\g2gv0\components\domain\talent\recruitment\interview-tools-drawer.tsx`
- `C:\Users\MILAN\Downloads\g2gv0\components\domain\talent\recruitment\recruitment-center.tsx`
