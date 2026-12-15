# P1-B swallowed failures: what `storage/logs` shows

Read only. Script: `P1B_logscan.py` (streams the file once; prints counts and masked message templates, no raw lines). Summary JSON: `P1B_logscan_summary.json`. No personal data is pasted here: digits and quoted values are masked.

## Which log files exist (verified)

| file | size | content |
|---|---|---|
| `storage/logs/laravel.log` | 1,222,664,247 bytes, 6,568,570 lines, **98,595 entries** (the rest is stack trace) | **first entry 2026-11-25 12:20:22, last entry 2026-12-14 12:36:08**. Levels: INFO 11,427, ERROR 76,986, WARNING 8,100, NOTICE 2,070, EMERGENCY 12. Nothing older exists. |
| `storage/logs/legacy-route-hits-2026-12-08.log` | 696 bytes, 8 lines | route-hit notes, not audit |
| `storage/logs/zzserve.log` | 0 bytes | empty |

Days with any entry: 25, 26, 27, 30 Nov; 1, 2, 3, 4, 5, 7, 8, 9, 10, 11, 14 Dec (no entries on 28 Nov, 6 Dec, 12-13 Dec).

## The headline: this log cannot be used as a loss meter

1. **It is shared by the real dev app and by every PHPUnit run.** Of 5,739 entries that mention the event or audit machinery (not counting the `task.audit` info lines), **5,652 (98.5%) came from the in-memory sqlite test database** (`Connection: sqlite, Database: :memory:`), 20 from the real dev MySQL, 61 carry no connection tag, 4 from `live`, 2 from `db3` (all six remote entries are SELECTs of other sessions' measurement scripts, "Unknown column"; none is a write).
2. **Four swallowing catches leave no trace at all** (see below), and `LmsAudit` returns without a word when the tenant is 0 (`app/Services/Lms/LmsAudit.php:26-28`).
3. The log starts on 25 Nov and is the dev machine's. **I could not see the production or db3 application logs** (not on this PC): the real loss rate of production is unknown.

## Entries per day, keyword matches only (verified)

| day | all matches | sqlite test runs | dev mysql | no tag | remote |
|---|---|---|---|---|---|
| 25 Nov | 34 | 34 | 0 | 0 | 0 |
| 26 Nov | 134 | 134 | 0 | 0 | 0 |
| 27 Nov | 1,066 | 1,066 | 0 | 0 | 0 |
| 30 Nov | 239 | 239 | 0 | 0 | 0 |
| 1 Dec | 7 | 6 | 1 | 0 | 0 |
| 2 Dec | 68 | 59 | 0 | 8 | 1 (db3) |
| 5 Dec | 45 | 31 | **14** | 0 | 0 |
| 7 Dec | 107 | 97 | **5** | 5 | 0 |
| 8 Dec | 188 | 175 | 0 | 13 | 0 |
| 9 Dec | 3,475 | 3,458 | 0 | 14 | 3 (live) |
| 10 Dec | 3 | 3 | 0 | 0 | 0 |
| 11 Dec | 11 | 11 | 0 | 0 | 0 |
| 14 Dec | 362 | 339 | 0 | 21 | 2 |

The `task.audit` INFO line that `TaskAuditService` writes beside every task event (`TaskAuditService.php:131-136`): 1,350 lines in total (25 Nov 2, 30 Nov 16, 7 Dec 105, 8 Dec 809, 9 Dec 293, 11 Dec 48, 14 Dec 77). It is a second, unstructured trail in a rotating log.

## Real failures on the dev database (verified, masked)

| count | when | message template | what it is |
|---|---|---|---|
| 14 | 5 Dec 11:34 to 12:32 | `SQLSTATE[22001] String data, right truncated: 1406 Data too long for column 'changes'` on `insert into s_compe...` | **the competency activity log's `changes` column is `varchar(50)`**; dev (strict) refused the field-by-field diff. The code comment at `CompetencyLibraryCrudController.php:790-791` says the same: every one of 612 stored values is cut at 50 characters, and "the catch below would swallow it". The fix there writes the diff to `description` instead. |
| 5 | 7 Dec 11:59 to 12:01 | `WARNING task.audit_event_failed ... Duplicate entry ... for key 'uq_event_idem'` (mysql) | a repeated approval key refused by the unique index; `TaskAuditService.php:104-129` swallows it with a warning (the intended behaviour of the idempotency key) |
| 1 | 1 Dec | `Data too long for column 'kind'` on `insert into geo_sta...` | not audit |
| 32 | 2, 8, 9, 14 Dec (8 each, no tag) | `WARNING GTM event type is not registered in GtmEvents/EventCatalogue` | `GtmAudit.php:31-33`: event types missing from the catalogue (the lead's AU-007) |

## What the test noise says (still useful: it shows which writers fail when a table or column is missing)

Top masked templates from the sqlite runs: `course.version_published not recorded` (no such table `g2g_audit_log`) 2,509; `Event reaction failed` / `no such column: attempts` on `g2g_event_delivery` 609; "A product change was saved but its audit line could not be written" 1,034 in total over 6 product event types (`ProductWriteAudit`/`ProductChangeEvents`, which swallow); `no such table: g2g_event` on the recorder insert 169; CRM history `no such function: CONCAT` 128; `no such table: s_competency_activity_log` 118; `GTM audit event not recorded` 116; `assessment missing notice not recorded` 54; `course.lessons_completed not recorded` 54; `course.completed not recorded` with a UNIQUE failure on `g2g_event` 27; "The product merge audit event could not be recorded. The merge itself is done" 12. These prove the swallow pattern ("saved, audit line lost, warning only") is in force across Product, LMS, GTM, Competency.

## Silent swallows (read in source)

- `Api/LmsGovernanceController.php:277-282` (`// swallowed, as before`), `Platform/SchedulerController.php:300`, `libraries/jobroletexonomycontroller.php:172`, `lms_course_enroll/LmsCourseEnrollController.php:614`: empty or non-logging catches around a recorder call.
- `Api/Crm/CrmWhatsappController.php:70,165`: the `crm_sms_log` insert has an empty catch.
- Logged swallows: `GtmAudit` (warning), `TaskAuditService` (warning), `Automation Audit` (warning, but a unique-key repeat is dropped silently by design, `Audit.php:39-41`), `LmsAudit` (`report()`), `AiAuditLogger` (falls back to an INFO line, `:142-145`), `PayrollController.php:3622-3625` (warning).

## Not done

- No search of the production or db3 logs (not accessible from here).
- I counted only header lines of the log; a failure written without one of my keywords (for example a bare `Log::warning('something')`) is not counted.
- No per-event-id comparison between `g2g_event` and `g2g_audit_log` (that is P1-A's database work).
