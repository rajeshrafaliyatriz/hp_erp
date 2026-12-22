# T3a: close the back-end holes (Phase 1)

Read `COMMON-RULES.md` first. You own the files listed under "Your files" and nothing else. Each fix has its own failing test first. Findings are in `../00-PROGRESS.md` section 5; the measured facts are in `../_evidence/dev-measure/com_measure-mysql-20261214.json` and `com_measure-live-20261214.json` (counts and booleans only).

## Your files (write)

- `app/Http/Controllers/Api/Organization/DeliveryController.php` (H1 only, plus H3 where it calls a tester)
- `app/Services/Platform/Integrations/*Tester.php` (H3)
- NEW `app/Support/Net/OutboundTargetGuard.php` (H3)
- `app/Http/Controllers/NewsletterController.php` (H4)
- `app/Http/Controllers/signupOtpController.php` (H5)
- `app/Http/Controllers/auth/authController.php` (H6: ONE small hunk; new helper `app/Support/Auth/OtpThrottle.php` if the controller cannot be tested directly)
- NEW tests, all prefixed `ComFix`: `tests/Feature/ComFix*Test.php`, `tests/Unit/ComFix*Test.php`; and `tests/Unit/Communication/SendSiteBaselineScanTest.php` (H7)

Not yours: `routes/*`, `config/*`, any migration, `app/Domain/Signals/**` (read `SafeUrlFetcher` but do not edit it), the front end.

## H1. `DeliveryController::index` hands one organisation another organisation's SMS and WhatsApp settings (COM-001, Critical)

Read `DeliveryController.php` from about line 85 to 190. When the caller's organisation has no `sms_api_details` row, the code takes "the first active row, preferring organisations 1 and 6" (`orderByRaw("sub_institute_id IN (1, 6) DESC, id DESC")`) and returns its `url`, `pram` (which carries `apikey=` on dev) and the three variable names. The WhatsApp block does the same with `whatapp_user_details` and returns another organisation's number and phone-number id. Measured: dev 20 of 24 organisations and live 23 of 25 have no SMS row of their own.

Fix: no row of the caller's own organisation means "not configured" (`null`), exactly what a table that does not exist already produces. Keep everything else identical (the vault block, the shape of the response). Then `grep -rn "IN (1, 6)" app/` and `grep -rn "sub_institute_id IN (1" app/`: fix the same pattern anywhere inside THIS controller; for any other file, do NOT edit, list it under "Needs from the lead" with file:line. Also read `app/Services/Sms/TenantSmsGateway.php` and `app/Services/Whatsapp/TenantWhatsappCloud.php` and say, with file:line, whether the SENDING path also borrows another organisation's gateway (read only: report, do not change).

Test: two organisations; A has no SMS or WhatsApp row, B has both (use a fake `pram` containing `apikey=FAKE-KEY-123` and a fake phone-number id); call the index action as an administrator of A through the real route if the world-builder helpers allow it (read `tests/Support/BuildsRolePermissionsWorld.php`, `tests/Feature/Concerns/BuildsNotificationWorld.php` for how organisations, users and tokens are made), otherwise call the controller method with a request whose identity resolves to A. The response must contain nothing of B (assert the fake key and the fake phone id are absent from the whole JSON body); and B's own call still returns B's settings (`pram` is returned today: keep that behaviour).

## H3. The connection testers reach any host or address a tenant types (COM-010, High)

Read `SmtpIntegrationTester.php`, `SmsIntegrationTester.php`, `WebhookIntegrationTester.php` (and any other tester in that folder), `DeliveryController::test`, `testSms`, `testWhatsapp` (about lines 346 to 800) and `app/Domain/Signals/Support/SafeUrlFetcher.php`. A tester opens a socket or an HTTP request to a tenant-supplied host or URL (SMTP host and port, SMS gateway URL with TLS verification off, webhook URL). Nothing stops `127.0.0.1`, `10.x`, `192.168.x`, `169.254.169.254` (the cloud metadata address), `localhost`, a hostname that resolves to one of those, or a decimal / hex / octal spelling of an address.

Fix: a small class `App\Support\Net\OutboundTargetGuard` with `assertPublicHost(string $host): void` and `assertPublicUrl(string $url): void` that throw an exception carrying a plain sentence ("That address points inside our own network, so it cannot be tested from here."). Refuse: schemes other than http and https, empty or malformed hosts, credentials inside a URL, `localhost` and any name ending `.local` / `.internal`, IPv4 and IPv6 literals in loopback, private, link-local, carrier-grade NAT (`100.64.0.0/10`), unspecified and multicast ranges, IPv4-mapped IPv6, and the numeric spellings of those; and, for a name, EVERY address it resolves to (inject the resolver as a closure so tests need no DNS). A config switch `config('communication.allow_private_targets', false)` read with that default lets a developer test against a local capture server; the lead creates the config file later, so read it with the default in code. If `SafeUrlFetcher` already has a pure, reusable range check, call it instead of duplicating; if not, say so. Call the guard in each tester and in the controller's test actions BEFORE any socket or HTTP call, and turn the exception into the tester's normal failure result (`ok => false` with that sentence), not a 500.

