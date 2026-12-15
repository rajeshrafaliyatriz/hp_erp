# Communication: what exists today, classified (Phase 1 deliverable; 15 Dec 2026)

One row per mechanism and per Integrations tile. **Numbers are measured** (`_evidence/dev-measure/com_measure-mysql-20261214.json` for dev, `...-live-...json` for live: counts, hosts, dates only; no secret, address or number was read). **What a mechanism does** is `read in source` (explorer reports of 14 Dec, re-checked where marked) unless tagged `agent-read`. **Seam** says whether the record and the safety floor already apply to it after the 14 and 15 Dec work (mail listeners, the SMS and WhatsApp wrappers): "yes" = a message through it is recorded and held by the floor; "no" = still a known gap, listed in `00-PROGRESS.md` section 5. **Fate** is a proposal, not a decision: nothing is moved or deleted until the owner agrees (open items 1 and 2 of the plan).

## A. The nine tiles of the Integrations console

| Tile | Communication? | What it really is | Who reads it | Records | Fate |
|---|---|---|---|---|---|
| SMTP | yes | saves and tests a mailbox in the vault `g2g_integration_credentials`; **the senders read `smtp_details`, not the vault** (live: 2 vault rows for org 6, tested 28 Sep; the test said "No credentials were given, so authentication was not attempted" and the tile still showed "Connected": COM-021) | no sender | last test result | becomes **Accounts** (e-mail); the vault row stops being a second copy |
| SMS | yes | vault row mirrored into `sms_api_details` | `TenantSmsGateway` (vault first, then the legacy table) | CRM only (`crm_sms_log`) | **Accounts** (SMS) |
| WhatsApp | yes | vault row mirrored into `whatapp_user_details` (absent on live: COM-020) | `TenantWhatsappCloud` (vault only) | CRM only | **Accounts** (WhatsApp) |
| Push (FCM) | yes | a status line; the sender needs a service-account file that is absent here (COM-015) | legacy task controllers | none | adapter only, blocked without the file; not in the Stage A account list |
| Gemini | no | AI provider key | AI module | none | owner's call: recommended **AI & Intelligence > Providers** |
| n8n task webhook | no | outbound call target | no sender | none | owner's call: recommended **Workflows** |
| Outbound webhook | no | outbound call target (tested, never used: live vault row for org 6) | no sender | last test | owner's call: recommended **Workflows** |
| Google Calendar | no | a stub that answers "not configured" | nothing | none | owner's call: remove or move to Calendar settings |
| LMS partners | no | a summary of `lms_integrations`, read only | LMS Administration owns the writes | none | owner's call: recommended **LMS Administration**; stays visible in "Other connections" until then |

## B. Every way a message leaves, or is recorded, today

| Mechanism | What it does | Measured | Records | Seam |
|---|---|---|---|---|
| Settings > Delivery mailboxes | one SMTP mailbox per module per organisation, `MailSender` picks module row else default | dev: 1 profile (org 6); live: 4 profiles in 3 organisations | none | **yes** (mail listeners; `MailSender` stamps the mailer name) |
| Event notices (`NotificationSender`, `events:react`) | 24 event types; in-app always, e-mail where a template exists and the person did not switch it off | templates: 24 in-app, 13 e-mail on both hosts; dev history 5 in-app for org 1, 1 e-mail + 1 in-app for org 6 | `g2g_notification` (in-app only) | **yes** for the mail; in-app untouched |
| CRM / GTM outreach e-mail | gated by `OutreachGate` (suppression, caps, approval) | dev: 3 sent, 3 pending approval (org 6); live: 1 queued, drafts only | `crm_emails`, `gtm_outreach_messages` | **yes** (gates stay in their order; `OutreachGateNoSendScanTest` green) |
| CRM SMS and WhatsApp | no consent check, no cap (COM-012) | dev: 17 sent, 4 failed (org 6); live: 3 failed | `crm_sms_log` | **yes** (wrappers) |
| Reports e-mailed / SMS / WhatsApp (`ReportDeliveryService`, `ReportMobileSender`) | 4 paths; SMS and WhatsApp results kept only for reports | dev: 1 sent; `report_schedules` empty on both hosts | `ai_report_deliveries` | **yes** |
| Invites, password reset, Talent offers (11 sites) | synchronous, no history | reset tokens: dev 15, live 98 (to 30 Sep) | none | **yes** for the mail |
| Newsletter (`/newsletter/send`) | any signed-in user could mail any list from the platform account | no caller found in g2gv0 | none | **yes**; and now administrator or HR only, 50 addresses (COM-008, committed) |
| Signup OTP | a public mail relay, dead only because its model file is missing | live: 3 rows up to 25 Jun; dev: 0 | `signup_otp` | shut with 410 (COM-009, committed); never revived |
| Login OTP SMS (`authController::sendSMS`, raw cURL) | TLS off, reply ignored, code stored in plain text (`tbluser.otp`: 1 row on each host) | rate-limited now (COM-008) | none | **no**: outside the wrappers (a known gap) |
| Connection testers (SMTP, SMS, webhook, WhatsApp, Delivery test mail) | send to whatever target is typed | live vault: 2 rows | last test | private addresses refused (COM-010, committed); **not** inside the seam, so the floor does not judge a tester's own message |
| Communication console (g2gv0) | 3 invented contacts, 5 hard-coded templates, log in browser storage; its Send sent for real | not in the launcher | browser storage | replaced by the new page (T2); until then its send route refuses (COM-002, committed) |
| Next send routes (`/api/crm/bulk-message`, `send-sms`, `send-whatsapp`) | no gate, TLS off, borrowed another organisation's mailbox | n/a | CRM logs | refuse until `COMM_NEXT_SEND_ENABLED=true` (committed in g2gv0) |
| Push (FCM) | legacy task controllers | file absent | none | **no** |
| In-app inboxes | `g2g_notification` (the bell), `task_management_notifications`; Workflows writes a third way | dev 7 rows, live 1 | themselves | `Communicator` writes `g2g_notification`; merging the inboxes is **Stage B** |
| Queue and clock | jobs and failed jobs exist, but no worker or clock is proven on any host | `jobs`: 8 waiting since 6 Oct on BOTH hosts (queue `documents`); dev `failed_jobs`: 2 (queue `signals`, 10 Oct) | n/a | the new delivery clock (`communications:dispatch`) writes its own heartbeat |
| Legacy menu rows | hidden "Communication Tools" (9) with five "Send ..." leaves, "Communication Report" (117) with five live report leaves, a task-module "Integration" row (220) | ~203 inert grants on live (8 Sep migration comment, `agent-read`) | n/a | untouched in Stage A (COM-019) |

## C. Where my premises were wrong (so the owner is not misled by the task's wording)

1. There is **no Gmail or OAuth mail code**: "Gmail" is the SMTP login and an app password.
2. My Profile has **no e-mail setup**; the only place is Settings > Delivery, for administrator and HR roles.
3. Only CRM, Reports, Talent offers, invites and reset mail, and the login code actually send. HR, LMS, Capability, Performance and Task have **no direct send**: they write events or in-app notices, so most of the task's examples (onboarding mail, enrolment mail, review reminder, deadline mail) are new message types or template edits, not migrations.
4. "Decentralise > Communication" is the module-scoped copy (`?module=`) of the Communication console, which is itself a mock and not in the launcher.
