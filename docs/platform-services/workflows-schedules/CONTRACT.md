# Workflows and Schedules: the contract (Phase 2, written 14 Dec 2026, BEFORE any screen or migration)

Every track (engine, time calculator, front end, integrations) works from this file. A change to it is logged in `00-PROGRESS.md` section 6 first. Tags: **verified** / **read in source** / **inferred** (as in the progress log).

## 0. The idea in four lines

1. A **workflow** is *what happens*: conditions and steps. A **schedule** is *a way to start one* (a trigger), exactly like "someone pressed Run" or "something happened". So there is ONE model: an **automation** (the code word; the screen word is "workflow") with a trigger of kind `manual`, `event` or `schedule`.
2. What today's "Schedules" menu shows is a different thing: the list of the **25 system jobs** the server runs from `routes/console.php`. That stays, as the admin-only **System jobs** tab, with only controls that do something.
3. Time is stored as **UTC instants computed from (rule, IANA zone)**. The clock never compares wall-clock strings.
4. "Ran exactly once" is enforced by **UNIQUE keys in the database**, and "the clock is alive" is a **heartbeat the screen shows**.

## 1. What exists and what changes (summary; the table is in `00-PROGRESS.md` section 4)

| Today | In this build |
|---|---|
| Approval chains (`g2g_platform_workflows`, 8 declared points; live has 3 chains) | Stay. Manager of approvals tab; defects fixed (WS-021 to WS-025). Not re-platformed (Stage B) |
| GTM automations (`gtm_workflows`, 33 triggers, 24 actions) and their runs | Keep executing. A read **adapter** lists them and their runs in the same Workflows and Runs views, with a link to the existing CRM builder |
| 25 system jobs, tenant retime of 2, ledger `g2g_platform_task_runs` | System jobs tab. Honest controls only (WS-010 to WS-012) |
| Department Process, Add Process, Talent, Agentic, Leave twin, Competency approvals | Untouched. Listed in the architecture note as legacy; Stage B |
| Report schedules, calendar recurrence, connector syncs | Untouched. New code uses the shared calculator |
| (nothing) | **The spine**: tables `g2g_automation*`, the `automations:tick` clock job, the registry, the API, the screens |

## 2. Vocabulary

- **Automation** = a definition owned by someone, with a scope, a module, a status and versions.
- **Version** = an immutable published copy. A **run** pins the version it started with, so editing never changes a run in flight.
- **Trigger** = `manual` | `event` (an event type from the event store) | `schedule` (a rule plus a time zone).
- **Run** = one execution. **Step** = one thing a run does. **Provider** = the one class a module writes to say which triggers and actions it offers.
- **Scope** = who the workflow is *about / for*: `personal` | `team` | `department` | `role` | `tenant` (the whole organisation). **Module** is an attribute: `competency | crm | hrms | lms | organization | talent | task`, or `platform` for a cross-module workflow.

## 3. Data model

New tables only (additive, guarded, one migration file each concern). MariaDB 10.1 safe: no JSON type (`LONGTEXT` holding JSON, validated in PHP), no foreign keys, no SKIP LOCKED, no generated columns, no CTE or window functions. Tenant column `sub_institute_id BIGINT UNSIGNED NOT NULL` on every table and in **every** unique index. Raw DDL for `mysql`/`mariadb` with `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`, Blueprint for SQLite (the PHPUnit database). Timestamps are `NULL DEFAULT NULL` (no implicit ON UPDATE on live). Migration file names sort after `2027_01_10_100300_*` (the newest on both hosts) and use a distinctive slot: `2027_01_12_14nnnn_*`. Indexed varchar columns stay at or under 191 characters.

**`g2g_automation`**

| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED AI | PK |
| sub_institute_id | BIGINT UNSIGNED NOT NULL | tenant |
| name | VARCHAR(160) NOT NULL | |
| description | VARCHAR(500) NULL | |
| module | VARCHAR(24) NOT NULL DEFAULT 'platform' | the seven module keys, or `platform` |
| scope_type | VARCHAR(12) NOT NULL DEFAULT 'tenant' | personal, team, department, role, tenant |
| scope_ref | BIGINT UNSIGNED NOT NULL DEFAULT 0 | personal = owner id; team = manager id; department = `hrms_departments.id`; role = `tbluserprofilemaster.id`; tenant = 0 |
| owner_user_id | BIGINT UNSIGNED NOT NULL | who it runs as (section 8) |
| status | VARCHAR(10) NOT NULL DEFAULT 'draft' | draft, active, paused, archived |
| trigger_kind | VARCHAR(10) NOT NULL | manual, event, schedule |
| trigger_event | VARCHAR(96) NULL | the event type when `event` |
| current_version_id | BIGINT UNSIGNED NULL | |
| draft_definition | LONGTEXT NULL | working copy, only while `draft` |
| activated_at | DATETIME(3) NULL | events before this are never acted on (no back-fill) |
| paused_reason | VARCHAR(255) NULL | plain sentence, e.g. "The owner left the organisation" |
| template_key | VARCHAR(64) NULL | which template it came from |
| created_by, updated_by | BIGINT UNSIGNED NULL | |
| created_at, updated_at, deleted_at | TIMESTAMP NULL DEFAULT NULL | soft delete = archive |

