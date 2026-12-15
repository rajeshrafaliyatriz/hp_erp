# Audit Log: the contract (back end and front end both build from this file)

Written 14 Dec 2026 after Phase 1 leads and before the build. A change to it is logged in `00-PROGRESS.md` section 5 first. Decisions marked **default taken** are the owner's to overturn (`00-PROGRESS.md` section 0).

## 1. The idea in five lines

1. `g2g_event` stays THE append-only record (`docs/phase3/05-data-flow-contracts.md` section 1). Nothing is added beside it: no second store, no second writer.
2. At the moment an event is written, the facts a person needs are written WITH it (who, in words; which record, in words; which module; one sentence; the changed fields with before and after). A rename or a delete of the record later cannot change what history says. Old events (written before this) have no such facts: they are shown as they are, marked "details not recorded", never invented.
3. Every one of the existing writers (about 115 call sites) gets the readable facts for free, because the enrichment lives in `EventRecorder::record()`. A module that wants before/after values adds ONE catalogue entry and ONE `Audit::event(...)->write()` call.
4. The screen reads `g2g_event` directly, so it cannot lag (the old screen read a copy that only fills when a scheduled job runs, and no scheduler is confirmed to run).
5. One API serves the central screen, the "history" of one record inside any module, and "my activity". They differ only in WHO may see WHICH rows (section 5).

## 2. Data (migration `2027_01_15_090000_extend_g2g_event_for_audit`)

New NULLable columns on `g2g_event`: `module, sub_module, tier (security|business|activity), outcome (success|failure|denied), actor_kind (user|delegate|system|workflow|schedule|import|api), actor_label, acting_for_label, subject_label, subject_user_id, subject_department_id, summary, data_quality (full|partial|legacy)`. New child table `g2g_audit_change` (one row per changed field: key, label, type, kind (added|changed|removed|status|relationship|assignment), classification (full|masked|changed_only|never_store), raw and display values). `acting_for_id` (already there) is the real human behind a delegate. Request facts (ip, user agent, route, method, request id) go in the existing `metadata` JSON under `ctx`.

## 3. The write path

`Audit::event('type')->tenant($t)->actor($uid)->subject('entity_type', $id, $labelOrNull)->subjectUser($uid)->change($before, $after)->with([...])->idempotency($key)->write()`

- The type MUST be in `app/Domain/Audit/Catalogue/*.php` (a PHPUnit test scans the code for `Audit::event('...')` literals).
- Call it INSIDE the business transaction and do not wrap it in a try/catch: a rollback then leaves no audit row. A failed or refused action is written AFTER the rollback with `->failed($reason)` or `->denied($reason)`.
- Fail closed (**default taken**): types matching `config('audit.fail_closed')` (rights, roles, user create/delete) throw if they cannot be written. Every other type fails open: logged, counted, spooled to `storage/app/audit-spool/`, and the action goes on.
- A duplicate idempotency key resolves to "already recorded" and returns the existing id. It never throws inside a business transaction.
- `EventRecorder::record()`'s signature is UNCHANGED (a test double extends it). Staged facts travel in `AuditFacts`.

## 4. The read API (all JSON `{status:1, data:{...}}`; errors `{status:0, message}` with 401/403/404/422)

Base `/api/audit`. Times are ISO-8601 UTC (`2026-12-14T11:50:11.123Z`); the screen shows them in the viewer's zone (`Asia/Kolkata` default) and groups by that day.

| Route | Who | What |
|---|---|---|
| `GET /events` | `api.token` + `platformright:/settings?s=audit,view` | the central list |
| `GET /events/{id}` | same | one event with its changes (`technical` only for the full tier) |
| `GET /facets` | same | `{modules:[{key,name}], actions:[{type,label,module}], outcomes:[...], tiers:[...]}` for the filters |
| `GET /history` | `api.token` + the subject guard | the history of ONE record: `?subject_type=employee&subject_id=123` |
| `GET /history/{id}` | same, plus the same `subject_type` and `subject_id` | one event of that record's history, with its changes (the event must belong to that record) |
| `GET /mine` | `api.token` | my activity: events I did or events about me. Takes no subject: it cannot be made to return anyone else's |
| `GET /mine/{id}` | `api.token` | one event of my activity, with its changes. Needs no Audit right |
| `GET /export` | same as `/events` AND the full tier | CSV, at most `config('audit.export_max_rows')`; writes an `audit.exported` event |
| `GET /health` | same as `/events` | `{facts_installed, last_event_at, events_24h, unsealed, last_seal_at, last_verify:{at,ok}|null, spool_depth, write_failures_24h}` |

