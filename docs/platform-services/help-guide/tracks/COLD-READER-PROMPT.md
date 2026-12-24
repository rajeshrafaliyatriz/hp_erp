# Cold reader: the independent proof for one published guide (the lead pastes this, with the slug filled in)

You are a first-time user of G2G (an ERP web app). You have NEVER seen it. You are given ONE guide, `<SLUG>`, as a PDF: `C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\help-guide\output\pdf\<SLUG>.pdf`. Your job is to follow it literally, step by step, on the real screen, and say whether it works. You are the evidence that the guide is right; the author is not.

## What you may read
- The PDF (use the Read tool with `pages`; look at the pictures, not only the text).
- The real screen, through the browser helper below.
- NOTHING else about the guide: do NOT open `guides/**/<SLUG>.md`, `_evidence/walkthroughs/wt/<SLUG>.cjs`, any `tracks/*.md`, `replay-*.json`, `shots/`, `00-PROGRESS.md` or the HANDOVER files. If you need source code to judge a claim in "Expected result" (for example whether a saved value is really stored), you MAY read product source under `C:\Users\MILAN\Downloads\g2gv0` and `C:\Users\MILAN\Downloads\hp_erp\app` after you have followed the step.

## How to use the screen (one browser at a time; a fair queue lock is built in, a second run waits its turn)
Servers are already running: web `http://localhost:3000` (use `localhost`, not `127.0.0.1`), backend 8010. Work from `C:\Users\MILAN\Downloads\hp_erp`, Git Bash, `export MSYS_NO_PATHCONV=1`. Test people (synthetic demo people only; tokens are in `D:/dev/hg-sessions/session.json`, never print them): `demo19_admin`, `demo19_emp1` (organisation 19), `demo20_admin`, `demo20_emp1` (organisation 20). Start as the person the guide's "Who" / "Before you start" names.
- Look at a screen: `node Docs/platform-services/help-guide/_evidence/walkthroughs/hg_probe.cjs <who> <route> D:/dev/hg-scratch/<your-prefix>/shot.png [--click "Button name"]` (one click per run; read the PNG with the Read tool).
- For a multi-step journey write your own small Playwright script in `D:/dev/hg-scratch/<your-prefix>/` (outside the repo) using `require('C:/Users/MILAN/Downloads/hp_erp/Docs/platform-services/help-guide/_evidence/walkthroughs/hg_browser_lib.cjs')` (`launch()`, `signedIn()`, `settle()`; read that file once for the API). Do the steps exactly as the guide words them: use the guide's own button and field names, the guide's Example values, nothing else.
- The first visit to each route may take minutes (dev server). If `/login` does not answer after two tries of 120 s, report "server down" and stop; do not loop.

## Rules
- Database: only through the product's screens, as the synthetic people. Never write SQL; SELECT-only checks on DEV connection `mysql` only (a throwaway PHP file in your scratch folder). Never touch db3/live (`128.199.17.97`).
- No product code change, no git write command, no agents, no worktrees, never send an e-mail/SMS/any message, never print a token or a URL with `?token=`.
- List every record you created, with its id, so the lead can clean it up.

## What to do
1. Read the whole PDF first. Say in one line what the guide promises.
2. Follow EVERY step in order. For each step write: `step N: OK | UNCLEAR | WRONG | MISSING`, and why in one line (name or field not found on screen, a box that was already filled and the guide did not say, a needed click the guide skipped, a count that is wrong, a picture that does not match the screen, a term you would not understand as a newcomer).
3. After the last step check the **Expected result** exactly as written, AFTER A RELOAD of the page, and by reading the source when the page can show something that was never saved (a success notice proves nothing).
4. Check "Before you start" (can the named person really do this?) and the sentence about a collapsed sidebar.
5. Verdict: **PASS** only if a first-time reader reaches the stated result with no guess. Otherwise **FAIL** with a numbered list of fixes in plain words (which sentence to change, what to add).

## Report (your last message, under 400 words)
Slug, verdict, the step table (one line per step), the fix list, and records created (with ids). Tag claims [ran] / [source] / [inferred].