Test: a table-driven unit test of the guard (each refused form above, plus one public IP and one public name with a stubbed resolver) and one feature-level test per tester proving no connection is attempted for a private target (use a resolver stub or a fake that fails the test if called).

## H4. `POST /newsletter/send` lets any signed-in user mail anyone from the platform account (COM-008)

Read `NewsletterController.php` and `app/Jobs/SendNewsletterJob.php` (the route is `routes/api.php`, line near `/newsletter/send`, `api.token` only; you may not edit it). Fix inside the controller: only administrator or HR may call it (find the repo's existing role helper: `RoleKey`, `RolePolicy` in `app/Support/`, `SubjectAuthority`, or how `DeliveryController`'s `profile:admin,hr` is implemented, and reuse it; do not read `role_key` raw, 30 of 42 live profiles have it NULL); a caller of another kind gets 403 with a plain sentence. Also cap one call at 50 recipients and validate each address. Everything else unchanged (the global `MailGate` check stays).

Test: an Employee-profile caller gets 403 and `Mail::fake()` sees nothing; an administrator passes the role check (and then meets the existing gate); 51 recipients are refused.

## H5. The signup-OTP endpoint is a public mail relay that works only by accident (COM-009)

Read `app/Http/Controllers/signupOtpController.php`. `use App\Models\SignupOtp;` points at a class that does not exist (the model file `signupOtp.php` was deleted on 19 Jun 2026), so both actions fail with a 500 today; g2gv0 never calls them; live holds 3 rows in `signup_otp` from June. DO NOT create the model. Make BOTH `sendOtp` and `verifyOtp` return HTTP 410 with `{"status": false, "message": "Signing up with an e-mailed code has been switched off."}` as their FIRST statement (before validation, database, cache and mail). Remove nothing else; leave the dead code below in place (a later cleanup is the lead's call) but add a comment saying why it is unreachable.

Test: POST to each action returns 410 and `Mail::fake()` sees nothing and the `signup_otp` table is untouched (assert row count 0 before and after).

## H6. Login-OTP requests and checks are not rate limited (COM-008)

Read `app/Http/Controllers/auth/authController.php` around lines 540 to 670 and 820 to 890 (the OTP login: it sends an SMS with a one-time code through `sendSMS` and later checks the code; the code is stored in plain text in `tbluser.otp`, which you must NOT change in this task). Add a limiter with Laravel's `RateLimiter`: at most 5 code requests per mobile number and per IP address in 10 minutes, and at most 5 wrong-code checks per mobile number in 10 minutes; when exceeded answer HTTP 429 (or the controller's existing JSON error shape, whichever the front end already understands: read `g2gv0/app/login` or `services/auth*` for how a refusal is shown) with a plain sentence including how long to wait. Put the logic in `App\Support\Auth\OtpThrottle` (pure, unit-testable with a fake clock via `Carbon::setTestNow`) and make ONE small call in the controller. Do not change the happy path.

Test: the 6th request inside the window is refused, another number is unaffected, the window expiring (move the clock 11 minutes) lets the number through again; plus a source-order test that the controller calls the throttle before it builds or sends the SMS.

## H7. A baseline scan of every place that can send (the first version of the "no new sender" test)

New `tests/Unit/Communication/SendSiteBaselineScanTest.php`, in the style of `tests/Unit/OutreachGateNoSendScanTest.php`. It lists the PHP files under `app/` (skip `vendor`, `storage`, tests) that contain any of: `Mail::` (not `Mail::fake`), `MailSender::mailer`, `curl_init`, `graph.facebook.com`, `Kreait`, or an `Http::` call inside `app/Services/Sms`, `app/Services/Whatsapp`, `app/Http/Controllers/Api/Crm/*Sms*`, `*Whatsapp*`; the baseline is the sorted list of those files AS THEY ARE TODAY, held as a constant array in the test. The test fails when a file appears that is not in the baseline, with the message "A new place that can send a message: route it through the Communication system, then add it here deliberately." (A file leaving the list is fine.) Report the baseline's size and paste it.

## Reporting extras

Besides the standard report: (a) for each of H1 to H7 the failing output you saw first, the passing output, and the deliberate breakage you tried; (b) the exact list of existing tests you ran as neighbours (`NotifyEmailValveTest`, `SmsWhatsappDeliveryTest`, `ReportMobileSenderTest`, `OutreachMailersGateTest`, `OutreachGateNoSendScanTest`) with counts, and whether any was already failing before you started (run them once BEFORE your first edit and record it); (c) anything you found that looks like another hole of the same family, with file:line, without fixing it.
