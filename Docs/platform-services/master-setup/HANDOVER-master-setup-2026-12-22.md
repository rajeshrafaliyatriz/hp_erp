# Master Setup: handover of 22 Dec 2026 (safe stop, afternoon, ~80%)

Written when the owner (Milan) said "safe stop fast, I will tell you when to start". Read this first, then `00-PROGRESS.md` sections 0, 8, 9h, 9g, then `02-DECISIONS-GUJARATI.md` (D14, D16, D17, D18).

## State (everything below is COMMITTED on the right branch; NOTHING is pushed or deployed)

- hp_erp branch `Milan-2`: `f6d58da4f` (Probation and notice back end), `f096a119d` (docs + evidence + ledger label) and this handover's commit. g2gv0 branch `milan1`: `58998282` (screen, exit form, Talent chip), `7a2d37bd` (design debts F1-F3).
- Done and proved on dev: Stage A (Leave policy), encashment, **Stage B area 1: Probation and notice** (B1 + B6). db3 (live) has the six migrations of 22 Dec (batches 554-559); the Probation area needs no migration. The engine is ON for nobody.
- Clean at stop: my servers on :8080 / :3080 stopped; the front-end copy `C:\Users\MILAN\Downloads\ms-web` deleted (junction removed first, g2gv0's `node_modules` intact); sentinel organisations 99801-99804 and 99812 removed from dev (school_setup, tbluser, custom field, policy versions and graph-outbox rows all 0); `D:/dev/ms-sessions/session.json` deleted. db3 untouched today after the migrations.
- Working tree still holds OTHER sessions' uncommitted files (Attendance, Support Projects, Gantt, Documents, Help guide entry in `registry.ts`, ...). They are not mine; I never staged them.

## Owner answers waiting to be built (22 Dec, asked just before the stop)

- **B2 (Task and Support SLA):** the clock counts **working hours only** (weekly offs and holidays skipped; working hours written by the organisation, default 9 to 6; holidays and weekly offs from the Holiday Calendar tab); **one priority list** for all (Low, Medium, High, Urgent; words renamable, meaning and order fixed; SLA hours per level written by the organisation). Readers named in `01-REQUIREMENTS-CHECKLIST.md` MSR-069, 071, 072, 073: `TaskOptionSetService`, `ProjectController` / `MyTasksController` validators, `tm-priority-management.tsx` ("SLA hours are informational for now"), `GanttFeedService`, `CapacityController`, `DeadlineExtensionService`, `WorkstreamHealth`; tickets have a third vocabulary (Normal/High/Urgent).
- **B3 (Capability scale):** **fixed 1 to 5**, level words renamable; define it in ONE place (today bands sit in `AssessmentScoringService.php:45-51` and `EvidenceRules.php:46`, three word sets, heatmap counts 1..6). MSR-079..082.

## Next steps, in order

1. Build B2 as the second proof of the spine (reads the Stage A calendar service), the same way as Probation: written brief for a back-end track and a front-end track (see `briefs/track-6-probation-notice.md` as the template), I review each track myself, a flip case in its OWN `WiringLedgerTaskSlaTest` (and add the area to `MasterSetupWiringCommand::FLIP_TESTS`), real HTTP check, real browser pass, docs.
2. Then B3, then the rest of section 13 of the checklist, each preceded by its owner question (section 14 has the six that exist; ask one for an area that has none).
3. Tell the owner the open warnings: MS-046, MS-057, MS-058, MS-062, MS-063, LIM-1, MS-069 (my `LeaveEnginePatchesTest::test_p6` fails only because of another session's uncommitted attendance edit), the Onboarding screen was never opened in a browser, F2 only unit-tested, human gates NOT RUN, nothing deployed.

## Traps met today (details in memory)

- PHPUnit only in the foreground of a background task via `bash /d/g2g-wpa1-work/phpunit-lock.sh`; a `( ... ) &` one dies and leaves the lock.
- React Compiler lint in `policy-area-screen.tsx`: do new reads of `detail`-derived values in a child component.
- Robocopy via PowerShell, not `cmd //c`; Python needs `D:/...` paths.

## Resume prompt (copy into a new session)

```text
Resume the Platform Services > Master Setup task (owner: Milan). Read Docs/platform-services/master-setup/HANDOVER-master-setup-2026-12-22.md, then 00-PROGRESS.md sections 0, 8, 9h, 9g, then 02-DECISIONS-GUJARATI.md (D14, D16, D17, D18); memory notes g2g-master-setup-effort, g2g-dev-env-tricks-master-setup and g2gv0-react-compiler-memo-trap hold the traps.
State: Leave policy, encashment and the first Stage B area (Probation and notice) are built, committed and proved on dev; six migrations are on db3 (live) with the owner's go; nothing is pushed or deployed; no sentinel organisations, servers or temporary copies are left.
Work the way we agreed: plan first and update 00-PROGRESS.md after every step; raw evidence before opinions; tag every claim verified / read / inferred / unverified; at most 3 agents, written contract, agents never start agents or commit, I review every track myself; small tests, no repeats of green ones; a setting exists only with its reader (a flip case in the area's own WiringLedger<Area>Test, and its name in MasterSetupWiringCommand::FLIP_TESTS); an area is whole or absent; commit through a private index (_evidence/tools/ms_commit_paths.sh and ms_commit_hunks.py), never push or deploy; db3 is live: scratch table first, one migration file at a time, never a plain migrate, never delete or drop data; Gujarati explanations in Latin letters with an example and a recommendation; end every message with one line of status and a rough percent; no CRM planning, Signals and Ingestion stay frozen; never send email, SMS or any message.
Do next, in order: (1) build B2 (Task and Support SLA: working-hours clock, one priority list, per D17) in two tracks with a written brief, review, real HTTP and browser proof, docs; (2) B3 (Capability fixed 1-5 scale, one place, per D18); (3) for each later area in section 13 of 01-REQUIREMENTS-CHECKLIST.md ask its owner question first; (4) tell me the open warnings (MS-046, MS-057, MS-058, MS-062, MS-063, LIM-1, MS-069). Start a fresh sentinel set only when a browser proof needs it and remove it afterwards.
```
