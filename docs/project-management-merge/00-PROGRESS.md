# Support Projects → Project Management merge — progress

**Read first after any reset:** `_original/TASK-AS-PASTED.md` (the owner's words), `PROMPT.md`, `CONTRACT.md`, then this file. Plan file: `C:\Users\MILAN\.claude\plans\pasted-content-id-aa4c-i-want-tranquil-cupcake.md`. Branches: hp_erp `Milan-2`, g2gv0 `milan1`. The git folder is lower-case `docs/`.

## Owner approvals (22 Dec 2026)
- Plan approved. Deploy path chosen: **I commit exact paths, push Milan-2 / milan1, update PR #660 (hp_erp) and open a g2gv0 PR; the owner merges the back end first and pulls on the server, then merges the front end; I run the one live menu-retire step (dry run first, before-image, restore ready) after the new code is live, then verify read-only.** I do not merge and have no server access.
- No manual / end-to-end test phase; only build, compile, route and migration-safety and deployment checks. Never claim comprehensive testing.

## Status (updated after every task)
| # | Task | State |
|---|---|---|
| 0 | Safety: git state both repos, live read-only before-snapshot, docs folder, original words, contract | **done 22 Dec** |
| 1 | Track A: back end (generic project API additions, ticket routes, feed extension, retire command, tests) | **done 22 Dec; lead re-ran every set (SQLite, through the lock wrapper): `tests/Feature/ProjectManagement` 92 tests / 1,699 assertions OK; `tests/Feature/SupportProjects` 253 / 3,380 OK; `tests/Unit/SupportProjects` 35 OK; AuditRouteDeclaration 23 OK; AuditScope 15 OK; CalendarFeedLinkedEvents 8 OK; MariaDb101Safety 6 OK.** `php -l` clean on all changed PHP; `route:list` shows the new routes; no MariaDB-10.1-unsafe SQL found by scan (not run on MariaDB). Follow-up applied: `unfiled` returns only the viewer's own tasks unless `assignee_id[]` names people. Retire command built and tested on SQLite only; NOT run anywhere. Track A's 11 route lines in `routes/api.php` were swept into another session's commit `371814108` (already in history). |
| 2 | Track B1: Gantt types/service move, filter bar, ProjectTimeline + PortfolioTimeline, group/event rows | **hand-back received 22 Dec; lead finished the front-end cleanup:** `lib/gantt/client.test.ts` retargeted to `projectLinksService`; `services/support-projects/**`, `types/support-projects.ts`, `components/domain/task/workstream-schedule.tsx` deleted; stale comments fixed; project Timeline now also asks for `events` by default (`PROJECT_INCLUDE`). **Lead-run results (g2gv0):** narrow `tsc` 0 errors; eslint on the 84 changed/new files 0 problems (4 pre-existing errors in files we did not touch: `workstream-record-forms.tsx` etc.); tests `lib/gantt` + `lib/gantt-ui` + `lib/task` + `module-scope` + ticket-modal: **1,150 pass / 0 fail**. Whole-project `tsc` and `next build` not yet run. |
| 3 | Track B2: project form/detail/list wiring, tickets, redirects, deletion of Support screens | **hand-back received 22 Dec; lead re-ran `lib/task/*` + `module-scope` tests: 448 pass / 0 fail (matches its claim).** Open: delete `services/support-projects/**` + `types/support-projects.ts` once B1 retargets `lib/gantt/client.test.ts`; delete orphaned `components/domain/task/workstream-schedule.tsx` (no importer, verified by grep); tsc/eslint/next build still to be run by lead after B1 |
| 4 | Integration + essential checks | **done 22 Dec:** g2gv0 narrow tsc 0 errors; eslint 0 problems on the 84 changed/new files; 1,150 front-end tests pass; **`next build --webpack` on an isolated copy (D:devpm-build) exit 0** (Vercel uses the default bundler: not run); hp_erp tests above. Whole-project tsc not run (over 10 min, other sessions' dirty files). |
| 5 | Commit by exact paths, push, PRs (release 1) | not started |
| 6 | Release 2 (after owner merges + live probes): delete legacy routes, retire leaf 515 (dev, then live), after-snapshot diff | not started |
| 7 | Gujarati summary with exact live URLs | not started |

## Findings (tags)
- F1 [verified, live read-only, `_evidence/live-snapshot-before-20261222.json`]: live holds ONE real Support Project (id 14 "hrms implementation", tenant 6, parent 7, customer org 2, manager 43, created 18 Dec by user 28, 1 task, ticket link to ticket 5). The 16 Dec report said 0; it is now 1. Preservation matters for real.
- F2 [verified]: leaf 515 has exactly one rights row (profile 16, tenant 6). Migrations 547-549 on live.
- F3 [read in source]: `/api/task-management/{gantt, schedule/batch, projects/{id}/implementations}` already have generic paths; only `/api/support-projects/*` is Support-specific.
- F4 [read in source]: nothing outside the Support folders links to Support Projects in g2gv0; `components/domain/gantt/*` imports `@/types/support-projects` and `@/services/support-projects/schedule`.
- F5 [read]: PHPUnit on `main` has been red since 18 Dec (other sessions' failures); PR #660 carries 91 commits of other sessions' work. Merge decisions are the owner's.

## Other sessions' uncommitted work (never touch; names only)
hp_erp: shared index holds 4 staged deletions (`Docs/platform-services/field-settings/_evidence/s12-*`); modified: `app/Domain/Audit/Catalogue/MasterSetup.php`, `SchoolSetupController.php`, `DocumentLibraryController.php`, `TalentOfferController.php`, `tblmenumasterG2gController.php`, `TenantProvisioner.php`, `bootstrap/app.php`, `routes/api.php` (shared: splice only our lines), `routes/master_setup.php`, `docs/agentic-crm/DB-CHANGELOG.md` (shared), tests under `tests/Unit/MasterSetup`; ~94 untracked under `Docs/platform-services/**`, `tests/Feature/{Talent,Leave}`, `app/Services/Talent`. g2gv0: 19 modified (documents, master-setup, talent, `page-tabs.tsx`, shell launcher, `content-map-m5.ts`, `services/account`, `services/platform`, registry) + 23 untracked. Five peer sessions are active.

## Decisions (see CONTRACT.md for the reasons)
D1 one concept, columns stay · D2 kind internal, validated · D3 Gantt in project detail Timeline tab + "Projects | Timeline" switch · D4 one scheduling path, events display-only · D5 two releases · D6 rights unchanged in release 1.

## Files changed
(none yet; this folder only: `docs/project-management-merge/**`)

## Problems and fixes
- B2 limits to state in the final report (agent-read, accepted): (1) the old Support Tasks tab's "Not on the team → Add to team" repair is not carried over (the generic `project.tasks` carries no assignee id; Track A could add `assignee_id` later); (2) the Timeline tab no longer has "+ Task" / "Link ticket" buttons in the Gantt toolbar (linking is in the Tickets tab; tasks are created in the Tasks tab); (3) impeccable's launcher script is not installed here, so its critique ran from source without the detector or screenshots (degraded); (4) redirects in `next.config.mjs` and the sidebar-click redirect component are not run in a browser.
- Lead decision on B2's questions: leaf 515 keeps landing on the redirect screen until release 2 (yes); no `actions` prop for `ProjectTimeline` (scope); `workstream-schedule.tsx` deleted in release 1 (orphan).

## Checks and results
- 22 Dec 05:55Z live read-only snapshot taken (host 128.199.17.97, `SET SESSION TRANSACTION READ ONLY`, `CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync`): saved in `_evidence/`.

## Next step
Launch Track A, B1, B2 against CONTRACT.md (≤3 agents, no sub-agents); lead writes the design-notes file skeleton and reviews hand-backs.
