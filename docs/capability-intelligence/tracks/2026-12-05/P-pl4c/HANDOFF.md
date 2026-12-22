# Track P - PL4c: a verified credential issued as a PDF from the Learning template

STATUS: DONE (7 Dec 2026), not run against a server or a browser (rules). Back end and front end built; 18 PHP tests / 140 assertions green (57 / 448 with the 4 neighbouring certification and route-gate files), 2 node files 18 tests green (+30 in the neighbouring credential files), tsc 13 old errors / none in my files, eslint clean. NO migration. NOT routed yet: the two route lines are under REQUESTS.

## WHAT "INTERNAL" MEANS (decision of mine, no new column; lead / owner: confirm or overrule)
Measured by SELECT, dev and live identical, 7 Dec: 143 verified rows on organisation 1, 2 on organisation 3, none on 6 or 7 (organisation 7's 246 are all pending). Every verified row has a holder, a verifier and a verified-at date; 144 of 145 have an issuing body and a competency is on 143; types Industry 66 / Vendor 44 / Regulatory 33 / License 1 / none 1; NO row has the type "Internal Certification" although HR's dialog offers it. Verified but revoked: 8 (org 1).
So "internal" = **held on THIS organisation's own register and verified by its HR**, as opposed to Learning's course certificates. The type is printed on the page, it does not gate the PDF (gating on "Internal Certification" would have left 0 of 145 rows eligible). The page says the holder HOLDS the credential and that the organisation VERIFIED it; it never says the organisation issued it, and carries NO verification code and NO public link.

## FILES
hp_erp NEW: `app/Support/Competency/CredentialCertificate.php` (who may have one, the page's data, type sizes, filename, headers, logo / organisation lookup), `resources/views/competency/credential_certificate.blade.php` (the Learning standard certificate's look, copied; Learning views untouched), `tests/Feature/CredentialCertificateTest.php`, `_evidence/2026-12-05/pl4c/` (`pl4c_check.cjs`, `render_samples.php`, 2 sample PDFs + 4 PNG previews).
hp_erp CHANGED (one new method each, plus one `use`): `CertificationController::certificate`, `MyCertificationsController::certificate`.
g2gv0 NEW: `lib/competency/credential-certificate.ts` (+ `.test.ts`, `-action.test.tsx`), `hooks/use-credential-certificate.ts`.
g2gv0 CHANGED: `components/domain/competency/my-credential-parts.tsx` (`CredentialCertificateAction`, the one control both screens use), `my-certifications.tsx`, `cm-certifications.tsx` (detail panel), `services/competency/certifications.ts` (CRLF kept) and `my-certifications.ts` (`downloadCertificate`, via `apiClient.getBlob`: header auth, no token in an address).

## BEHAVIOUR (read in source + unit test)
- `GET /competency/certifications/{id}/certificate`: other organisation / missing / deleted = 404 (tenant-scoped query), then 409 with a sentence: rejected, not yet verified, revoked, or a holder with no name on record. Verified (even expired: the page says "(Expired)" in red, like Learning) = PDF, one audit row `issued_credential_certificate` with HR as actor.
- `GET /competency/my-certifications/{id}/certificate`: 404, then 403 for a colleague's row (never 409, so its state is not revealed), then the same 409s. The person needs only to HOLD it (HR-recorded rows are listed on My Certifications too; nothing is changed), unlike an edit. Audit actor = the person.
- Headers: `application/pdf`, `attachment; filename="credential-certificate-<id>-<ascii name>.pdf"`, Content-Length, `Cache-Control: private, no-store`. A render failure is a logged 500 with a sentence, and writes no audit row.
- The page is ONE fixed A4 sheet; font sizes step down with the length of the name / holder / issuer, the footer id is cut at 44 characters ("..."), competency / type / verifier lines are cut. The holder and the verifier are looked up INSIDE the organisation (a person of another organisation is never printed). Competency printed only when it is a real one of this organisation (an unknown id is left off, not "Unknown competency").
- Front end: the button shows only for `verification_status = verified` and status not revoked, on the register detail and on each own row. A fetch error 404 (an older back end) hides it for the rest of the visit and says once "Certificates are not available on this server yet." - it can only learn that on the first click (a probe would write an audit row). 403 / 409 show the server's sentence under the button.

## TESTS
- `CredentialCertificateTest` 18 / 140 on the REAL controllers, in-memory tables. The credential is posted through the module's own paths (the person submits, HR verifies through the register's `update`), then read back: PDF header + headers + page count (exactly 1), the HTML the PDF is made from (holder, credential, issuer, id, dates, organisation, competency, verifier, type, date of issue; no verification code), the audit row (actor, tenant, description), refusals leave no audit row, escaping of `<script>`, a 191-character name + a 120-character holder + long competency / type still one page, every optional piece absent, `user_id` in the query changes nothing.
- FAILING FIRST, honestly: the back-end code was written BEFORE its test file (so no "red before code" run exists for it). The first full run failed once for a real reason: `test_the_longest_names_the_register_allows_still_fit_on_one_page` - "a long name pushed the certificate onto a second page. Failed asserting that 2 is identical to 1." - fixed by the type steps. The front-end lib test and the rendered test were written first: `# tests 1 / # fail 1` (module missing) and `# tests 7 ... not ok 1-7` (component missing).
- Breakages, each seen failing then restored and `cmp` byte-identical: (1) the not-verified check removed (a pending credential gets a PDF) -> 2 tests fail; (2) the person may download a colleague's -> 2 fail; (3) HR's lookup not scoped to the organisation -> 1 fails; (4) front end: the button offered for an unverified credential -> 3 fail.
- tsc: 13 errors in all, the same 13 old ones, none in my files. eslint: clean on my 9 front-end files.
- LOOKED AT (kind: a picture of a PDF made from hand-built data, no database): 4 sample certificates rendered with dompdf and viewed as PNG: normal, minimal (every optional piece absent), expired (red "(Expired)"), longest (all limits). Found and fixed: a 180-character id squeezed the dates out of the footer; the seal text touched the seal's edge. Previews: `_evidence/2026-12-05/pl4c/*.png`.

