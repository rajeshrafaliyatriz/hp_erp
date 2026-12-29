# QA-VISUAL: the new agent screens in a real browser (29 Dec 2026, 16:20-17:05)

An agent that did not write the code rendered the real components (webpack dev server on a scratch copy of the app, Edge through Playwright, harness page with a stand-in app shell; the API was answered by Playwright, nothing mocked inside the components) at 1440x900, 1280x800 and 1024x768, light and dark theme, with keyboard-focus shots. Pictures and the video in the shots are placeholders (Pillow), so the real card and photo were judged separately (QA-CONTENT). It could not write this file itself; the lead saved its report here, condensed.
Screenshots kept in this folder: `current2/` (the new minimal layout, 17:04) and the scripts (`qav_driver.py`, `harness.py`, `fixtures.mjs`, `qav_metrics.py`, `qav_newlayout.py`, `qav_yt.py`, `qav_caret.py`, `agent-harness-page.tsx`). The first-look set (about 190 files, 26 MB) is not committed.

Verdict on the first build: **no blocker, 7 majors, 14 minors** (the caret hidden by the floating bar at 1024 was a blocker on the old layout; the bar is now buttons-only, not re-measured). On the new layout: 1 new major (below).

| # | Sev | What was seen | Fix | Status |
|---|---|---|---|---|
| 1 | major | Two floating cards at once; the result bar (175 px at 1024) covered the caption being edited | form bar sticky only before a run; result bar = buttons only, the sentence moved above it | fixed (verified in `current2/`) |
| 2 | major | "Publish without review" wore no warning, 12 px low-contrast consequence line | warning box on the release path; review choice text-sm with a warning tone | see PR notes |
| 3 | major | The picture/video choice had no visible label | visible label "The post goes out with" | see PR notes |
| 4 | major | Purple "edit with AI" sparkle on the brief and the caption | `data-no-ai-assist` | fixed (verified) |
| 5 | major | Example lines looked like plain text and ran together | bordered rows | fixed (verified) |
| 6 | major | Result column only 244 px wide with the sidebar open at 1024 | `@3xl` container breakpoint, skeleton aligned | see PR notes |
| 7 | major | A finished run still read as a form; the picture sat low | finished track collapses to one line; form is now minimal | partly fixed |
| NEW | major | The one-button default path dead-ended for a tenant with a YouTube channel: every selectable account was preselected, so "Send for approval" was disabled | leave video-only accounts out of the preselection unless Video is on; quiet "Needs a video" note on that card | sent for fix |
| 8-21 | minor | repeated words in the track, infrastructure jargon, hashtag remove button 20 px, empty daily drawer, daily row weight, chooser far from a clicked day, "Save draft" wording, leave dialog without "Save draft", faint day buttons, switch knob contrast (shared component), faint connector | various | mostly fixed or `later` (see the PR) |

What already looked right: same language as the composer, buttons that name their consequence, honest progress track (icon + word, server's own notes), calm failure box with the recovery as the primary button, small chooser popover (not a modal), visible focus, contrast at least 4.5:1 in light and 4.6:1 in dark, no horizontal scroll at 1440, 1280 and 1024, a tidy Daily drawer.
Could not render: lazy-load skeleton and some loading/error states, the "video working" middle state, the confirm dialogs, real pictures/cards/video, mobile (out of scope), the real app shell.
