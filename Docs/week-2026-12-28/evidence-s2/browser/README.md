# S2 / E and D: a real-browser pass of the exit screens (30 Dec 2026)

Tags: **[verified]** = I watched it happen in Chromium (Playwright) against my own copy of the front end and my own back end on the DEVELOPMENT database. Nothing was sent to anybody. The two people are development-database sign-ins (an administrator and an ordinary employee); the employee's name, initials and e-mail are covered with a grey box in every screenshot, and so is the Employee column of the Directory.

## How it was run

- Back end: `php -S 127.0.0.1:8012` on this repository (opcache on), the development database. Front end: a copy of the g2gv0 working tree (with the helper's screens) running `next dev` on port 3080 against that back end.
- `tools/browser_seed.php seed` makes ONE exit case (last working day 3 days ago, notice 33 days ago) for an ordinary employee of organisation 1, and one sign-in each for an HR administrator and for that employee (the token text goes only into a scratch file that is deleted afterwards). `tools/browser_seed.php clean` puts everything back: the doors are restored through the service, the case is withdrawn and soft-deleted, the sign-ins are deleted. The audit lines the doors wrote stay (the audit log is append-only).
- `tools/browser_pass.mjs <seed.json> <out-dir> [url] [stages]` is the pass. Each step is written down as `ok:` or `FAILED:` and the pass goes on; every 401/403 the API answered and every console error is in the log.
- Sizes: 1440 px and 390 px (a phone).

## What the pass showed (each line is one real click-through)

| # | Who | What | Result | Screenshot |
|---|---|---|---|---|
| 1 | HR | Exit register, open the case (Overview tab, then Clearance tab) | the case opens; the two doors, the handover list and the "Final Dues Calculation" row sit on Clearance | `e01-`, `e01b-` |
| 2 | HR | "Access after leaving" on a case whose last working day has passed | Work access: **Closing now**, Login: **On, switches off after 26 Jan 2027**; the rule in one sentence; both buttons offered | `e02-case-two-doors-{1440,390}` |
| 3 | HR | "Waiting on this person" | 32 open tasks (first five named, "and 27 more", a "Hand over" button), people who report to them, interviews and approvals with where to change them | `e03-handover-{1440,390}` |
| 4 | HR | "Open draft" on the Final Dues Calculation row | "Draft, to be checked by HR"; notice not served ₹0.00 ("30 days of notice are required and 30 days were served, so nothing is short"); leave cash-in **Needs HR input** ("Leave policy is not turned on for your organisation"); the total stays open ("1 line still needs HR input. Worked out so far: ₹0.00"); "Not included in this draft": salary for the last month, bonus, gratuity, PF and ESI, tax, advances and loans | `e04-final-dues-draft-{1440,390}` |
| 5 | HR | Press **Close work access** | one plain question ("They will keep only their own payslips and documents."), then the card says **Closed on 30 Dec 2026 by Admin User** and "They can still open their payslips and documents until 26 Jan 2027."; in the database `access_closed_at` is written and the person's leaving date and relieving date become 27 Dec 2026, status still 1 | `e05-`, `e06-` |
| 6 | Employee behind Door 1 | My HR | opens, with "Your last working day was 27 Dec 2026. You can still open your payslips and documents until 26 Jan 2027."; the last payslip (₹3,403, Aug 2025) is listed; the sidebar shows ONE row | `e07-leaver-my-hr-{1440,390}` |
| 7 | Employee behind Door 1 | Open the Directory | sent back to My HR, the same sentence on top | `e08-leaver-opens-the-directory-{1440,390}` |
| 8 | HR | Press **Switch off login** | one plain question ("They will not be able to sign in. Nothing is deleted."), then **Login: Off, Switched off on 30 Dec 2026 by Admin User** | `e09-`, `e10-` |
| 9 | HR | Directory, the "Show" box | "Current employees" (the default) does NOT list the person; "Former employees only" lists them with "Former employee, left on 27 Dec 2026" and status Inactive; "Include former employees" lists everybody | `e12-`, `e13-`, `e14-` |
| 10 | HR | Master Setup, "Leaving the company" | the three settings (30 days; what one day of pay is divided by; unserved notice), the server's own help and the worked examples in "What this does"; at 390 px one column | `e15-master-setup-leaving-{1440,390}` |

What the person behind Door 1 is refused, from the log of the run (a refused call there only keeps the sentence; nothing redirects from My HR): `GET /api/account/me`, `/api/notifications/unread-count`, `/api/group/me`, `/api/platform/me` (the shell's own calls, 403 `former_employee`); on the Document Library `GET /api/documents` and `/api/documents/folders/tree`. My HR itself, with its payslips, loaded in every run.

## Two things the pass found, and what was done

1. **The Document Library was treated as open to a person behind Door 1. It is not.** The server keeps only `api/account/documents`, `api/my-hr/*`, the sidebar call and sign-out open. On `/documents` the person got the library's own shell with a red "Your last working day was 27 Dec 2026. You can still open your payslips and documents until 26 Jan 2027." and a Retry button (`finding1-before-fix-e08b-leaver-documents-{1440,390}.png`). Fixed in the front end: a closed page, the library included, now sends them to My HR with the sentence, exactly like the Directory. **Checked again after the fix, at both sizes: `/documents` lands on `/module/hrit-solutions/my-hr` and is still there 6 and 12 seconds later (no loop)** (`finding1-after-fix-e08b-leaver-documents-{1440,390}.png`, `pass-log-after-the-two-fixes.md`).
2. **"Switch off login" deletes the person's sign-ins, so a tab that still holds the old session got a plain 401 ("Invalid token", no code) and hung on loading skeletons for ever.** The coded 401 (`login_switched_off`) only arrives while the sign-in still exists. The run of the leaver with the login off timed out waiting for the sign-in page (`pass-log-before-the-two-fixes.md`, run 3), and a direct look at the stale tab showed the skeletons (`finding2-before-fix-stale-tab-skeleton-1440.png`; the calls were `401 /api/account/me "Invalid token"` and the others, none with a code). Fixed in the front end, narrowly: a plain 401 on the shell's own identity call (`/api/account/me`) signs the person out and shows the sign-in page with "You have been signed out. Sign in again, or ask HR if you think this is a mistake." No other call does that (connectors and two-factor steps may answer 401 for other reasons). **Checked again after the fix, at both sizes: the stale tab lands on `/login` with that sentence** (`finding2-after-fix-e11-leaver-login-off-{1440,390}.png`).

## What this pass did NOT do

- The **"Hand over" box was opened, a person chosen, the question read and then cancelled, never confirmed** (`e16-handover-box-1440.png`, `e17-handover-question-1440.png`; 32 tasks were still allocated to the person afterwards): the reassign endpoint writes an event that can feed notices, and nothing is sent from a pass. Its confirm path is covered by the front end's unit tests and by the existing endpoint's own tests.
- "Restore access" is offered only for a withdrawn exit; the back end proves it (`ExitAccessServiceTest`), the screen was not pressed.
- A real sign-in with the switched-off person's password was not tried (the sign-in call answers "This account is no longer active. Please contact your administrator or HR." in `authController.php:364`, read in source).
- A person's real documents: the dev employee has none filed that the pass could open, so "Download" of a filed document was not pressed in a browser.

## The order of the runs and the files

1. Runs 1 to 4 (before the two fixes): `pass-log-before-the-two-fixes.md`. Run 1: HR on a phone and a desktop, "Close work access". Run 2: the person behind Door 1. Run 3: "Switch off login", the person with the login off (this is where the gap showed: the step FAILED after 120 s), the Directory and Master Setup (their screenshots were taken while loading, so run 4 repeated them with proper waits).
2. The verification run (after the two fixes), driven by `tools/browser_drive_doors.php` for the two doors so the browser starts from each state: the hand over box (HR, doors open), Door 1 and the person (My HR, Directory, Document Library), Door 2 and the person's stale tab, the Directory with the Employee column covered: `pass-log-after-the-two-fixes.md`.
3. Screenshots: `e01` to `e17` in the order of the table above; `finding1-*` and `finding2-*` are the two gaps, before and after. 390 px pictures end in `-390`, desktop in `-1440`.
4. Tools: `tools/browser_seed.php` (seed and clean), `tools/browser_drive_doors.php` (close1, close2), `tools/browser_pass.mjs` (the pass; stages `hr390,hr1440,handover,leaver1,door2,leaver2,directory,master`).
