# PROGRESS-S1: close the open doors, one overdue rule, Grade on the employee, tasks linked to duties

Session S1 of four. Owner: Milan (his messages in the session beat this file; extra asks are done and logged as "extra"). Repos: hp_erp on `Milan-2`, g2gv0 on `milan1`, one shared tree each. Started 30 Dec 2026.
Resume rule: read `00-CONTRACT.md`, `S1-security-and-tasks.md`, this file, then the "Next step" line at the bottom. Evidence tags: verified (ran) / read in source / inferred / unverified.

## Original requirements (pointers, not copies)

- `Docs/week-2026-12-28/00-CONTRACT.md` (rails: nothing on the live DB without Milan's "go"; nothing sent to a real person; only my own paths through the private-index commit tool; no secrets anywhere) and `S1-security-and-tasks.md` (items A, C, D, B). Source of the tasks: `G2G_Audit_and_Week_Plan_2026-12-28.xlsx` rows 1, 5, 8, 12.
- Working prompt (deeper, not bigger): measure the old behaviour first from the rawest source; make the smallest change that reaches the goal and look behind each door; prove it with something outside my own code; ship each item alone; update this file. Cut polish before correctness. About four minutes of tests per item.
- Reply to Milan in simple Gujarati in English letters, picture first, one recommendation, end every message with one status line and a rough percent.

## Plan (order A, C, D, B)

| Item | What | Est. | Status |
|---|---|---|---|
| 0 | Progress file, evidence folder, baselines, own servers | 45 min | done |
| A | Close the AI and data routes (6 web routes + editor + imports + Next routes + webhooks + secrets) | 6.5 h | built and proved; waiting to ship (commit, push, PR) |
| C | One overdue rule `TaskOverdue`, places switched, decision page | 4 h | not started |
| D | Grade on Add / Edit Employee (written to `org_designation.level`) | 4 h | not started |
| B | Duty links: suggest, edit, proposals, approve | 4.5 h | not started |

Sub-steps: A1 inventory, A2 back end, A3 tests, A4 front end, A5 secrets and records, A6 proof. C1 table, C2 rule, C3 switch places, C4 triggers, C5 proof and decision page. D1 baseline, D2 back end, D3 front end, D4 proof. B1 matcher and measurement, B2 API, B3 Assign Task, B4 old-task proposals, B5 proof.
Cut order if time runs short: Duty links tab polish; `throttle`, `mcp/health`, `voice/*`, `mcp/capabilities`; Next-route ratchet; tenant scope of `queryBusinessData`; rule switches beyond the five biggest places; front-end `overdue.ts`. Never cut: the six locks and tests, `getSupervisor` / `ckeditor` / `eval` / key fixes, the rule class with the oracle, the Grade before / after proof, "no link written without a person".

## Item log

| Item | Status | Evidence tag | Commit | Waits for Milan |
|---|---|---|---|---|
| 0 | done | verified | with A | |
| A1 inventory | done: `_evidence/S1/open-doors.md` | verified (route table run), read in source (Next files) | with A | |
| A2 back end | done | verified (probe-before / probe-after on a CSRF-real server) | with A | rotate keys; hit counter after deploy; the webhook question |
| A3 tests | done: Security 101 OK (49 new), Feature+Unit 15 OK | verified | with A | |
| A4 front end | done: 8 Next routes + 2 callers + webhook removed; `node --test` 7 new OK, lib/task suite 565 OK | verified | with A | |
| A5 secrets | done in the untracked `.env` (see below) | verified | n/a (not tracked) | rotate in Supabase / Vercel |
| A6 proof | done | verified | with A | |

### A: what was measured (verified, `Docs/week-2026-12-28/_evidence/S1/probe-before.txt` and `probe-after.txt`, my own server on 8011, APP_ENV=staging so CSRF is real, every sending switch forced off, one 3-hour dev token for user 28 minted and deleted in the same command)

| Call | Before | After |
|---|---|---|
| POST gemini_chat, no token | 419 CSRF mismatch | 401 Token not provided |
| POST gemini_chat, fake token | 419 | 401 Invalid token |
| POST gemini_chat, GOOD token | **419** (the Assign Task autofill fails on any server that is not APP_ENV=local) | **200** `{"ok":true}` (a real Gemini call; autofill works) |
| GET AIassignTask / AICourseGeneration / gammaContent, no token | 200 `status 0` / 400 / 422 | 401 / 401 / 401 |
| GET DeepSeekChat, no token | 401 (its own inside check) | 401 |
| GET getSupervisor, no token | **200 with name, e-mail and mobile** | 401 |
| GET getSupervisor, good token, own organisation | 200 | 200 (Assign Task's observer suggestion is unchanged) |
| GET getSupervisor / AIassignTask, org-6 token naming another organisation's person | 404 / 200 `status 0` | 404 `User not found` / 404 `Employee not found` |

Route table (`route:list --json`, 3,354 routes): routes with no login or role gate 674 before, 660 after (the 6 routes + 2 editor routes + 6 import routes are closed). The unscoped leave-analytics SQL reads leave rows of 4 organisations in 2026 (org 3: 40 rows / 7 people, org 6: 3, org 99501: 2, org 19: 1): a login alone would have left that leak.

## Decisions (Decision: ..., because ...)

- Decision: lock `gemini_chat` and its five neighbours with the existing `api.token` gate on the ROUTE (not inside `geminiChat`), because `AICourseGeneration` and `GammaContentGeneration` call `geminiChat` internally without a token (read in source).
- Decision: exempt `gemini_chat` from CSRF (the route authenticates by token only), because the web group runs CSRF before `api.token`: measured on a CSRF-real server, a signed-out POST, a fake token AND a good token all answered 419 (verified). This also repairs K12's call (same path, Bearer only).
- Decision: the five AI routes and `getSupervisor` carry `LegacyRouteHitCounter` first, because it is the repo's own tool for "does anything outside the repositories call this" and nothing else can answer that (read in source).
- Decision: the editor upload and the six import routes get `['auth','session']` (the Blade group's login check), because every caller is a signed-in Blade page (grep: only `resources/views/lms|HRMS|front_desk|import`), and an anonymous caller could upload any file type or park a CSV and insert it into a table (read in source).
- Decision: `AIassignTask` is locked and its `eval()` removed (JSON parsed by `App\Support\AiTaskReply`), but its write leg is NOT repaired: it hands a plain `Request` to `taskController::store(StoreTaskRequest)` and cannot run (read in source). No caller exists anywhere; recommend deleting it next week (Milan).
- Decision: `mcp/queryBusinessData` is switched off (403 after sign-in) instead of locked, because its SQL (`WHERE 1 = 1`) reads other companies' employee names (measured: 4 organisations) and no screen calls it; `MCP_BUSINESS_DATA_ALL_COMPANIES=true` turns it on for a one-company install. The AI chat's own MCP tool path has the same unscoped SQL: AI work, left for Milan to decide.
- Decision: the legacy `PUT /task/{id}` webhook address leaves the code; `services.n8n.task_update_webhook` (N8N_TASK_UPDATE_WEBHOOK_URL), default OFF, because it sent the whole task row of every organisation to one n8n address on a dev host with a 5-second wait (read in source). Milan's answer can switch it on.
- Decision: the browser webhook is deleted, because the server already posts to the organisation's webhook when a task is made (`services.n8n.task_webhook`, `LegacyTaskController`), so the browser call was a duplicate to a TEST address.
- Decision: the ratchet reads the router directly, not the `route:list` command, because the command reflects on every controller and another session's unfinished route (`CourselessTopController`, S3) stopped it for everybody (verified once).
- Decision: the grade is written as the step's WORDS into the first non-deleted `org_designation` row, because `HireTerms` and promotions already write words and `DbSubjectFacts::grades` reads the first row (read in source).
- Decision: a due date lasts to the end of that day in the organisation's time zone and `time_end` is not used, because all 16 back-end places already read "due today = not overdue" and no place compares `time_end` (read in source).

## Extra (beyond the brief, found by the open-door inventory)

- `getSupervisor` (PII, called by Assign Task), `POST ckeditor` + `ckeditor/create` (anonymous upload), the six `import_*` routes, `ai/chat` (trusted userId / role / organisation / token from the body), `voice/*`, `mcp/capabilities`, `mcp/health` (answered the database host, port, name and user), the literal Gamma key in `AJAXController` (3 places), the token written to the error log by `AICourseGeneration`, the first 10 characters of a shared Gemini key in an error body, the second task webhook in the legacy `PUT /task/{id}`, `GammaContentGeneration` taking organisation and user from the request.
- Frozen for next week (ratchet list): `api/get-standard-list` and four sibling lookups, `skill_dashboard` (7 routes), `getSkillCompetency`, `getUsersMappings`, `collectsct`, `menuLevel2`, `neo4j-test`, `studentLists`, `ajax_checkEmailExist`, and 631 `api`-group routes with no route-level gate.

## Modified files (A)

hp_erp: `routes/web.php`, `bootstrap/app.php`, `config/services.php`, `app/Http/Controllers/AJAXController.php`, `app/Http/Controllers/CkeditorFileUploadController.php`, `app/Http/Controllers/front_desk/taskController.php`, `app/Http/Controllers/Api/Account/AccountController.php` (one column added to `me`), new `app/Support/AiTaskReply.php`; tests: new `tests/Security/DirectCallers/GroupSAiRoutesTest.php`, `tests/Feature/OpenRoutesRatchetTest.php`, `tests/Feature/CkeditorUploadTest.php`, `tests/Unit/AiTaskReplyTest.php`, `tests/Fixtures/open_routes.txt`; evidence: `_evidence/S1/open-doors.md`, `probe-before.txt`, `probe-after.txt`.
g2gv0: `app/api/ai/chat/route.ts`, `app/api/conversation/history/route.ts`, `app/api/mcp/{queryBusinessData,capabilities,health}/route.ts`, `app/api/voice/{synthesize,transcribe}/route.ts`, `lib/crm/request-auth.ts`, `lib/ai/conversation/verified-context.ts` (new), `lib/ai-core/runtime.ts`, `components/shell/gtg-app-shell.tsx`, `components/domain/task/create-task-modal.tsx`; tests: new `lib/ai/ai-routes-signed-in-only.test.ts`, changed `lib/task/priority-screens.test.tsx`.
Not in git: the Supabase service-role line removed from g2gv0's untracked `.env`.

## Issues and fixes

- The existing source-text test `lib/task/priority-screens.test.tsx` asserted that the browser webhook carried the held priority key; the webhook is gone, so it now asserts that nothing in the form posts the task to an outside address (fixed).
- `GroupSAiRoutesTest`: the snapshot was taken before the bad-token fixtures were created (36 false failures on the first run); order fixed (verified: 101 Security tests OK).
- A first ratchet used `route:list`, which broke on another session's route to a controller that does not exist yet; rewritten to read the router (see Decisions).
- ESLint on my front-end files: 3 errors, all in lines I did not touch (`gtg-app-shell.tsx:358` impure call during render; `create-task-modal.tsx:533` set-state-in-effect). Left alone.
- The existing test `GroupYSourceGuardTest` pins `AJAXController` to 4 resolver lookups and 1 plain one: unchanged (I added no lookup).

## Test and verification results

- `tests/Security/DirectCallers/GroupSAiRoutesTest.php` + `GroupYSourceGuardTest` + `GroupYAjaxTest`, isolated bootstrap: OK (101 tests, 355 assertions).
- `tests/Feature/OpenRoutesRatchetTest`, `CkeditorUploadTest`, `LegacyRouteHitCounterTest`, `tests/Unit/AiTaskReplyTest`: OK (15 tests, 89 assertions).
- g2gv0 `lib/ai/ai-routes-signed-in-only.test.ts`: 7 of 7 OK; `lib/task/*.test.ts*`: 565 tests OK after the one assertion above was updated.
- `tsc --noEmit` on g2gv0 (whole project, 4 min 47 s, for the record; `next.config.mjs:45-47` keeps `ignoreBuildErrors: true` until March): **22 errors in 9 files**, none in a file I changed: `.next/types/validator.ts` 6 (generated), `lib/signals/outreach-model.ts` 3, `lib/signals/outreach-filters-model.test.ts` 3, `lib/automation/ready-made.test.ts` 3, `lib/signals/outreach-filters-people.test.tsx` 2, `lib/signals/outreach-filters-companies.test.tsx` 2, `lib/signals/signal-parts.test.tsx` 1, `components/domain/hrms/hrit/leave-management/leave-configuration/components/LeaveTypesTab.tsx` 1, `components/domain/help-guides/help-guide-registry.test.tsx` 1 (verified, measured 30 Dec 2026 with other sessions' uncommitted files in the tree).
- Other `NEXT_PUBLIC_` names in g2gv0's `.env` (names only): `API_BASE_URL_DEV`, `API_BASE_URL_PROD`, `HP_API_URL`, `SUPABASE_URL`, `SUPABASE_ANON_KEY`; `NEXT_PUBLIC_SUPABASE_SERVICE_ROLE_KEY` is no longer in `.env` (no source used it; `git log -S` found it in no commit; the whole Supabase block is unused: no `createClient` anywhere).

## Waiting for Milan

1. Rotate the Supabase service key (and delete it from Vercel), the Gamma key that sat in `AJAXController` (3 places, in git history), and the OpenRouter keys that sat in git history (G-SEC-25: ever rotated?). Set `GAMMA_API_KEY` on the servers after rotating.
2. Gemini usage graph for the last 30 days; after deploy, the hit counter on the server (`storage/logs/legacy-route-hits.log`): `org=anonymous status=401` lines are outside callers.
3. One question: the back-end task-edit webhook (default now OFF; set `N8N_TASK_UPDATE_WEBHOOK_URL` on the server to switch it on).
4. Merge the hp_erp and g2gv0 pull requests of item A together.
5. HR person for one Grade worked example; one manager for 20 duty proposals.
6. Next week: `AIassignTask`, `conversation/history`, `queryBusinessData`, `voice/*` have no caller (delete?); the AI chat's MCP tool still reads leave rows of all companies; the frozen routes above.

## Next step

Ship A: commit through `commit_private3.py` (hp_erp then g2gv0), fast-forward push, PR comment; then C1 (the table of overdue places with org-6 counts).