Indexes: `(sub_institute_id, status)`, `(sub_institute_id, module)`, `(sub_institute_id, owner_user_id)`, `(trigger_kind, status, trigger_event)`.

**`g2g_automation_version`**: id; sub_institute_id; automation_id; `version_no` INT UNSIGNED; `definition` LONGTEXT (the document of section 4); `summary` VARCHAR(500) (the plain sentence shown in lists); published_by; published_at DATETIME(3). `UNIQUE(sub_institute_id, automation_id, version_no)`.

**`g2g_automation_schedule`**: id; sub_institute_id; automation_id; `rule` VARCHAR(1000) (normalised rule JSON, section 5); `timezone` VARCHAR(64) NOT NULL; `next_fire_at` DATETIME NULL (UTC; NULL = finished); `last_fire_at` DATETIME NULL (UTC); `end_at` DATETIME NULL (UTC); `fired_count` INT UNSIGNED DEFAULT 0; `overlap_policy` VARCHAR(10) DEFAULT 'skip' (skip, queue_one, allow); `misfire_policy` VARCHAR(10) DEFAULT 'fire_once' (fire_once, skip, catch_up); `misfire_grace_min` INT UNSIGNED DEFAULT 60; `active` TINYINT(1) DEFAULT 0 (kept equal to "automation is active", so the due scan is one index). `UNIQUE(sub_institute_id, automation_id)`, `INDEX(active, next_fire_at)`.

**`g2g_automation_run`**: id; sub_institute_id; automation_id; version_id; `trigger_kind` VARCHAR(10); `dedupe_key` VARCHAR(120) NOT NULL; `scheduled_for` DATETIME NULL (UTC); `event_id` BIGINT UNSIGNED NULL; `subject_user_id` BIGINT UNSIGNED NULL (the person the run is about); `requested_by` BIGINT UNSIGNED NULL (a person pressed Run); `run_as_user_id` BIGINT UNSIGNED NOT NULL; `status` VARCHAR(12) (queued, running, waiting, succeeded, failed, cancelled, skipped, missed); `reason` VARCHAR(255) NULL (a plain sentence for skipped, missed, failed); `attempt` INT UNSIGNED DEFAULT 0 (claims); `manual_retries` TINYINT UNSIGNED DEFAULT 0 (cap 5); `not_before` DATETIME NULL; `wake_at` DATETIME NULL; `claimed_by` VARCHAR(120) NULL; `claimed_at` DATETIME(3) NULL; `lease_expires_at` DATETIME NULL; `context` LONGTEXT NULL (facts the run decided on: event payload slice, resolved subject; capped at 16 KB); `summary` VARCHAR(500) NULL ("Told 1 person, created 1 task"); `records_affected` INT UNSIGNED DEFAULT 0; started_at, finished_at DATETIME(3) NULL; created_at, updated_at TIMESTAMP NULL.
**`UNIQUE(sub_institute_id, automation_id, dedupe_key)`**; indexes `(status, not_before)`, `(status, wake_at)`, `(status, lease_expires_at)`, `(sub_institute_id, automation_id, created_at)`, `(sub_institute_id, created_at)`.
`dedupe_key`: `s:<scheduled_for as YYYYMMDDHHMMSS UTC>`, `e:<event_id>`, `m:<client uuid>`.

