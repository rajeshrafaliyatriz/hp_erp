# Industry packs: the API contract (back end <-> front end)

Written 26 Dec 2026 so the two repos can be built at the same time. The back end (`hp_erp`, Laravel) implements it; the front end (`g2gv0`, Next.js) calls it. Change it here first, then in code.

All routes sit under `/api`, need a signed-in token (`api.token`) and the platform-owner gate (`platform.owner`: **404 for everybody else**, not 403). The front end sends them through `platformOrganizationsService` the same way it already sends `/platform/organizations`. Success bodies are `{ "status": true, "data": ... }`. Validation failures are HTTP 422 `{ "message": "...", "errors": { "field": ["..."] } }` (the shape `ApiError.errors` already reads).

## The nine components the person ticks

A component is what the form shows as one tick. Keys are fixed and always in this order:

| key | label to show | needs |
|---|---|---|
| `departments` | Departments | |
| `roles` | Job roles | `departments` |
| `tasks` | Tasks of each job role | `roles` |
| `skills` | Skills (and which role needs which skill) | |
| `kasba` | KASBA items (knowledge, ability, attitude, behaviour, skill) | |
| `competencies` | Competencies (and which role needs which) | `kasba` |
| `taxonomy` | Competency groups and categories (and where each competency is filed) | `competencies` |
| `frameworks` | Frameworks (named sets of competencies) | `competencies` |
| `levels` | Proficiency levels (the five-level scale and its descriptions) | |

A pack offers only the components it has content for. **A component with no content is simply absent from the response; the screen never says that something is missing** (owner's ruling). If an industry offers no component at all, show nothing about a pack for it.

`created` counts the thing the tick is named after (skills, competencies, groups and categories, frameworks, the five scale levels); what hangs on it (skill links, role requirements, the knowledge, ability, attitude and behaviour descriptions, competencies filed) is said in `notes`.

Where a component "needs" another, the server refuses (422, field `components`) a request that ticks the first without the second **unless the organisation already holds the second** (for example `tasks` for an organisation that already has the roles). The screen mirrors this: unticking a needed component unticks and disables the ones that need it.

## 1. List the packs

`GET /api/platform/industry-packs`

```json
{ "status": true, "data": { "industries": [
  { "industry": "Information Technology", "pack_id": 24, "version": 1,
    "components": { "departments": 12, "roles": 152, "tasks": 3643, "skills": 177, "kasba": 83, "competencies": 28 } },
  { "industry": "Carbon Services and Trading", "pack_id": 9, "version": 1, "components": {} }
] } }
```

* `industries` holds **all 43** industries of the list (alphabetical), including those whose `components` is `{}`.
* Counts are the number of rows the component would add to an empty organisation. `kasba` counts the KASBA items, `competencies` the competencies.
* The dropdown is these names plus one extra option the front end adds itself: **"Other / not listed"**, sent as `industry: "Other"`.

## 2. Create an organisation (existing endpoint, two changes)

`POST /api/platform/organizations`. Body as today, plus:

* `industry` (optional): must be one of the 43 names or `"Other"`; anything else is 422 on `industry`. Empty is allowed (no industry).
* `pack_components` (optional, array of component keys): what the person ticked. Absent or `[]` means "no pack". Unknown key is 422 on `pack_components`.

Creating **never** applies the pack inline. The 201 body gains `pack`:

```json
{ "status": true, "message": "...", "data": {
  "tenant_id": 29, "name": "...", "short_code": "...", "admin_user_id": 1, "admin_email": "...", "profiles": {}, "rights_granted": 31,
  "pack": { "industry": "Information Technology", "pack_id": 24, "version": 1, "components": ["departments", "roles", "tasks", "skills", "kasba", "competencies"] }
} }
```

`pack` is `null` when no pack was asked for or the industry has none. `components` is the validated, dependency-ordered list the front end should now apply one by one with endpoint 4.

## 3. Read what an organisation has received

`GET /api/platform/organizations/{tenant}/industry-pack`

```json
{ "status": true, "data": {
  "tenant_id": 29, "industry": "Information Technology",
  "pack": { "industry": "Information Technology", "pack_id": 24, "version": 1, "components": { "departments": 12, "roles": 152 } },
  "applied": [
    { "component": "departments", "status": "done", "created": 12, "existing": 0, "collisions": 0, "run_id": "ip_20261226_ab12cd", "applied_at": "2026-12-26 12:01:10", "error": null }
  ],
  "overall": "partial"
} }
```

* `industry` is the organisation's own industry (`school_setup.institute_type`). `pack` is the published pack for it, or `null`.
* `applied` has one row per component ever run on this organisation (latest run). `status` is `done`, `failed` or `skipped`.
* `overall`: `none` (nothing applied), `partial` (some of the pack's components not yet `done`), `complete`.
* `GET /api/platform/organizations` rows gain `industry_pack_status` with the same `overall` values.
* Unknown organisation: 404 `{ "status": false, "message": "Organisation not found." }`.

## 4. Apply (or preview) components

`POST /api/platform/organizations/{tenant}/industry-pack/apply`

```json
{ "components": ["departments"], "dry_run": false, "industry": "Information Technology" }
```

* `components`: array of keys, or the string `"all"` (every component the pack offers). Applied in dependency order, **each in its own database transaction**; the call stops at the first failure and reports it.
* `dry_run` (default `false`): same code path, writes nothing, returns the counts it would write.
* `industry` (optional): the pack to use; defaults to the organisation's own industry. Used by the roster action when the organisation's industry is empty or free text.
* The front end applies **one component per request** in the order of section "The six components", so each request stays short.

```json
{ "status": true, "data": {
  "tenant_id": 29, "industry": "Information Technology", "pack": { "pack_id": 24, "version": 1 }, "dry_run": false,
  "results": [
    { "component": "departments", "status": "done", "created": 12, "existing": 0, "collisions": [], "collisions_total": 0, "run_id": "ip_20261226_ab12cd", "notes": [] }
  ]
} }
```

* `status`: `done`, `dry_run`, `failed`. `created` rows written (or that would be). `existing` rows that were already this pack's own (re-running is a no-op, never a duplicate).
* `collisions`: the organisation already holds something with that name or code that is **not** from this pack. It is left alone, never merged, and its dependants (for example the tasks of a skipped role) are skipped too. At most 50 entries `{ "name": "...", "reason": "..." }`, plus `collisions_total`.
* `notes`: short plain sentences for the person ("12 role requirements were left out because the role is not in this organisation").
* `failed`: HTTP 200 with `status: "failed"` and `error: "plain message"` on that result, after the transaction was rolled back; earlier components stay applied. Bad input is 422. Unknown organisation is 404.

## Errors the screen must show in plain words

| Situation | What the person sees |
|---|---|
| 422 on `industry` | the field message, on the Industry field |
| 422 on `components` | the message under the starter-content card |
| a component `failed` | "Departments could not be added: <error>. Everything before it is kept." with a **Try again** button for that component |
| collisions | "3 already existed with the same name and were left as they are." (expandable list) |
