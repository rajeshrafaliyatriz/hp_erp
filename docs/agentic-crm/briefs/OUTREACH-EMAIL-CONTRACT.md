# Outreach "Send message": e-mail through the gated send, with Cc and Bcc (30 Dec 2026)

Ask (owner, 30 Dec 2026, screenshot of Market Signals > Outreach > People > "Send message"): the dialog answers "Sending from this screen is switched off ... once your organisation is switched on for sending"; switch the e-mail sender on for tenant 6 and add Cc, Bcc and the like to the e-mail sender.

Tags: **verified** = I ran or read it myself in this session; **read in source**; **inferred**; **unverified**.

## 1. What the red box really is (read this before building)

- **verified (read in source)** The sentence comes from `g2gv0/lib/crm/send-switch.ts`. It is NOT a per-organisation setting. It is the server environment variable `COMM_NEXT_SEND_ENABLED` of the Next.js host (Vercel). The three Next routes `/api/crm/bulk-message`, `/api/communication/send-sms`, `/api/communication/send-whatsapp` send straight from that process with none of the Laravel safeguards (no suppression list, no consent, no daily cap, no per-organisation switch, no unsubscribe link, no outreach gate). They were closed on purpose on 14 Dec 2026 (finding COM-002, owner decision D8) "until the dialogs that use them move to the gated send". **Decision: the switch stays OFF. Turning it on would open ungated sending (and SMS and WhatsApp) for every organisation.**
- **verified (live db3, read-only, 30 Dec 2026)** The organisation switch the sentence talks about is ALREADY ON for tenant 6: `school_setup.outbound_email_enabled = 1` (organisations with it on: 6 and 15) and `tenant_setting comm.mode = live`. There is nothing to switch on in the database.
- **verified (live db3, read-only)** Tenant 6 has two mailboxes in `smtp_details`: row 4 `module_key = default` ("Main mailbox", smtp.gmail.com:587) and row 6 `module_key = gtm_outreach` (smtp.scholarclone.edu.in:587, created 5 Nov by `Tenant6CrmLifecycleSeeder`). `MailSender::resolveRow(tenant, 'gtm_outreach')` prefers row 6. **The domain scholarclone.edu.in does not exist in DNS** (nslookup 30 Dec: "Non-existent domain"), and the one gated send of tenant 6 (1 Dec, `gtm_outreach_attempts` id 1) failed with "getaddrinfo for smtp.scholarclone.edu.in failed: Name or service not known". Until row 6 is fixed or removed, every Outreach e-mail of tenant 6 through the gated path fails the same way. That is a data decision for the owner, not made here.
- **read in source** The gated path already exists for a SAVED message: draft -> submit -> approve -> `POST /api/gtm/outreach/{id}/send` (`OutreachMailer::send`): organisation switch (`MailGate`), mailbox, unsubscribe link (needs a public `APP_URL`), recipient status and suppression list, Master Setup > Outreach limits (quiet hours, per-contact limit, daily cap), approved-text hash, the outreach gate (10 checks). Every attempt is stored in `gtm_outreach_attempts`.

- **verified (read in source `RecipientMap::gtm()`, and seen when a test of the new call was first run)** The outreach gate also asks for a CRM record. An outreach person is a prospect, not a CRM record. If no CRM contact, lead or organisation of the organisation carries the same address, the gate says "No CRM contact, lead or organisation ... has this address, so its consent cannot be read. Add the person to the CRM first." and refuses, **unless the server's `.env` has `OUTREACH_GATE_UNMAPPED_GTM_RECIPIENT=gtm_only`** (default `fail`; `config/outreach_gate.php`). With `gtm_only` their consent rests on the outreach status and the suppression list, both still checked. That switch is the owner's own and is not changed by this work. The gate also refuses: more than one link, more than 1500 characters, banned phrases, an unfilled `{{...}}`, and a numeric or superlative claim not found in an approved product claim.

## 2. What is built

**One new server call for the Outreach send box (e-mail only):** `POST /api/signals/outreach/send-email`. For each person it makes (or takes) the outreach message, records the sender's approval of exactly that text, and hands it to `OutreachMailer::send`, so every gate above stays in force. Nothing is skipped; the only thing collapsed is the two clicks "submit" and "approve" into the one click on Send, and only when `GTM_OUTREACH_REQUIRE_SECOND_APPROVER` is off (when it is on, a person cannot approve a message they wrote: the message is kept as a draft and the answer says so).

**Cc and Bcc** are added to the shared Send dialog (e-mail channel) and honoured by (a) the new server call and (b) the old Next route (still switched off, so no behaviour change there until the owner turns it on).

