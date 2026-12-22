# Track X - TE2: every route added or changed today, probed with another organisation's id and the wrong role

STATUS: **DONE as a script; the ONE real check is written and NOT run (yours).** No server, browser, token or HTTP call was made by me; the database was only read (SELECT / SHOW through q.php). Nothing outside `_evidence/2026-12-05/te2/` and this file was touched (no source file, no frozen list, no doc). Kinds of check: **source** = read in code; **SELECT** = read-only on dev; **unit** = `node --test` on the pure parts; **rehearsal** = the real runner against an in-memory pretend server (fetch replaced, dummy tokens, no HTTP); **not run** = needs the dev servers.

## FILES (all `Docs/capability-intelligence/_evidence/2026-12-05/te2/`)
`te2_probe.cjs` (runner) - `te2_spec.json` (39 routes, 21 id-choosing SELECTs, 17 fingerprinted tables, 3 tier probes) - `te2_lib.cjs` (pure parts) - `te2_lib.test.cjs` (14 tests) - `te2_rehearsal.cjs` (offline rehearsal) - `README.md` (run command, LEDGER, how to read a FAIL) - evidence: `unit-test-result.txt`, `breakages/`, `plan.console.txt`, `rehearsal/*.console.txt`.

## CHECK FOR THE LEAD (the ONE real check)
```
node Docs/capability-intelligence/_evidence/2026-12-05/te2/te2_probe.cjs Docs/capability-intelligence/_evidence/2026-12-05/te2/out <sessionDir>
```
`<sessionDir>` holds `session-28.json`, `session-63.json`, `session-42.json` (as for `pl2a_check.cjs`). Dev back end on 127.0.0.1:8000 with all route lines in (they are in `routes/api.php` today; I checked the 21 new / changed keys of the frozen list against HEAD). **Revert `borrow_rajesh.php` first** (employee 42 as a plain Employee): if he is borrowed the script says so and skips his refusals instead of failing them. `--plan` first (SELECT only, no HTTP) prints every request and every skip.
Expected: `RESULT: every probe was refused or answered as the contract says`, exit 0, about 200 PASS, **14 SKIPPED and 2 VACUOUS on dev today, all with reasons** (README "What to expect"), the LEDGER lines last. Exit 1 = a probe failed / a 2xx came where a refusal was expected / a table changed; 3 = safety stop (wrong database, route missing); 4 = session refused or back end wedged.

## WHAT IT PROVES (per route group; the spec has the exact rows)
| group | routes | wrong role | another organisation | missing id | refused body |
|---|---|---|---|---|---|
| credentials (K, P) | my-certifications POST / PUT / DELETE / documents / certificate, certifications/{id}/certificate, course-certificates, PUT certifications/{id}, bulk | 63, 42 on the record tiers | credential 3087 (tenant 7), foreign Learning certificate by number | 404 + sentence | name over 191, bad link |
| plans (M, O) | decision, close, PUT actions/{actionId} (gate removed), plan-settings x3 | own plan (63: 403), 42 | plan 2096 (tenant 1) | 404 | `decision: maybe`, reason 501, not-a-boolean |
| engine and weights (N, R) | engine-settings/preview, group-weights x3 | 63, 42 | foreign group (skipped on dev) | 404 | limit 0, stale_days 0 |
| frameworks (V) | adopt-preview, adopt | 63, 42 (lock asked in the controller) | framework 320, job role 77 (tenant 1) | 404 | no job role |
| library (U) | level-descriptions, levels GET / PUT (gate changed), detail | 63, 42 | competency 42 (tenant 1) | 404 | `levels: []`, 201 ids |
| taxonomy (FO2) | 3 reads, node POST / PUT / DELETE, assign | 63, 42 | competency 42 in `assign` (404) | 404 | `{}` |
| approvals (FO10) | settings GET / PUT, approve-existing GET / POST | 63, 42 | - | - | not-a-boolean |
| dashboard, career (Q, T) | command-center `?scope=my_reports`, career-paths/explorer | 63, 42 | user 391 (tenant 7) as `employee_id`, plan 2096 as `plan_id` | - | - |
Before anything else the script proves the back end is the dev one: the tenant-6 framework ids and competency count by the API must equal the dev SELECTs (dev 22 competencies, live 30; stop with exit 3 otherwise). Every route also gets one request with no token (401) - this doubles as "the route exists" and stops the run (exit 3) before any write probe if one is missing. Reads with `sub_institute_id=1&user_id=42` in the query must answer exactly what the plain read answers (`ResolvesApiIdentity` says the token wins: read in source). A foreign id must be 404 with the right sentence (a 403 FAILS: it would confirm the id exists) and the foreign row's name must not appear in the answer.

