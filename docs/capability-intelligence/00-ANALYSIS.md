# Capability Intelligence — module analysis (features + why the real gap is not found)

**Written:** 2026-12-04 · **Branch:** Milan-2 · **Status:** ANALYSIS ONLY. No code or database was changed.
**Purpose:** this is the context file for the next step: improve every feature, then define ONE proper process
(find the employee's real capability gap → teach → close the gap → prove it closed).
**Read this first in any new session that touches Capability Intelligence / Competency / KASBA / capability gap.**
**Tenant 6 (the owner's own IT company, candidate pilot) was checked separately on 2026-12-04: see `01-TENANT-6.md`.**

Evidence tags used everywhere below:

| Tag | Meaning |
|---|---|
| **[V]** | Verified by me in this session: I ran a read-only query, ran the real engine, or opened the code. |
| **[A]** | A sub-agent read the source and reported it. I did not re-open it. Treat as "read in source", not as proven. |
| **[D]** | An earlier document says so (Docs/phase3, Docs/talent-audit, Docs/cross-repo-audit). Not re-checked. |
| **[I]** | Inferred. Reasoning, not proof. |

Databases touched (SELECT only, scripts in `_evidence/2026-12-04/`):
- **dev** = Laravel default connection `mysql`, host 202.47.117.220, MariaDB 10.11.9.
- **live** = connection `live`. `db3` returned identical figures, so they are the same data. MariaDB 10.1.48.
- Live is what the deployed site uses (see memory `g2g-database-hosts`). Dev and live differ a lot. **Always say which one a number came from.**

---

## 1. Verdict in one paragraph

The module has a well-designed core (KASBA items → competency → role requirement → one roll-up → one gap comparison, with
"unmeasured is not zero" done properly). But **the gap it reports is not a real-life gap.** It is
*what people say about themselves, compared against a generic checklist, using ratings that never expire,
while the evidence from real work never reaches the rating, and the loop that teaches and re-measures has never run in production.*
On the biggest live pilot tenant (tenant 7, 94 employees) **92.4% of all ratings are self-reported and 35.5% of the "met" results are empty passes.**
On top of that, the screens HR actually opens (Employee Profile, Dashboard) still calculate a *different* gap from the old skill-matrix tables.

Three missing links, in one line each:
1. **A trustworthy requirement** (what the job really needs, at what level) is incomplete and generic.
2. **Trustworthy evidence** (what the person really did) is almost all self-opinion; real work evidence is dead.
3. **A closed loop** (teach → re-measure → prove closed) has never produced a single assignment on live.

---

## 2. The intended process vs what is built

Intended (from the 3 Dec design brief `Docs/capability-intelligence-design-brief.html`, untracked, written by an earlier session):

```
Job Role → Tasks → Task analysis → required KASBA items → Competency (a bundle of KASBA items) → Framework
→ Required proficiency → SME/manager validation → Role profile
→ (Task→competency map) + (Employee assessment) → KASBA evidence → Current level (weighted)
→ Required − Current = Gap (Met / Gap / Unmeasured) → Learning / development plan
```

What actually drives the gap today [V]:

```
jobrole_competency_map  (what the ROLE requires)         ┐
competency_kasba_item   (the items inside a competency)  ├─► ProficiencyService::rollUp ─► ResolvesCompetencyGap::competencyGapFor
competency_kasba_rating (one rating per user per item)   ┘     (weighted mean of MEASURED items; NULL if none)   (met / gap / unmeasured)
```

Things in the intended chain that **do not** drive the gap: Frameworks, the task→competency map, task outcomes/evidence, weighting config, cycle approvals. See section 5.

---

## 3. Feature inventory (everything that exists today)

Maturity: **REAL** = real logic · **THIN** = plain CRUD · **PARTIAL** = real but with a defect/caveat · **STUB** = stored but does nothing · **BROKEN** · **DEAD** = code exists, no route/screen.
Scale: about 265 routes under `/api/competency/*` plus 12 under `/api/competency-library/*`; about 31,600 lines of PHP in the module [V: wc]. 150 front-end endpoint strings were cross-checked against `routes/api.php`; only `/skill-matching/explain` has no route [A].

### 3.1 Sidebar (module id 2, "Capability Intelligence", slug `capability-intelligence`)

Order is from the 28 Nov snapshot `g2gv0/docs/client-presentation/content/g2g/g2g-menu-2026-11-28.json`; the live menu table was not read [A].

| # | Menu | Screen component | Notes |
|---|---|---|---|
| 1 | Dashboard (Command Center) | `CmCommandCenter` | real data, many dead click-throughs |
| 2 | Capability Library | `CmLibrariesTaxonomy` | largest screen, 8 tabs |
| 3 | Competency Library | `CmCompetencyLibrary` | competency CRUD + drawer |
| 4 | Competency Framework | `CmFrameworkMapping` | 8 tabs, "Framework Studio" |
| 5 | Capability Explorer | `CmTaxonomyOntology` | read-only Neo4j viewer |
| 6 | Audit & Activity Center | `CmAudit` | 6 tabs |

Capability screens that live in **other** modules: Talent → My Capability (404), Capability Progress (303), Employee Profiles (156), Development & Career Paths (157), Certifications (158), My Certifications (401), 9-Box (tab inside Performance); LMS → Assessments (155), My Assessment (301), Capability Gap Inbox; Readiness Gates (304). Stand-alone `/skill-matching` (not in sidebar, BROKEN) [A].

### 3.2 Features by journey

**A. DEFINE — what the job needs**

| # | Feature | What it does | Maturity | Key files |
|---|---|---|---|---|
| A1 | Capability Library | CRUD for Skill, Job Role, Job-role Task, Knowledge, Ability, Attitude, Behaviour, "Invisible" library; taxonomy rename/delete; usage lookup | REAL | `LibraryController` (2,436 lines) |
| A2 | Job-role merge | Preview + merge duplicate roles across tasks/skills/maps/plans | REAL | `JobRoleMergeService` |
| A3 | Competency Library | Create/edit competency + KASBA items, clone, archive, import/export CSV, level descriptors, approval submit, saved views | REAL | `CompetencyLibraryCrudController` |
| A3b | Competency definitions (old creator) | Same table, older route; screen removed, routes remain | THIN | `CompetencyDefinitionController` |
| A4 | Legacy "competency = skill" CRUD | Writes `s_users_skills`, NOT `competency` | THIN, legacy | `CompetencyController`, `skillLibraryController` |
| A5 | Frameworks | Create/clone/edit, items with required level, category weights | THIN (+ BUG, see CI-12) | `FrameworkController` |
| A6 | Framework import | Dry-run + commit of an external framework into competency + KASBA items | REAL (no visible screen) | `FrameworkImportController` |
| A7 | Catalogue adopt / seed preview | Browse shared catalogue (about 3,347 roles, 5,640 skills), adopt chosen rows | REAL | `CatalogueAdoptController` |
| A8 | **Role → competency map** (the requirement) | Bulk sync of required level + mandatory per role; inline in Job Role form and Framework "Role Requirements" tab | REAL — but see CI-04 | `RoleCompetencyMapController` |
| A9 | Role Mapping Matrix + Studio structure/requirements/reconciliation | Legacy name-keyed matrix (read-only); requirements matrix; broken-link reconciliation | REAL read-only | `RoleMappingController`, `StudioController` |
| A10 | Proficiency scale, weighting, remediation config | Scale + remediation days are used. **Weighting config is stored but not enforced.** | scale REAL, weighting STUB | `StudioController` |
| A11 | **Task → competency map** | Which competency a job-role task exercises; per-task "readiness" (cleared / not cleared / unknown / unmapped) used in the assign-task modal | REAL, but not part of the gap | `JobroleTaskCompetencyMapController` |

**B. MEASURE — what the person has**

| # | Feature | What it does | Maturity | Key files |
|---|---|---|---|---|
| B1 | HR KASBA rating | HR rates an employee 1–5 per KASBA item; clear returns item to unmeasured | REAL | `KasbaRatingController` |
| B2 | Self-rating / My Capability | Employee rates self (no user_id accepted); never overwrites HR | REAL | `MyRatingController`, `MyCapabilityController` |
| B3 | **Single rating writer** | One writer, history row per change, emits `competency.rating_changed` | REAL | `RatingWriter` |
| B4 | Capability Progress | Roster + per-person rating history | REAL | `CapabilityProgressController` |
| B5 | **AI assessments** | DeepSeek drafts questions per role/competency/item → HR reviews → employee takes → scored → **proposal** → HR approves → rating written | REAL (needs DeepSeek key) | `AiAssessmentController`, `AssessmentScoringService` |
| B6 | LMS quiz → rating | Course quiz result becomes a rating; also writes course effectiveness | REAL | `QuizScoringService` |
| B7 | Assessment cycles (legacy campaigns) | Cycle CRUD, participants, calibration queue. **Approve/calibrate only sets `review_status`; proficiency does not move.** Cycle config values are stored, not read | THIN + STUB config | `AssessmentCycleController` |
| B8 | Employee profile (legacy skill matrix) | HR opens a person: ratings tab, notes, uploaded evidence, history | PARTIAL — computes the gap on the LEGACY engine (CI-09). `skillHistory` is a stub | `EmployeeCompetencyProfileController` |
| B9 | Observed evidence projector | Turns task approved/reopened/rejected, certificate issued into `competency_evidence` rows; never changes proficiency | writer REAL, but dead in prod (CI-02) | `CapabilityEvidenceProjector` |

**C. FIND GAPS**

| # | Feature | What it does | Maturity |
|---|---|---|---|
| C1 | **Gap report** `/competency/gap` (+ AI narrative) | required − measured per competency; separate list of mandatory items below target; returns 409 if readiness gate `capability_coverage` is below threshold | REAL (defects CI-04, CI-05) |
| C2 | Role fit ranking `/competency/role-fit` | Ranks employees for a role: mean of min(measured/required,1) over measured competencies | REAL, **no screen** |
| C3 | Profile summary `/competency/profile/{id}` | KASBA roll-up + AI narrative | REAL, **no screen** |
| C4 | 9-Box | Capability (roll-up) × manager performance rating; unplaceable people listed | REAL |
| C5 | Command Center dashboard | 6 tiles, 4 rings, 6 work queues, activity, calendar | PARTIAL — KPIs read the legacy tables (CI-09); most click-throughs dead |
| C6 | Analytics endpoints (heatmap, kpi, role-similarity, coverage scorecards, health radar, funnel, alignment) | Legacy `s_user_*` based. "Alignment" is a hard-coded 89 / placeholder | PARTIAL, **no screen** |
| C7 | Skill gap / heatmap / matching reports | Legacy skill-matrix reports | UNCLEAR; `/skill-matching` BROKEN |
| C8 | Intelligence layer detector `hr.capability_development` | Counts overdue plans/assessments. **Its own header says "CAPABILITY GAP ANALYSIS IS NOT IMPLEMENTED"** | THIN [V] |

**D. CLOSE GAPS**

| # | Feature | What it does | Maturity |
|---|---|---|---|
| D1 | **Capability Gap Responder** | On `competency.rating_changed`/`competency.course_mapped`: re-run gap; if a course is mapped → assign + enrol with due date; else raise a per-competency request for HR | REAL code, **dormant in prod** (CI-10) |
| D2 | Course → competency map | Maps a course to competencies; closing the HR request and assigning waiting people | REAL |
| D3 | Capability Gap Inbox (LMS) | HR sees "needs a course" requests, creates/maps a course, dismisses, reopens | REAL; severity filter is invented client-side |
| D4 | Development plans | Plan CRUD, per-plan gaps, actions, history, AI narrative | REAL; has a legacy "guidance" arm |
| D5 | Learning assignments (manual) | HR assigns a course against a competency | THIN |
| D6 | Career paths + explorer | Named paths/steps; % match uses the gap engine | REAL |
| D7 | Certifications (+ requirements, my certifications, expiry sweep) | Full certificate lifecycle, compliance, documents, daily expiry scan | REAL |

**E. GOVERNANCE**

| # | Feature | Maturity |
|---|---|---|
| E1 | Approval queue (competencies, frameworks) | THIN — approval is a label, **not a gate** (the gap query ignores `approve_status`) [A] |
| E2 | Mapping reviews (role-mapping change approval) | REAL |
| E3 | Audit & Activity Center (7 routes, export logs itself) | REAL; "open record" link is dead |
| E4 | Readiness gates (5 gates, nightly recompute). **Only `capability_coverage` is enforced** (on the gap endpoint) | REAL, 1 of 5 enforced |

**F. OTHER**: ESO documents + Task-execution classifier (AI "can a machine do this task" — not capability gap); Capability Explorer (Neo4j graph viewer — may be empty; competencies saved from the main Library screen may not sync because `CompetencyLibraryCrudController` emits no `competency.changed` [A]); AI chat datasets for capability; 6 scheduled jobs (`events:project` 5 min, `events:react` 10 min, `certifications:scan-expiry`, `learning:scan-due-assignments`, `readiness:recompute`, `approvals:escalate`).

### 3.3 Screens with broken / misleading behaviour (front end) [A unless noted]

1. Dashboard: 6 tile links, 4 ring links, 5 of 6 queue rows, "View all" and calendar push to `/module/competency-management/...` — a module that is not in the menu → probably "screen not available".
2. Dashboard "Job Roles Mapped" / "Role Mapping Completion" count the **legacy** `s_user_skill_jobrole`, not `jobrole_competency_map`, so a tenant can look 100% mapped and have no gap requirements.
3. Quick Action "Create Skill" writes a flat skill, not a competency.
4. Audit "open record" and the Competency Library drawer tiles push dead URLs.
5. Employee Profile gap sign is **current − required** (positive = fine) while My Capability uses **required − measured** (positive = shortfall). Opposite meaning on two screens.
6. Employee Directory competency tab swallows a 409 (readiness gate) / 422 and says "role has no requirements".
7. `CmGapLearningPanel` says "You're meeting every requirement" even when everything is unmeasured.
8. Capability Gap Inbox "severity" = `is_mandatory && affected_count >= 5` (not the real gap).
9. `/skill-matching` calls an endpoint that does not exist.
10. Dead components: `cm-competency-definitions`, `cm-skill-taxonomy`, `cm-course-competencies`, `cm-task-competencies` (not routed). `lib/intelligence-center/modules.ts` still says "eight screens".

---

## 4. Why the current architecture cannot find the correct gap in real life

Each item: what is wrong → evidence → effect on the gap. Severity: **C** critical (gap is wrong/misleading), **H** high, **M** medium.

### CI-01 (C) The "measurement" is mostly self-opinion  — Link 2: evidence
- Live tenant 7: **11,589 of 12,544 ratings (92.4%) are self-reported** (`self_assessment` 11,111 + `self` 478). Assessor ratings: 955, of which 954 are one seeded batch (`hr` 477 + `manager` 477, 30 Sep, same ~3 hours). One real `manual` rating. [V]
- The 11,111 `self_assessment` rows were inserted by 196 users in **3 minutes** (1 Oct 11:49:34–11:52:55). No code in the repo writes `source='self_assessment'` (grep found only an unrelated `self_assessment_required` setting) → out-of-app bulk script. [V grep, I on cause]
- `ProficiencyService` reads only `rating` and ignores `source`: a self-claim and an assessor judgement carry the same weight [V: ProficiencyService.php:47-58, 96].
- The objective path produced almost nothing on live: AI assessment attempts **0**, tests 1, questions 8, proposals 3 (1 approved, 2 pending). [V]
- **Effect:** "met" means "the person says they are fine". Self-ratings are known to be inflated and uncalibrated.

### CI-02 (C) Evidence from real work never reaches the rating  — Link 2: evidence
- Real-work signal exists: live `task` table 4,095 tasks, 1,151 completed; events `task.approved` **131** (latest 3 Dec), `task.reopened` 1, `task.rejected` 0. [V]
- But `competency_evidence` has **0 rows** (dev and live) [V]. In the delivery ledger there is **no `capability_evidence_projector` row at all**; the last projector delivery on live is 19 Oct and the last responder delivery is 14 Oct, while events continue to 3 Dec → `events:project` / `events:react` are **not running on the live host** [V ledger; I that the cause is the scheduler not running].
- Even if it ran, three more breaks [V]:
  1. The `task.approved` payload has **no competency/KASBA key** (sample event 2465) → the evidence row would have `competency_id` NULL. `task.reopened` payload is only from/to/reason (`TaskStatusWriter.php:157-161`).
  2. The projector takes `user_id` from `$after['user_id'] ?? $payload['user_id'] ?? $event->actor_id`. The payload has neither, so it falls back to the **actor = the approver (manager)**, not the employee who did the work (`task_allocated_to` is inside `before`). Positive evidence would be credited to the wrong person.
  3. By design the projector "never changes proficiency"; the confirmation half ("manager confirms") was never built (`CapabilityEvidenceProjector.php:14-25`). `ProficiencyService` does not read `competency_evidence`.
- **0 of 1,151 completed tasks** sit on a job-role task that has a competency mapping. [V] So even a perfect projector cannot attribute task outcomes to a competency today.
- **Effect:** what a person actually does on the job (approved / sent back) has zero influence on their level.

### CI-03 (H) The task → competency map is outside the gap  — Link 1: requirement
- The gap requirement comes only from `jobrole_competency_map` [V: ResolvesCompetencyGap.php:57-62]. The task map feeds only a per-task "readiness" badge in the assign-task modal [A].
- Coverage is thin: tenant 7 has 806 of 3,562 tenant tasks mapped (22.6%); tenant 6 only 42 mappings on catalogue tasks. [V]
- **Effect:** "Job role → Tasks → Competencies" in the design brief is not how the requirement is derived. Requirements are typed in by hand per role; nothing proves a requirement reflects the role's real tasks.

### CI-04 (C) The requirement side is empty, generic or meaningless  — Link 1: requirement
- Tenant 7: **628 of 2,251 role requirements (27.9%) have NULL required level.** `competencyGapFor` casts NULL to 0.0, so the person is "met" automatically. Running the real engine over live tenant 7: **393 of 1,107 "met" results (35.5%) are vacuous** (`met_with_req0_vacuous`). [V]
  The trait's own header admits it (`ResolvesCompetencyGap.php:210-212`); the sibling `employeesBelowRequired` skips NULL targets, `competencyGapFor` does not. `JobRoleMergeService.php:433` can write NULL (`$keep ?: null`) [A].
- **All 2,251 requirements are `is_mandatory = 1`** — the flag carries no information. [V]
- Only 18 competencies are used across all 165 roles of tenant 7, and **6 of them are required by all 165 roles** (Professional Ethics & Core Values, Professional Knowledge & Understanding, Professional Practice & Competence, Professional Growth & Development, ICT-Integrated Pedagogy, Digital Literacy & ICT Administration). Any two roles in this tenant therefore share most of their bar. [V]
- Required levels in use: only 3 (1,562 rows), 4 (116), or NULL (628). No 1, 2 or 5. [V]
- Live tenants 3 (108 users) and 15 have **no role requirements at all** → no gap can exist there. [V]
- **Effect:** the bar is partly missing and mostly generic; the engine cannot tell the difference between "role X needs this" and "everyone is given this".

### CI-05 (C) A "competency" is usually one number on one item, with no level definition  — Link 1/2
- Live: **201 of 266 competencies have exactly one KASBA item**; 2 have none; only 15 have 4+. Dev: 199 of 244 have one item. [V]
- So "competency level" = one rating. The coverage safeguard (`coverage` = measured weight / total weight) is **always 100%** when there is only one item, so it protects nothing. Engine result on tenant 7: `met_but_coverage_lt_100pct` = 0. [V]
- `competency_proficiency_levels` (what level 1 vs 4 *looks like*) has **0 rows** on live. [V] Raters pick "3" with no behavioural anchor → inconsistent ratings between raters.
- Requirement rows whose competency has **no KASBA item** can never be measured: 286 on dev, 4 on live. [V]
- **Effect:** the KASBA decomposition (the main idea of the product) is not really used; a gap is a single self-score vs a number.

### CI-06 (H) Ratings never expire and are never re-checked
- `rollUp` selects `rated_at` but never uses it. [V: ProficiencyService.php:56 vs the fold at 70-100] No decay, no "last verified", no re-assessment trigger.
- Live tenant 7 ratings are 60–65 days old; nobody has re-rated. [V]
- **Effect:** a person who improved (or forgot) stays at the one-time number forever.

### CI-07 (H) No notion of confidence, source quality or "unverified"
- States are only `met / gap / unmeasured`. `state` is decided by `level` alone; `coverage` and `source` do not influence it. [V: ResolvesCompetencyGap.php:90-94]
- So a self-claim of 4 vs requirement 3 is "met", identical to a manager-verified 4. There is no "self-claim only, not verified" state and no "stale" state.
- Running the engine on tenant 7: 1,107 met / 193 gap / 0 unmeasured; **85 of 94 employees have at least one gap**, 821 mandatory-item shortfalls. [V] Because 92% of the inputs are self-claims and 28% of the bars are empty, neither the 193 gaps nor the 1,107 passes can be trusted.

### CI-08 (M) People-to-role and data integrity
- Role resolution reads two columns (`jobtitle_id`, `allocated_standards`); a multi-role CSV uses only the first. They disagree for some employees (6 on dev). [V code, A for the counts] Works for all 94 tenant-7 employees on live. [V]
- Ratings are not tied to real people by a foreign key: on **dev**, 93 of 94 tenant-7 rated user ids do not exist in `tbluser` (orphans, 1,420 of 1,432 rows). On **live**, 102 of the 196 rated tenant-7 user ids are not active real users. [V]
- 5,108 job-role rows (tenant copies of a catalogue of about 3,347) and 91 duplicate (tenant, role-name) groups exist per [D]; tenant 7 has none. [V]

### CI-09 (C) Two engines give two answers; the main screens use the old one
- **New engine** (KASBA roll-up + `competencyGapFor`): Gap report, My Capability, Role Fit, Nine-Box, Capability Progress, Career Path, Gap Responder, Development Plan "competency arm". [V counts of references]
- **Legacy engine** (`s_user_skill_jobrole` vs `s_skill_matrix`, matched **by skill name**): **Employee Competency Profile** (18 legacy refs, 0 new), **Competency Dashboard KPIs** (9 / 0), Skill heatmap/matching/development, Development Plan "guidance arm". [V grep counts]
- The Employee Profile gap (the screen HR opens for a person) [V: EmployeeCompetencyProfileController.php:212-248]:
  - requirement looked up by **skill title**; if not found → required = **0**;
  - gap = **current − required** (opposite sign to the new engine);
  - `(int)` cast on a varchar level ("Advanced" → 0);
  - it iterates only skills the person **already holds**, so a required skill that was never rated **never appears**.
  This is exactly the defect `ResolvesCompetencyGap` documents as the cause of an **85.9% wrong-answer rate** (3,328 of 3,873 gap rows). It was fixed in the new engine and in one controller, not here.
- Scale of the legacy data: `s_user_skill_jobrole` 87,804 rows (dev), `s_jobrole_skills` 62,208, vs `jobrole_competency_map` 2,306. A third schema `hpbrain_*` (82 capabilities, 1,035 proficiency rows, **0 requirements**) also exists. [V]
- **Effect:** the same employee has different gaps depending on which screen is opened. "Two numbers that disagree are worse than one that is wrong."

### CI-10 (H) The "teach → close" loop is dormant and thin
- `lms_assignments` with `source='capability_gap'`: **0** on live and on dev. `capability_course_requests`: 3 on live (all `course_created`), 0 on dev; likely from the demo seed command `lms:seed-capability-loop` [I]. `capability_gap_responder` last delivery 14 Oct. [V]
- Only **5 of 55** required competencies have any course mapped on live (13 of 55 on dev). [V] For the other 50, every gap becomes an HR request, not learning.
- Learning means "a course". No on-the-job task, mentor, shadowing or practice option. Re-measure = a quiz that can only **raise** a rating automatically (a drop stays a proposal) [V: RatingWriter header]. There is no re-assessment schedule.
- The event `development_plan.approved` is registered, but the sub-agent found no emitter [A]. **Caution:** my own first grep missed the dynamic emitter of `task.approved` (built as `'task.' . $event` in `TaskAuditService`), so treat any "never emitted" from grep as unverified until a live event count is checked.

### CI-11 (M) Governance layers give a false sense of control
- Frameworks: tenant 7 has **664 frameworks and all 664 are empty**; tenant 6: 8 of 10 empty. [V] Framework items and category weights are not read by the gap [A]. The weighting screen says "relative weight in scoring" — it scores nothing.
- Assessment-cycle approve/calibrate returns `proficiency_moved:false` and the cycle config (self/manager/calibration required, reminders…) is stored and unread [A].
- Approval is a label, not a gate (gap query has no `approve_status` filter) [A]. The legacy import path still writes `'Approved'` directly [D, checked by agent 3].
- Readiness gates: 5 exist, **1 is enforced**, and it guards only the gap endpoint; plans/career/responder reuse the same engine ungated [D+A].

### CI-12 (M) Concrete bugs found while tracing
1. `FrameworkController::frameworkItems()` joins `s_competency_framework_items.competency_id` to the **legacy** `s_users_skills` table instead of `competency` [V: FrameworkController.php:713-720]. The database rows are correct (framework 348 and role 4342 both list the same 5 Full-Stack competencies [V]), but `GET /competency/frameworks/{id}/items` returns names of unrelated skills. This explains the "unrelated competencies" symptom in the 3 Dec design brief.
2. Evidence projector credits the approver (CI-02 item 2).
3. NULL requirement passes (CI-04).
4. `/skill-matching/explain` has no backend route [A].
5. Dashboard "alignment" is a hard-coded 89 [A].
6. `skillHistory` returns two entries both stamped with today's level [A].

### What is NOT the problem (checked, so we don't chase it)
- **Duplicate ratings per (user, item): 0** on dev. The unique key holds; roll-up math is not double counting. [V]
- "Unmeasured is not zero" is correctly implemented in the new engine and in the My Capability / Progress / 9-Box screens. [V code, A screens]
- Single rating writer with history, idempotent event handling, subject-less self-rating endpoint: sound design. [V/A]
- The 3 Dec brief's framework "mismatch" is **not a data problem** (CI-12 item 1).
- The role-resolution fallback (`ResolvesEmployeeJobRole`) resolves all 94 tenant-7 employees. [V]

---

## 5. Which intended links are real vs decorative

| Intended link | Real today? | Note |
|---|---|---|
| Role → required competency + level | **Yes, but 28% empty and generic** | the only thing the gap really reads |
| Competency → KASBA items | Yes, but 1 item for 75% | CI-05 |
| KASBA item → employee rating | Yes | CI-01: mostly self |
| Required − measured = gap | Yes | CI-04/05/06/07 limit trust |
| Task → competency | Map exists, **outside the gap** | CI-03 |
| Task outcome → evidence → rating | **No** | CI-02 |
| Framework → anything | **Decorative** | CI-11 |
| Weighting / cycle config | **Decorative** | CI-11 |
| Gap → course → re-measure | Code real, **not running** | CI-10 |

---

## 6. Proposed target: ONE proper process (to be agreed with the owner before building)

Principle: **a gap is real only when (a) the job demands the capability, (b) the evidence about the person is trustworthy and recent, and (c) the closing action is tracked until re-measured.**

1. **Requirement (job side).** Role → critical tasks → competency (via the task map, with task importance) → **required level (never NULL, never blank-passes)**, role-specific, SME/manager validated. A role profile is "published" only when complete. Framework becomes a grouping label only, outside the gap path.
2. **Evidence (person side).** Every rating keeps *source, weight, date, valid-until*. Source tiers: verified assessment / manager observation tied to a real task / task outcome (proposal the manager confirms) / certificate / **self-claim = input only, never "met" on its own**.
3. **Level + confidence.** Level from evidence-weighted items, plus a confidence value (coverage × source quality × freshness).
4. **States.** `Met (verified)` · `Gap (verified)` · `Unverified (self-claim only)` · `Stale` · `Unmeasured` · `No target`. Only **verified gaps** trigger learning; **unverified/stale** trigger a *verify* step (assessment or manager observation), not a course.
5. **Priority.** gap size × task criticality × mandatory flag.
6. **Close.** Options: course, practice task, mentor/shadow, certification. Track owner and due date. **Re-measure** with a fresh assessment/observation; close the gap only on verified evidence; escalate if not closed in N days.
7. **One engine.** Retire legacy reads from Employee Profile, Dashboard KPIs, heatmaps and plans; all screens call the one gap service.
8. **Quality gates** (extend the existing readiness gates): requirement completeness, evidence coverage, evidence freshness, loop running (scheduler health).

### Suggested improvement slices (small, ordered by value ÷ risk) — not started
| Slice | Content | Fixes |
|---|---|---|
| S1 Truthful engine | NULL target ≠ met; add `unverified` and `stale` states using `source`/`rated_at`; surface confidence; fix the 6 bugs in CI-12; unify gap sign; stop UI messages that hide data problems | CI-04, 06, 07, 12 |
| S2 One engine | Move Employee Profile, Dashboard KPIs, heatmaps onto `competencyGapFor`; mark legacy read-only | CI-09 |
| S3 Requirement quality | Fill/validate required levels; role-specific competency sets via the task map; real `is_mandatory`; split 1-item competencies into real KASBA bundles; author level descriptors | CI-03, 04, 05 |
| S4 Real evidence | Make `events:project/react` run on live (scheduler health check); carry competency + assignee in task events; manager "evidence inbox" to confirm; assessments push (AI test attempts) | CI-01, 02 |
| S5 Close the loop | Map courses to the 55 required competencies; non-course actions; re-measure schedule; loop dashboard (time-to-close) | CI-10 |
| S6 Clean-up | Empty frameworks, stub config, dead components/routes, orphan ratings, hpbrain schema decision | CI-08, 11 |

---

## 7. Open questions for the owner (answers change the design)

1. Which tenant is the real target for the first working version: tenant 7 (education/teacher competencies), tenant 6 (IT roles, Full Stack example), or a new one?
2. Who is allowed to *verify* a capability: direct manager only, HR only, or both? (There is almost no `reporting_manager_id` data: 8 of 2,345 per [D].)
3. Is a self-claim acceptable as a *trigger to assess* (recommended) but never as proof?
4. Do we keep the Framework layer, or reduce it to a label?
5. Must non-course learning (mentor, practice task) be in the first version?
6. Is the production scheduler (`events:project`, `events:react`) supposed to be running on the live host? (Cause of CI-02 and CI-10 dormancy is **inferred**, not confirmed.)

---

## 8. Not verified / limits of this analysis

- Sidebar order today (live menu table not read). Whether the Neo4j graph has data. What users see after dead-link clicks (no browser run).
- Whether `development_plan.approved` is emitted (see CI-10 caution).
- Causes: why `events:project` is idle on live; who inserted the 11,111 `self_assessment` rows (out-of-app script is inferred).
- Sub-agent items tagged [A] were not re-opened by me. The design brief's other counts (129 skills, 270 roles, 30 competencies, 10 frameworks, 35 tasks) were not re-verified.
- No test files were searched. No performance review of the roll-up.
- Prior audit ids collide across docs (F-71..F-77 appear in both LMS and Talent audits). Always cite document + id. The memory index says next Talent id F-66, the memory file says F-95.

## 9. Prior audits — still-open items that matter here [D, spot-checked by sub-agent]
- NULL target passes: **still present** (CI-04). `s_library_map` written only by the JD parser: still present. Legacy `skill_library/competency-import` writes `'Approved'`: still present. 9-box scale hard-coded bands (Talent F-63) and ratings validated 0–10 but labelled 1–5 (F-62): open. Dashboard text joins (L-11, G-DASH-01; 4 sites in `CompetencyDashboardController`): still present. Only 1 of 5 readiness gates enforced (OA F-147): still present.
- Fixed and verified: one rating writer; authorization boundary S2–S8, S12; `course_competency_map` has writers; Talent F-87 superseded; HRIT phase-17 model trait.
- LMS F-72/F-74/F-75 (e.g. `course.completed` never emitted → no competency evidence): open as of 2026-09-05, not re-checked.

## 10. Appendix — key numbers (all read-only)

| Item | Dev | Live |
|---|---|---|
| competency | 244 | 266 |
| competency_kasba_item | 325 | 387 |
| competencies with exactly 1 item | 199 | 201 |
| jobrole_competency_map | 2,306 | 2,306 |
| competency_kasba_rating | 1,694 | 12,830 |
| competency_rating_history | 3 | 28 |
| competency_evidence | 0 | 0 |
| s_competency_assessments (legacy cycles) | 142 | 142 |
| AI assessment attempts | – | 0 (1 test, 8 questions, 3 proposals) |
| competency_proficiency_levels (descriptors) | – | 0 |
| course_competency_map | 77 | 61 |
| required competencies with a course | 13 of 55 | 5 of 55 |
| capability_course_requests | 0 | 3 |
| lms_assignments source=capability_gap | 0 | 0 |
| s_user_skill_jobrole (legacy) | 87,804 | – |
| s_competency_frameworks / empty | 699 / – | tenant 7: 664 / 664 |
| task → competency map rows | 960 | 960 |

Engine run over live tenant 7 (94 active employees, 1,300 requirement rows):
met 1,107 · gap 193 · unmeasured 0 · vacuous met (target NULL→0) 393 · employees with ≥1 gap 85 · mandatory-item shortfalls 821.
Tenant 6: 11 users, 5 with requirements, 16 rows: met 5 / gap 9 / unmeasured 2. Tenant 1: 12 rows all unmeasured. Tenant 3: 108 users, no requirements.

Reproduce: `php Docs/capability-intelligence/_evidence/2026-12-04/q.php <live|mysql> <file.sql>` and `PROBE_CONN=live php .../gapprobe.php 7 6 15 3 1`
(scripts accept SELECT/SHOW/DESCRIBE only).