**`g2g_automation_run_step`**: id; sub_institute_id; run_id; `step_key` VARCHAR(40); `step_type` VARCHAR(48); `position` SMALLINT; `status` VARCHAR(12) (pending, running, waiting (a `wait` step asleep until the run's `wake_at`), succeeded, failed, skipped, retry_wait, cancelled); `attempt` INT DEFAULT 0; `next_attempt_at` DATETIME NULL; `idempotency_key` VARCHAR(64) NOT NULL (sha1 of tenant, automation, run, step); `records_affected` INT UNSIGNED DEFAULT 0; `result` VARCHAR(1000) NULL (what it did, plain words); `error` VARCHAR(500) NULL; started_at, finished_at DATETIME(3) NULL. **`UNIQUE(run_id, step_key)`**, `INDEX(status, next_attempt_at)`.

**`g2g_automation_heartbeat`**: id; `host` VARCHAR(120) UNIQUE; `last_tick_at` DATETIME(3); `last_ok_at` DATETIME(3) NULL; `ticks` BIGINT UNSIGNED; `last_duration_ms` INT UNSIGNED; `last_summary` VARCHAR(500) NULL; `last_error` VARCHAR(500) NULL.

## 4. The definition document (JSON inside `definition` / `draft_definition`)

```json
{
  "trigger":    { "kind": "schedule", "rule": { ...section 5... } },
  "conditions": [ { "field": "days_left", "op": "<=", "value": 30 } ],
  "steps": [
    { "key": "s1", "type": "notify", "when": [], "params": { "to": "owner", "title": "Weekly review", "body": "Time for the team review." } },
    { "key": "s2", "type": "wait",   "params": { "minutes": 1440 } },
    { "key": "s3", "type": "create_task", "params": { "to": "department_head", "title": "Team review", "due_in_days": 3 } },
    { "key": "s4", "type": "lms.enrol_course", "params": { "course_id": 12, "to": "subject" } }
  ],
  "settings": { "retries": 3, "overlap": "skip", "misfire": "fire_once", "misfire_grace_min": 60, "pause_after_failures": 5 }
}
```

- `trigger.kind = event` carries `{ "event": "<type>", "subject": "any" | "self" }`; `manual` carries nothing.
- **Conditions**: a list, all must hold (AND). Operators: `=, !=, >, >=, <, <=, in, not_in, contains, is_empty, is_not_empty`. `field` must be a field the trigger declares (for schedule and manual triggers the fields are `now` and `scheduled_for`). One evaluator, written once, replaces a fourth grammar: it is used only by new automations; GTM and approvals keep theirs.
- **Steps**: at most 12, executed in order. A step may carry `when` (a list like `conditions`): false means the step is `skipped`. This gives conditional logic without a branching graph.
- **Step types in v1**: `notify` (in-app only, never mail), `create_task` (through `App\Services\Tasks\TaskPublisher`, idempotent by key), `wait` (a durable delay: the run goes `waiting` with `wake_at`), and any `<module>.<action>` a provider registers. **`approval` is designed in (a step type and the `waiting` state exist) and implemented last, only if the generic approver inbox question (section 15, O-A) is settled; the Approvals tab remains the approval manager.**
- **Targets** (`to`): `owner`, `subject`, `subject_manager`, `subject_department_head`, `user:<id>`, `role:<role_key>`, `department:<id>`, `team`. Every target must lie inside the automation's scope (section 8) or the step is refused at publish time. A step addressing more than 500 people fails with a plain sentence rather than sending.
- Validation happens in PHP (`DefinitionValidator`) on save: unknown step type, unknown field, a target outside the scope, more than 12 steps, an event type with no emitter in the registry, a schedule whose first fire would be in the past. Errors are field-level sentences the screen shows.

## 5. Schedules: rule, time and the clock

Rule document (the UI writes it, the calculator reads it):

```json
{ "freq": "once|hourly|daily|weekly|monthly|yearly", "interval": 1,
  "byweekday": ["MO","TU"], "bymonthday": [1, 15, -1], "bysetpos": null,
  "month": null, "time": "09:00", "tz": "Asia/Kolkata",
  "start": "2026-12-21", "until": null, "count": null }
```

- `daily|weekly|monthly|yearly`: local wall time `time` in `tz` on the dates the rule selects. `hourly` with interval N means **elapsed hours** from the anchor (`start` + `time`): DST-safe by construction. `once` fires at `start` + `time` and then `next_fire_at` becomes NULL. Monthly selects by `bymonthday` (31 in a short month: that month is skipped, as RFC 5545 does; `-1` is the last day) or by `bysetpos` plus one `byweekday` (first Monday = `1` + `MO`; last Friday = `-1` + `FR`). Minimum granularity is 1 minute of time-of-day; the smallest interval is 1 hour (no per-minute user schedules: a per-minute workflow is a load decision for an operator, not a user).
- **Calculator** (`App\Domain\Automation\Time\ScheduleCalculator`, pure, no database, injectable clock): `next(rule, afterUtc): ?CarbonImmutable` (first instant strictly after), `between(rule, fromUtc, toUtc, limit)`, `upcoming(rule, afterUtc, n)`. It must be **proven against an independent implementation** (section 12).
- **DST** (RFC 5545 section 3.3.5, read verbatim in `_evidence/web-reports/03-scheduling-semantics-primary-docs.md`): a local time that does **not exist** (spring forward) "is interpreted using the UTC offset before the gap", so 02:30 on 2026-03-08 in New York is 07:30 UTC, the same instant as 03:30 after the jump; a local time that occurs **twice** (fall back) "refers to the first occurrence", so the workflow fires **once**. **The RFC contradicts itself** here: section 3.3.10 also says a recurrence instance on a nonexistent local time "MUST be ignored". **We choose to shift, not skip** (3.3.5 and the last sentence of 3.3.10): it keeps every instance and the count intact, a reminder one hour later on the clock is better than none, and it is exactly Python's PEP 495 `fold=0`, which makes the oracle independent AND on the same convention. An invalid DATE (Feb 30, 31 April) IS ignored and not counted (3.3.10, no contradiction). Both DST cases are tested in zones with DST (America/New_York, Europe/London, Australia/Lord_Howe with its 30-minute shift) and in zones without (Asia/Kolkata, Asia/Kathmandu +05:45). The owner is told this choice in the decisions document (D10).
- **Persisted state**: `next_fire_at` (UTC). The tick only asks "which active schedules have `next_fire_at <= now`".
- **Activation never back-fills.** `next_fire_at` is computed from *now*, whatever the start date was.
- **Missed run** (clock was stopped, or the tick was late): a slot at most **5 minutes** late is **on time** and fires under every policy (tick jitter, a held lock). A **late** slot (more than 5 minutes) is handled by the `misfire` setting: `fire_once` (default) fires ONE run for the most recent due slot if it is at most `misfire_grace_min` late (default 60), otherwise records one `missed` run with the reason "The clock was not running from <local time> to <local time>: N runs were missed"; `skip` records `missed` and never fires late; `catch_up` fires one run per missed slot, at most 5 per tick and 24 slots in all, then `missed` for the rest. After handling, `next_fire_at` is the first slot **after now** (for `catch_up`, one slot at a time). A person pressing Run is never "late" (Temporal: "Manual triggers and Backfills are not restricted by the Catchup Window"). **These defaults are stricter than the industry's on purpose** (Quartz fires once now however late; Temporal catches up to a year; Kubernetes has no deadline unless set): a Monday 9:00 reminder arriving on Wednesday is wrong, and this estate has already had a first clock start escalate 37 old approval steps and delete 48 documents at once.
- **Overlap** (the previous run of the same automation is `queued`, `running` or `waiting`): `skip` (default) records a `skipped` run, reason "The previous run was still going"; `queue_one` keeps at most one `queued` behind it; `allow` starts regardless.
- **Order of writes (crash safe, no duplicate, no lost slot):** (1) insert the run with its dedupe key (the UNIQUE index makes a repeat harmless); (2) advance the schedule with a compare-and-set `UPDATE ... SET next_fire_at = :new WHERE id = :id AND next_fire_at = :old`. A crash between the two is repaired by the next tick: the insert is ignored as a duplicate and the advance happens.
- **What the calculator decided where this contract was silent** (T1, 14 Dec 2026; each is pinned by a unit test, and the oracle agrees with them):
  1. A field that does not belong to the frequency (weekdays on a daily rule, a day of the month on a weekly one, a month on a monthly one) is REFUSED with a sentence, not quietly dropped. Only `once` ignores them and stores them empty. A monthly rule that names both days of the month and a weekday is refused even without a position ("never both").
  2. `count` over 10,000 is refused (not clamped). `interval` empty or null means 1. `start` and `until` must be real dates from 1970 to 2999; `time` must be exactly `HH:MM`.
  3. `tz` must be a name PHP lists (`DateTimeZone::listIdentifiers(ALL_WITH_BC)`, case-insensitive, stored in the list's own spelling). That refuses `+05:30` and `Z` but accepts aliases such as `Asia/Calcutta`. A zone newer than the server's time-zone data is refused. The zone picker offers `DateTimeZone::ALL` names.
  4. Validation does NOT reject a rule that can never match (yearly 30 February, monthly 31st every 12 months from February): `next()` returns null and the service says "would never run".
  5. `next()` looks 20 years ahead and no further. `upcoming()` chains `next()` (each step gets its own 20 years, capped at 1,000 dates). `between()` is `(after, to]`, `limit < 1` gives none, default limit 1,000.
  6. `hourly`: the anchor goes through the same gap and overlap policy; `until` is the LOCAL date of each occurrence and filters (it does not stop the walk); `count` counts from the anchor.
  7. Instants are floored to whole seconds: an occurrence at 09:00:00 is not "after" 09:00:00.5.
  8. Sentences name the zone as the IANA name ("(Asia/Kolkata)"); a friendly label ("India") is the screen's job. The start date is shown only for `once`, `hourly` and any rule with an interval of 2 or more (it decides the phase).
  9. Rule errors are keyed by the rule's own field names (`freq`, `interval`, `byweekday`, `bymonthday`, `bysetpos`, `month`, `time`, `tz`, `start`, `until`, `count`); the validator files them as `trigger.rule.<field>`. Each message is one sentence.
- **How the calculator was checked, by something other than its author** (`_evidence/oracle/`): Python `dateutil.rrule` with `zoneinfo` (PEP 495, `fold=0`) computes the expected instants independently. Run 1 (T1, seed 20261214): 6,546 rules, 601,410 occurrences (961 on a local time that did not exist, 943 on one that happened twice), 130,920 `next()` queries, 0 disagreements; a simulated year of 525,600 minute ticks over 12 rules (10,681 fires) equal; 14 deliberately broken copies of the calculator all caught. Run 2 (me, seed 777001, PHP's default zone set to America/Los_Angeles so a hidden dependence on it would show): 2,646 rules, 229,991 occurrences, 52,920 `next()` queries, 30,000 `localToUtc` conversions, 0 disagreements. **Limit of the proof:** it holds against the time-zone data PHP carries (2023.3 here). Python carries 2026.6, and for zones whose rules changed in between (Asia/Almaty, America/Asuncion, ...) a daily 09:00 rule fires an hour off; the oracle reports that separately as TZDATA-DRIFT and never counts it as a logic error. The host's `timezone_version_get()` is part of the clock's health.

## 6. Event triggers

- Intake is a consumer named `automation_runner` on the **existing** delivery ledger (`g2g_event_delivery`, `UNIQUE(event_id, consumer)`): events of a type some active automation listens for, not yet ledgered for this consumer, with `occurred_at >= activated_at` of at least one such automation, oldest first, bounded by the tick budget. For each event and each matching automation (same tenant; scope matches the *subject person*; conditions hold) the run is inserted with `dedupe_key = e:<event_id>` first and the ledger row is written after, so a crash re-reads the event and the UNIQUE key absorbs the repeat.
- **Subject person** comes from the trigger's declared `subject_path` in the registry (for example `payload.user_id`). Scope matching: personal = subject is the owner; team = subject's `tbluser.reporting_manager_id` is the owner; department = subject's `tbluser.department_id` equals `scope_ref`; role = subject's profile equals `scope_ref`; tenant = any (including events with no person). Triggers with no `subject_path` are offered only to `tenant` and `role` scope.
- Events that happened before an automation was activated or while it was paused are never acted on.
- The event bus screen and projectors are not edited. If the Event Bus consumers view cannot show an unknown consumer name, that is a finding and the view is fixed in a separate, small change.

## 7. Execution

- **Tick** `php artisan automations:tick [--max-seconds=50] [--batch=25] [--tenant=ID] [--dry-run]`, registered in `routes/console.php` every minute with `withoutOverlapping(5)` and `onOneServer()`, **foreground** (no `runInBackground()`: on Windows `schedule:finish` never reports, which left 25 of 235 dev ledger rows open) and guarded by `SchedulerGuards::tableIsThere('g2g_automation_run')`. It needs no queue worker. Steps in order: heartbeat start; materialise due schedules; take event triggers; run due work; reap expired leases; (once an hour) prune; heartbeat end.
- **Claiming**: `UPDATE g2g_automation_run SET status='running', claimed_by=?, claimed_at=?, lease_expires_at=now+5min, attempt=attempt+1 WHERE id=? AND status IN ('queued','waiting') AND (not_before IS NULL OR not_before <= now)`; affected rows must be 1. Works on MariaDB 10.1. The lease is refreshed after each step.
- **Reaper**: a `running` run whose lease expired is set back to `queued` (its succeeded steps stay succeeded and are skipped, its in-flight step is retried; steps are idempotent) up to 3 attempts, then `failed`, reason "The worker stopped before finishing".
- **Step execution**: insert the step row (`UNIQUE(run_id, step_key)`); if it exists and `succeeded`, skip; call the provider with `idempotency_key`; record `result`, `records_affected`. A `RetryableActionException`, a deadlock (1213), a lock wait timeout (1205) or a lost connection retries with backoff 2 minutes, 10 minutes, 60 minutes (4 attempts in all); anything else fails the step and the run at once, with the exception's own plain message (never a stack trace). `wait` sets the run `waiting` with `wake_at` and returns.
- **Pre-flight at every claim** (section 8 "run-as"): refuse and record why, never run half.
- **Cancel** (`queued`, `waiting`, `running`): status `cancelled`; the executor re-reads the status before each step. **Retry** (a `failed` run, at most 5 times by hand): re-queue the **same** run, succeeded steps are skipped.
- **Pause on failure** (Temporal's idea): when a run fails and the last `pause_after_failures` runs of that workflow (default 5, 0 = never) all failed, the workflow is set `paused` with `paused_reason` "Paused after 5 failed runs in a row", and its owner and the organisation's administrators get an in-app notice. A workflow that fails every minute is stopped, not left to fail for ever.
- **Limits**: 12 steps, 500 people per step, 100 runs a day per automation, 2,000 runs a day per tenant (config `automation.*`). Over a limit the run is recorded `skipped` with the limit named.
- **Retention**: terminal runs older than `automation.retention_days` (default 365) and their steps are deleted in chunks of 500 per tick; `g2g_automation_version` rows are never deleted.

## 8. Authority (who may do what) and "run-as"

Route gate: the existing group (`AiAuth`, `AiRateLimit:platform`, `AiContextHydrator`) plus `platformright:` with the **action** that matches the verb: `view` for reads, `add` for create, `edit` for update, publish, pause, resume, run and cancel, `delete` for archive (the old Workflow routes use `view` for writes: WS-025; the new ones do not). `platformright:/platform-services/workflow?module={module},<action>|/platform-services/my-workflows,<action>` (the `|` alternative is already supported by the middleware) so a person with only the personal right can reach only the personal endpoints.

| Scope | Who may create, edit, run | The steps may target |
|---|---|---|
| `personal` | the owner themself, with the "My workflows" right (a new hidden menu row `/platform-services/my-workflows`, seeded administrator-only, opted in per role in Role and Permissions) or an administrator | `owner` / `subject` only, and only actions marked `affects: targets` |
| `team` | the manager (`scope_ref` = their id) when their role is `reporting_manager`, `department_head`, `hr_*` or `administrator`, or an administrator | their direct reports (`reporting_manager_id`) and themself |
| `department` | that department's head (`hrms_departments.head_user_id`), `hr_manager`, `hr_executive` or an administrator | people with that `department_id` and the head |
| `role` | administrator, or the holder of the module's Platform Services right | people holding that profile |
| `tenant` | administrator, or the holder of the module's Platform Services right (every module the workflow touches) | anyone in the tenant |

- A workflow that uses several modules needs the right on **each** of them (`module = platform` is shown as "Several modules").
- **Reads** follow the same scope: a personal workflow is visible to its owner and administrators; team to the manager and administrators; department to the department head and HR; role and tenant to anyone who may see that module.
- **Run-as** = `owner_user_id`. At **every claim** the engine re-checks that the owner is still an active member of the tenant (`tbluser.status = 1`, not deleted), still allowed the scope (department still exists with the same head or HR rights; profile still exists) and still holds the module rights. If not: the run is recorded `skipped`, reason "The owner no longer has access", the automation is set `paused` with `paused_reason`, and the organisation's administrators get an in-app notice. `RoleKey` is used for every role comparison, never a raw `role_key` (30 of 42 live profiles have a NULL `role_key`).
- **Tenant isolation**: every query carries `sub_institute_id` from the token scope (`AiRequestScope`), never from input; another tenant's id is a 404.

## 9. Providers (how a module joins)

```php
interface AutomationModuleProvider {
    public function key(): string;                 // 'lms'
    public function label(): string;               // 'Learning'
    /** @return list<TriggerDef> */ public function triggers(): array;  // event type, label, fields, subject_path
    /** @return list<ActionDef> */  public function actions(): array;   // key, label, params schema, affects, run()
}
```

Listed in `config/automation.php` (`providers`). `ActionDef::run(ActionContext $ctx, array $params): ActionResult` must be **idempotent for `$ctx->idempotencyKey`**, must not send mail or SMS, and must return how many records it touched and one plain sentence. Each action declares `affects`: **`targets`** (it acts only on the people its `to` parameter names, which is always limited to the workflow's scope: a notice, a task, an enrolment) or **`records`** (it changes shared records of the module). A personal, team or department workflow may use only `targets` actions; `records` actions need a role or whole-organisation workflow. (This replaces the earlier `self | people | records`: one rule that can be checked on save.) A refusal with a plain sentence is `ActionRefused`; a failure that may pass is `RetryableActionException`; anything else is logged and shown as a generic sentence. v1 providers: `core` (notify, create_task, wait), `lms` (enrol in a course, assign an assessment, only if the existing LMS APIs allow a clean call: Phase 6), `competency` (triggers for gap events), `hrms` (triggers, department-head and manager resolvers), `crm` (read-only catalogue of the 33 GTM triggers, no actions).

## 10. API (all under `/api/platform/automations`, JSON envelope of `PlatformController`: `success`, `message`, `data`, `errors`)

| Method and path | Does |
|---|---|
| `GET /` | paged list; filters `module`, `scope`, `status`, `trigger`, `q`; each row: id, name, module, scope label, owner, status, trigger sentence, last run, next run (UTC and local), 7-day counts, `needs_attention`, `can` {edit, run, pause, archive}. Includes read-only adapter rows for GTM automations when the module is `crm` or central |
| `GET /{id}` | definition, schedule, version history (who, when, summary), next five fire times |
| `POST /` | create a draft (validates) |
| `PUT /{id}` | update a draft, or publish a new version of an active or paused one (validates, snapshots) |
| `POST /{id}/activate` `/pause` `/resume` `/archive` | status changes; activation sets `activated_at` and the schedule's `next_fire_at` from now |
| `POST /{id}/run` | manual run (`Idempotency-Key` header becomes `m:<uuid>`); answers with the run |
| `POST /preview` | validates a definition and answers: the sentence, the next five fire times in the person's zone, for an event trigger the dry-run result on a sample record the person picks; writes nothing |
| `GET /runs` | paged runs, filters `automation_id`, `status`, `source` (`automation` / `gtm` / `system`), `from`, `to` |
| `GET /runs/{id}` | the run with its steps in plain words: why it ran, what it did, what failed, what happens next |
| `POST /runs/{id}/cancel` `/retry` | as section 7 |
| `GET /registry` | the modules, their triggers, fields, actions, parameter schemas, the target list, the zone list |
| `GET /templates` | the shipped templates (section 11) |
| `GET /health` | `{ status: running\|late\|stopped, last_tick_at, seconds_since, hosts: [...], due_now, stuck_runs }` (`running` <= 120 s since the last tick, `late` <= 300 s, else `stopped`) |
| `GET /system-jobs` | the existing `/scheduler/tasks` data, kept as the System jobs tab's source (its fixes are WS-010 to WS-012) |

## 11. Screens (the user's side)

One launcher entry **Workflows** (Schedules folded in; `/platform-services/scheduler` redirects to `/platform-services/workflow?tab=system-jobs`). `?module=<key>` keeps its present meaning (the module-scoped view the module screens already link to).

- **Header strip**: "Clock running, last tick 12 s ago", or a plain warning "The clock is not running: scheduled workflows will not start. Ask the person who looks after the server." (never technical words).
- **Tabs**: Workflows | Approvals | Runs | System jobs (administrators). The CRM view keeps the GTM automations inside Workflows, with their own builder.
- **Workflows**: a table (name, when, status, last run, next run, owner), filters as chips, **New workflow** (primary, the only one). A template gallery first, a blank start second. Row actions: Run now, Pause or Resume, Edit, History, Archive, in a menu.
- **Builder** (drawer): **When** (Manual / Something happens / On a schedule) then **If** (optional) then **Then** (steps) then **Settings** (collapsed: scope, overlap, missed runs, retries) then **Try it** (next five times in the person's own zone; the dry-run for events). A live sentence at the top: "Every Monday at 9:00 AM (India), create a task for the department head."
- **Runs**: day-grouped list; a run drawer in plain words with the steps, what each did, how many records, the failure reason in one sentence, a Retry or Cancel button where allowed.
- **States** every list and drawer must have: loading skeleton, empty (with the one next action), error with retry, and the "clock stopped" state. No toasts that disappear before they are read; inline confirmations.
- **Words**: no "cron", "idempotency", "dedupe", "lease", "payload" on screen. Times are shown in the person's zone with the zone named.
- **Design**: the product's tokens and shared primitives only (`components/ui/*`, `RecordDrawer`, `PageTabs`, `useUrlTab`); Unslop, impeccable and the Vercel guidelines audit are run on the real screens with before and after screenshots.
- **Decentralised**: `components/domain/automation/AutomationsPanel.tsx` takes a `module` prop and is the same list, builder and runs the central page uses; it is placed in Capability Intelligence, LMS, HR and Performance where their integration ships, and renders only what the person's rights allow.

**Templates (v1, each one a published definition with sensible defaults):** `personal.recurring_reminder`, `department.weekly_review`, `hr.new_hire_welcome`, `capability.gap_enrol`, `lms.recurring_assessment`.

## 12. Proof obligations (what each part must show, and who decides)

| Part | Proof | Decided by |
|---|---|---|
| Calculator | thousands of generated rules in five zones, both DST changes of 2026 and 2027, equal to an independent implementation; a simulated year of minute ticks equals the oracle's list | python-dateutil `rrule` plus IANA zones (and PHP `cron-expression` for the cron-expressible rules) |
| Exactly once | 8 parallel `automations:tick` processes on one due schedule on real MariaDB: one run, one side effect; `taskkill /F` mid-step then tick again: no duplicate; the same claim statement on a live scratch table (10.1) | the database's UNIQUE keys and row counts |
| Safeguards bite | mutation script: each safeguard broken one at a time, the suite goes red every time, files restored byte for byte | the test suite |
| No browser needed | a clock process started by the operating system fires a controlled workflow with no browser and no web server running; ledger, heartbeat and run rows show it | the rows |
| Authority | every endpoint against own org, other org, no right, no token; route inventory before and after | the server's refusals |
| Screens | real Chromium with a real login at 1440, 1024 and 390 px; axe-core; `scripts/dead-controls.mjs` | the browser and the scanners |
| Existing engines unchanged | golden-master before and after (GTM run results, approval outcomes), the repo's existing tests for touched areas | the old tests and the stored results |

## 13. Ownership of files (disjoint; the tracks)

- **Me (engine core)**: `database/migrations/2027_01_12_14*`, `app/Domain/Automation/{Model,Engine,Intake,Registry,Policy,Support}/**`, `app/Http/Controllers/Platform/Automation*Controller.php`, `app/Console/Commands/AutomationsTick.php`, `config/automation.php`, the route and console edits, their tests.
- **T1 agent**: `app/Domain/Automation/Time/**`, `tests/Unit/Automation/Time/**`, `Docs/platform-services/workflows-schedules/_evidence/oracle/**`.
- **T3 agent**: fixes in `app/Http/Controllers/Platform/{SchedulerController,WorkflowController}.php`, `app/Services/Platform/{ApprovalEngine,WorkflowChainSelector,TenantTaskSchedule,ScheduleReader}.php` and their new tests (names prefixed `WsFix`).
- **T2 agent**: g2gv0 `app/platform-services/workflow/_automations/**`, `lib/automation/**`, `services/platform/automations.ts`, `components/domain/automation/**`, and their tests.
- **Me, last**: shared edits (`registry.ts`, the launcher visibility switch, `workflow-tabs.ts`, `page.tsx` of the workflow route, the scheduler route redirect).
- Nobody edits: anything the other sessions have modified (listed in `00-PROGRESS.md` section 0), `ReactEvents.php`, `EventCatalogue.php`, `AuditLogProjector.php`, `RequirePlatformRight.php`.

## 14. Rollout order (DB-RULES)

1. Migration files and models on dev, one file at a time (`--path=`), `SHOW CREATE TABLE` saved. 2. Tests green. 3. Live, with the owner's standing word for this work (14 Dec 2026): a `zz_probe_` scratch table first, then the real file with `--database=live --path=`, `SHOW CREATE TABLE` compared with dev, one `DB-CHANGELOG.md` row each. 4. The menu row for `/platform-services/my-workflows` and its administrator-only grant, with a before-image and an undo, by a guarded command. 5. The clock: the runbook for the server administrator and the heartbeat check.

## 15. Open questions that do not block the start

- **O-A** Is there a generic "approvals waiting for me" inbox? If not, the `approval` step type stays designed-in but not shipped, and the owner is told in plain words.
  **Answered 15 Dec 2026 (the owner: "okk banavi de"):** there is none, so one is built, as an ADDITION: section 16.
- **O-B** Can the Event Bus consumers view show the new consumer name `automation_runner`? Tested at Phase 3; if not, a small fix.
- **O-C** Which LMS call enrols a person in a course cleanly and idempotently, and which assigns an assessment? Read in Phase 6 before promising `lms.assign_assessment`.
- **O-D** Who installs the one-minute `schedule:run` on live (needs server access)? Runbook plus heartbeat either way.

## 16. The approval step and the inbox (Stage B, step S1; 15 Dec 2026)

A workflow can ASK a person, or anyone holding a role, to decide before it carries on. Nothing old is edited and no table is added.

- **The step** `approval` (declared in `CoreProvider`, handled by `RunExecutor` like `wait`). Parameters: `to` (who decides: `user:<id>`, `role:<key>`, `subject_manager`, `subject_department_head`; a group, `owner` and `subject` are refused), `title` (what they are asked, 160), `body` (details, 1,000), `remind_after_hours` (0 to 720; 0 = none), `require_comment` (a reason is needed to reject). Core steps belong to no module, so any scope that may reach those people may use it.
- **Where the question lives:** ONE row of the old approval engine's table `g2g_platform_approval_steps`, subject type `automation_step`, subject id = the engine's own run-step id, flow key `automation.approval`. So two approval steps in one run cannot collide, the decision is `ApprovalEngine::recordDecision` unchanged (its compare-and-set claim, its conflict answer), and `approvals:escalate` already sweeps these rows for the reminder. Only `ApprovalEngine` reads that table (SB-B, read in source).
- **The run:** opens the question, tells the people asked (an in-app notice, recorded once per step so a repeat tells nobody twice), sets the step `waiting` and sleeps for `approval.poll_minutes` (10). A decision sets the run's `wake_at` to now, so it carries on within the minute; the look every 10 minutes exists only for what nothing wakes (a reminder the sweep stamped, a question withdrawn). **Approved:** the step is done and the run carries on. **Rejected or sent back:** the step is done ("Rejected by X: reason. The workflow stopped here.") and the run ENDS as done; a "no" is an answer, not an error, so five rejections cannot pause the workflow the way five failures do. **Nobody can be asked** (nobody holds the role): the run fails in plain words and no question is left open.
- **Cancelling a run or archiving a workflow withdraws its open questions** (status `skipped`), so nobody is asked to decide what no longer exists.
- **The inbox** `GET /api/platform/automations/inbox` and `POST /api/platform/automations/approvals/{id}/decide` (`decision` = `approved` or `rejected`, optional `comment`, at most 255). Two layers, tested separately: the DOOR is the right to open "My approvals" (menu row `/platform-services/my-approvals`; view reads, edit answers; Administrators by default, other roles by an administrator in Role and Permissions), and the LOCK is per question, by `ApprovalEngine::roleMayDecide` unchanged (an administrator always may; a named person only that person; a role, anyone holding it; an escalated question also the role it was passed to). A question that is not the caller's, or belongs to another organisation, is **not found (404)**, never forbidden. A second answer is 409; a rejection without a reason the question asked for, or a word other than approve or reject, is 422.
- **The older engines' pending items are in the same list (S6-lite, 15 Dec late night; `00-PROGRESS.md` 14.13), read only.** `GET .../inbox` returns `items` (each with `key` = `wf:`/`leave:`/`point:` + id, unique on the page; `kind` = `workflow`/`approval`/`leave`; `can_answer`; `open_url`), `total`, `zone`, `now` and `older_unavailable`. Only `kind: workflow` has `can_answer: true`; the decide route refuses (404) any other row, so the old engines' own decision paths are the only way to decide an older item and nothing of theirs changed. The workflows' questions take the page's 200 places first, the older items fill the rest, the whole list is oldest first. Which older rows are the caller's is each old engine's OWN rule, called not copied (`ApprovalEngine::roleMayDecide`, `LeaveApprovalWorkflow::roleMayDecide`); leave and attendance corrections are also behind the leave module's gate (`approve_leave`, the role's scope, never the caller's own request) by USING its trait (`LeaveDecisionAuthority`). If the older engines cannot be read the answer carries `older_unavailable: true` and the page says so; it never serves a silently partial list as a complete one.
- **What is NOT done in S1:** a decision about leave's 38 stuck steps (they are LISTED, nothing about them was changed); remind and escalate for the OLD domains still write no notice (that is their behaviour today and is not changed here); a workflow cannot send a question back for changes (`sent_back` exists in the old engine and is not offered); an approval step has NO deadline: a question can wait for ever (the 30-day limit belongs to the `wait` step, not to this one), and the only nudge is the reminder. A deadline that ends the run ("if nobody answers in N days, stop") is a decision for the owner and is not built.
