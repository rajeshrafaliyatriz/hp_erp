# HB1 reader API (written 25 Dec 2026 17:40 IST by H-B1; the file exists and passes php -l)

`App\Services\Talent\HiringTeamReader` (final, all STATIC, never writes, tolerant of missing tables) and `App\Services\Talent\TalentTeamRoles` (role rules; the reader calls it).
H-B2: use ONLY these for the drawer endpoint. Do not write your own query on `talent_team_members`, and do not re-implement role lookup, system role or the Recruitment check.

## Methods you need

    HiringTeamReader::membershipForUser(int $tenant, int $userId): ?array
      null = not a member / removed / table absent. Newest live row (highest id) of that user. Shape (exact keys, this order):
      { id:int, role_id:?int, role:string, role_key:?string, role_active:?bool, can_recruit:bool, can_interview:bool, active:bool,
        department_id:?int, department:?string, added_on:?string ('YYYY-MM-DD'),
        system_role:?{id:int, name:string, key:?string}, can_open_recruitment:?bool }
    HiringTeamReader::systemRoleFor(int $tenant, int $userId): ?array       // {id,name,key}|null; key null = a role made on the R&P screen
    HiringTeamReader::canOpenRecruitment(int $tenant, ?int $profileId): ?bool
    HiringTeamReader::available(): bool                                     // talent_team_members exists on this host

Meaning of the values (show them as is; do not recompute):
- `role` = the role's current name (or the stored label when no stored role matches). `role_id` null = legacy row not matched to a stored role yet (still has flags from the 3 built-in labels).
- `role_active` false => show "(inactive role)" next to `role`; both flags are then false. `role_active` null = unknown (no stored role).
- `system_role` null = person has no system role. `can_open_recruitment`: true / false, or NULL = cannot be known (show nothing, never "no"). An administrator is always true (same rule as the shell).
- Nothing is assigned automatically; hiring roles do not change the system role.

## Roster side (what the roster endpoint uses; you may ignore)

    HiringTeamReader::rows(int $tenant, array $filters = []): Collection       // joined rows; filters role|active|search
    HiringTeamReader::presentMany(int $tenant, iterable $rows): list<array>     // roster items: lookups made once for the set
    HiringTeamReader::present(object $row, ?array $context = null): array      // roster item = membership + { user_id, name, initials, employee_no (tbluser.employee_no), email } (id first, then user_id...)
    HiringTeamReader::find(int $tenant, int $id): ?array                        // one roster item by member id
    HiringTeamReader::permissionsFor(int $tenant, ?object $user): array        // {can_manage, can_add, can_edit, can_delete}: same decision as the three WRITE route gates
    HiringTeamReader::canRead(int $tenant, ?object $user): bool                // same decision as the two GET gates (25 Dec, lead's correction): admin / hr / recruiter role, or EDIT (not View) on the Administration screen
    HiringTeamReader::eligible(int $tenant, 'can_recruit'|'can_interview'): array // user_id => {user_id,name,role,role_id}; active members of an ACTIVE role with the flag
    HiringTeamReader::query(int $tenant) / columns() / context(int $tenant, iterable $rows)  // building blocks

## Roles (TalentTeamRoles)

    TalentTeamRoles::available(): bool; rows($tenant); ensureFor($tenant) (lazy, idempotent seed of HR Manager / Recruiter / Interviewer; no-op when the table is absent)
    TalentTeamRoles::all($tenant): list<{id, role_key, name, can_recruit, can_interview, profile_id, profile_name, sort_order, active, member_count}>
    TalentTeamRoles::DEFAULTS, defaultFor($label), index($tenant), roleOf($row, $index), standing($row, $index)   // the single role-resolution rule: role_id, else label, else built-in label

## Tables your tests need (sqlite)

`talent_team_members (id, sub_institute_id, user_id, department_id, role varchar30, active, created_at, updated_at, deleted_at [, role_id])`, `tbluser (id, first_name, last_name, employee_no, email, user_profile_id, sub_institute_id, deleted_at)`,
`hrms_departments (id, sub_institute_id, department, deleted_at)`, `tbluserprofilemaster (id, name, role_key, sub_institute_id, status, deleted_at)`.
`talent_team_roles` and `role_id` are optional (absent = label mode). `can_open_recruitment` needs `tblmenumaster_g2g` (access_link) + `tblgroupwise_rights_g2g`; without them it is null (administrator still true).
Migration for the two additions: `2027_02_03_100000_create_talent_team_roles_and_member_role_id.php` (H-B1, in progress; `tests/Support/BuildsBulkRecruitingWorld.php` will apply it).