Not built (on purpose, v1): Cc/Bcc saved inside a draft (a draft keeps the text only; the dialog says so); Reply-To; Cc on SMS or WhatsApp; scheduling.

## 3. API: `POST /api/signals/outreach/send-email`

Middleware: bearer token like its siblings, `throttle:20,1`, `ModuleGate::signals('/gtm/outreach', 'edit', 'read')` and `ModuleGate::gtm('/gtm/outreach', 'edit')` (the same right that approving and sending use).

Request (JSON):

```
person_ids   int[]   required unless message_ids is given; 1..20 people
message_ids  {"<personId>": <draftId>}  optional: send THIS saved draft for that person instead of making a new one
subject      string  required, 1..255
body         string  required, 20..20000 (the draft rule "at least 20 characters" stays)
messages     {"<personId>": {"subject": string, "body": string}}  optional: reviewed text per person (wins over subject/body for that person)
cc           string[] optional, at most 10, each a valid e-mail address of at most 191 characters
bcc          string[] optional, at most 10, same rules
```

`{{first_name}}` and `{{company}}` in subject and body are filled in per person (same as "Save as draft").

Answer (HTTP 200 whenever the request itself was valid, even if nobody was sent):

```
{ "status": 1,
  "message": "1 email sent." | "2 of 3 emails sent. Meera Patel: <reason>. ..." | "Nothing was sent. Meera Patel: <reason>.",
  "data": { "sent": n, "failed": n, "skipped": n,
            "results": [ { "id": "<personId>", "person_id": n, "message_id": n|null, "name": "...", "target": "<to address>|null",
                           "status": "sent" | "failed" | "skipped", "code": "sent" | "<refusal code>",
                           "reason": "<sentence, when skipped>", "error": "<sentence, when failed>" } ] } }
```

- `sent`: the mail server accepted it. `failed`: the mail server was tried and did not accept it (code `send_failed`; the message stays `failed` and can be sent again). `skipped`: a rule refused it BEFORE anything was handed over (opted out, no address, suppressed, daily limit, quiet hours, gate, mailbox, the second-approver rule, "this exact message was just sent", ...). The sentence is the one the existing gates already produce.
- 422 `{status:0, message, errors?}` for a request that is wrong as a whole: validation, a bad Cc/Bcc address (`code: bad_copy_address`), a Cc/Bcc address on the suppression list (`code: copy_suppressed`; nothing is sent), more than 10 addresses.
- Cc/Bcc rules: trimmed, lower-cased for comparison, duplicates dropped, an address equal to the person's own address dropped, an address in both lists stays in Cc only. Every person's message is copied to the same Cc/Bcc addresses (one message per person, as before; nobody sees another person in To). Cc and Bcc do not count against the daily cap (the cap counts messages).
- Double click: an identical subject and body to the same contact that is `sent`/`sending` within the last 15 minutes is skipped (`already_sent`).
- Recorded: the usual `gtm_outreach_messages` row (status sent/failed), `gtm_outreach_attempts`, the audit lines, and `gtm_activity` (metadata now also carries `cc` and `bcc` when given).

## 4. Front end contract (g2gv0)

All new wording is plain English, no jargon, no emoji, no "AI" wording. Existing tokens only.

