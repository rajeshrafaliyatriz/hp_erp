# The real "Sent" path of the bulk e-mail, run through the real routes to a loopback-only SMTP sink (23 Dec 2026) [verified]

Why: until today "Sent" was proved only with a fake mailer. The local clone copies dev, so its organisation gate was open and its mail profile was the company's real `smtp.gmail.com` (see the incident in the progress file): a test of the real path had to be arranged so that nothing can leave this computer.

How (all local, all undone afterwards; scripts `_evidence/e2e/smtp_sink.py` and `_evidence/e2e/local_mail_profile.php`):
1. The clone's mail profile (id 7) was saved to a file OUTSIDE the repository (it holds an encrypted password), then moved to `127.0.0.1:2525` with a made-up sender `sink@local.test`. `local_mail_profile.php gate open` REFUSES to open the organisation's gate unless every profile of the organisation points at 127.0.0.1 (shown: it refused while the profile was still Gmail).
2. `smtp_sink.py` listens on 127.0.0.1 only, keeps every message it is given, delivers nothing.
3. The local backend was restarted with the Communication floor ENFORCING and only `@example.invalid` on its allow-list (`COMM_TEST_ALLOWLIST_EMAIL`). With an empty allow-list the app's own safety layer (`GuardOutgoingMail`) held both messages back ("The message was held back by the e-mail safety rules.": a second protection, which also means a normal local run cannot send).
4. Real HTTP calls as the clone's admin to `POST /api/talent/applications/bulk/email` for two synthetic candidates (`*.invalid`), then the sink was stopped for the failure path.

What happened:
- POST #1: 200, `mail_open: true`, `sent: 2`; the sink received 2 SMTP messages: from `<sink@local.test>`, to the two `.invalid` addresses, subject "Your interview with Scholar Clone" (`{company_name}` merged), body "Dear Priya Sharma & O'Neil, we would like to meet you about the Associate Security Analyst role." (`{candidate_name}`, `{position}` merged). Two `sent` rows in `talent_candidate_messages` with the batch reference.
- POST #2, same reference and message: 200, `replayed: true`; the sink still holds 2 messages (nothing was sent again).
- POST #3, same reference, another subject: 409; the sink still holds 2.
- `GET .../bulk/email/{reference}`: 200, `state: finished`, `sent: 2`.
- Failure path, sink stopped (connection refused), four candidates: `failed: 3` ("The mail server did not accept this message."), the fourth "Not tried: the mail server did not accept 3 messages in a row, so the rest of this batch was stopped.", `not_attempted` names it, the message says so; a repeat of the stopped batch answers from its record (`replayed: true`, same counts).

Undone: gate closed, the original profile restored byte for byte from the saved row (`show` after: smtp.gmail.com:587, gate 0), the test tokens deleted, the batch and throttle cache entries cleared, the backend restarted without the allow-list.

NOT proved by this: a real delivery by the company's provider (Gmail) to a real mailbox. That would be a real e-mail and needs the owner's explicit go for ONE message to his own address.
