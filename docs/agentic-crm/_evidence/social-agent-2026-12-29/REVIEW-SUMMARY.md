# Social agent: what the reviews found and what was done (29 Dec 2026)

Four independent checks ran on the finished first build, each by an agent that did not write the code: **REV-BE** (back-end review with probes), **REV-FE** (front-end review), **QA-VISUAL** (real browser screenshots of the new screens), **QA-CONTENT** (13 real model calls judged as a copy editor; cards viewed). **QA-STACK** (real-stack rehearsal against stand-in servers) is reported separately. Status column: `fixed` = changed and tested in this PR; `later` = known, not in this PR.

## Back end (REV-BE)
| # | Sev | Finding | Status |
|---|---|---|---|
| 1 | blocker | Second-approver rule bypassed: an agent draft carried no author, so the same admin could release it | fixed (`agent_created` is recorded with the acting user and counted by the rule) |
| 2 | blocker | An `auto` daily agent kept publishing after its creator was disabled (profile read, not `tbluser.status`) | fixed (active status + tenant checked; the agent pauses itself) |
| 3 | major | Run now by an employee published under the creator's admin name | fixed (the actor is the person who pressed) |
| 4 | major | A daily agent with video on made no post when video was unavailable | fixed (falls back to the picture) |
| 5 | major | Two overlapping accepts made two scheduled posts | fixed (locked, one post per run) |
| 6 | major | The person's own caption and hashtags were re-cleaned like model text | fixed (light clean only; an empty hashtag list means none) |
| 7 | minor | Dead worker never recovered | fixed |
| 8 | minor | Image size cap too high, redirects followed, no body cap | fixed |
| 9 | minor | Any other error in a picture source ended `auto` mode instead of falling back to the card | fixed |
| 10 | minor | Validator crashed on wrong JSON types | fixed |
| 11-19 | minor | Daily robustness (retry after a transient failure, midnight lead), orphan media clean-up, phase A duration, store_failed wording, memoising | partly fixed; the rest `later` |
| 20 | hygiene | PHPUnit runs of different sessions wipe one shared fake disk | tests were run with a private storage path |

## Post quality and safety (QA-CONTENT, real model)
Held on the hard rules in 9 of 9 outputs: no invented numbers/prices/awards/customers, no leaked internal notes, both injection attempts ignored. Fixed because the validator had no backstop: DeepSeek ran out of its token budget while "thinking" (thinking now switched off for this call, budget raised); a DeepSeek HTTP 500 never reached Gemini (now falls back on every non-JSON failure); school wording on non-school products (G2G); the readiness label ("built and not yet live") and invented company activity ("we are showing it to ...") were published (now banned and checked in code); facts were cut at 4,000 characters (now 8,000, rule line first); hype and generic-hashtag lists had holes (extended, applied to the call to action and hashtags); bare domains / phone numbers / handles survived (stripped); card theme and motif are chosen in code. Cards: a 30-character call to action was cut mid-word (never cut now), long labels and long words fit. Empty brief with no product is a valid request: the agent picks the product and one named job (angle) itself.

## Real-stack rehearsal (QA-STACK)
The real app (`php -S`) on the dev database with its own stand-in server playing DeepSeek, Gemini, Hugging Face, Cloudflare and Pollinations, a local media disk, a sentinel tenant: **253 checks, 249 passed; the 4 others were faults of the check script**, not of the product. Covered: options, a run end to end including the detached worker and the clock, the picture chain (credit finished = not asked again; all sources down = card with a plain note; photo mode = honest failure then a card), accept as draft / submit / release (employee downgraded, administrator scheduled, second approver required), schedule words, daily agents (one run per agent per day, paused / weekday / switches stop the clock), isolation between organisations (404 everywhere), validation sentences, failure sentences, temp files. Cleanup proof: 34 counts equal to the picture before the seed. Its two small findings (the run said `effective: auto` after a downgrade; a worker that cannot reach the database looked like "not migrated") were fixed. Not exercised: the Linux `nohup` spawn, real races (single-threaded server), `accept` with `when: now`, the publisher itself.

## Owner's requests made during the hour
Account strip and "Post to" redesigned (equal tiles, no heavy text, strip shows only accounts that can publish, the "can't publish" line only after an unpublished account is pressed), composer and agent screens open and hand over from the top, minimal input for the agent. Screenshots: `fea/` (before, and the final spec as `after2-*`).

## Front end (REV-FE, QA-VISUAL)
Fixed: false "the form changed" notice, focus lost after cancelling "Publish now?", every 429 read as a per-minute limit, failed run with a draft could not be retried, "Preview" disabled with no reason, "Write it again" discarded edits silently, a daily agent that posts by itself started without a second click, "video is being made" shown too early, stock AI icon, two floating bars covering the caption, no warning on the path that publishes unread, missing visible label for picture/video, purple "edit with AI" sparkle on the agent's text boxes, example lines that looked like plain text, result column too narrow with the sidebar open. The form now starts minimal (one optional line, preselected accounts, one button; the rest under "More options"). `later`: moving the picture beside the words on a finished run, a "Set up a daily agent" button in the empty drawer, anchoring the chooser to a clicked calendar day, a "Save draft" button inside the "Leave without saving?" dialog (shared component), `social-workspace-states.tsx` still prints its own "No account can publish yet" paragraph next to the strip's new line.
