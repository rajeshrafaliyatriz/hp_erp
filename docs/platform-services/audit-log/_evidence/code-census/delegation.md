# P1-B delegation: who is "the actor" when a group admin works inside a branch

Read in source (file:line), 14 Dec 2026. No database. Everything below is code reading; no row was checked.

## The chain

1. **A group admin ("home user")** is a `tbluser` row in the parent institute holding a `group_admins` grant (`app/Services/Group/GroupAccess.php:26-68`; the grant is checked on every call).
2. **Entering a branch** is `GroupController@enter` (`app/Http/Controllers/Api/Group/GroupController.php:140-183`; the routes are web routes `POST /group/switch` and `/group/return`, `routes/api.php:4801-4806` comment). It calls `GroupDelegates::forEntering($home, $child)` (`:162`), swaps the session (`:167`), mints a token for the **delegate** (`:175`) and writes the audit row (`:177`).
3. **The delegate is a synthetic `tbluser` row inside the branch** (`app/Services/Group/GroupDelegates.php:39-97`, created at `:58-72`): `user_name`/`email` = `group-delegate-<home>-<child>@delegates.invalid` (`:56`), `first_name` = the home user's first name, `last_name` = home last name + `' (Group)'` (`:62`), the branch's Administrator profile (`:47,64`), `sub_institute_id` = the branch (`:65`), `is_admin 1`, **`status 0`** (`:68`, so sign-in refuses it), and **`group_home_user_id` = the home user's id (`:69`)**. A pointer row goes to `group_delegates` (`:74-82`).
4. **The token** is a Sanctum token named `group-delegate`, 8 hours, not slid forward (`GroupDelegates.php:34-36,100-105`; `app/Http/Middleware/TouchTokenActivity.php:141-143`). `PersonalAccessTokenResolver.php:144` accepts a status-0 owner only because of the `group_home_user_id` marker.
5. **Every later API call resolves the caller through that token.** `ResolvesApiIdentity::resolveApiIdentity` (`app/Http/Controllers/Api/Concerns/ResolvesApiIdentity.php:34-77`): token -> `$user = $accessToken->tokenable` (`:42-43`) -> tenant `UserOrganization::idOf($user)` (`:67`) -> returns `['user' => delegate row, 'user_id' => (int) delegate id, 'sub_institute_id' => branch id]` (`:73-77`). **The home user appears nowhere in that array.** The talent, performance and competency contexts wrap this same method (`ResolvesTalentContext.php:31-45`, `ResolvesPerformanceContext.php:49-61`); the other context resolvers I did not each open (inferred: same, because they all go through `PersonalAccessTokenResolver::findToken`).
6. **The recorders therefore receive the delegate's id as `actorId`.** Callers pass `$identity['user_id']` or the context's `user_id` (for example `CrmCampaignController.php:206`, `LmsGovernanceController.php:277-282` via `lmsIdentity`, `TaskAuditService.php:118-126` from its caller). `EventRecorder::record(... ?int $actingForId = null ...)` (`EventRecorder.php:45,64` HEAD) is **never given a value by any caller** (writers.md 1d: verified by AST and grep).
7. **Readers then show the delegate**: `OrganizationSettingsController@audit` joins `tbluser` on `actor_id` (a "Asha Patel (Group)" style name, status 0); `AccountController@activity` filters `where actor_id = <token owner>` (`AccountController.php:705-741`), so a group admin's own security history shows nothing of the work done inside branches (different actor id) and the branch delegate has nobody to open it.

## Where the real human lives

| what | where | read in source |
|---|---|---|
| the home user of any delegate | **`tbluser.group_home_user_id`** of the actor row (nullable bigint, index `tbluser_group_home_user_idx`) | migration `2026_12_31_090100_add_group_home_user_id_to_tbluser.php:37,43`; set at `GroupDelegates.php:69`; read as the marker at `GroupDelegates.php:163-166`, `GroupAccess.php:32-33`, `PersonalAccessTokenResolver.php:144`, `IntelligenceIdentity.php:62`, `LmsTeamLearningController.php:202`, `RequireTwoFactorEnrolment.php:172` |
| the visit window, ip and token | `group_switch_audit` (`home_user_id`, `parent_sub_institute_id`, `child_sub_institute_id`, `delegate_user_id`, `token_id`, `action` enter/return, `ip`, `user_agent`, `entered_at`, `ended_at`) | migration `2026_12_31_090400_create_group_switch_audit_table.php:32-48`; INSERT `GroupDelegates.php:117-134`; `ended_at` UPDATE `:137-144,182-193,282-286`; read by `GroupController@visits` (`:107-137`) for the branch's administrators |
| which delegate belongs to which home user and branch | `group_delegates` (`home_user_id`, `child_sub_institute_id`, `delegate_user_id`, `revoked_at`) | `GroupDelegates.php:74-82,291-331` |
| the person's real name | the home user's own `tbluser` row | `GroupController.php:116-123` joins it for the visits list |

The enter/return events themselves are **not** in `g2g_event`: `GroupDelegates::audit` writes only `group_switch_audit`.

## What a recorder would read to name both people (design input)

At `record()` time, from the already-resolved actor id alone (no request, no session, no token needed):

1. `SELECT group_home_user_id FROM tbluser WHERE id = :actor` (primary key lookup, one row). NULL means an ordinary person: `actor = that user`, `acting_for = null`. Non-null means a delegate: **real human = `group_home_user_id`** (store it as `acting_for_id`, as the column was designed to be: "A4: delegation - B acting for A", `2026_08_10_140000_create_g2g_event_store.php:50-51`), and the branch is the delegate's own `sub_institute_id`.
2. Labels, taken once and stored in the event: the home user's current name from `tbluser` (`first_name`, `last_name`); the delegate's display name is the home name plus `(Group)` (`GroupDelegates.php:61-62`), so it is better to store the home user's plain name and a kind of "group admin, in branch X".
3. Optional proof of the window: the open `group_switch_audit` row for the token (`token_id`, `action = 'enter'`, `ended_at IS NULL`). Not needed to name the people.

The Audit session's new `app/Domain/Audit/LabelRegistry.php:89-100` already does step 1 (untracked file; not part of this census).

## Traps found while reading

- The delegate is `status = 0` and `deleted_at` may be set when the branch is cleaned: any label query that filters `status = 1` drops the delegate's name; `PersonalAccessTokenResolver.php:144` shows the same exemption pattern.
- A delegate row can be hard-deleted behind the code's back and is then rebuilt with a **new id** on the next entry (`GroupDelegates.php:302-309`): old events keep the old id, so the delegate id is not a stable identity; `group_home_user_id` stored in the event is.
- A delegate token expires after 8 hours and is deleted on revoke, sign-out or password change (`GroupDelegates.php:201-217,255-259,265-289`); `personal_access_tokens` therefore cannot be used to resolve the person later.
- Employee-directory and org screens already hide delegates with `whereNull('group_home_user_id')` (`EmployeeDirectoryController.php:184`, `OrgStructureService.php:110`, and others), so a label resolver reading those lists will not find them either.
- `UserJourneyLogController` writes whatever `user_id` the client sends (see writers.md), so its rows cannot show who really acted.

## Not done

- I did not open every context resolver (`ResolvesTaskContext`, the CRM and LMS identity helpers). I read `ResolvesApiIdentity`, the talent and performance wrappers, `PersonalAccessTokenResolver`, `GroupAccess`, `GroupDelegates`, `GroupController@enter/leave/visits`.
- No database check of how many delegate rows or delegate-attributed events exist.