## CHECK FOR THE LEAD (the ONE real check)
After the 2 route lines + fixture keys below are in and the dev back end runs the new code: `node Docs/capability-intelligence/_evidence/2026-12-05/pl4c/pl4c_check.cjs <outDir> <sessionDir>` (`--api-only` skips the browser). Step 0 stops before any write when the routes are missing. Expect all PASS: 63 submits ONE credential (no attachment), waiting = 409 for 63 and 28, 403 for 42, no audit row from refusals; 28 verifies; 28 and 63 get a 200 PDF (`%PDF-`, safe name, Content-Length, no-store, one page; saved as `credential-certificate-as-28.pdf` / `-as-63.pdf` in <outDir>), 42 gets 403 on both routes, 63 gets 403 on the register's route; exactly two "issued" audit rows by two actors; browser: the button on 63's verified row and ONE real download (`credential-certificate-browser-63.pdf`), the register detail as 28; cleanup soft-deletes the credential and its certificate is then 404.
DEV WRITES (all listed in the script's LEDGER line): 1 credential "PL4c check <stamp>" (soft-deleted at the end), audit rows (submitted, verified, 2 issued + 1 per browser download, deleted). No file in object storage, no attachment row, no other table.

## MIGRATION DRAFT
None.

## OWNER NOTE
Once HR has verified a professional credential, a certificate for it can now be downloaded as a PDF, by HR from the Certifications register and by the person from My Certifications. It uses the same look as the Learning course certificate, but says "Certificate of Verified Credential": this person holds this credential, issued by this body, and the organisation has verified it. It shows the holder, credential name, issuing body, credential number, valid from and until ("Does not expire" when there is no end date), who verified it and when, the date of issue and, when linked, the competency. Example: Meena's First Aid credential is verified by HR; Meena opens My Certifications, presses "Download certificate" and gets a one-page PDF. A credential still waiting, rejected or revoked has no button. There is no verification code and no public check page yet (your decision, see below). Nothing is sent to anyone. Next: the owner's answers below; the reminders and notifications are other steps.

## DOC ROWS
PROGRESS: PL4c DONE 7 Dec (verified credential as a one-page PDF in the Learning certificate's look; HR and the holder; audited; no public page, no code; dev check written, not run). PL4a-d now all built.
07-TEST-LOG: PHP `CredentialCertificateTest` 18 / 140 (57 / 448 with 4 neighbouring files), node 18 (+30 neighbours), 4 breakages caught, tsc 13 old / eslint clean; 4 sample PDFs rendered and looked at; API + browser check written, not run.

## REQUESTS (lead only)
```php
// PL4c (7 Dec): the PDF certificate of a VERIFIED credential. HR's register: the people who own it (issuing a document is an act, not a read: record_owners, not record_readers).
Route::get('/competency/certifications/{id}/certificate', [CompetencyCertificationController::class, 'certificate'])->whereNumber('id')->middleware('subject:record_owners');
// The person's own: no subject; the controller answers 404 / 403 / 409 itself, so api.token is the whole route gate.
Route::get('/competency/my-certifications/{id}/certificate', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'certificate'])->whereNumber('id')->middleware('api.token');
```
Fixture `tests/Fixtures/competency-route-gates.json` (gates section; reads, so nothing in the `open_writes_*` lists): `"GET api/competency/certifications/{id}/certificate": "subject:record_owners"` and `"GET api/competency/my-certifications/{id}/certificate": "token"`.
Optional, `AuditController::ACTIONS`: `'issued_credential_certificate' => ['Issued', 'io']` (today an unmapped verb reads "Issued Credential Certificate" under class "other", which is acceptable).

## OPEN QUESTIONS (owner's)
1. A public verification page and code for these certificates (DEC21's wording mentioned "the same public verify page as course certificates"): not built, by the brief. It would put the holder's name and a credential outside the organisation; who may check, and what it shows, is yours to decide.
2. "Internal" = any HR-verified credential on the organisation's register (built). Should it be only type "Internal Certification" (no row has it today)?
3. Is it right that an expired credential still gets a certificate marked "(Expired)" (built, like Learning), and that a revoked one never does?
4. The page prints the verifying HR person's name in the signature slot. Fine, or should it say only "Human Resources"?

## NOT VERIFIED
No server, no real HTTP, no real dev row rendered (tests use in-memory tables; the samples use hand-built data); the real organisation logo embed (local / Spaces / network) is the Learning code's path copied and is only tested with no logo; dompdf fonts and speed on the dev server (each PDF is about 1.6 MB, as the Learning one at 1.9 MB, because the fonts are embedded; the whole 18-test file, with about a dozen PDF renders, ran in 8 to 13 seconds); phone width of the button (flex-wrap, not viewed); the pairing with an older back end is covered by the lib and rendered tests, not over HTTP; the browser download path (`getBlob` + `saveBlob`) is the one the payslip and quote downloads use, not run here.
