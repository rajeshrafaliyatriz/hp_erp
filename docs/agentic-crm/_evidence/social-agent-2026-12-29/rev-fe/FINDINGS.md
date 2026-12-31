# REV-FE: independent review of the agent front end (29 Dec 2026, 16:44-16:56)

Reviewer: a read-only review agent (it could not write this file itself; the lead saved its report here, condensed). Scope: `components/domain/crm/social/social-agent-*.tsx`, `use-daily-agents.ts`, `social-workspace.tsx` diff, `use-social-data.ts`, `lib/social/agent-*.ts` and tests.
Result: **no blockers, 3 majors, 6 minors.** tsc: 23 errors, none in social folders (10 in stale `.next` generated types, 13 in other modules). eslint on social folders: clean. Tests run by the reviewer: 205 pass, 0 fail (agent-panel-state 39, agent-daily-model 33, agent-panel behaviour 38, agent-daily behaviour 21, social-posts behaviour 32, composer behaviour 42).

Checked and sound: contract conformance (every field the UI reads exists with the right nullability; steps always 4), polling (one chain per working run, stops on ready/done/failed/unmount, newest answer wins), edits survive "New picture", Back and `beforeunload` guarded, chooser keeps `plannedFor`, accessibility basics (labels, role=switch, aria-live track, alt text), design rules (no hex, gradient, glow, sparkle icons, emoji, purple, AI copy), existing behaviour with the agent off or its call failing (all four entry points).

| # | Severity | Finding | Status |
|---|---|---|---|
| 1 | major | False "The form changed after this post was written" notice (compares the form with the server's echo: ISO format, `review.asked` from the words, `picture_mode` after a card redo, cleaned brief) | sent to FE-PANEL to fix |
| 2 | major | The post the server makes is not the post the person read (server re-cleans caption/hashtags and refills to 3 tags) | FE parity + server honours an edited hashtag list (lead) |
| 3 | major | Focus lost to `<body>` after cancelling "Publish now?" | sent to FE-PANEL |
| 4 | minor | Every 429 reads "asked too many times in a minute", also the daily limit | sent |
| 5 | minor | A failed run with a draft can only be written again, unless `picture_failed` | sent |
| 6 | minor | "Preview one post now" disabled with no reason when the daily quota is used | sent |
| 7 | minor | "Write it again" discards edits without asking | sent |
| 8 | minor | Starting a daily agent that publishes without review has no second click | sent |
| 9 | minor | "The video is being made." shown while the picture is still being made | sent |
| 10 | minor | `Bot` icon on the chooser (stock AI symbol); daily files re-write the tone colours | sent (ImagePlus; shared tone classes) |
| 11 | tests | The tests could not catch 1-3 (time compared as the same string on both sides; calendar click, Escape on the chooser, cancel of "Publish now?", double click untested) | sent |

Fix order used: 1 and 3 first (a few lines each), then 2, then 4-11. The final status of each item is in the PR description.
