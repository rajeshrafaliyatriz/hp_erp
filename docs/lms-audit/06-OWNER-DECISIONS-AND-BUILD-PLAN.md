# Owner decisions of 9 Dec 2026 and the build plan

The owner answered the gate page (Hinglish). This file is the record; `00-PROGRESS.md` carries the status.

## Decisions (what he said, what I decided)

| # | Owner said | Decision |
|---|---|---|
| S0 security fixes | "go", all in one slice | **Build.** Scope = section A of `02-OWNER-GATE.md` (7 P0 bugs, 8 ids) plus the short P1 family listed there. |
| D1 course edited after allocation | "do what you recommend; I was thinking of versions, the same course gets a version and the learner levels up" | **Lightweight course versions** (S2): a course has a version number; publishing a material change creates the next version with a change note; learners in progress move to the new content automatically; completed learners keep their record (never reopened) and see "New version available" with an optional refresher; the admin can mark a version "re-completion required", which assigns it again (the "level up"). Certificates and completions record the version. |
| D2 session attendance | "you decide; this is an enterprise multi-tenant product" | **Per-course setting**, default = today's behaviour: sessions the learner registered for count toward completion; a tenant can switch a course to "sessions do not count". Explicit, visible in Course Builder, no tenant is surprised. |
| D3 course without a quiz | "the admin sees an alert (the module I forgot); 100%-lesson courses must not affect competency" | **Lessons-only courses complete at 100% of lessons** (plus counted sessions). No certificate and **no competency evidence** unless the course has a valid assessment. The admin alert stays: Capability Gap Inbox -> "Needs an assessment" tab (the module he could not name). |
| D4 repair old wrong data | "do it on db3, tenant 6 only" | **Authorised: db3 (`live`), tenant 6 only.** Dry run first, before-image saved, counts shown, nothing deleted (mark, not remove), re-run changes nothing. Dev (`mysql`) first. No other tenant is touched. |
| D5 sidebar | "agree, but our sidebar is managed from the database, not static" | **Database-driven.** New group rows are added in `tblmenumaster_g2g` and the existing LMS rows are re-parented by a visibility-preserving migration (access links unchanged, so routes and rights keep working). The proposed code-only fold is dropped. |
| D6 managers and trainers | "no idea; make it complete and well designed, nothing half done" | **Build both properly**: a Team Learning screen for managers (scoped to their team) and a My Sessions view for trainers, with the rights and menu rows they need, designed with Impeccable + unslop. |
| D7 hand-set status | "you decide" | **Audited override only**: admin / HR, reason required, audit row (who, from, to, why). Learners cannot set status. |
| D8 external platforms | "not now" | **Nothing built.** Research dossiers stay as they are. |
| D9 cron | "I turned it on; check it yourself" | **Investigate why reactions stopped** (code + read-only data) and fix what is in the repo; server facts I cannot see are listed for him. |
| Sidebar tree test | "do it yourself" | **Simulated test** with independent agents who see only the labels. It is NOT a test with real staff and is labelled so. |
| Design | "web-search the best Claude Code design skill and use it with unslop (heydamir)" | Search done: Anthropic's official `frontend-design` is the common baseline; head-to-head tests are single-author and anecdotal. Installed here: **Impeccable** (built on frontend-design) and **unslop** (heydamir, CC BY 4.0, already installed). I use those two. |

## What is NOT approved (stays on the list)
The other findings in the register (about 230) are not part of this go. After this build I will ask which group comes next (allocation unification S3, assessment-authoring tooling S4, UX and dead code S7, and the P2/P3 tail).

## Build plan (waves; at most 3 agents at once, none may start agents, no worktrees, disjoint files)

**Wave 1: S0 security** (three tracks + me)
- T1 enrolments and the dashboard: `LmsCourseEnrollController`, g2gv0 dashboard widgets / hook / service, test `tests/Feature/LmsEnrolmentSecurityTest.php`.
- T2 assignments, sessions, discussions, course reads: `assignmentController`, `LmsSessionController`, discussion and course-read methods of `LmsLearningController`, test `tests/Feature/LmsAssignmentSessionSecurityTest.php`.
- T3 governance and course audience: `LmsGovernanceController`, `LmsPartnerController`, `LmsCourseController` (audience preview and admin-only reads), test `tests/Feature/LmsGovernanceSecurityTest.php`.
- Me: `routes/api.php` (LMS-034 guards), the rights-cleanup migration, `LmsAudit` service, review of every track, D9 investigation.
**Wave 2:** S1 + S2 + D2 + D3 (one completion door, versions, session setting), then S5 + D6 (menu migration, Team Learning, My Sessions, design), D4 repair command and the db3 tenant-6 run, simulated tree test.
**Every change:** failing test first, fix, mutation proof (break it, see red, restore), targeted regression, evidence in `_evidence/`. No commit, push or deploy unless he asks. `live` writes only for D4 tenant 6.
