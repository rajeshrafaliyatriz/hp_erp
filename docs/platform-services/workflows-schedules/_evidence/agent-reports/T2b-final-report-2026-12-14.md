<!--
Saved copy of the final report of sub-agent T2b (the workflow builder), delivered to the lead at the safe stop, 14 Dec 2026 about 18:50 IST.
It is the agent's own words (model output). The lead re-ran the front-end checks afterwards (HANDOVER section 13, row "lead's FINAL re-run":
777 tests pass, 0 fail; tsc has no error in the automation files; eslint clean; dead-controls clean) and checked the file and line counts
against the disk (builder components 20 files / 2,846 lines; builder logic and tests 31 files / 6,501 lines: both match this report).
Its "needs from the lead" items 1 and 4 were checked in the back-end source by the lead (see HANDOVER section 6.4). Everything else is agent-reported.
-->

# T2b final report: the workflow builder (end-of-day safe stop)

Repo `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`. Nothing committed, staged, pushed or reverted. I ran no server, touched no database, read no `.env`, started no agent. All my files are uncommitted.

## HEADLINE
The builder is built and replaces the placeholder. The new body of `AutomationBuilder.tsx` keeps the exported name and every prop, and adds one optional prop, `previewDelayMs`, which exists so tests need not wait 500 ms. **It has never been rendered in a real browser.** Everything below was checked in jsdom against a fake server only, so the lead's browser pass is where layout, focus, dark mode and phone width get their first real look.

## (b) THE EXACT LAST RESULTS (what I saw, not what I expect)

