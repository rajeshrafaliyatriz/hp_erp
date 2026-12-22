# Capability Intelligence on tenant 6 (the owner's own IT company) — check of 2026-12-04

**Written:** 2026-12-04 · READ-ONLY check, nothing changed · companion to `00-ANALYSIS.md` (CI-xx ids refer to that file).
**Database:** `live` connection (= db3, MariaDB 10.1.48) unless a line says dev. Scripts: `_evidence/2026-12-04/t6a-e.sql`, `gapdetail.php`.
**Tags:** [V] verified by query / real engine run today · [I] inferred.
People are shown by user id and role only (no names, no login details).

Why this tenant matters: it is the pilot test bed (memory `g2g-ai-course-pal-research`), an IT company, and it holds **all** of the real-work
events on live (`task.*` counts for tenant 6 equal the platform totals). Courses 201–204 (competencies 442, 426, 427, 444) were built here on 23 Oct.

## 1. Snapshot [V]

| Item | Value |
|---|---|
| tbluser rows | 21: **11 active** (all logged in), **10 inactive** (status 0, never logged in) |
| Roles held by the 11 active people | 8 distinct roles (requirements exist for 3 of them) |
| Role requirements (`jobrole_competency_map`) | 22 rows, 9 roles, 22 competencies. **All level 3, all mandatory, none NULL** |
| Active people whose role HAS a requirement | **5 of 11** (ids 28, 63 Full Stack Dev; 33, 61 AI/ML Engineer; 49 Sales Executive) |
| Active people with NO requirement (invisible to the gap) | **6**: 29, 35 Back End Dev; 34 Front End Dev; 42 Project Manager; 43 Operations & Support Mgr; 384 Finance Director |
| Competencies owned / KASBA items | 30 / 83 (about 2.8 items each — far better decomposed than tenant 7) |
| Level descriptors, evidence rows, legacy assessments | 0 / 0 / 0 |
| Ratings | 126 rows: manual 106, self 11, kasba_library 5, lms_quiz 4 |
| Courses mapped to a required competency | 4 of 22: 442 → course 201, 426 → 202, 427 → 203, 444 → 204 |
| Frameworks | 10, **8 empty** (only Full Stack and Pre-Sales have items) |
| Tasks | 1,854 total, 1,127 completed, **16 linked to a role task**; 42 task→competency mappings (38 catalogue tasks, 0 tenant tasks) |
| Development plans | 1 (user 63, "Close the Secure Software Engineering gap", `active`, due 23 Nov = overdue) |

## 2. What the real gap engine says today (per person) [V]

Engine = `ResolvesCompetencyGap::competencyGapFor` over live data. 16 requirement rows: **met 5 · gap 9 · unmeasured 2**.