`/events` and `/mine` query parameters (all optional): `from`, `to` (`YYYY-MM-DD`, days in the display zone), `module` (key), `action` (event type), `person_id` (the actor OR the person the event is about), `actor_id`, `subject_user_id`, `q` (words in names and the sentence), `mode` (`manual` = a person did it, `automatic` = the system, a workflow, a schedule or an API), `outcome`, `tier`, `cursor` (opaque, from the previous page), `limit` (default 50, at most 100). Order: newest first by `occurred_at`, then `id`. NO total count (it would scan the table on every call): the response has `next_cursor` (null at the end).

Entry (list and detail):

```json
{ "id": 912, "occurred_at": "2026-12-14T11:50:11.123Z",
  "module": {"key": "rbac", "name": "Roles and Permissions"}, "sub_module": "Role assignment",
  "tier": "security", "outcome": "success", "data_quality": "full",
  "action": {"type": "role.assigned", "label": "Role assigned"},
  "actor": {"id": 145, "name": "Milan Baldaniya", "kind": "user", "acting_for": null},
  "subject": {"type": "employee", "id": 77, "name": "Asha Patel"},
  "summary": "Milan Baldaniya changed the role of Asha Patel from Employee to Department Administrator",
  "change_count": 1 }
```

Detail adds `"changes": [{"field":"role_id","label":"Role","kind":"assignment","type":"reference","classification":"full","before":"Employee","after":"Department Administrator"}]` (display values only; a hidden value is `null` with `classification` `changed_only` or `never_store`, and the screen says "changed, value hidden"), and for the full tier `"technical": {"event_uuid","type","entity_type","entity_id","correlation_id","ip","user_agent","route","method","request_id","before_raw","after_raw"}` (else `null`). `data_quality` `partial` = a readable sentence but no before/after recorded; `legacy` = copied from an older trail. The screen says "details not recorded" for both, and never shows a guessed value.

## 5. Who sees what (`visibleTo`; one scope shared by every endpoint)

Tenant first, always (the token decides the tenant; a request value is ignored). Then the tier, resolved through `RoleKey` (never `role_key` raw: most live profiles have it NULL):

- **full** (administrator, auditor): every event of the organisation, and the technical details.
- **scoped** (any other person who was given the Audit right in Roles and Permissions): events of the modules whose menu they may view, and events about other people only if their role is in `SubjectAuthority::HR_ELEVATED`; always their own.
- **history** of a record: allowed when the viewer may read that record (people: themselves, or `HR_ELEVATED`/`PEOPLE_MANAGERS`; roles: the full tier). The history of a record they may not read answers 404, like the record itself.
- **mine**: `actor_id = me OR subject_user_id = me`. Nothing else.

## 6. The screen (front end; Next.js in `g2gv0`, branch `milan1`)

- New route `/platform-services/audit-log`. Platform Services → Audit Log opens it (launcher entry in `packages/platform-services-core/src/registry.ts`, gated by the same `access.audit`). The Settings "Audit" section becomes a pointer to it.
- Tabs: **Audit log** (central), **My activity**, **Pipeline** (administrators only: embeds the existing event-bus console; the separate "Activity feed" tile goes, its functions stay).
- Central list: grouped by day; columns when, who, what happened (the sentence), module, outcome. NO raw ids anywhere in the list. A row opens a drawer: the sentence, who and for whom, when (exact), module, outcome, then a before/after table (kinds: added, changed, removed, status, relationship, assignment; hidden values say so), then "Technical details" (full tier only, collapsed).
- Filters: date range, module, action, person, manual or automatic, outcome, search box; active-filter chips; Reset. "Show more" (cursor), no page numbers. Export button (full tier).
- `AuditTimeline` (reusable): `<AuditTimeline subjectType="employee" subjectId={77} />` lists the history of one record using `/history`, with the same row and drawer.
- Design: the repo's tokens (`docs/frontend/design-tokens.md`, `app/globals.css`), `components/ui/*` untouched, and the `unslop` checklist (4px spacing scale, one accent, no gradients, no emoji, no glow, tabular numbers, no uppercase tracked labels).