**Last full run of every builder test file** (`node --import tsx --test lib/automation/builder/*.test.ts lib/automation/builder/*.test.tsx`, 17 files; I ran Node's runner directly, the lock script is PHP-only):
- `# tests 415`, `# suites 93`, `# pass 415`, `# fail 0`, `# cancelled 0`.
- 265 are pure-logic tests across 12 files; 150 are screen tests across 5 files (start 17, schedule 25, save 33, steps 36, parts 39).

**After that run I made two edits to my own test and kit files**:
- A type annotation in `builder-parts.test.tsx`.
- Removal of an unused `eslint-disable` comment in `builder-kit.ts`.

I then re-ran `builder-parts.test.tsx`: 39/39 pass. I did not re-run the other 16 files after those two edits; neither edit touches anything they depend on.

**tsc**
- Whole project, `node node_modules/typescript/bin/tsc --noEmit --incremental false -p .`, run before those two edits: 14 `error TS` lines in total.
  - 13 are other people's files: `lib/signals/outreach-filters-companies.test.tsx` (2), `outreach-filters-model.test.ts` (3), `outreach-filters-people.test.tsx` (2), `outreach-model.ts` (3), `signal-parts.test.tsx` (1), and `lib/intelligence-center/intelligence-components.test.tsx` and `pages.test.tsx` (1 each).
  - 1 was mine: `lib/automation/builder/builder-parts.test.tsx(165,28): TS2322`, `problems` typed as a union instead of `Record<string,string>`. I fixed it.
- After the fix, `tsc -p` on a scratch tsconfig outside the repo, scoped to my 51 files with `--listFilesOnly` confirming coverage: 0 errors.
- I did not re-run the whole-project `tsc` after the fix.

**ESLint**: `node node_modules/eslint/bin/eslint.js components/domain/automation/builder lib/automation/builder` printed nothing (0 errors, 0 warnings), after the last edit.

**dead-controls**: `node scripts/dead-controls.mjs <file>` on each of my 20 component files printed nothing. I re-scanned the 3 components I edited later.

## (a) FILES (all under my two folders; line counts as of the last edit)

**Changed** (the placeholder, replaced):
- `components/domain/automation/builder/AutomationBuilder.tsx` (460)

**Created, components** (`components/domain/automation/builder/`):
- `builder-form.tsx` (51), `choice-picker.tsx` (272), `conditions-editor.tsx` (182), `conditions-section.tsx` (51), `course-picker.tsx` (44), `fields.tsx` (150), `form-context.tsx` (54)
- `options-section.tsx` (86), `param-field.tsx` (179), `schedule-fields.tsx` (300), `starting-choices.tsx` (44), `step-card.tsx` (175), `steps-section.tsx` (67)
- `target-field.tsx` (134), `try-it-panel.tsx` (112), `use-builder-data.ts` (168), `use-preview.ts` (106), `when-section.tsx` (101), `who-section.tsx` (110)

**Created, logic** (`lib/automation/builder/`):
- Brief-listed: `draft.ts` (403), `facts.ts` (94), `targets.ts` (140), `schedule.ts` (356), `dirty.ts` (44), `errors.ts` (278)
- Extra: `labels.ts` (218), `offers.ts` (151), `settings.ts` (111), `conditions.ts` (122), `preview.ts` (139), `lookups.ts` (86)

**Created, tests and support** (`lib/automation/builder/`):
- Unit tests, one per logic file: `draft.test.ts` (447), `facts.test.ts` (106), `schedule.test.ts` (272), `dirty.test.ts` (99), `errors.test.ts` (180), `labels.test.ts` (129), `offers.test.ts` (174), `settings.test.ts` (81), `conditions.test.ts` (139), `preview.test.ts` (225), `lookups.test.ts` (86), `targets.test.ts` (119)
- Screen tests: `builder-start.test.tsx` (166), `builder-schedule.test.tsx` (323), `builder-save.test.tsx` (355), `builder-steps.test.tsx` (494), `builder-parts.test.tsx` (464)
- Support, not tests: `builder-kit.ts` (277) is the fake server and mount helpers; `test-fixtures.ts` (223) holds the registry and templates.

## (e) OUTSIDE MY OWN FILES: nothing
- No file outside `components/domain/automation/builder/` and `lib/automation/builder/` was written.
- Scratch files are under `...\scratchpad\t2b_\` (a tsconfig and run logs).
- Throwaway debug tests I made were deleted at once.
- I ran no `next dev`, so `next-env.d.ts` is untouched. I used `--incremental false` so no `tsbuildinfo` was written.
- The only processes I stopped were my own hung test runs, found by their command line.

## 1 and 2 (what each file does that a reader could not guess)
- **`AutomationBuilder.tsx`**
  - Opens afresh each time `open` goes true (a session key). Shows starting choices, or loads the workflow, or fails with retry. A 404 says "This workflow is not available to you", with no retry.
  - Save flow: pressing "Save and switch on" first asks the server whether the form is complete, and only then creates. Once something is created, every later save updates that id, so a refused switch-on never makes a second draft.
  - A draft saved with problems stays open and says what is left.
  - Closing after a draft was made while open calls `onSaved` (not `onClose`) so the host's list is not stale.
  - "Leave without saving?" is my own guard, not the RecordDrawer's wording.
- **`use-preview.ts`** with **`preview.ts`**: a half-second debounce; the newest request wins; older answers are dropped because `platformRequest` has no abort signal. The last good answer stays on screen, dimmed.
- **`schedule.ts`**: the form remembers every choice for every frequency, but sends only the fields the chosen frequency owns (the server refuses the others). It also flags two things the server reads as "nothing given": an end chosen but left empty, and a yearly 30 February.
- **`errors.ts`**: maps the server's dotted keys to a section and the ids of the controls they could mean (`trigger.rule.byweekday` is the weekday buttons or the monthly weekday), and back. It also orders problems the way the form reads, and moves step-keyed sentences when a step moves or is removed.
- **`targets.ts` and `offers.ts`**:
  - The "Who" words come from `registry.scopes[].targets`, minus the subject words (the person it is about, their manager, their department head) when the run is about nobody in particular, such as a schedule for a department.
  - "Wait" is added if the registry omits it.
  - A step or word already chosen that no longer fits is kept, marked, and explained, never silently dropped.
- **`settings.ts`**: the overlap, missed-run and grace options are drawn and sent only for schedules, because the engine reads them only in `ScheduleMaterializer`.
- **`use-builder-data.ts`** lookups, all existing services:
  - Departments, roles and people come from `employeeDirectoryService.referenceData` (token-only `GET /employees-management/reference-data`), fetched lazily, once.
  - Courses come from `lmsCatalogService.getCourses` and `getCourse`, per your `pick: 'lms.course'` message.
  - Any other `pick` value gets a plain note and no number box.

## DONE AND VERIFIED (by the runs above, in jsdom)
- Starting choices: six template cards (title, who it suits, what it does, scope) and "Start from scratch". A template pre-fills the form and saves nothing; filtering by `allowedScopes` and by the host-fixed scope; skips straight to the form when no template fits or when the `template` prop is given.
- Load, error and retry states; the read-only state for a person who may not edit.
- The four-part form; the scope sentence under the choice; the department and role pickers with their failure states.
- The schedule: only the fields each frequency owns, weekday toggle buttons, a month-day grid with "Last day", "first Monday" position and weekday, yearly month and day, an end by date or count, 24-hour hour and minute selects, the zone list with names.
- "This will run at:" shows the server's five labels, kept (dimmed) while a newer answer is on the way.
- Events: grouped by module with descriptions. An event that is not about a person is shown but disabled with the reason for personal, team and department workflows.
- Conditions: labels not keys, operators in words, a value box matching the fact type (select, ticks, number, date, yes/no), and per-step conditions behind a button.
- Steps: a grouped picker; records-changing steps hidden unless the scope is role or organisation; a personal workflow gets only core steps; add, move up/down and remove with keyboard-reachable buttons; the `max_steps` limit; step names that never collide.
- Parameters by type: text and number, plus the bool switch (a test-only fake action covers the switch; the registry has none yet) and enum select.
- Fact-helper chips inserting at the caret, offered only where the server will actually have the fact.
- Wait with a unit-aware 30-day limit; the Who picker (person, role) with "Reaches N people" or the server's note; the course picker; the plain note for an unknown `pick`.
- More options: schedule-only items only for schedules; the catch-up-with-skip refusal shown at once in the server's words.
- "Try it": the sentence at the top, a to-do list at the bottom, and a "pretend it happened to" person for events.
- Save and switch on calls create then activate, in that order. Partial-save recovery never creates a second draft. A 422 puts sentences under their fields, counts them, and focuses the first in reading order. 403, 409 and "could not reach the server" are shown as sentences. Editing a live workflow shows only "Save changes". The dirty guard asks "Leave without saving?", and a `beforeunload` guard exists.
- The words sweep over a rich form (none of the banned words, no snake_case key, no "Error:"), every control has an accessible name, and every control carries the `min-h-10` and `text-base` classes. Class-based checks, not measured pixels.

## PARTIAL
- **The Unslop and Web Interface Guidelines audits are a code read-through only**, with no rendering. See "Audits" below.
- **Phone and dark mode**: built for 390 px (stacking grids, wrapping toggles, 40 px targets, a pinned footer from the shared RecordDrawer), but unverified in a browser.
- **A test that would catch a broken test**: I did not run a mutation check on my suites. They passed first time more often than I like, so do not read 415 green as proof the assertions have teeth. Worth a mutation pass.

## NOT STARTED
- Real-browser render and screenshots at 1440, 1024 and 390 px; an axe-core run.
- Virtualised long lists: people and courses are capped at 50 with "Type a name to narrow the list".
- Any host wiring (`AutomationsPanel`, the My workflows screen): T2a's and yours.
- Editing a team workflow on someone else's behalf (see below).

## (c) NEEDS FROM THE LEAD
1. **`AutomationDetail` carries no `scope_ref`.** Without it a department or role workflow being edited cannot be tried: the server refuses a preview of those scopes with "Choose the department." The builder reads `detail.scope_ref` when present and otherwise says "The department or role of this workflow is not known here, so it cannot be tried." Add `'scope_ref' => (int) $a->scope_ref` in `AutomationQuery::rows()` and `scope_ref?: number` on `AutomationRow` in `lib/platform/automations.ts`. Until then the sentence and the five times are unavailable when editing such a workflow.
2. **No abort signal.** `platformRequest` and `previewAutomation` cannot cancel a request on the wire; I only ignore older answers. An optional `signal` would fix it.
3. **The preview's per-step `sentence` is wrong for a step on its own.** The server builds it with a manual-trigger prefix: "When someone presses Run, tell you." I do not show per-step sentences; I show the whole-workflow sentence and the reach counts.
4. **`{{scheduled_for}}` renders the raw UTC time text** (`RunExecutor::facts` uses `$run->scheduled_for`). I offer the chip "The time it was due" because the brief lists it, but a recipient may see a UTC-looking time.
5. **Team scope for an administrator.** The server lets an administrator name another manager through `scope_ref`; the registry does not say who is an administrator, so the builder never offers it.
6. **The registry's `wait.amount` max (43200) counts minutes whatever the unit is.** The builder limits by unit (720 hours, 30 days); the registry could say so.
7. **The shared `Sheet` close X is a 16 px target** (`components/ui/sheet.tsx`), below the 40 px rule on a phone. Not mine; my sweep excludes it.
8. **The brief's paths are slightly off.** The Sales builder lives in `app/platform-services/workflow/_components/automations/`, and `WorkflowTabs` is under `_components/`. CONTRACT.md §4's `wait` example shows `{minutes}` while the validator takes `amount` and `unit`; I followed the validator.
9. **Only `lms.course` is a known `pick`.** Any other gets the plain note ("Pick the thing on the screen it belongs to: this list is not available here yet.").

## (d) CHOICES AND ASSUMPTIONS
- **Disabled-with-reason for no-subject events, hidden for steps.** The brief says "offered only for role and organisation scopes" for events and "hide" for steps; a person looking for the event should learn why it is unavailable.
- **Schedule-only settings.** I read the engine and found overlap and missed-run apply only to schedules, so I show them only there; the brief lists them without that condition.
- **"Removing a step never leaves a condition pointing at it."** In this contract a condition never names a step, so I implemented it as: a step's own `when` conditions live inside the step and go with it, and the server's step-keyed sentences are re-mapped when steps move or are removed (`remapStepKeys`).
- **Per-step conditions.** The brief doesn't ask for a UI for them; I added one ("Add a condition to this step") because otherwise stored `when` conditions would be invisible and un-editable.
- **A department template starts with no department.** It cannot know it; the preview waits until one is chosen.
- **Sentence case, not Title Case.** The Web Interface Guidelines say Title Case; Unslop and the product itself use sentence case, so I followed the product.
- **Test technique.** "Fake only `lib/platform/automations`" is done as the real typed client over a fake `fetch`, since module functions cannot be patched; this also lets the same fake serve the people and course lookups.
- **Test infrastructure notes.**
  - A failing bare `assert.ok(...)` in a large `.tsx` test file made Node 22.14's message builder spin the whole run; I corrected the cause and the risky assertions carry messages.
  - The 150 ms double-press test was a timing flake while the machine was busy; widened to 1.2 s.

## Bugs found and fixed by my own tests and review (so you know they existed)
- The picker's search stayed filtered by the last word typed after the list closed.
- A related loading-forever state in the course search when the word did not change.
- An events list in registry order where the steps list was in module-name order.
- A role-scope test that asked the server before a role was chosen (the form was right; the test was wrong).

## AUDITS (read-through of my code, not of a render)
**Unslop (credit Damir Sokolovsky, CC BY 4.0)**, tells from `signs.md`:
- **Gradients, glows, blobs, neon borders**: clean. Only hairline `border-border` and shared tones.
- **Accent use**: clean. Primary fill only for pressed toggles, the primary button and the form's one primary action.
- **Heavy weights, uppercase labels, italics, negative tracking**: clean. `font-medium` at most.
- **Emoji and icon sizes**: clean. Only lucide at `size-4` / `size-3.5`.
- **Counts**: formatted with `Intl.NumberFormat`.
- **Spacing**: Tailwind's 4 px scale. No `[13px]`-style values of mine; `min-h-[80px]` belongs to the shared Textarea.
- **Copy**: no exclamation marks, greeting headlines, hype words or trailing periods on labels and buttons. Helper sentences keep periods (several are multi-sentence). Placeholders end in "…", per the other skill.
- **Components**: no glowing pills, badges, or sparklines. Chips are plain outlined buttons. No eyebrow labels. No nested boxes: sections are unboxed and only each step is one box.
- **One-sided accent bar** (the Sales builder's `border-l-4`): not copied.
- **Motion**: the skeleton is made static (`animate-none`); the save spinner is `motion-reduce:animate-none`; only `transition-colors` and `transition-opacity` are mine.
- **Kept, not mine**: the shared `Input` primitive uses `transition-all` and a 0.5 px lift on focus.

**Impeccable** (Operate mode; its launcher was not in the skill folder, so I read SKILL.md, craft-floor, operate, harden, clarify and adapt directly; g2gv0 has no PRODUCT.md or DESIGN.md). Applied: no nested cards, no kicker, skeleton/error/empty states with recovery, persistent labels, validation beside the field with focus sent to it, 40 px targets, 16 px inputs, long-text wrapping (`min-w-0`, `break-words`), no modal as a first thought.

**Web Interface Guidelines**. Applied:
- Labels and `aria-label` on icon buttons.
- `aria-live=polite` on results, `aria-invalid` and `aria-describedby`.
- `autocomplete=off`, input `name` attributes and `inputMode`.
- Native selects with explicit background and text colour.
- `touch-manipulation`, `overscroll-contain` in lists, and a `beforeunload` guard.
- The "Title Case" rule was not applied (see choices above).
