# T3b: the three Next send routes refuse to send until a server-side switch is on (Phase 1)

Read `COMMON-RULES.md` first. This track is in the **g2gv0** repo (`C:\Users\MILAN\Downloads\g2gv0`, Next.js 16, TypeScript, node:test). You own ONLY the files listed here. Findings: COM-002 (Critical), owner decision D8 in `../00-PROGRESS.md` section 6.

## The problem (read in source by the lead; re-read it yourself)

`app/api/crm/bulk-message/route.ts` sends e-mail (nodemailer), SMS (a GET to the tenant's gateway) and WhatsApp (Meta Graph) straight from Next.js, reading `smtp_details`, `sms_api_details` and `whatapp_user_details` with its own database connection. It passes through none of the safety gates the Laravel side has (no `MailGate`, no consent check, no suppression list, no daily cap, no per-organisation e-mail switch, no `OutreachGate`); it sets `tls: { rejectUnauthorized: false }` (around line 227); and its e-mail mailbox query (around line 207) is `WHERE (sub_institute_id = ? OR module_key = 'default') ... ORDER BY (sub_institute_id = ?) DESC, id DESC LIMIT 1`, which means an organisation with no mailbox of its own sends from **another organisation's default mailbox**. The two proxies `app/api/communication/send-sms/route.ts` and `app/api/communication/send-whatsapp/route.ts` just forward to the bulk-message route (read them). Callers: `services/crm/index.ts` (about lines 1040 to 1190), `lib/communication/dispatch-store.ts`, and the Outreach send box (`components/domain/signals/outreach/outreach-send.tsx`).

## Your files (write)

- `app/api/crm/bulk-message/route.ts`
- `app/api/communication/send-sms/route.ts`
- `app/api/communication/send-whatsapp/route.ts`
- NEW `lib/crm/send-switch.ts`
- NEW `lib/crm/send-switch.test.ts` (tests must live under `lib/` to be picked up by `npm test`)

Everything else is read-only, including `services/crm/index.ts`, `lib/communication/*`, every component. If a dialog needs a change, put it under "Needs from the lead".

## What to build

1. `lib/crm/send-switch.ts` exports `sendingSwitchIsOn(env = process.env): boolean`, true only when `COMM_NEXT_SEND_ENABLED` (trimmed, case-insensitive) equals `true`; anything else, including absent, `1`, `yes`, empty, is OFF. It also exports `SEND_SWITCHED_OFF` (the refusal body) and `refuseWhenSwitchedOff(): Response | null` that returns a `Response` with HTTP **503** and a JSON body in the SAME shape the callers already read on failure (read how `services/crm/index.ts` and `dispatch-store.ts` parse a failed response, and reuse that shape and key names so the refusal shows up as readable text in the dialogs), with the plain sentence: "Sending from this screen is switched off. Messages go out from the Communication screen once your organisation is switched on for sending." Add a stable machine code `send_switched_off` if the shape has room for one.
2. In each of the three routes: the VERY FIRST statement of every exported handler (`POST`, and any other exported method) is `const refused = refuseWhenSwitchedOff(); if (refused) return refused`. Before authentication, before any `dbQuery`, before any `fetch`, before nodemailer is created. (A refusal must not read the database at all.)
3. In `bulk-message/route.ts` only: fix the borrowed mailbox. The query takes the caller's own organisation only: `WHERE sub_institute_id = ? AND deleted_at IS NULL`, preferring a `module_key = 'default'` row (then the newest `id`); with no row, keep whatever "no mailbox" error the route already returns for that case. Do not touch the SMS and WhatsApp queries (they already select only the caller's own organisation: verify and say so). Do NOT remove or change `rejectUnauthorized: false` (the lead handles transport security in Laravel; say in the report that it is still there and where).
4. Do not change anything else in the three routes. No new dependency, no new env file (the lead documents `COMM_NEXT_SEND_ENABLED`).

## Tests (`lib/crm/send-switch.test.ts`, node:test, `node:assert/strict`)

- `sendingSwitchIsOn`: `true`, `TRUE`, ` true `, ` True` on; `false`, `1`, `yes`, `on`, empty, undefined off.
- `refuseWhenSwitchedOff`: status 503, JSON body has the plain sentence and the code; returns `null` when on.
- **Source-order tests** (read each route file as text, like `tests/Unit/OutreachGateNoSendScanTest.php` does for PHP): in each of the three files, `refuseWhenSwitchedOff(` appears, and its first occurrence comes BEFORE the first occurrence of each of `dbQuery(`, `fetch(`, `nodemailer`, `createTransport` and `getAuth`/the auth helper the route uses; and it is the first statement inside the exported handler (check the text between the handler's opening brace and the call contains only whitespace and comments).
- For `bulk-message/route.ts`: the mailbox query text no longer contains `OR module_key`.
- Prove the tests bite: for each of the three routes, temporarily move the call below the first `dbQuery(` (or delete it), run the test, see it FAIL, restore the file byte for byte, and report that you did.

## Commands

`node --import tsx --test lib/crm/send-switch.test.ts`; `node node_modules/eslint/bin/eslint.js app/api/crm/bulk-message/route.ts app/api/communication/send-sms/route.ts app/api/communication/send-whatsapp/route.ts lib/crm/send-switch.ts lib/crm/send-switch.test.ts`; `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (report only errors that are in YOUR files). Never `npx`, never `next dev`.

## Reporting extras

(a) the exact refusal body you chose and the file:line where each caller parses a failed response, so the lead can confirm the dialogs will show the sentence; (b) the list of every caller of the three routes with file:line; (c) whether the Outreach send box (`outreach-send.tsx`) reaches the route through a path that would swallow the refusal; (d) any other Next route under `app/api` that sends a message or reads `smtp_details`, `sms_api_details` or `whatapp_user_details` (grep), with file:line, without changing it.
