# Track D report — Job role and Skills & competencies tabs (24 Dec 2026)

Front-end repo `d:\Vivek Work\next\g2gv0` (branch `milan1`). Format: CONTRACT 0.9. Every claim is tagged **verified** (a command or test I ran showed it), **read** (I read the code or document), **inferred** or **unverified**. No git write command was run in either repository. No screenshots were taken, and I did not touch the database, a server or the whole test suite.

## 1. Files

**Replaced (stubs → real tabs)**
- `components/domain/organization/edit-employee/job-role-tab.tsx` — `JobRoleTab`, two inner tabs "Role and tasks" and "Level of responsibility"; prop type kept.
- `components/domain/organization/edit-employee/skills-competencies-tab.tsx` — `SkillsCompetenciesTab`, inner tabs "Competencies" and "Skills"; prop type kept.

**Created — `edit-employee/job-role/`**
- `role-model.ts` — pure helpers: role lookup, responsibility lines, task grouping and search, readiness wording, level picker options, `cleanText`.
- `role-and-tasks.tsx` — role heading, responsibilities (first 5 + "Show all"), collapsible function groups, readiness counts and per-task badge, search above 12 tasks, the two links.
- `level-of-responsibility.tsx` — current level row, HR picker (explicit "Save level"), responsibility list with add/change/remove and the limit sentence.
- `responsibility-form.tsx` — the inline add/change form with client and server messages.
- `level-meaning.tsx` — read-only "What this level means" disclosure; reads the ladder only when opened.

**Created — `edit-employee/competencies/`**
- `competency-model.ts`, `skill-model.ts` — pure logic (status, headline, items, note rule, history lines, skill rows).
- `use-competency-data.ts` — gap, items, history, and one `reloadAll`.
- `competencies-section.tsx`, `competency-row.tsx`, `status-chip.tsx`, `level-descriptors.tsx` (holds the pinned line), `rated-items.tsx`, `rating-scale.tsx`, `how-it-changed.tsx`.

**Created — other**
- `edit-employee/skills-tab.tsx` — the Skills list with the person's own 1–5 control.
- `lib/organization/employee-job-role-model.test.ts` (30 tests), `employee-job-role-tab.test.ts` (22), `employee-skills-competencies-tab.test.ts` (22), `employee-job-skills-kit.ts` (shared fixtures, no tests).

**Changed**
- `services/organization/employee-profile-service.ts` — types for tasks, skills and the role row on the edit answer; new `saveSkillLevel(userId, skillId, level)` (PUT `/competency/employee-profiles/{userId}/skills/by-skill/{skillId}`, body exactly `{ skill_level }`, nothing in the query).
- `lib/competency/competency-level-descriptions.test.tsx` lines 276–279 — **on purpose**: the "level a person has REACHED" test now reads `competencies/level-descriptors.tsx` instead of the deleted `competency-assessment-tab.tsx`; both assertions (pinned `const at = levelBand(row.measured_level)`; no `Math.round(row.measured_level)`) are unchanged.

**Deleted** (grep for any importer over the whole front end, excluding the files themselves, found only the pinned test, now repointed): `jobrole-tasks-tab.tsx`, `lor-tab.tsx`, `jobrole-skill-tab.tsx`, `competency-assessment-tab.tsx`, `competency-rating-tab.tsx`, `expected-competency-tab.tsx`.

**Left on purpose:** `custom-fields-section.tsx` (no importer; Track B/C question — see OM-D9) and `cm-capability-progress.tsx` (not edited).

Other changes in `git status` under `edit-employee/` (`certificates-tab.tsx`, `personal-info-tab.tsx`, `upload-doc-tab.tsx` deleted, `attendance-tab.tsx`, `documents-tab.tsx`, `history-tab.tsx`, `profile/`, `lib/fields/edit-employee-tab.test.tsx`) are Track B's or the integrator's, not mine (read).

## 2. Commands and outcomes

