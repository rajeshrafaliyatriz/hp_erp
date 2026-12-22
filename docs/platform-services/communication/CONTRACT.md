# Communication: the contract (Phase 2, written 14 Dec 2026, BEFORE any screen or migration)

Every track (pure domain T1, back-end glue, front end T2) works from this file. A change to it is logged in `00-PROGRESS.md` section 6a first. Tags: **verified** / **read in source** / **inferred**. It binds the approved plan (`PLAN-APPROVED-2026-12-14.md`) to the code as measured on 14 Dec; where they differ, `00-PROGRESS.md` section 6a says so.

## 0. The idea in six lines

1. **One ledger.** Every message to one person on one channel is one row (`g2g_comm_message`); every status change is an append-only event row (`g2g_comm_event`).
2. **One resolver.** A pure function answers "may this go, through which account, under which rules, and why". The engine and the screen call the same function.
3. **One door for new sends** (`Communicator::send`); **the old doors are covered by a seam under them** (Laravel's mail events, wrappers on the SMS and WhatsApp gateways). Existing call sites are not rewritten.
4. **Honest states.** A message says only what its channel can prove. Accepted is not Delivered.
5. **Exactly once by UNIQUE keys** for sends through `Communicator`; an unknown outcome is never retried blindly.
6. **Safe by default.** A floor (allowlist) on developer hosts and per-organisation modes `observe` / `sandbox` / `live`.

## 1. What exists and what changes

| Today (measured 14 Dec) | In Stage A |
|---|---|
| Credentials live in four places: `smtp_details` (encrypted password), the Integrations vault `g2g_integration_credentials` (encrypted JSON; SMS and WhatsApp mirrored into) `sms_api_details` and `whatapp_user_details` (plaintext; the second table does not exist on live) | **Not copied.** One list in the new Accounts tab through an adapter (section 3.2); writes go through the existing writers. `g2g_comm_account` holds ONLY accounts of new drivers (Google send). Copying the stores into one table is Stage B |
| `g2g_notification_template` (global; 24 in-app, 13 e-mail; no organisation column, no edit screen) read by `NotificationComposer` | Stays the platform default. `g2g_comm_template` holds ONLY an organisation's overrides; `NotificationComposer` looks there first. The three new message types carry their platform defaults in a PHP registry |
| Histories in six tables (`crm_emails`, `crm_sms_log`, `gtm_outreach_*`, `ai_report_deliveries`, `g2g_notification`, `task_management_notifications`) | They stay, untouched. The new ledger records every send that passes the seam, so the Activity tab is the first place that shows ALL of them |
| `MailGate`, the Outreach gates, `ConsentGate`, `Suppressions` | Untouched and consulted first. The new layer only ADDS restrictions |
| The Communication console, Integrations console | Replaced by the four-tab Communication page. The three Next send routes refuse to send until `COMM_NEXT_SEND_ENABLED=true` (T3b) |

## 2. Vocabulary

**Account**: something messages leave through (a mailbox, an SMS gateway, a WhatsApp number, a Google sign-in). **Message type**: a named kind of message (`performance.review_reminder`, `leave.submitted`), with a module, a category (`mandatory` / `optional`), the channels it may use, and declared variables. **Template**: the words of one type on one channel. **Message**: one row of the ledger. **Seam**: the code under the existing senders. **Floor / mode**: section 6.

## 3. Data model

New tables only, additive, guarded (`SchedulerGuards::tableIsThere`-style), one migration per concern, file names `2027_01_14_10nnnn_*` (after `2027_01_13_090000`). MariaDB 10.1 safe: no JSON type (`LONGTEXT` validated in PHP), no foreign keys, no generated columns, no SKIP LOCKED, no CTE or window functions, indexed varchar at most 191 characters, timestamps `NULL DEFAULT NULL`, keys `NOT NULL`. Raw DDL for `mysql`/`mariadb` with `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`, Blueprint for SQLite (the PHPUnit database); copy the structure of `2027_01_10_094000_create_task_links_table.php`. Tenant column `sub_institute_id BIGINT UNSIGNED NOT NULL` (the organisation: `school_setup.id`) on every table and in every unique index.

**`g2g_comm_message`** (the ledger): `id` PK; `sub_institute_id`; `idempotency_key CHAR(40) NOT NULL` (`sha1(tenant|type|callerKey|channel|recipientKey)`; legacy rows `sha1('legacy|'.uuid)`); `source VARCHAR(12)` (`communicator` | `legacy`); `type_key VARCHAR(96)`; `module VARCHAR(24)`; `channel VARCHAR(12)` (`email` `sms` `whatsapp` `push` `inapp`); `account_key VARCHAR(64) NULL` (`smtp:12`, `sms:6`, `whatsapp:6`, `google:3`, `platform:smtp`); `recipient_user_id NULL`; `to_address VARCHAR(191) NULL` and `to_name VARCHAR(120) NULL` (cleared after retention); `subject VARCHAR(255) NULL`; `body LONGTEXT NULL` (never for a person-owned account); `template_ref VARCHAR(40) NULL` (`org:17` or `platform`); `variables LONGTEXT NULL` (JSON, at most 4 KB); `state VARCHAR(12) NOT NULL`; `reason_code VARCHAR(40) NULL`; `reason VARCHAR(255) NULL` (a plain sentence); `why LONGTEXT NULL` (the resolver trace, at most 4 KB); `provider_message_id VARCHAR(191) NULL`; `attempt SMALLINT UNSIGNED DEFAULT 0`; `not_before DATETIME NULL`; `expires_at DATETIME NULL`; `claimed_by VARCHAR(80) NULL`; `lease_expires_at DATETIME NULL`; `requested_by BIGINT UNSIGNED NULL`; `run_ref VARCHAR(60) NULL` (`automation_run:123`); `sent_at`, `delivered_at`, `read_at DATETIME NULL`; `created_at`, `updated_at TIMESTAMP NULL DEFAULT NULL`. Indexes: **`UNIQUE(sub_institute_id, idempotency_key)`**; `(sub_institute_id, state, not_before)`; `(sub_institute_id, created_at)`; `(sub_institute_id, module, created_at)`; `(sub_institute_id, recipient_user_id, created_at)`; `(state, lease_expires_at)`; `(provider_message_id(64))`.

**`g2g_comm_event`** (append-only): `id`; `sub_institute_id`; `message_id BIGINT UNSIGNED NOT NULL`; `event_key VARCHAR(191) NOT NULL` (`<state>:<attempt>` locally, `<providerMessageId>:<status>` from a provider); `state VARCHAR(12)`; `source VARCHAR(12)` (`seam` `dispatcher` `provider` `webhook` `reaper` `person`); `detail VARCHAR(500) NULL` (redacted: no address, number or key); `at DATETIME(3)`; **`UNIQUE(message_id, event_key)`**; `(message_id, at)`.

**`g2g_comm_template`** (overrides only): `id`; `sub_institute_id`; `type_key VARCHAR(96)`; `channel VARCHAR(12)`; `locale VARCHAR(10) DEFAULT 'en'`; `subject VARCHAR(255) NULL`; `body LONGTEXT`; `action_path VARCHAR(255) NULL`; `status VARCHAR(10) DEFAULT 'active'` (`active` `inactive`); SMS: `dlt_entity_id VARCHAR(40) NULL`, `dlt_header VARCHAR(20) NULL`, `dlt_template_id VARCHAR(40) NULL`; WhatsApp: `wa_template_name VARCHAR(80) NULL`, `wa_category VARCHAR(16) NULL` (`utility` `marketing` `authentication`), `wa_language VARCHAR(10) NULL`, `wa_approval VARCHAR(12) NULL` (`draft` `pending` `approved` `rejected`), `wa_params VARCHAR(500) NULL` (variable keys in positional order, comma separated); `version INT UNSIGNED DEFAULT 1`; `updated_by`; timestamps; `deleted_at`. **`UNIQUE(sub_institute_id, type_key, channel, locale)`**.

**`g2g_comm_account`** (new drivers only): `id`; `sub_institute_id`; `channel`; `driver VARCHAR(24)` (`google_send`); `owner_kind VARCHAR(12)` (`organisation` `module` `person`); `owner_ref VARCHAR(40) NOT NULL DEFAULT ''`; `label VARCHAR(120)`; `identity VARCHAR(191)` (the from-address, not secret); `credentials LONGTEXT NULL` (`Crypt::encryptString(json)`; never returned, never logged); `state VARCHAR(16)` (`connected` `needs_reconnect` `disabled`); `created_by`, `updated_by`; timestamps; `deleted_at`. `(sub_institute_id, channel, owner_kind, owner_ref)`.

**`g2g_comm_account_health`** (what actually happened, for every account key including legacy ones): `id`; `sub_institute_id`; `account_key VARCHAR(64)`; `last_ok_at`, `last_error_at`, `last_tested_at DATETIME NULL`; `last_error VARCHAR(255) NULL` (redacted); `sent_7d INT UNSIGNED DEFAULT 0`; **`UNIQUE(sub_institute_id, account_key)`**. Written by the seam and the dispatcher on every outcome and by every test.

**`g2g_comm_heartbeat`** (the dispatcher's own clock): `id`; `host VARCHAR(120) UNIQUE`; `last_tick_at DATETIME(3)`; `last_ok_at DATETIME(3) NULL`; `ticks BIGINT UNSIGNED`; `last_duration_ms INT UNSIGNED`; `last_summary VARCHAR(500) NULL`; `last_error VARCHAR(500) NULL`.

**Settings** go in the existing `tenant_setting` (empty on both hosts): `comm.mode` (`observe` default, `sandbox`, `live`), `comm.inherit_from_parent` (`0` default), `comm.cap.email|sms|whatsapp` (per day), `comm.quiet` (`HH:MM-HH:MM` in the organisation's zone, SMS and WhatsApp only). **Preferences** go in the existing `user_preferences` (`user_id`, `device_id`, `pref_key`, `pref_value`): the master `notify_email` and `notify_event.<event>` keep their meaning; new keys `comm_pref.<type_key>.<channel>` = `0`/`1`.

### 3.2 The account adapter (`AccountDirectory`)

One class that lists accounts for an organisation as one shape, reading the existing stores through their existing readers: `smtp_details` rows (`MailSender::resolveRow` semantics: module row, else default; key `smtp:<id>`), SMS (`TenantSmsGateway::resolve`: vault first, then `sms_api_details`; key `sms:<org>`), WhatsApp (`TenantWhatsappCloud::resolve`: vault first, then the legacy table when it exists; key `whatsapp:<org>`), `g2g_comm_account` (key `google:<id>`), push (`push:platform`, state `needs_attention` while the service-account file is absent), and the platform mailer (`platform:smtp`, offered only when `MailGate::allowedForTenant` says so). Writes call the existing writers: SMTP through the profile logic of `DeliveryController` (password encrypted, never returned), SMS and WhatsApp through the vault writer of `IntegrationController::upsert` (encrypted, mirrored where the legacy table exists). **No credential is copied, decrypted into a response, or logged.**

## 4. States, rank table, capability matrix

States: `waiting` (queued, maybe `not_before`), `sending` (claimed, or the seam's pre-send row), `accepted` (the provider took it), `delivered`, `read`, `failed` (the provider refused, or retries ran out), `bounced` (a later, asynchronous refusal), `not_sent` (refused before it left: always with a reason), `unknown` (a timeout or a crash after submit: we cannot tell).

**Rank** (a state change is allowed only to a HIGHER rank): `waiting 10 < sending 20 < unknown 25 < accepted 30 < delivered 40 < read 50`; terminal: `failed 90`, `bounced 90`, `not_sent 95` (`not_sent` is entered only from `waiting` or `sending`). Exceptions, all through one function `MessageState::canMove(from, to, by)`: `sending -> waiting` (a retry after a retryable error, by the dispatcher, `attempt < 4`); `unknown -> accepted|delivered|read|failed|bounced` (the provider answers later); a person's **Retry** on a `failed` message that the provider refused BEFORE accepting (`waiting` again, `attempt + 1`, same idempotency key). **Retry is offered only for `failed` and `not_sent` rows that never reached the provider; never for `unknown`** (that offers "Check with the provider", then "Send again as a new message" with a warning).

**What each driver can honestly report** (`CapabilityMatrix`):

| Driver | Can report | Cannot report (so never shown) |
|---|---|---|
| `smtp` | accepted (the server's 250), failed (an SMTP error) | delivered, read, bounced (a bounce goes to the mailbox, which we never read) |
| `google_send` | accepted (the API returned an id), failed | delivered, read, bounced |
| `sms_http` | accepted or failed from the gateway's reply (`TenantSmsGateway::refusal` finds refusal text) | delivered (no delivery report is wired) |
| `whatsapp_cloud` | accepted (wamid), then through the signed webhook: delivered, read, failed | nothing else |
| `fcm` | accepted | delivered, read |
| in-app (`inapp`) | delivered (the row is in the inbox), read (`read_at`) | nothing else |

The screen labels: `accepted` = "Handed to the mail server / SMS gateway / WhatsApp", never "Delivered". A state a driver cannot report is never displayed for it.

## 5. The resolver (pure; `App\Domain\Communication\Resolve\Resolver`)

`Resolver::resolve(World $w, ResolveRequest $r): Decision`. `World` is a read-only snapshot (settings, accounts, preferences, caps used today, allowlist, clock) built by one repository; the resolver touches no database, so it is property-testable. `ResolveRequest`: tenant, type key, channel, recipient (user id or address, optional `consentRef`), actor, module, optional requested account, now. `Decision`: `outcome` (`send` | `capture` | `hold` | `refuse`), `account_key`, `not_before`, `reasons[]` (each `{step, code, sentence, passed}`), `floor`, `mode`.

Steps, in this order, the first refusal wins, every step leaves a line in the trace (this trace is the "why this account" the screen shows and is stored in `why`):

1. **Type** exists and the channel is allowed for it (`type_channel_not_allowed`).
2. **Address** is valid for the channel (e-mail syntax; phone normalised to E.164, `+91` for ten digits) (`bad_address`).
3. **Suppression and consent**: a suppressed address is refused (`suppressed`, reuse `Suppressions`); for SMS and WhatsApp to a CRM person, `ConsentGate::allows` (`no_consent`).
4. **Preference**: a `mandatory` type ignores preferences and says so; an `optional` type is refused when the person switched it off (`preference_off`): order platform-mandatory, organisation policy, the person's `comm_pref`, the master `notify_email`, the type's default.
5. **Quiet hours** (SMS and WhatsApp, optional types): defer `not_before` to the next window start.
6. **Daily cap** per organisation and channel (`cap_reached`).
7. **Account** chain: the requested account (if the actor may use it) -> the person's own account (only if the type allows "send as me" and they own it) -> the module's account -> the organisation default -> **the parent organisation's default, only when `comm.inherit_from_parent` is 1** -> the platform mailer (only when `MailGate::allowedForTenant` allows) -> none (`no_account`). The chosen account must be `connected` (`account_not_ready`). Each skipped candidate is named with the reason it was skipped.
8. **Compliance** for the channel: SMS needs `dlt_entity_id`, `dlt_header`, `dlt_template_id` on the template (`missing_compliance`); WhatsApp needs an `approved` template (`missing_compliance`).
9. **Mode and floor**: floor `enforce` (section 6) and the recipient is not on the allowlist -> `hold` (`floor_held`); organisation mode `observe` -> `capture` for a `Communicator` send (`observe_captured`; legacy sends are not touched); `sandbox` and not allowlisted -> `hold` (`sandbox_not_allowlisted`); `live` -> `send`.

## 6. Floor and modes

- **Floor** key `COMM_FLOOR` = `enforce` | `shadow` | `off`, default `auto`: **decided from the host a WEB REQUEST actually arrived on** (`Seam/FloorState.php`, committed `6078702c`): `enforce` when that host is `localhost`, `.localhost`, `.local`, `.test` or a private or reserved address, else `shadow`; a command-line run (artisan, scheduler, queue) has no host, so under `auto` it is `shadow`. Neither `APP_ENV` (the live site reports `Environment local`) nor `APP_URL` (Laravel falls back to `http://localhost` when it is unset, which would switch the floor on by accident) is used. A developer PC therefore sets `COMM_FLOOR=enforce` in its own `.env` (this PC does), and `phpunit.xml` sets `shadow` so tests do not inherit it. (Corrected 14 Dec evening: this paragraph used to say `APP_URL`.) `enforce`: only the allowlist (`COMM_TEST_ALLOWLIST_EMAIL`, `COMM_TEST_ALLOWLIST_PHONE`, comma lists, e-mail by address or `@domain` via `MailGate::addressOnAllowlist`, phone by E.164 equality) may receive anything, on EVERY channel, for EVERY organisation. `shadow`: nothing is held, but the ledger records what would have been (`reason_code floor_shadow`). The Rules tab and the strip show the state and the reason.
- **Mode** per organisation (`tenant_setting comm.mode`): `observe` (default; `Communicator` sends are captured and legacy sends pass exactly as today), `sandbox` (allowlist only, on every host; the sentinel organisations 99301 and 99302), `live` (explicit, flipped by the owner). In-app notices are always delivered. `MailGate` is consulted first on every path; this layer never loosens it.
- **The seam holds the same line for legacy sends:** the `MessageSending` listener applies the floor and `sandbox` to every mail (organisation read from the mailer name); `shadow` and `observe` only record.

## 7. The seam under the existing senders

- **Mail.** `MailSender::mailerForRow` passes `name => "g2g|<tenant>|<module>|<profile id>"` to `Mail::build` (`MailManager::build` takes `$config['name']`, read in source: it reaches the event as `$data['mailer']`); the bare `Mail::` sites carry no tenant (tenant 0). Listeners in `app/Listeners/Communication/` (auto-discovered): `GuardOutgoingMail::handle(MessageSending)` applies section 6, writes the `sending` row (`source legacy`) and may return `false` to cancel; `RecordSentMail::handle(MessageSent)` moves it to `accepted` with the message id. A row still `sending` after 10 minutes becomes `unknown` (the legacy path never reports failures). **Both listeners catch `Throwable`, log and return `null`: a listener that throws after the server accepted the mail would reach the caller, who retries, and a second mail would go out.** Registered by discovery only (a hand registration would double-count: assert exactly one row per mail).
- **SMS and WhatsApp.** A thin wrapper around `TenantSmsGateway::dispatch` and `TenantWhatsappCloud::send` (the two real send points) applies the same floor and writes the same rows.
- **Not covered, marked as such in the measured table:** the login-OTP cURL (`authController::sendSMS`), the three Next send routes (own switch), the connection testers (own guard), the FCM senders (file absent). Legacy sites get the record and the guard, **not** exactly-once.

## 8. `Communicator` (new sends) and the dispatcher

`Communicator::send(MessageRequest): list<SendOutcome>`: for each recipient and channel: resolve (section 5) -> write the ledger row (the UNIQUE key makes a repeat harmless: catch the duplicate-key error, **never `INSERT IGNORE`**) -> if `send`: inline for an interactive call, else leave `waiting` -> record the outcome. In-app: write `g2g_notification` the way the engine's `notify` does (one recorded event per message, `insertOrIgnore` under UNIQUE(event, user, channel)) and the ledger row as `delivered`.

`php artisan communications:dispatch [--tenant=ID] [--max-seconds=50] [--batch=25] [--dry-run]`, foreground, no queue worker: claim `waiting` rows by compare-and-set (`UPDATE ... SET state='sending', claimed_by=?, lease_expires_at=now+5min, attempt=attempt+1 WHERE id=? AND state='waiting' AND (not_before IS NULL OR not_before <= now)`, affected rows must be 1), re-check floor and mode at send time, call the driver, record state and event; a retryable error goes back to `waiting` with backoff 2, 10, 60 minutes (4 attempts in all) then `failed`; **a timeout after submit is `unknown`, never retried**; rows older than 7 days (`expires_at`) become `not_sent` (`expired`): a clock that starts late never floods; the reaper turns a `sending` row whose lease expired into `unknown`; per-run and per-organisation caps; every tick writes `g2g_comm_heartbeat`. Registered in `routes/console.php` every minute (`withoutOverlapping`, foreground) with its catalogue entry in `config/platform_services.php` and its expiry in `tests/Feature/SchedulerHardeningTest.php` (three small hunks, landed together, staged as a patch).

## 9. API (all under `/api/platform/communication`, JSON envelope of `PlatformController`: `success`, `message`, `data`, `errors`; the organisation comes from the token scope, never from input)

Middleware: the platform group (`api`, `AiAuth`, `AiRateLimit:platform`, `AiContextHydrator`) plus `platformright:/platform-services/workflow?module={module}|/platform-services/communication,<verb>` (decision D15, 15 Dec 2026: the second token is the hidden row of Communication itself, granted to Administrators by migration `2027_01_14_110000_add_communication_menu_row`, on dev and live; the module rows seed add, edit and delete as 0 and the matrix has no administrator bypass); verbs: `view` reads, `add` creates and sends, `edit` updates, tests, retries and rules, `delete` removes. `?module=<organization|hrms|talent|lms|competency|task|crm>` is the decentralised scope; absent = central (any module row). Performance maps to `hrms`, Recruitment to `talent`. Every row carries `can: {view, add, edit, delete}`. **The write verbs need the rights top-up** (section 4 of the progress log); until it is applied the API answers 403 with a plain sentence.

| Method and path | Does (data shape in short) |
|---|---|
| `GET /overview` | `{clock:{state:running\|late\|stopped\|never,last_tick_at,seconds_since}, floor:{state,why}, mode:{value,sentence}, accounts:{connected,needs_attention}, messages_7d:{waiting,accepted,delivered,read,failed,not_sent,unknown}, can}` |
| `GET /accounts` | `{accounts:[{key,channel,driver,label,owner:{kind,ref,label},identity,state,state_sentence,last_ok_at,last_error_sentence,sent_7d,used_by:[{module,label}],can:{edit,test,disable,delete}}], other_connections:[{key,label,status}]}` (secrets never present; identity masked for a person-owned account) |
| `POST /accounts`, `PUT /accounts/{key}`, `DELETE /accounts/{key}` | create, update, remove through the existing writers; secret fields are write-only (an empty secret on update keeps the stored one) |
| `POST /accounts/{key}/test` | `{ok,sentence,checked_at}`; the test message, if any, goes ONLY to the caller's own allowlisted address; refused targets get a plain sentence |
| `GET /message-types` | `[{key,module,label,category,channels,variables:[{key,label,example}],customised:{email,sms,whatsapp,inapp}}]` |
| `GET /templates/{type}` | `{type, channels:{<ch>:{subject,body,source:'platform'\|'organisation',status,compliance?}}}` |
| `PUT /templates/{type}/{channel}`, `DELETE ...` | save an override (an unknown variable is refused: `422` with the variable named) / reset to the platform default |
| `POST /templates/{type}/{channel}/preview` | `{subject,body,sms:{encoding,characters,segments},whatsapp:{params},warnings:[]}` from sample values |
| `POST /templates/{type}/{channel}/test` | one real message to the caller through `Communicator` (floor-limited) -> the outcome |
| `GET /messages` | filters `module`, `state`, `channel`, `from`, `to`, `q`, `page`; rows `{id,created_at_label,module,type_label,channel,recipient_label,state,state_label,reason_sentence,account_label,can:{retry}}` (a person-owned account's rows show state and counts only) |
| `GET /messages/{id}` | the row plus `timeline:[{at_label,state,sentence,source}]`, `why:[{step,passed,sentence}]`, `body` only when the caller may see it |
| `POST /messages/{id}/retry` | only where section 4 allows; else `409` with the plain reason |
| `GET /rules`, `PUT /rules` | `{mode,floor,inherit_from_parent,caps,quiet,allowlist_masked,mandatory_types}`; `PUT` changes mode, parent fallback, caps, quiet hours |
| `POST /explain` | `{type_key,channel,recipient,module}` -> a `Decision` in words (the send dialog calls it before Send) |
| `POST /send` | an ad hoc send `{type_key,recipients,variables,module,idempotency_key}` -> per-recipient outcomes |
| Self-service (`api.token` only, the caller's own record) `GET`/`PUT /api/account/communication` | categories x channels with `{on,locked,reason}`; `my_accounts` (Google) only once credentials exist |

### 9a. Request bodies and the shapes the rows above leave open (authoritative for the front end; field names are those of the EXISTING writers, read in source on 14 Dec)

Errors: `422` with `errors: { "<field name>": ["a plain sentence"] }` (bare field names, the sentence already in words); `403` and `409` carry `message` as one plain sentence. Times are strings already formatted (`*_label`, `*_at_label`); `*_at` keys are ISO instants for sorting only, never shown.

- **`GET /accounts`** also returns `options: { email_modules: [{key,label,taken}], channels: ['email','sms','whatsapp'] }` (`email_modules` = `MailSenderModules::OPTIONS`: `default`, `talent_recruitment`, `crm`, `gtm_outreach`, `hrit_management`, `ai_reports`, `report_builder`; `taken` = the organisation already has a mailbox for it; one mailbox per module).
- **`POST /accounts`** `{ channel: 'email'|'sms'|'whatsapp', label?: string, fields: {...} }`; **`PUT /accounts/{key}`** `{ label?, fields: {...} }`, a secret left out (or sent empty) keeps the stored one. Response `{ account: <one row of GET /accounts> }`.
  - `email` fields: `module_key` (required on create), `from_address` (required; it is also the login name: there is no separate login field), `from_name?`, `server`, `port`, `password` (required on create). `label` required.
  - `sms` fields: `url`, `pram`, `mobile_var`, `text_var`, `last_var?`, `is_active?` (0|1). `pram` carries the gateway key: secret, write-only, never returned (the row shows `identity` masked).
  - `whatsapp` fields: `user_whatsapp_no`, `phone_number_id`, `access_token?` (secret), `api_version?`, `app_secret?` (secret), `is_active?`.
  - `can.disable` is true only for `sms` and `whatsapp` accounts (their existing Activate switch); `PUT { fields: { is_active: 0|1 } }` switches them. An e-mail account can be edited or removed, not disabled.
- **`DELETE /accounts/{key}`** `{ removed: true }`; a remove is the existing soft delete.
- **`POST /accounts/{key}/test`** body `{ to?: string }` (an address or number; must be the caller's own or on the allowlist, else `422` with the sentence); response `{ ok, sentence, checked_at_label }`.
- **`GET /message-types?module=&q=`**: rows exactly as in the table; `channels` is the list the type may use, `customised` maps channel to boolean.
- **`GET /templates/{type}`** per channel adds `variables: [{key,label,example}]` (the same list as the type), `active: boolean`, `mandatory: boolean`.
- **`PUT /templates/{type}/{channel}`** `{ subject?, body, status: 'active'|'inactive' }` -> the channel object of `GET /templates`; `422` names the unknown variable (`errors: { body: ["{payload.foo} is not a field of this message"] }`). Variables are written `{payload.key}` (terminology `{term:key}` is allowed and is shown as is). `DELETE` -> `{ reset: true }`.
- **`POST /templates/{type}/{channel}/preview`** `{ subject?, body, values?: {key:value} }` (draft text, sample values by default) -> `{ subject, body, sms?: {encoding,characters,segments}, whatsapp?: {params: [string]}, warnings: [string] }`.
- **`POST /templates/{type}/{channel}/test`** `{ subject?, body }` -> `{ result: <one result of POST /send> }`; the target is the caller, always.
- **`GET /messages`** -> `{ rows: [...], page, per_page, total }`; `state` filter = one of `waiting|sending|unknown|accepted|delivered|read|failed|bounced|not_sent`; `channel` = `email|sms|whatsapp|push|inapp`; `from`, `to` = `YYYY-MM-DD`; `q` searches the recipient and the type label.
- **`GET /messages/{id}`** adds `provider_label` (e.g. "Mail server", "SMS gateway", "WhatsApp"), `attempts`, `can: { retry, retry_sentence }` (`retry_sentence` is shown when `retry` is false, e.g. "Check with the provider").
- **`GET /rules`** -> `{ mode: { value: 'observe'|'sandbox'|'live', sentence, options: [{value,label,sentence}] }, floor: { state: 'enforce'|'shadow'|'off', sentence, why }, inherit_from_parent: boolean, caps: { email: {limit,used_today}, sms: {...}, whatsapp: {...} }, quiet: { enabled, from: 'HH:MM', to: 'HH:MM' }, allowlist_masked: { emails: [string], phones: [string] }, mandatory_types: [{key,label,module}], can }`. **`PUT /rules`** `{ mode?, inherit_from_parent?, caps?: {email?,sms?,whatsapp?}, quiet?, confirm_live?: true }`; `mode: 'live'` without `confirm_live: true` is refused with `422` (the confirmation is enforced here as well as on the screen); the response is the same object as `GET /rules`.
- **`POST /explain`** `{ type_key, channel?, recipient: {user_id?|address?}, module? }` -> `{ outcome: 'send'|'capture'|'hold'|'refuse', sentence, account_label?, steps: [{step,passed,sentence}] }`.
- **`POST /send`** `{ type_key, recipients: [{user_id?|address?, name?}], variables: {key:value}, module, idempotency_key }` -> `{ results: [{ recipient_label, channel, state, state_label, sentence, message_id? }] }` (a captured or held message is a result with `state: 'not_sent'` and the sentence saying why).
- **Self-service `GET /api/account/communication`** -> `{ categories: [{key,label,description,channels: {email?: {on,locked,reason}, sms?: {...}, whatsapp?: {...}, inapp?: {...}}}], my_accounts: [] }`; **`PUT`** `{ category: string, channel: string, on: boolean }` -> the same object. A `locked` cell cannot be changed (`409` with the reason). The existing master e-mail switch and the ten event switches keep their own calls and meaning.

### 9b. Answers to the front-end agent's fourteen questions (15 Dec 2026; these settle the gaps in 9 and 9a; the API is built to them)

1. **Account rows** carry `last_ok_at_label` (already produced by `AccountDirectory`) and `state_label`, the short word for the chip: `connected` = "Ready", `needs_attention` = "Needs attention", `needs_reconnect` = "Reconnect needed", `disabled` = "Switched off". These four are the closed list. `state_sentence` is the long form. The chip is never colour alone.
2. **The Google card** is recognised by `driver === 'google_send'` (key prefix `google:`); the API lists it only when such an account exists, so a screen with none shows no dead button.
3. **`caps`** is `{email, sms, whatsapp}`: on `GET` each is `{limit: int|null, used_today: int}` (null = no limit); on `PUT` each is an integer or null. **`quiet`** is `{enabled: bool, from: 'HH:MM', to: 'HH:MM'}` both ways; `enabled: false` removes the setting. **`can`** is `{view, add, edit, delete}`, booleans, on every object that carries one.
4. **Templates:** `PUT /templates/{type}/{channel}` also accepts `action_path` and `compliance: {dlt_entity_id, dlt_header, dlt_template_id, wa_template_name, wa_category, wa_language, wa_approval, wa_params}` (every key optional, strings; `wa_params` is the comma list of variable names that fill {{1}}, {{2}} in order); `GET` returns the same `compliance` object. A WhatsApp body is written with Meta's numbered blanks and is NEVER checked with the `{payload.x}` rules (it would be refused as code-looking text); an SMS with no registered DLT ids, or a WhatsApp template not marked `approved`, is saved but cannot be sent (the resolver refuses it with its own sentence). **No registered message type offers SMS or WhatsApp yet** (`TypeDef.channels`); a type gains them when the owner supplies the gateway details and the approved templates.
5. **Envelopes:** the platform API answers `{success, message, data, errors}`; `data` of a list endpoint is an object with a named array (`{types: [...]}`, `{rows: [...], page, per_page, total, has_more}`), never a bare array. The self-service endpoint follows the existing account envelope `{status, data: {categories, my_accounts}}`; a `my_accounts` item is an account row limited to the caller's own.
6. **A mandatory type** cannot be switched off: `PUT` with `status: 'inactive'` answers `409` "People cannot switch this off." **`module_key` of a mailbox is read-only on edit** (changing it is remove and add). On `PUT /accounts/{key}` a non-secret field that is left out keeps its stored value.
7. **`sms.encoding`** is `GSM-7` or `UCS-2` (with `characters`, `segments`, `per_segment`).
8. **422 keys** are bare field names (`server`, `port`, `body`), never `fields.server`.
9. **`POST /explain`** takes ONE recipient; a dialog with several calls it once for each.
10. **The clock** in `GET /overview` also carries `sentence`, so no screen words it: running = "The delivery clock is running; it last ran 12 seconds ago."; late = "The delivery clock is late: it last ran 7 minutes ago. Waiting messages will be sent when it catches up."; stopped = "The delivery clock has stopped: it last ran 3 hours ago. Messages that have to wait will not be sent until it runs again."; never = "The delivery clock has never run on this server. Messages that have to wait will not be sent until it does." The word "tick" never appears on screen.

WhatsApp status webhooks keep their existing route and verification (`app/Services/Whatsapp/WhatsappWebhook.php`); one small call after its own update moves the matching ledger row by `provider_message_id` (rank rule, `event_key = wamid:status`).

## 10. Workflows interface

`CommunicationProvider implements AutomationModuleProvider`, `module()` = `platform`, one action `communication.send` (`affects: 'targets'`): params `to` (target), `message_type` (enum of types flagged `workflow_ok`), `note` (text, becomes the variable `note`). Its runner resolves `$c->people($to)`, calls `Communicator::send` with `callerKey = $c->idempotencyKey` (stable across retries), returns an `ActionResult(count, sentence)` that says the truth ("Captured 3 messages, not sent: this organisation is in observe mode"). Needs from the Workflows session, requested not made: the docblock line "must never send e-mail, SMS or any message" amended, and one line in `config/automation.php` `providers`. Their `notify` keeps writing in-app notices.

## 11. Screens (structure; the words are in plain language, no "SMTP", "payload", "lease")

One page `/platform-services/communication` (launcher entry replaces "Integrations"; `/platform-services/integration` redirects to `?tab=accounts`; Settings > Delivery becomes a link into Accounts). A strip: clock state, floor/mode banner. Tabs (`PageTabs`, `useUrlTab`): **Accounts**, **Messages**, **Activity**, **Rules**. `?module=` filters the same page; `CommunicationPanel` (Messages + Activity for one module) is embedded in HR, LMS, Capability, Performance, Recruitment; `SendMessageDialog` shows the resolved sender (`/explain`) before Send. My Profile > Notifications: categories x channels, locked rows with the reason. Every list and drawer has loading, empty (one next action), error with retry. Reuse `components/ui/*`, `components/shared/scaffolds/*`, `console-ui.tsx`, `section-primitives.tsx`; the three best patterns to copy are Settings > Delivery, Workflows and Settings > Notifications. Unslop, impeccable and the Vercel guidelines audit run on the real screens.

## 12. Files by owner (disjoint)

- **T1 agent (pure domain, no database):** `app/Domain/Communication/Core/**` (`MessageState`, `CapabilityMatrix`), `app/Domain/Communication/Resolve/**` (`World`, `ResolveRequest`, `Decision`, `Resolver`), `app/Domain/Communication/Template/**` (`PlaceholderRenderer` with the same two passes as `NotificationComposer`, `SmsCounter`, `WhatsappParams`), `tests/Unit/Communication/Domain/**`.
- **Me (glue):** migrations `2027_01_14_10*`, `app/Domain/Communication/{Store,Seam,Send,Dispatch,Driver,Account}/**`, `app/Listeners/Communication/**`, `app/Http/Controllers/Platform/Communication*Controller.php`, `routes/communication.php`, `app/Console/Commands/Communications*.php`, `config/communication.php`, the small edits listed in `00-PROGRESS.md` section 0, their tests.
- **T2 agent (front end):** `app/platform-services/communication/**`, `components/domain/communication/**` (the mock console files in it are replaced), `services/communication/**`, `lib/communication/**` (the old `dispatch-store.ts` and its test go; grep for importers first), `components/settings/sections/notifications-section.tsx`, `services/account/**` for the preference calls, their tests.
- **Me, last:** `packages/platform-services-core/src/registry.ts`, the launcher's `case 'communication'`, `lib/settings-sections.ts`.

## 13. Proof (the fast set: about 4 minutes per round, owner's cap)

Per `00-PROGRESS.md` section 0, "Test budget": the new tests of the code touched; the baseline scan plus one refusal test per send entry point; one 4-process race and one kill-mid-send on the dispatcher; three mutations (floor check removed, UNIQUE key ignored, mandatory bypass flipped); one small rights matrix (own organisation, other organisation, no right, no token); one short real-browser run on a sentinel organisation plus one phone-width shot, `dead-controls.mjs` and the axe helper on my files. Real delivery only to the two allowlisted recipients and only when the prerequisite exists; otherwise "not verified".

## 14. Open (none blocks the start)

O-A the live server's `APP_URL` (decides what `COMM_FLOOR=auto` does there; the owner can set `COMM_FLOOR` explicitly). O-B Google Cloud OAuth client. O-C whether the Meta app secret is stored per organisation in the vault (the existing webhook reads it from there). O-D the rights top-up shared with the Workflows session. O-E which of the 24 event notices should be `workflow_ok`.
