# Unslop audit of the rendered screens, 15 Dec 2026 (evening)

Method: the Unslop skill (by Damir Sokolovsky, @heydamir, CC BY 4.0; installed at `~/.claude/skills/unslop`), its audit step only (`references/signs.md`), run by the lead on the screenshots the real-browser pass saved in `D:\dev\wf-browser-2026-12-15\` (read: list 1440 and 390, builder 1440, run history 1440, System jobs 1440 [caught while loading], dark list 1440) and as greps over the non-test sources of this work. **Not done, on purpose:** the direction step and the nine fixing passes. The skill says to show the audit and the direction to the owner and wait before editing; this session cannot ask, and the screens are built with the product's own design system, so nothing was changed. impeccable and the Vercel web-design-guidelines audit were NOT run.

## Result: no slop in the files of this work (mode: "no slop, suggest at most three small refinements")

| Sign group (signs.md) | Evidence | Verdict |
|---|---|---|
| Gradients, gradient text, glows, colored shadows, blobs, neon borders | grep over `components/domain/automation`, `lib/automation`, `app/platform-services/workflow/{_components,engine}`, `app/platform-services/my-workflows`: `gradient` 0, `shadow-[0_0` 0, `blur-` 0, `backdrop-blur` 0; none visible in the screenshots | clean |
| Type: heavy weights, uppercase tracked labels, italic | `font-(extrabold\|black\|bold)` 0, `uppercase` 0, `tracking-` 0, `italic` 0 in my files | clean (the one uppercase tracked label on screen, "PLATFORM SERVICE", is the shared service header) |
| Emoji and sparkles as icons | no emoji or pictographs in the non-test sources; icons are the project's line icons | clean |
| Spacing: arbitrary values | `[Npx]` utility values 0 in my files (4 px grid not measured on screen) | clean by grep; unmeasured on screen |
| Motion: pulse, ping, bounce, `transition-all`, `hover:scale` | all 0 | clean |
| Copy: greetings, exclamation marks, hype, unsourced claims | none seen; changes say what they compare to ("Last run: Done, 52 minutes ago"); the plain-words rule of the brief held | clean |
| Components: glowing pills, badges, rainbow charts, sparklines | status chips (On, Done, Waiting to start) are quiet outlined chips with one semantic colour each; no charts | clean |
| Template look | the screens use the product's own shell, blue accent and neutral ramp; there is no "moment" (no rich object or chart), which is right for an administration list | not an issue here |

## Three small refinements I would suggest (NOT applied; the skill says apply only if the owner agrees)

1. **Native selects.** "Who it is for", "When it starts", "Area" and "Workflow" on the list and history screens, and the selects in the builder, draw the browser's default chrome (heavy chevron) beside the product's own inputs. If the design system has a select, use it for one radius and height.
2. **The meta line of a workflow row** (For, Owner, Area, Next run, Last run, runs in the last 7 days) is six muted items on one line with only spaces between them. Group them in two ranks (who and where; when) or add a quiet separator.
3. **The success bar** ("Saved, and switched on.") is a full-width green outlined bar that stays until the next action and weighs as much as the red clock bar. A quieter, self-clearing confirmation would keep the red bar the one loud thing.

## Found in the shared shell and registry (not my files; reported, not touched)

- The service header: an uppercase tracked label ("PLATFORM SERVICE"), a soft indigo-to-lavender gradient band (navy-to-indigo in dark mode), an "In progress" chip, and the sentence "Decide who signs a request off and, in Sales & Marketing, what happens on its own when something changes." that no longer describes this page.
- At 390 px the shell's search box shows "Fir" (cut off).

## What this does and does not show

It shows that the screens of this work have none of the signs on the skill's list, on the six screenshots read and in the sources. It does not show that the design is good for a non-technical person (nobody but me has used it), and it is not the skill's full process.