## SAFETY (read in source, enforced in code, tested)
A write route is only sent a request that must be refused. `validateSpec` / `assertSafeToSend` refuse a write probe that expects a 2xx, a body that is a decision word or a switch turned on, and `POST approve-existing` as the administrator (an empty body approves every unapproved competency). Where the refusal comes before the id lookup the id does not exist. The SQL guard allows SELECT / SHOW / DESCRIBE only. No token or query string is ever printed. **The only requests that could damage another organisation's row if its tenant check were missing** are the foreign DELETEs (credential 3087, pending, tenant 7; taxonomy node: none on dev): the restore statement is printed first; `--skip-foreign-deletes` drops them.

## TESTS
- `node --test te2_lib.test.cjs`: **14 / 14 pass** (q.php reader, SQL guard, templates, the "answer must not contain the foreign name" check, `classify`, the real spec obeys its safety rules and the rules bite on five bad specs, **every spec gate equals the frozen list**, **COVERAGE: every key new or changed in the frozen list against git HEAD is in the spec**, plan resolution and skips, fingerprint, redaction, tiers, override comparison). Not failing-first (the library came first); instead **3 deliberate breakages**, each seen failing and restored `cmp`-identical (`breakages/`): (1) valid bodies no longer denied -> test 7 fails; (2) a write may expect a 2xx -> test 7 fails ("a write that expects 201"); (3) a 403 accepted for a 404 -> test 5 fails ("HTTP 403, expected 404").
- `node te2_probe.cjs <out> --plan`: ran on dev (SELECT only): 183 requests planned, 14 skipped with reasons (`plan.console.txt`).
- **Rehearsal** (`rehearsal/*.console.txt`; fake `fetch`, dummy tokens, real q.php SELECTs): `none` exit 0 (about 200 pretend requests, 202 passed, 0 failed, 14 skipped, 2 vacuous; the database check of step 2 read "frameworks 10 / 10, competencies 22 / 22, plans 1 / 1"); then one deliberate wrongness per run, each caught: `foreign-200` exit 1 (2xx flagged), `403-for-404` exit 1, `override` exit 1 (6 FAIL), `leak` exit 1, `route-missing` exit 3 (stops before any write probe), `table-change` exit 1 (a changed checksum), `wedge` exit 4. This proves the plumbing, **not** that the real back end answers as the contract says.
- Slips the rehearsal found and I fixed: a failure line echoed an answer's data; the "moving table" test compared the whole database instead of the one table; the tamper in my own rehearsal was cumulative.

## THINGS I MEASURED THAT THE LEAD SHOULD KNOW
- (SELECT) the dev database is **not quiet**: during a clean rehearsal the `competency` table gained a row and its checksum kept moving (another session). So a WARN on a shared table is normal; a change counts against the probes only if a row was lost or changed, or the new rows name user 28 / 63 / 42.
- (SELECT) dev tenant 6 holds 0 credentials, 1 plan (2247, for 63, approved, no approver), 0 taxonomy nodes anywhere, 0 level texts: hence the 14 skips and 2 vacuous passes. Employee 42 is a plain Employee (profile 17) today.
- (source) every authenticated request touches the token's last-used time (`TouchTokenActivity`): the one server write for a refused request, outside the fingerprinted tables.
- Not in the brief's list, not probed: `GET /competency/role-fit`, 9-box, radar and gap readers (Tracks N and R changed answers, not gates), `LmsCourseController` suggested audience (new `unreliable` key), `GET development-plans/{id}` (new `decision` key). I added `PUT certifications/{id}` and `POST certifications/bulk` (K changed their behaviour) and FO10's four routes.

## OWNER NOTE
What it is: a safety check you can run in one command. It asks each new or changed screen's address the questions a stranger or the wrong person would: "give me another company's credential", "approve this plan though I am not its approver", "rename a competency though I am an employee". Why: one forgotten check lets one organisation read or change another's records, and a polite "forbidden" can itself reveal that a record exists. Example: an employee types the number of a credential that belongs to another organisation: the right answer is "not found", never "forbidden", never the credential. It sends nothing and changes nothing; it compares the database before and after. Where to see it: the log it writes (`out/te2-log.txt`). Next: the lead runs it once; every FAIL becomes a fix.

## DOC ROWS
- PROGRESS TE2: script + spec + README written 7 Dec (39 routes, about 200 probes; wrong role, another organisation, missing id, refused body, query-string override, before / after fingerprint); 14 unit tests, 3 breakages, 8 offline rehearsals; **real run not done**.
- 07-TEST-LOG: TE2 unit 14 / 14; breakages T1-T3 restored `cmp`-identical; rehearsal none / foreign-200 / 403-for-404 / override / leak / route-missing / table-change / wedge as designed; `--plan` 183 requests, 14 skips; dev data written: none.

## REQUESTS (files I do not own)
None. (If the lead adds a route to the frozen list, the COVERAGE test fails until a spec row is added: that is its job.)

## OPEN QUESTIONS (the owner's)
None. For the lead: run with 42 un-borrowed; a FAIL on a route whose gate the brief calls "controller" (decision, close, action tick, adopt-preview, explorer) means the controller's own order of refusals (404 -> 403 -> 422) is not what the HANDOFFs say.