| Command | Outcome |
|---|---|
| `node --import tsx --test` on my three test files + `lib/competency/competency-level-descriptions.test.tsx` + `lib/competency/engine-state.test.tsx` + `components/domain/competency/cm-capability-progress.test.tsx` | `ℹ tests 100 · pass 100 · fail 0` (verified) |
| `npx tsc --noEmit` | 14 errors, the same count as `_evidence/baseline-tsc-2026-12-23.txt` (14); a filter for `edit-employee`, `organization/employee`, `employee-profile-service`, `competency-level-desc` returned nothing — none in my files (verified) |
| `npx eslint` over my 3 tab files, `job-role/`, `competencies/`, the service, 3 test files, the kit | exit 0, no output (verified). First run flagged `useMenu` in tests as a hook (`react-hooks/rules-of-hooks`); renamed to `seedMenu` |
| `node scripts/dead-controls.mjs` | `2 dead control(s) across 2 file(s), 139 scanned` — the same two baseline findings (`cm-assessment-workspace.tsx:622`, `cm-candidate-assessments.tsx:512`); none added (verified) |
| Mutation check: changed `saveSkillLevel`'s body to `{ skill_level: level, knowledge: true }` | the "saves a chosen level at once…" test failed (`fail 1`); change reverted and re-read (verified) |
| Style scan (grep) over my files for `sm:/md:/lg:/xl:` prefixes, `transition-all`, `gap-1.5/py-1.5…`, `font-semibold/bold`, `text-[Npx]`, `uppercase`, `gradient`, `tracking-`, `any`, `...` | no matches (verified) |

The old `jobrole-skill-tab.tsx:112` lint error vanished with the deletion (read).

## 3. What was proven by the tests (all verified, node:test, fake browser, only `fetch` replaced)

Role and tasks: heading with department; first five responsibilities, "Show all"; groups with first open, others collapsed; readiness counts and per-task badge; search appears only above 12 tasks; no role → one sentence and no requests; empty role → the two links, shown only when `resolveAccessLink(x) === x`.
Level of responsibility: picker starts from the server's number and re-syncs; save sends a number 1–7, clearing sends `null`, never a row id; add/change/remove (remove asks once through `useConfirm`); client and server validation; the limit of 20 as a sentence; viewers (by prop and by server `can_edit`) see no controls; 404 → "This part is not available on this server yet."; 403 → one sentence; "What this level means" reads the ladder only when opened.
Competencies: headline and chips from `/competency/gap` only (a rating of 5 and an overall score of 92 in the other answers change nothing, and "92" is not on screen); legend of four chips; row shows Mandatory, Target, Reached with one decimal (2.8 stays 2.8), one chip, "40% measured"; the level descriptors mark the reached band; items with `Rate {item} {n}` radios, type words, weight, notes; "How it changed" with day or "Date not recorded", old → new, source; 403 on items → rows stay with "Item ratings are visible to HR only." and no radios; rating save sends `{user_id, kasba_type, item_id, rating, note}` with the note re-sent, a held label goes by `kasba_item_id`, and gap, items and history are read once more; note save blocked until the item is rated; refusals shown beside the item; Library link with `?competency_id=`, editor vs "Open" wording, no link when the menu lacks the page; gap with no `coverage` block shows the empty sentence; gap 403; history-only failure keeps the rows.
Skills: one list of role skills plus extra rated skills; "Needed: level n"; "Not rated"; choosing sends exactly `{ skill_level: n }` to the by-skill route, no token in the address, "Saved", `onProfileChanged` and `onNotice` called; refusal shown beside and the level goes back; 403 sentence; no Yes/No, checkboxes or Save bar; viewer sees plain words.
Source scan: none of my files contains `KASBA`, `Jobrole`, `Lvl` or `Math.round(row.measured_level)`; the pinned `const at = levelBand(row.measured_level)` is present; no gradient, `uppercase`, `tracking-wide`, `transition-all` or pixel font sizes.

## 4. Findings

