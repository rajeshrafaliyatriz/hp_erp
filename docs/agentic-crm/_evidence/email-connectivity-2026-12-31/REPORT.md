# Is the e-mail setup connected? (31 Dec 2026; read-only; nothing sent)

Asked by the owner: Communication (centralised and decentralised) and the e-mail setup in Account Settings: is it all connected? Tags: **verified** = I read or ran it; **read in source**; **inferred**.

## The map

| Place the owner sees | What it writes / reads | Connected to the senders? |
|---|---|---|
| Account Settings > Delivery (`/settings?s=delivery`, `profile:admin,hr`, `DeliveryController`) | `smtp_details`, one mailbox per module (`module_key`), password `Crypt::encryptString` [read in source] | **Yes**: every real sender asks `MailSender` for this table |
| Communication, centralised (Platform Services > Communication, Accounts tab; hidden menu row 508 `/platform-services/communication`, status 0, reached from the Platform Services launcher) | `AccountWriter` writes the SAME columns of the SAME table, same encryption, same one-per-module rule; `AccountDirectory` / `AccountView` read `smtp_details` [read in source] | **Yes** (same store, a second door) |
| Communication, decentralised (`/platform-services/communication?module=hrms|talent|lms|competency|task|crm|organization`) | The same page and data, scoped to one module (`DECENTRALIZED_MODULES`; `ModuleMap` maps hrms->hrit_management, talent->talent_recruitment, crm->crm, gtm->gtm_outreach, reports->report_builder, ai->ai_reports; **lms, competency, task, organization have no mailbox of their own and use `default`**) [read in source] | **Yes** |
| Integration > Email / SMTP and easy_com SMTP pages | both only redirect to `/settings?s=delivery` [read in source] | Redirect only |
| Integration vault tiles `smtp` and `webhook` (`g2g_integration_credentials`) | tenant 6 has 2 rows from 28 Sep ("configured") [verified, live] | **No**: no sender reads them (COM-005, re-checked: the only readers are the Accounts list, the status detector and SMS / WhatsApp senders) |
| My Profile > Notifications (per-person switches) | `user_preferences`, read by `NotificationSender` | Separate on purpose: it says WHO wants a notice, not which mailbox |

Senders and the mailbox module each asks for [read in source, `MailSender::mailer` call sites]: Outreach `gtm_outreach`, CRM e-mails `crm`, Talent hiring `talent_recruitment`, leave notices `hrit_management` (NotificationSender `leave.*`), emailed AI reports `ai_reports`, scheduled / ad hoc reports `report_builder`, password reset, invites, customer portal and every other notice `default`. All of them fall back to the organisation's `default` mailbox when their module has no row (`MailSender::resolveRow`), and to the platform `.env` account when the organisation has no row at all.

## What is NOT connected, or catches people

1. **The old Next send route** `/api/crm/bulk-message` (the Send dialogs of Leads, Organizations, People; Outreach until 30 Dec) reads `smtp_details.password` RAW and hands it to SMTP. Every saved password is a 228-character Laravel encrypted payload [verified, live: 4 of 4 rows], so that route could never log in, even if its switch (`COMM_NEXT_SEND_ENABLED`, off) were turned on. Only Outreach has moved to the Laravel send (hp_erp #737, g2gv0 #526); Leads, Organizations and People still use the old route.
2. **Newsletter** (`NewsletterController`, `SendNewsletterJob`) sends through the platform `.env` mail account, not the organisation's mailbox [read in source].
3. **System notices by e-mail** (leave, talent and the like) need the server variable `NOTIFY_EMAIL_MODE` = `on` or `allowlist`; the default is off (`config/notify.php`), in addition to the mailbox and the organisation switch. The live value is not known to me [unverified].
4. **SMS and WhatsApp** are separate stores (vault, `sms_api_details`, `whatapp_user_details`). Tenant 6 has no SMS row and the WhatsApp table does not exist on live [verified].

## Tenant 6 on live (db3, read-only)

- `school_setup.outbound_email_enabled = 1`, `tenant_setting comm.mode = live` [verified].
- `smtp_details` row 4 (`default`, smtp.gmail.com:587): the app's own health record says a test through `smtp:4` succeeded on 30 Dec 11:01:19 (the Communication test sends a real test mail and records `last_ok_at`; someone pressed it, not me) [verified].
- `smtp_details` row 6 (`gtm_outreach`, smtp.scholarclone.edu.in:587): the domain is not in DNS. The Communication Activity ledger shows two Outreach attempts on 30 Dec (11:42:54 and 11:43:31), source `legacy`, account `smtp:6`, state `unknown`, reason `no_answer`: they went to this dead mailbox and nothing was accepted [verified]. This proves the Activity tab does record the old senders.
- All 4 `smtp_details` rows on live (organisations 1, 6, 15) are in the encrypted format the Laravel sender reads [verified].

Raw read-only outputs behind this: the scratchpad tools `email_menu_map.php`, `email_store_format.php`, `email_ledger_t6.php` (no secrets were printed: flags, counts and formats only).
