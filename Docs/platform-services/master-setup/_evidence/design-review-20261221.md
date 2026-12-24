# Design review of the Leave policy screen, 21 Dec 2026

Method: ⚠️ DEGRADED: single-context (no second reviewer and no detector: the `impeccable` launcher could not be run from this shell, "Context loading did not run", and the skill's two-sub-agent
method conflicts with my rule that agents never start agents). This is Assessment A of the `impeccable critique` skill only, read against its rubric, from four real screenshots
(`_evidence/browser/shots/ui-axe-a-form-1024.png`, `ui-axe-a-form-390.png`, `ui-a-5-turn-on-sheet-1440.png`, `ui-a-error-1440.png`) and the source of `components/domain/master-setup`.
Deterministic scan: not available. Nothing was saved into the g2gv0 repository (the skill would write `.impeccable/critique/` there). Questions skipped: read-only run, no one to ask.
The other tools used: the Vercel Web Interface Guidelines (the skill `web-design-guidelines`, run as a grep of its anti-patterns over all components plus a read of the four input elements: no
`transition: all`, no `outline-none` without a focus-visible ring, no div-with-onClick, aria-live on the sentences only, Intl.DateTimeFormat for every date; two findings fixed, below), axe-core 4.x
at 1440 / 1024 / 390 px, `scripts/dead-controls.mjs` (0 dead controls in 18 files, its self-test passes), and the Unslop direction written before the build (colour and type are locked by
`docs/frontend/design-tokens.md`, so its colour and type passes are no-ops here; spacing, copy, icons, layout and details did the work).

## Design specificity
Authored for this product, not interchangeable: the one sentence that is the same in the list row, the preview, the save bar and the history ("21 days on 1 April each year ..."), and the
year strip with its "Today" marker, "+21" and carried-over hatching, are things only a leave policy screen has. No gradients, no emoji, no cards inside cards, one primary action per view.

## Scores (honest, from four screenshots and the source; not a session with a real first-time user)
| # | Heuristic | Score | Key issue |
|---|---|---|---|
| 1 | Visibility of system status | 3 | "Not turned on" / "On from 21 Dec" chip, "Saved." line, "Checking..." in the bar. The page shell's own "Live" chip next to ours is not ours to change |
| 2 | Match with the real world | 4 | plain words, a vocabulary test guards copy.ts |
| 3 | User control and freedom | 3 | Cancel, History with "Use this again", End exception, Turn off. At 1024 px the leave-type tabs clip with no cue that they scroll (F3) |
| 4 | Consistency | 3 | one grammar everywhere; Leave Types / Entitlements now carry the same banner |
| 5 | Error prevention | 3 | no past dates, server-side limits next to each box, opening balances shown before Turn on |
| 6 | Recognition rather than recall | 3 | the phone header shows the DRAFT start date, not the saved one (F1) |
| 7 | Flexibility and efficiency | 2 | no keyboard shortcuts, no copy-from-another-leave-type; fine for a screen used a few times a year |
| 8 | Aesthetic and minimalist | 3 | the Turn on sheet repeats the same people and numbers in two tables (F2) |
| 9 | Error recovery | 3 | "You have 20 days left. This leave cannot go below zero." says why; the page behind the apply drawer says "Unable to load leave requests" (F5, not ours) |
| 10 | Help | 2 | sentences teach, but there is no "what does this do" help on "Joiners" or "Unused days" beyond the preview |
| | Total | 29/40 | Good |

## Findings
| ID | P | Where | What | Fix |
|---|---|---|---|---|
| F1 | P2 | phone header (`applies-to.tsx:52`) | "Everyone (6) · from 1 Apr 2027" is the date of the change being drafted, so on a screen whose policy started on 21 Dec it reads as if the rules start in April | say "Change from 1 Apr 2027" or show the saved start; not changed yet |
| F2 | P2 | Turn on sheet at 1440 px | "What people start with" and "Balances that change" list the same six people and numbers twice | one table with the explanatory sentence under each row; not changed yet |
| F3 | P3 | leave-type tabs at 1024 px | the strip clips "Leave Without Pay · not set" with no fade or arrow | add a scroll cue; not changed yet |
| F4 | P2 | Leave Types table | with the policy on, the old "Annual Quota 12" stayed with nothing to say why | FIXED: one banner "Leave days are set in Leave policy while it is on." with "Open Leave policy" |
| F5 | P2 | Leave Requests page (not part of this work) | a refused application is shown behind the drawer as "Unable to load leave requests"; the drawer's own sentence is right | report to the owner of that screen |
| F6 | P3 | Web Interface Guidelines | loading words had no ellipsis; number boxes had no `name` | FIXED |
| F7 | P3 | axe | `landmark-banner-is-top-level` and `landmark-main-is-top-level` (moderate) on every width: the shell nests header and main inside another landmark. Nothing else fails (contrast, labels, names, focus order, target size all pass) | belongs to the app shell |
| F8 | P3 | dev server only | the Next dev badge overlaps the phone save bar | none, not in production |

## Personas
- Jordan (first-timer, an HR person): the first action is obvious (pick an example); the sheet before Turn on shows every person's number; "Left now" vs "By the new rules" needs the table to be understood (F2 makes it longer than it needs to be).
- Sam (keyboard and screen reader): the segmented choices are real radios in labels, every number box has a name, focus rings are visible, the sentences are `aria-live="polite"`; the History and Turn on drawers are the shell's focus-trapped sheets.
- Casey (phone): the save bar is at the bottom with a 40 px target, one column, no sideways scroll (0 px at 390); F1 is her one real trap.