| User | Role | Result | What the number is really made of |
|---|---|---|---|
| 28 | Full Stack Dev (the owner's admin account [I]) | 3 gaps at level 1.0, 2 unmeasured | 12 ratings of exactly 1, all `manual by 325` on 14 Oct |
| 33 | AI/ML Engineer | 2 gaps at 1.0 | 6 ratings of exactly 1, `manual by 325`, 14 Oct |
| 61 | AI/ML Engineer | 2 gaps at 1.0 | 6 ratings of exactly 1, `manual by 325`, 14 Oct |
| 63 | Full Stack Dev | 1 gap (Back-End 2.8), 4 met | mostly `self` (11) + `kasba_library` (5, by 28) + one `lms_quiz` (Secure SW Eng = 5.0 on 4 items, 7 Sep) |
| 49 | Sales Executive | 1 met (3.5), 1 gap (2.4) | 4 ratings `manual by 28`, 18 Aug, typed within 5 seconds |
| 29, 35, 34, 42, 43, 384 | various | no requirement → nothing computed | — |

**Seven of the nine gap rows (users 28, 33, 61) are a test fixture, not a measurement [V data, I purpose]:** 24 ratings of value 1 were written in 15 seconds
(13:16:32–47 on 14 Oct) with assessor id **325**, which is an inactive account that never logged in. The three capability course requests were created
seconds later (13:16:54–57). Most of the other "manual" ratings were typed in about 93 seconds (12:06:45–12:08:18 on 18 Aug) for 17 people, including 10 inactive accounts.

## 3. The teach → close loop, step by step [V]

| Step | What should happen | What happened on tenant 6 |
|---|---|---|
| Gap found | rating written → `competency.rating_changed` | 7 events on 14 Oct, delivered to the responder |
| HR request / course assigned | responder raises a request, or assigns a mapped course | 3 requests `course_created`; **0** assignments with `source = capability_gap`; the 4 live assignments are the owner's self-assigned "Optional" courses (source NULL) |
| Course appears | `competency.course_mapped` → responder assigns waiting people | 4 events on 23 Oct with **no delivery row at all**. 5 people still sit in `capability_course_request_subjects` (28 ×1, 33 ×2, 61 ×2) though courses 201–203 now exist |
| Learner learns | course + quiz | user 28: quiz 201 = 100%, quiz 202 = 0% then 90%, quiz 204 = 20% (2nd attempt in progress), quiz 203 in progress |
| Re-measure | passing quiz raises the rating | proposals 20 and 21 for user 28 are still **pending**; his level on those competencies is still **1.0** (set 14 Oct). Learned, tested, gap unchanged |
| Close | request and plan close | development plan for user 63 (Secure SW Eng) is still `active` and overdue, while his engine level on that competency is **5.0 (met)** — plan and engine disagree |

Delivery ledger: `capability_gap_responder` last delivered 14 Oct; `course.completed` (23 Oct) also has no delivery. [V] That `events:react` / `events:project` are not running on the live host is **inferred** (CI-02, CI-10).

## 4. Readiness gates are stale [V]

`tenant_readiness_gate` for tenant 6 was last computed **2026-09-28**. `capability_coverage` = 76.19% "ready" ("16 of 21 employees have a measurement").
That denominator is all 21 rows including the 10 inactive accounts that carry the bulk ratings. Today: 7 of the 11 active people have any rating, and only 5 have a requirement at all.
`reporting_coverage` shows blocked "0 of 21 employees have a manager" — 9 of the 11 active people now have a supervisor set. The nightly `readiness:recompute` evidently has not run since 28 Sep.

## 5. Real-work signal on tenant 6 [V]

- 1,127 completed tasks, **1,127 approved, 0 rejected, 0 unreviewed**. 1 `task.reopened` event total.
  An approval that is given to every task carries no information about who is weak. [I: auto-approval or rubber-stamping — not checked.]
- Per person (completed): 63 → 261, 43 → 190, 29 → 127, 33 → 120, 34 → 119, 61 → 109, 35 → 98, 42 → 71.
- **605 of the 1,127 completed tasks (54%) belong to people with no role requirement** (29, 34, 35, 42, 43).
- Only 16 of 1,854 tasks link to a role task; **0 completed tasks sit on a role task that has a competency mapping**.
- So the richest real-work history in the platform cannot be turned into capability evidence today.

## 6. The two screens disagree here too [V counts, I screen effect]

Employee Competency Profile reads `s_skill_matrix`: **0 rows** for the active tenant-6 people (while `s_user_skill_jobrole` holds 3,239 required-skill rows for their roles).
By the code path (CI-09) that screen shows no competencies for anyone, while My Capability / the gap report shows gaps for five people.

## 7. Findings for tenant 6

| Id | Finding | Related |
|---|---|---|
| T6-01 | 6 of 11 active people (and 54% of completed work) have no requirement, so no gap can exist for them | CI-04 |
| T6-02 | 7 of the 9 gap rows are a 14 Oct test fixture (24 ratings of 1, written by an inactive account in 15 s) | CI-01 |
| T6-03 | Other ratings are bulk-typed (93 s for 17 people), self-rated, or one old quiz; none is a verified assessment of real work | CI-01 |
| T6-04 | Teach → re-measure stalls: passed quizzes sit as pending proposals; `course_mapped` events never delivered; 5 people still waiting although courses exist | CI-10 |
| T6-05 | A plan says "gap" while the engine says met (user 63, Secure SW Eng); the plan is not closed by evidence | CI-10 |
| T6-06 | Readiness gates frozen at 28 Sep and counting inactive accounts in the denominator | CI-11 |
| T6-07 | 100% approval, 16 of 1,854 tasks linked, 0 completed tasks on a mapped role task: real work carries no competency signal | CI-02, CI-03 |
| T6-08 | Employee Profile (legacy engine) is empty for all active people | CI-09 |
| T6-09 | 8 of 10 frameworks empty; requirements exist for roles with no active holder (Data Analyst, Product Designer, Associate PM, Ops Centre, Infra Support, Product Manager) | CI-11 |
| T6-10 | All 22 requirements = level 3 + mandatory (authored in one phase), so level and criticality do not differ by role | CI-04 |

## 8. What is already good on tenant 6 (use it)

- No NULL required levels (CI-04 does not hit here) and about 2.8 KASBA items per competency (CI-05 is milder than tenant 7).
- 4 courses with quizzes already mapped to 4 required competencies, and quiz → proposal → rating plumbing exists (proposals were created).
- Abundant real work: 1,127 completed tasks across 8 active people, plus an event stream that already records task outcomes.
- 9 of 11 active people have a manager set — the "who verifies" question can be answered from data.

## 9. If tenant 6 is chosen as the first real target (to confirm with the owner)

Not started. A minimum honest first version would need, in this order:
1. Requirements for the 6 uncovered active people's roles (with differing levels, a real mandatory flag).
2. Remove or clearly mark the 14 Oct test ratings, so the only gaps shown are real ones. (**A data change — needs the owner's decision and the DB rules; not done.**)
3. Make the event jobs run on live, then deliver the stuck `course_mapped` events and clear or approve the pending proposals.
4. Decide how real work becomes evidence (a manager "evidence inbox" per task, not a blanket approval), and link tasks to role tasks / competencies.
5. Recompute the readiness gates against active people only.

## 10. Limits
- Live only; dev tenant 6 differs (dev: 22 requirement rows, 5 assessable people, 4 gap-related mandatory item shortfalls) and was not re-probed in detail.
- "Test fixture" for the 14 Oct ratings is an inference from timing and the inactive assessor id; the author of that run was not identified.
- Which person is the "owner's account" is inferred from the course-enrolment pattern.
- Why `events:react` / `readiness:recompute` are idle is inferred (scheduler not running on the live host), not confirmed.