- **OM-D1 — Departure: the "edit definition" dialog is not carried over.** The old competency tab edited a competency's definition in a dialog. The brief says to link to the Library, so each row has "Edit this competency in the Competency Library" (when `canEditDefinition`) or "Open this competency in the Competency Library" with `?competency_id=`. The link shows only if the person's menu holds the Library page. (read, test verified)
- **OM-D2 — Departure: the "weight × rating" working line is dropped.** It re-did the server's arithmetic on screen. (read)
- **OM-D3 — Decision: chip priority.** When the server lists a mandatory item below target for a competency, the chip is "Mandatory below target" and that wins over "Met". The headline "met of required" counts rows whose chip is Met; `required` = `coverage.competencies_required` when it is a number and at least the row count, else the row count. An unknown state shows "Not confirmed". (read; the first three verified by test)
- **OM-D4 — Shell passes `profileData` null both while loading and after a failed load.** Tabs cannot tell the two apart; for a person who has a role they show "Loading…" in both cases, so a failed load never says so. Fix belongs to the shell `employee-directory-sheets.tsx` (not mine): pass a separate failed flag. (read)
- **OM-D5 — Competency GET services put the token and the organisation in the query string** (`gap`, `kasba-rating`, `capability-progress`, `task-readiness`, via `withLaravelParams`). The back end reads the bearer header as well (read), so they can drop it; I did not change those services (outside my list). My new `saveSkillLevel` sends nothing in the query (verified by test). Related: Track A's change to `baseParams` in `employee-record.ts` already follows this rule (read).
- **OM-D6 — A skill level cannot be cleared.** `PUT …/skills/by-skill/{id}` validates `skill_level` as `nullable|integer|min:1|max:5` but writes only when filled, so `null` does nothing. I offer no clear control. Back-end owner decides if clearing is wanted. (read)
- **OM-D7 — Route vs controller mismatch on the skill save.** The route allows `admin,hr,manager` but the controller's `competencySubject` uses the HR-elevated rule, so a manager can reach the route and be refused. The tab shows "You are not allowed to change this person's skills." (verified by test for 403; mismatch read)
- **OM-D8 — `usersJobroleComponent` crashes server-side for a person with no role** until Track A's guard (OM-001) is in. The Job role tab has the no-role sentence and makes no requests in that case, but the edit answer itself must not fail. (read; depends on Track A, unverified end to end)
- **OM-D9 — `custom-fields-section.tsx` has no importer** and I left it. Track C or the integrator should decide if it is deleted. (verified by grep)
- **OM-D10 — Item ratings are HR-only.** `GET /competency/kasba-rating` answers 403 for others; the tab keeps all rows and says so (verified by test). A manager seeing the tab sees chips and levels but no items.
- **OM-D11 — The gap answer may have no `coverage` and no `user_id`** when a role has no requirements; the tab tolerates that (verified by test).
- **OM-D12 — A failing test outside my files:** Track B reported `organization-information-custom-fields.test.tsx` failing; it is Track C's area and I did not run or touch it. (read, from TRACK-B-REPORT)
- **OM-D13 — Level/responsibility and skill writes call `onProfileChanged()`** so the History tab refreshes; the shell must pass a function that reloads the profile data (read; the shell does).

## 5. Departures from the contract and why

- OM-D1 and OM-D2 above (brief said Library link; arithmetic duplicated the server).
- "No `Jobrole` in any source file": two **API field names** (`usersJobroleComponent`, `userJobrole`) come from the server's edit answer and must be spelled as they are. The scan test strips those two identifiers and scans the rest, so nothing visible says "Jobrole". (verified)
- `engineStateLabel` / `engineStateSentence` are existing helper names from `lib/competency/engine-state`; the word "engine" is in an identifier, never on screen. (read)
- The picker for the level uses an explicit "Save level" button (and a "Not set" option) rather than saving on change, so a mis-click does not write. (read)
- Skills control: a native radio group (one tab stop), shown only when `canEdit`; otherwise plain words. Level words come from `useProficiencyNames`. (read, test verified)

## 6. What could not be verified

- **Real server behaviour.** Every request was answered by a fake; no run against Track A's routes or the live back end (unverified). The shapes follow Track A's controller code as read.
- **Visual result.** No screenshots by instruction; spacing, wrapping at narrow container widths and focus rings are checked by class scan only (inferred).
- **Unslop checklist and Vercel web-design-guidelines:** I did not invoke the two skills; I applied the checklist by hand (grep scan above, container-based `flex-wrap` layouts, `tabular-nums`, weights 400/500, tokens only, `aria-expanded` on disclosure rows, `role="status"` on loading/saving text, `aria-label` on every control, `useReturnFocus` and `useConfirm` where the brief says, sentence case, "…" not "..."). Nothing flagged; nothing left unfixed that I know of (read/inferred).
- Mutation checks were run on one assertion only (the skill save body); the other tests were not individually mutation-tested (unverified).
- The shell integration (lazy imports of both tabs, props) was read, not run in a browser.

## 7. For the integrator

Nothing in Track B's, Track A's or Track C's files needed to change for my tabs to work, except the optional shell flag in OM-D4. The six old tab files are deleted in the working tree (shown as `D`); please include them in the commit. All my front-end files are untracked or modified in `g2gv0` and nothing is staged.