## 7. Integrity (**default taken**; proof of the triggers needs a private MariaDB)

- `audit:guards` prints (dry run) or installs (`--apply`) BEFORE UPDATE / BEFORE DELETE triggers on `g2g_event` and `g2g_audit_change` that SIGNAL an error. They are NEVER installed on the shared dev database (other sessions' cleanup scripts delete their test events).
- `audit:seal` writes sealed batches (an HMAC over the exact stored rows, chained to the previous seal) into `g2g_audit_seal`; `audit:verify` recomputes them. Sealing is not part of the write path (no lock, no clock needed for correctness); "N events not yet sealed" is shown on the health panel. The HMAC key is `AUDIT_HMAC_KEY` in the environment; anchoring the newest seal where the application cannot write is an owner step.
- Retention: nothing is deleted by this system (**default taken**). `audit:retention` only reports.

## 8. Ownership while building (disjoint)

- Back end (me): `app/Domain/Audit/**`, `app/Http/Controllers/Api/Audit/**`, `routes/audit.php`, `config/audit.php`, migrations `2027_01_15_*`, `app/Console/Commands/Audit*.php`, `tests/Unit/Audit/**`, and small hooks in `app/Services/Events/EventRecorder.php` and the last line of `routes/api.php`.
- Front end (the front-end track): `g2gv0/app/platform-services/audit-log/**`, `g2gv0/components/domain/audit/**`, `g2gv0/services/audit/**`, `g2gv0/lib/audit/**`, and three small edits: `components/settings/sections/audit-section.tsx`, `packages/platform-services-core/src/registry.ts`, `app/platform-services/event-bus/page.tsx` (a redirect). Nothing else in `g2gv0`.
- Frozen (other sessions): see `00-PROGRESS.md` section 0.

## 9. The coverage floor and the legacy trails (added 15 Dec 2026)

**The floor** (`App\Domain\Audit\Floor\ChangeFloor`, global terminable middleware `AuditChangeFloor`, registered in `bootstrap/app.php`). After the response is sent, a successful (2xx) POST/PUT/PATCH/DELETE that carries a token and wrote **no event of its own** gets ONE event `http.change` (tier `activity`, `data_quality` `partial`): actor and organisation from the token, module from the controller namespace (`config('audit.floor.modules')`, else the first path segment), the action in words from the controller and method names ("Update status", "Create lead"), the record id from the first numeric route parameter, and the route pattern and HTTP verb in `with`. Never request bodies. It stays silent for: a failed or refused request, a read, a POST that only reads (action name starts with a verb in `config('audit.floor.read_verbs')`, or the path matches `skip_paths`), a request with no valid token, and any request during which `AuditEnrichment` already wrote an event (`AuditContext::recordedThisRequest()`). A failure to write it is fail-open (spool) and never reaches the caller. `AUDIT_FLOOR=off` switches it off; it defaults to off while `APP_ENV=testing` so that older tests that count events exactly are unaffected.

What the floor does NOT do: it has no before/after values; it does not see changes made without an HTTP request (artisan, queue, scheduler), requests with no token (the older Blade pages that authenticate by session, and the anonymous public forms), or two changes inside one request (one line per request). It is a floor under the modules, not a substitute for `Audit::event` in them.

**Fail-closed list (`config('audit.fail_closed')`)** now also holds `employee.role_changed` (AU-012): if the audit row cannot be written, the role change is rolled back with it.

**The two older readers (AU-016)**: `GET /api/talent/admin/audit-logs` applies `Visibility::scope(... 'central')` (the same scope as the central list; its filter option lists too), and `GET /api/performance/activity[/filters]` shows the whole organisation only to `SubjectAuthority::RECORD_READERS`; anybody else sees what they did and what happened on their own review.

**Legacy trails** (`g2g_audit_legacy`, command `audit:backfill`, see `_evidence/backfill/B2-REPORT.md`): the old competency, performance and onboarding trails are COPIED (never moved, never into `g2g_event`) into a provenance-marked table that the audit API reads together with the event store; legacy rows have `data_quality` `legacy` and ids `1000000000000 + legacy id`.
