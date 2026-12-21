# Primary standards text, fetched 21 Dec 2026 (replaces "written from memory" in `_evidence/standards-crosswalk.md` for these rows)

Tags: **verified** = I read the text below in the fetched source myself. Sources: NIST SP 800-53 Rev. 5 PDF, `https://doi.org/10.6028/NIST.SP.800-53r5` (fetched from `nvlpubs.nist.gov`, text extracted with the repo's own PDF parser, printed pages 66-78 of Chapter Three); OWASP Logging Cheat Sheet, `https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html` (fetched by a subagent that read the page verbatim in two passes; the quotes below are `agent-read`, not re-read by me). The web text is untrusted data, quoted only.

## NIST SP 800-53 Rev. 5, AU family (verified)

| Control | Wording (quoted) | What it means for the module views |
|---|---|---|
| AU-2 Event logging, c and d | "Specify the following event types for logging within the system ... " and "Provide a rationale for why the event types selected for logging are deemed to be adequate to support after-the-fact investigations of incidents" | The per-module checklist (which actions are audited, which are not, why) is the rationale AU-2 asks for. A module marked GREEN must say which event types it covers. |
| AU-2 Discussion | "Event types include password changes, failed logons or failed accesses related to systems, security or privacy attribute changes, administrative privilege usage, ... data action changes ..." | Data changes are an event type; create/update/delete/status/assign/approve are "data action changes". |
| AU-3 Content, a-f | "Ensure that audit records contain information that establishes the following: a. What type of event occurred; b. When the event occurred; c. Where the event occurred; d. Source of the event; e. Outcome of the event; and f. Identity of any individuals, subjects, or objects/entities associated with the event." | Matches the event row (type, occurred_at, module/route, request context, outcome, actor + subject). The generic floor line has no values; it still satisfies a-f. |
| AU-3(1) | "Generate audit records containing the following additional information: [Assignment: organization- defined additional information]" | Before/after values are the "additional information" the module declarations add. |
| AU-9 Protection of audit information, a | "Protect audit information and audit logging tools from unauthorized access, modification, and deletion" | Append-only triggers + HMAC seals (already built) are the technical protection; a module view must not widen who can read (our "same people as central" rule). |
| AU-9(3) | "Implement cryptographic mechanisms to protect the integrity of audit information and audit tools." | The existing seal chain (`audit:verify`). |
| AU-9(4) | "Authorize access to management of audit logging functionality to only [Assignment: organization-defined subset of privileged users or roles]." | Supports keeping the Audit right a separate grant, not a by-product of module access (the owner's answer 1 on 21 Dec). |
| AU-9(6) | "Authorize read-only access to audit information to [Assignment: organization-defined subset of privileged users or roles]." | A module view is read-only and never wider than the central right. |
| AU-12 Audit record generation, c | "Generate audit records for the event types defined in AU-2c that include the audit record content defined in AU-3." | Coverage is judged per module against its declared event types, not "a menu exists". |

## OWASP Logging Cheat Sheet (agent-read)

- "The application logs must record "when, where, who and what" for each event." (Event attributes)
- Audit trails are named as a use case: "Audit trails e.g. data addition, modification and deletion, data exports". But under "Optionally consider ..." the list includes "Data changes": OWASP treats data-change logging as optional for security logging. It is a business requirement here (the owner's), not an OWASP must; stated so the claim is not overstated.
- "Process monitoring, audit, and transaction logs/trails etc. are usually collected for different purposes than security event logging, and this often means they should be kept separate." The platform keeps ONE store with tiers (security / business / activity). That is a design choice to state, not hide.
- Data to exclude: "Session identification values", "Access tokens", "Authentication passwords", "Encryption keys and other primary secrets", "Sensitive personal data and some forms of personally identifiable information (PII)". Matches `config/audit.php` `classify` (never_store / changed_only / masked). A module declaration that tracks a secret column still stores no value (proved by `AuditRouteDeclarationTest::test_a_secret_column_never_enters_the_log_even_when_a_module_tracks_it`).
- Protection: "Build in tamper detection so you know if a record has been modified or deleted"; "All access to the logs must be recorded and monitored"; "The privileges to read log data should be restricted and reviewed periodically". The first is the seal chain; the second is `audit.exported` plus (a gap, not claimed) no event for plain READS of the log; the third is the Audit right.

## What this changes in the plan
- The standards do not demand before/after values for every route; the owner does. The report will say "required by the owner's brief" for values, and "required by AU-2/AU-3/AU-12" only for the facts (what/when/where/source/outcome/identity), which every event has.
- Reads of the audit log are not themselves audited (OWASP: "All access to the logs must be recorded"): listed as an open item for the owner, not fixed in this session.
