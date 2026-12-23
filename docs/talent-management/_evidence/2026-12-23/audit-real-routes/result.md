# The typed Audit events of the ten Talent routes, on the REAL routes of the local clone (23 Dec 2026) [verified]

**What this is.** The unit tests of the AU track run the floor by hand on in-memory sqlite. This run is the other half: the real HTTP stack (middleware, real tokens, the real controllers) of the local clone (a copy of dev: MariaDB 10.4 at 127.0.0.1:3307, backend `php -S` on 127.0.0.1:8000), as the Admin (user 28, tenant 6) and the Employee (user 63). Script: `docs/talent-management/_evidence/e2e/audit_real_routes.py`; what the Audit store held afterwards: `events-written.txt` (the output of `audit_events_since.php`).

**Safety.** The e-mail gate of the clone was closed (`outbound_email_enabled = 0`) and the safety floor enforcing, so the one bulk e-mail step could send nothing. Candidates are the clone's synthetic `.invalid` ones. No password and no token is written anywhere; the 3-hour local tokens are deleted afterwards.

## The 18 steps and what the Audit log did

| # | Step | Answer | Audit event written |
|---|---|---|---|
| 1 | create a template (letter text carries the sentinel `SECRET-LETTER-TEXT-AUDIT-1`) | 201 | `recruitment.offer_template_created`: title, status "Active", letter text "changed" (no value) |
| 2 | rename it and change the letter text | 200 | `offer_template_updated`: title old to new, letter text hidden |
| 3 | change ONLY the order in the list | 200 | `offer_template_updated`: order 0 to 7 (an order-only change is not lost) |
| 4 | save the same title again | 200 | **none** (nothing the log tracks changed) |
| 5 | archive | 200 | `offer_template_archived`: Active to Archived |
| 6 | archive again | 200 | **none** |
| 7 | restore | 200 | `offer_template_restored`: Archived to Active |
| 8 | preview a letter (sentinel `...-PREVIEW`) | 200 | **none** (writes nothing, not declared) |
| 9 | assign a recruiter to 2 candidates | 200 | `applications_recruiter_assigned`: "(recruiter <name of the recruiter>: 2 candidates)" |
| 10 | remove the recruiter again | 200 | `applications_recruiter_assigned`: "(recruiter removed: 2 candidates)" |
| 11 | add a tag (sentinel `Sentinel-Audit-Tag`) to 2 candidates | 200 | `applications_tags_changed`: "(2 candidates: adding 1 tag)" |
| 12 | remove that tag again | 200 | `applications_tags_changed`: "(2 candidates: removing 1 tag)" |
| 13 | e-mail 1 candidate (gate closed; subject carries an address; body carries `SECRET-MESSAGE-BODY-AUDIT-2`) | 200 "nothing was sent" | `applications_bulk_emailed`: `(subject "E2E audit check, write to (address left out)": nothing sent, the organisation's e-mail is switched off)` |
| 14 | the same batch again | 200 "had already been processed" | **none** (answered from its record) |
| 15 | Employee completes their own onboarding task | 200 | `onboarding.task_completed_by_employee`: the task named, status Pending to Completed, completed at |
| 16 | press it again | 200 | **none** |
| 17 | Employee submits a resignation (notes carry `SECRET-RESIGN-NOTES-AUDIT-3`) | 201 | `offboarding.resignation_submitted_by_employee`: last working day and reason only |
| 18 | Employee withdraws it | 200 | `offboarding.resignation_withdrawn_by_employee`: who and when |

**13 events, exactly the ones expected. 0 generic `http.change` lines among them** (each route writes its typed event INSTEAD of the generic line). The scan of everything stored (event rows, the change rows, the handed facts) for the five sentinel texts and for the address and name of both candidates found **0 leaks**.

## The hand-over (new this afternoon, my own addition on top of the AU track)
The three bulk routes now hand the floor one plain phrase and counts (`audit.floor.with`: `detail`, `candidates`, `skipped`, `sent`, `not_sent`, `failed`): see steps 9-13. The recruiter is named (an employee of the same organisation, as the actor is); no candidate, no tag name, no message text, no address (an address typed into the subject line is replaced by "(address left out)"). 13 tests in `tests/Feature/Talent/BulkAuditHandOverTest.php`; 16 valid mutants all killed (`_evidence/2026-12-23/mutants/bulk-audit-handover.log`).

## What it also showed
- The withdrawal (step 18) was filed with no record id: the answer of the withdraw route carried no other case. The rare case the AU track noted (a withdrawal filed under an OLDER closed case that is still on the person's page) did not occur here although the person has an older cancelled case; it depends on the answer and a declaration cannot prevent it. Words, person and time are right either way. **Seen, not fixed.**
- `html_content NULL -> NULL` appears as a change row on create and update: the letter text is listed as "changed", never shown.

## The clone was put back
`audit_check_cleanup.php` (dry run first, then `--apply`, one transaction, readback): the template, the completed task (back to pending, `completed_at` and `updated_by` cleared), its activity line, the resignation case and the one closed-gate message row were removed; the recruiter of both candidates is NULL again, the tag rows are net zero. The only rows left from this run are the 13 audit events and their 12 change rows (an audit store is never edited; they are the evidence). Row counts of every other table checked equal to the count taken before the run.
