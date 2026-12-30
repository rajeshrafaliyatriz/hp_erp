# S1 / A1: the open doors, from the machine's own list (30 Dec 2026)

Names and counts only. Source: `php artisan route:list --json` on the shared tree before any change (APP_ENV=testing, in-memory database), and the file list `app/api/**/route.ts` of g2gv0. "No gate" = the route's middleware holds no login or role gate (`api.token`, `auth`, `profile:`, `subject:`, `menuright`, `platformright`, `anyaccess`, `capgate`, `hrit.role`, `task.permission`, `group.admin`, `platform.owner`, Ai / portal / intelligence gates). Many "no gate" routes check the caller INSIDE the controller; that is why the list is the first test of a door, not the last.

## Laravel (hp_erp)

| | Before | After |
|---|---|---|
| Routes in the table | 3,354 | 3,354 |
| With a gate | 2,680 | 2,694 |
| No gate | 674 (631 in the `api` group, 43 with only the `web` group) | 660 |

Frozen in `tests/Fixtures/open_routes.txt`; `tests/Feature/OpenRoutesRatchetTest.php` fails when a route with no gate appears that is not on the list, and when a locked route is still on it.

### The 43 routes that carried only the `web` group

| Route | Verdict |
|---|---|
| `GET AIassignTask`, `GET AICourseGeneration`, `GET gammaContent`, `POST gemini_chat`, `GET DeepSeekChat` | FIXED: `api.token` + hit counter; organisation and user from the token; `eval` removed; literal Gamma key removed; no key fragment in an error body |
| `GET getSupervisor` | FIXED: `api.token` + hit counter; organisation from the token (anonymous callers got a supervisor's name, e-mail and mobile number) |
| `POST ckeditor`, `GET ckeditor/create` | FIXED: signed-in session only; images only, by extension and by content; safe generated name; the answer is safe to embed |
| `import-data`, `marks-import`, `custom_import_parse`, `import_parse`, `import_parse_fields`, `import_process` | FIXED: signed-in session only (Blade import screens; the organisation comes from the session, so an anonymous caller had none yet could park a CSV and have `import_process` insert it into the table the request names) |
| `GET /`, `GET login`, `POST login`, `GET logout`, `POST user_login`, `POST user_check_otp`, `POST forget-password`, `POST reset-password`, `GET reset-password/{token}/{email}`, `GET sanctum/csrf-cookie` | PUBLIC BY DESIGN (sign-in, sign-out, password reset, the CSRF cookie) |
| `GET api/get-standard-list` (the organisation is read from the request when `type=webForm`), `api/get-subject-list`, `api/get-all-subject-list`, `api/get-exam-master-list`, `api/get-exam-name-list` | FROZEN for next week: look at what each returns to an anonymous caller |
| `skill_dashboard` (all 7 resource routes; only `index` exists; with `type=API` it takes organisation and user from the request) | FROZEN for next week |
| `GET getSkillCompetency`, `GET getUsersMappings` | FROZEN: they check the caller inside the controller (`resolveApiIdentity`) |
| `POST collectsct` (organisation from the session only), `GET ajax_checkEmailExist` (body commented out), `GET studentLists` (method missing), `GET menuLevel2` (echoes the request), `GET neo4j-test` (returns a connection message) | FROZEN: low risk, listed |

### The 631 routes of the `api` group with no route-level gate

Frozen as a list (not examined one by one this week). `RequireApiToken`'s own docblock records an earlier sweep of 689 API routes (25 guarded nothing); the controllers of most of these resolve the caller themselves (`resolveApiIdentity`). The ratchet keeps the list from growing.

## Next.js (g2gv0): the 22 files `app/api/**/route.ts`

| Route | Before | Verdict |
|---|---|---|
| `ai/chat` | no check; believed userId, role, company and token from the body | FIXED: the bearer token is checked with Laravel `/account/me`; user, company, role and the tools' token come from that; the two callers send the header |
| `conversation/history` (GET, DELETE) | no check; chat read or cleared by `userId` in the URL | FIXED: signed-in person only; another `userId` = 403; no caller exists |
| `mcp/queryBusinessData` | no check; SQL `WHERE 1 = 1` reads every company (2026 leave rows of 4 organisations, run) | FIXED: 401 signed out; switched off (403) for everybody until the queries are limited to one company; `MCP_BUSINESS_DATA_ALL_COMPANIES=true` for a one-company install; no caller exists |
| `voice/synthesize`, `voice/transcribe` | no check; audit line written for the `userId` in the body | FIXED: signed-in only; audit user and organisation are the verified ones; no caller exists |
| `mcp/capabilities` | no check; lists internal tools, prompts, resources | FIXED: signed-in only |
| `mcp/health` | no check; answered the database host, port, name and user | FIXED: signed-in only; answers only ok / not ok and the time |
| `voice/config` | static list of languages | PUBLIC by design |
| `ai/field-edit`, `crm/message-draft`, `screenCandidate`, `mcp/tools/call`, `mcp/graph` | a bearer token must be present and is forwarded to Laravel, which validates it | already gated |
| `crm/bulk-message`, `graph-quarantine/**` (4 files) | `resolveAuthenticatedTenant` / `resolveAuthenticatedTenantAdmin` | already gated |
| `communication/send-sms`, `communication/send-whatsapp` | forward the bearer token to Laravel; also behind the sending switch | already gated; the switch stays off |
| `sales-training/images/[slug]`, `portal/[...path]` | public images; the Customer Portal has its own session and Origin rules | PUBLIC by design |

## What this list cannot see

Callers outside the three repositories (an n8n flow, a partner script). The six Laravel routes now carry `LegacyRouteHitCounter` (route, organisation or `anonymous`, status, one line per request, 30 days, before the gate): after a deploy, `org=anonymous status=401` lines in `storage/logs/legacy-route-hits.log` are exactly those callers.
