# Track K - PL4a + PL4d: employees submit their own credential; Learning certificates in the register

STATUS: DONE (7 Dec 2026), not run against a server or a browser (rules). Back end and front end built, 37 PHP tests / 301 assertions green in my 3 files (55 / 389 with 3 neighbouring certification files), 3 node files (42 tests) green + 70 in the neighbouring certificate / record-reader files, tsc and eslint clean on my files, NO migration.

## FILES
hp_erp NEW: `app/Support/Competency/MyCredential.php` (rules, the order of refusals, status from the date, rejection-reason reader), `CredentialDocuments.php` (the HR attach code, moved, shared), `CredentialPlacement.php` (HR's department / role fill, moved, shared); `tests/Feature/MyCredentialSubmitTest.php`, `MyCredentialVerifyTest.php`, `CourseCertificateRegisterTest.php`; `_evidence/2026-12-05/pl4/pl4_check.cjs`.
hp_erp CHANGED: `MyCertificationsController.php` (store / update / destroy / storeDocument; list keeps every old key, adds `can_edit`, `submitted_by_me`, `rejection_reason`, `verified_on`); `CertificationController.php` (`courseCertificates`, `rejection_reason` on update + `reason` on bulk reject, `submitted_by_holder` on rows, filter label, `storeDocument` / `employeePlacement` now delegate, compliance guard below).
g2gv0 NEW: `lib/competency/my-credentials.ts`, `course-certificate-register.ts`, `components/domain/competency/my-credential-parts.tsx`, `credential-reject-dialog.tsx`, `course-certificate-register-view.tsx`, `hooks/use-course-certificate-register.ts`, 3 test files.
g2gv0 CHANGED: `my-certifications.tsx`, `cm-certifications.tsx`, `services/competency/certifications.ts` (CRLF kept), `services/competency/my-certifications.ts`, `hooks/use-my-certifications.ts` (the my-certifications service and hook). `course-certificates-view.tsx` not needed (the person's own list is unchanged).

## MEASURED (SELECT/SHOW, dev and live, 7 Dec)
Learning certificates: dev t3 1, t6 2; live t3 1, t6 3; none with an end date, none without a code, none with a NULL / foreign tenant. Register: pending t1 55, t7 246; rejected t1 22 (all with NULL notes: no reason kept); 60 rows on t1 have `created_by = user_id` (legacy). Audit `changes` is `text` on both hosts. LMS `downloadCertificate` answers only admin / hr (`AUTHORING_PROFILES`) - narrower than `record_readers`, so NO download button in the register (verification code shown).

## DECISIONS I MADE (lead: confirm or overrule)
1. "Own" = held by the caller AND submitted by the caller. A credential HR recorded for the person is HR's: edit / withdraw / attach refused (403). Order: other organisation or missing 404, colleague 403, HR-recorded 403, verified / rejected 409. Stricter than the brief.
2. A rejection keeps its reason as a dated notes line `[date - name] Rejected: <reason>` (no column). Server: optional `rejection_reason` on `PUT /competency/certifications/{id}`, `reason` on bulk reject; the screen asks (dialog). A reject is now audited as `rejected_certification` (it was `verified_certification` and read "Verified").
3. FINDING + guard: `employeeCompliance()` and the Requirements tab matched ANY held credential by name, verified or not. Once a person can type a credential that would be self-certification. A credential submitted through My Certifications (read from its `submitted_certification` audit row) now counts toward a requirement only after HR verifies it; HR's own entries and every older row count exactly as before. Other readers of the register still ignore verification (CommandCenterService, HrDashboardService, MeDashboardService, CertificationExpiryDetector, RemediationRecommender, ScanCertificationExpiry): not mine, not changed.
4. A person holds at most 200 credentials through this path (the list's own cap); 201st is 422.

## TESTS (PHP, real controllers, in-memory tables; node, rendered)
- `MyCredentialSubmitTest` 19: SEEN FAILING first - `Tests: 19, Assertions: 0, Errors: 19 ... Call to undefined method ...MyCertificationsController@anonymous::store()`. Post-then-read for create (every field), edit (untouched field stays), withdraw (files go too), attach (file, link, neither, .exe, over 10 MB), refusal order, rejection reason read-back.
- `MyCredentialVerifyTest` 11: HR verify / reject (reason kept, older screen without a reason still works, 501 chars refused), bulk reject with reason, holder cannot verify, filter label, the compliance guard (3), the cap, HR attach through the shared code. `CourseCertificateRegisterTest` 7: scoped list, expiry states, paging / search, no Learning tables = empty list not 500, the REAL `subject:record_readers` middleware with real tokens (employee 403, readers 200), token organisation wins.
- Written after the code (so their failing proof is the breakages): the last two PHP files and the 3 node files (`my-credentials.test.ts` 14, `my-credential-parts.test.tsx` 16, `course-certificate-register.test.tsx` 12; rendered with the dom kit).
- Breakages, each seen failing then restored and `cmp` byte-identical: (1) `user_id` from the body -> `test_the_holder_is_always_the_caller_whatever_the_body_says`; (2) edit allowed after verification -> `test_once_hr_has_verified_it_...`; (3) course list not scoped to the organisation -> 2 tests.
- tsc (temporary tsconfig, deleted): only error outside the 13 old ones is `cm-capability-progress.tsx(56)` = Track N's file. eslint on my 14 files: clean.

## CHECK FOR THE LEAD
`node Docs/capability-intelligence/_evidence/2026-12-05/pl4/pl4_check.cjs <outDir> <sessionDir> [--api-only]` after the 5 route lines below are in. Expect all PASS: 63 submits (hostile body ignored), 42 sees / edits nothing, 28 sees it "waiting", rejects with a reason (63 reads it, 409 on edit), verifies another (63 locked, 409), 63 withdraws a third; course list total 2 (SELECT oracle) and 403 for 63 / 42; then a read-only browser pass (My Certifications as 63, the two register tabs as 28). Dev writes: 3 credentials "PL4 check <stamp> ..." (soft-deleted by the script), 2 attachment rows, ONE tiny PDF left in Spaces (`public/competency_certifications/*_pl4_check_<stamp>.pdf`), audit rows. Step 0 stops before any write when the routes are missing.

## MIGRATION DRAFT
None. (`s_competency_certifications`, `s_competency_evidence`, `lms_certificates` already hold everything; the reason is a notes line.)

## OWNER NOTE
An employee can now add a professional credential they hold (name, who issued it, number, dates, an optional competency, a file or link) on My Certifications. It goes to HR as "Waiting for verification"; until HR decides, the person can edit it, attach a file or withdraw it. Once HR verifies or rejects it, it is locked; a rejection shows HR's reason on the person's page. Example: Meena adds "First Aid" valid until June 2028 with a scan; HR opens Certifications, sees it under "Waiting for verification" (marked as submitted by the employee) and verifies it. An unverified credential never counts as meeting a mandatory requirement. The register has a second tab, "Course certificates": what Learning issued when people finished a course, read-only, with "Does not expire". Nothing sends a message. Next: the PDF for internal credentials (PL4c) and the 90 / 60 / 30 reminders (PL4b, dormant until the scheduler runs).

## DOC ROWS
PROGRESS: PL4a DONE 7 Dec (self-submitted credentials, HR verify / reject with reason, compliance guard); PL4d DONE (course certificates tab, read-only; no download, code shown).
07-TEST-LOG: PHP 3 files 37 tests / 301 assertions (+ 3 neighbouring files: 55 / 389), node 3 files 42, 3 breakages, tsc / eslint clean; browser / API check written, not run.

## REQUESTS (routes - lead only; add to `tests/Fixtures/competency-route-gates.json` too)
```php
Route::post('/competency/my-certifications', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'store'])->middleware('api.token');
Route::put('/competency/my-certifications/{id}', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'update'])->whereNumber('id')->middleware('api.token');
Route::delete('/competency/my-certifications/{id}', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'destroy'])->whereNumber('id')->middleware('api.token');
Route::post('/competency/my-certifications/{id}/documents', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'storeDocument'])->whereNumber('id')->middleware('api.token');
Route::get('/competency/certifications/course-certificates', [CompetencyCertificationController::class, 'courseCertificates'])->middleware('subject:record_readers');
```
Fixture keys: `POST api/competency/my-certifications`, `PUT api/competency/my-certifications/{id}`, `DELETE api/competency/my-certifications/{id}`, `POST api/competency/my-certifications/{id}/documents` = `token`; `GET api/competency/certifications/course-certificates` = `subject:record_readers`. The PUT / DELETE / bulk on `/competency/certifications*` stay `subject:record_owners` (verify and reject already go through them).

## OPEN QUESTIONS (owner's)
1. Should a course certificate count as evidence of a competency? It would change ratings; not built.
2. Should the expiry reminders (PL4b) also go out for a credential nobody has verified yet? Today the scan ignores verification (lead's file).
3. Should an HR-entered credential that is still pending count toward compliance? It does today (246 rows on tenant 7); only the person's own submissions are held back.

## NOT VERIFIED
No server, browser or phone-width run (rendered tests only); the real Spaces upload, the document-library indexer on real data, the SearchableSelect inside the dialog on a real screen, and the pairing of the new screen with an OLD back end (new keys are optional in code and tested as absent, not exercised over HTTP).