1. **`BulkSendMessageDialog`** (shared by Leads, Organizations, People, Contacts and Outreach): on the e-mail channel a small ghost button "Add Cc / Bcc" opens two text inputs "Cc" and "Bcc" (placeholder `name@example.com, other@example.com`; separators: comma, semicolon, space, new line). Shown for the one shared message AND for reviewed per-person drafts. Open when either has text. Reset when the dialog opens. Each input has a visible label, `aria-invalid`, and an inline `aria-live="polite"` line: `"x" is not a valid email address.`, `Cc can hold up to 10 addresses.`. While Cc or Bcc has text and there is more than one recipient: `Every message is copied to these addresses.`. When `onSaveDraft` exists and Cc or Bcc has text: `Cc and Bcc are used when you send. A saved draft keeps only the text.` Validation runs in `validate()` before anything is claimed or sent. SMS and WhatsApp show nothing and send nothing of it.
2. **Pure helper** `lib/crm/email-copies.ts`: `parseAddresses(text) -> string[]` (split, trim, dedupe case-insensitively, keep the first spelling), `copyProblems(cc, bcc) -> string | null` (invalid address, more than 10), `normaliseCopies(cc, bcc, to?) -> { cc, bcc }` (drop an address that is in both lists from Bcc, drop the person's own address). Fully unit-tested.
3. **New optional prop on the dialog** `sendEmail?: (input: { ids: string[]; subject: string; body: string; messages?: CrmRecipientMessages; draftId?: number; recipientId?: string; cc: string[]; bcc: string[] }) => Promise<{ message: string; data: { sent: number; failed: number; skipped: number; results?: unknown[] } }>`. When it is given and the channel is e-mail, the dialog calls it INSTEAD OF `crmService.bulkSendEmail`, does NOT call `savedDraftHooks.start/finish` (the server claims and records), and handles the answer exactly as it handles the route's (`sent > 0` closes with the message; `failed > 0` or only skipped shows the message in the red box). Without the prop, nothing changes for the other callers except that `cc` and `bcc` are passed to `crmService.bulkSendEmail`. With the prop, `validate()` also asks for at least 20 characters of body (the server's draft rule), in plain words: `An email needs at least 20 characters.`
4. **`OutreachSendDialog`** (`outreach-send.tsx`) passes `sendEmail`, calling the new `outreachService.sendEmail`. More than 20 people: send in chunks of 20 one after the other, stop at the first request that throws, merge counts and results, and build one summary sentence. It still calls only the GTM methods `directStart`, `directFinish`, `update` (SMS and WhatsApp keep that path). A saved draft that is open is sent with `message_ids`.
5. **Service** `services/signals/outreach.ts`: `sendEmail(body: SendEmailBody): Promise<SendEmailResponse>` posting to `/signals/outreach/send-email` with the types of section 3 in `outreach-types.ts`.
6. **`app/api/crm/bulk-message/route.ts`**: accept `cc` and `bcc` (strings or arrays), validate (valid address, at most 10), pass them to `sendMail`, and add them to the stored `crm_emails` row's body note only if that needs no new column (it does not: skip it). The switch (`refuseWhenSwitchedOff`) stays the very first statement and stays OFF by default. Do not touch `lib/crm/send-switch.ts`.
7. **Guard test** `lib/signals/outreach-no-send.test.ts` is amended deliberately: the send box may call exactly `personMessages`, `writeMessages` and `sendEmail` on the Outreach API and the three GTM methods; nothing else of the Outreach screens changes.

## 5. Safety rules for this work

Nothing in development or in any test delivers mail: back-end tests use the in-memory `capture` transport of `BuildsOutreachWorld`; front-end tests use fakes and never call `fetch` to a real address. No key, password or token is printed or stored. No Vercel setting and no live row is changed by the build. The live data decision (the dead mailbox row 6) and the deploy stay with the owner.

## 6. What the owner must do on the live server for the first real send of tenant 6 (not done by this work)

1. **Mailbox.** Remove or correct the `gtm_outreach` mailbox row of tenant 6 (row 6, smtp.scholarclone.edu.in: the host does not exist). Settings > Email & SMS, or the Communication accounts list. Once it is gone, Outreach falls back to the organisation's Main mailbox (row 4, Gmail). Until then every Outreach e-mail of tenant 6 fails with a DNS error.
2. **Prospects who are not in the CRM:** add `OUTREACH_GATE_UNMAPPED_GTM_RECIPIENT=gtm_only` to the server `.env`, then `php artisan optimize:clear` and a PHP-FPM reload. Without it the gate refuses them with "Add the person to the CRM first".
3. **`APP_URL`** on the server must be the public address of the API: every message carries an unsubscribe link built from it, and the mailer refuses to send when it points at localhost.
4. Deploy the back end (hp_erp `Milan-2`) first, then the front end (g2gv0 `milan1`). Nothing about `COMM_NEXT_SEND_ENABLED` changes: it stays off.
5. A message must be at least 20 characters, with at most one link, and no unfilled `{{...}}`.

## 7. State of verification (30 Dec 2026, written when the owner asked to stop testing and hand it over)

- Back end written and `php -l` clean. `tests/Feature/OutreachSendEmailTest.php` (23 cases, in-memory mail transport only) was written; its first run showed the gate behaviour of section 1 (the test world now sets `gtm_only`); a re-run was started in the background and its result is in the progress log entry of 30 Dec. Not run: the older outreach suites after the `OutreachMailer::send` change (its new fourth argument is optional, so existing callers are unchanged).
- Front end written by hand (the helper agent was stopped before it wrote anything): `lib/crm/email-copies.ts`, the dialog, the send box, the service and the old route's Cc/Bcc pass-through. No front-end test was written or run; the existing tests of the send box and the dialog were not re-run. eslint and a type check were started in the background.
- **Not verified at all:** any real e-mail, the dialog in a browser, a real round trip to the mail server, Cc and Bcc against Gmail.
