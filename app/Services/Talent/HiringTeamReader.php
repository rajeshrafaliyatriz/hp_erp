<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Support\MenuRight;
use App\Support\RoleKey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * THE ONE READER OF THE HIRING TEAM (25 Dec 2026, Talent round 2, track H-B1).
 *
 * Three places show or use the same facts about a hiring team member: the roster on Talent > Administration (HiringTeamController), the Hiring team panel on the Employee
 * Directory drawer (its own endpoint, track H-B2) and the two pickers that act on the flags ("Assign recruiter" and the interview panel). They all read through this class, so they
 * cannot disagree about who is on the team, what role they hold, whether that role is switched on, what their own system role is, or whether that system role can open Recruitment.
 * Nothing in here writes. Nothing in here assumes the migration has been applied: with `talent_team_members` absent every answer is "nobody"; with `talent_team_roles` or
 * `talent_team_members.role_id` absent the role is found by its label and judged by the three built-in definitions (TalentTeamRoles::DEFAULTS).
 *
 * ── "CAN OPEN RECRUITMENT" ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * It answers the question the shell answers when somebody follows the address of the Recruitment screen: an administrator is always in; anybody else is in when their own
 * system role holds View on `/module/talent-management/recruitment` in Roles & Permissions (App\Support\MenuRight, the same rule every gate uses). It is NULL (not known) when the
 * member has no system role, when the Recruitment menu row cannot be found, or when the rights tables cannot be read; a screen shows nothing in that case, never "no".
 * It costs one rights query per DISTINCT system role in the answer (at most about nine), never one per member.
 *
 * ── TENANCY ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Every method takes the organisation from the caller (the token's, never the request's) and puts it inside the query: a member row, a person, a department and a hiring role of
 * another organisation are all "not found".
 */
final class HiringTeamReader
{
    /** The screens whose rights this class reads: the access_link of the menu row. */
    public const RECRUITMENT_LINK = '/module/talent-management/recruitment';

    public const ADMINISTRATION_LINK = '/module/talent-management/administration';

    // ── the schema, as this host has it ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Has this host the hiring team table at all? */
    public static function available(): bool
    {
        return RecordSchema::hasTable('talent_team_members');
    }

    /** Has the member table its `role_id` column yet (the 2027_02_03_100000 migration)? */
    public static function hasRoleColumn(): bool
    {
        return RecordSchema::hasColumn('talent_team_members', 'role_id');
    }

    // ── one person ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What a person is on the hiring team: the NEWEST live (not removed) row of that user in this organisation, or null when they are not a member or the table is absent.
     *
     * @return array{id:int, role_id:?int, role:string, role_key:?string, role_active:?bool, can_recruit:bool, can_interview:bool, active:bool, department_id:?int, department:?string, added_on:?string, system_role:?array{id:int, name:string, key:?string}, can_open_recruitment:?bool}|null
     */
    public static function membershipForUser(int $tenant, int $userId): ?array
    {
        if ($tenant <= 0 || $userId <= 0 || ! self::available()) {
            return null;
        }

        $row = self::query($tenant)->where('m.user_id', $userId)->orderByDesc('m.id')->first();

        return $row ? self::membership($row, self::context($tenant, [$row])) : null;
    }

    /**
     * The system role (`tbluser.user_profile_id`) of a person of this organisation, or null when they have none or are not found. `key` is the role key the gates compare
     * (null for a role made on the Roles & Permissions screen, which fails every `profile:` and `subject:` gate).
     *
     * @return array{id:int, name:string, key:?string}|null
     */
    public static function systemRoleFor(int $tenant, int $userId): ?array
    {
        if ($tenant <= 0 || $userId <= 0) {
            return null;
        }

        $row = DB::table('tbluser as u')
            ->leftJoin('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
            ->where('u.sub_institute_id', $tenant)
            ->where('u.id', $userId)
            ->whereNull('u.deleted_at')
            ->first(['u.user_profile_id', 'p.id as profile_id', 'p.name as profile_name', 'p.role_key as profile_role_key']);

        return $row ? self::systemRoleOf($row) : null;
    }

    /**
     * Can a person whose system role is `$profileId` open the Recruitment screen? True / false, or null when it cannot be known (see the class comment).
     */
    public static function canOpenRecruitment(int $tenant, ?int $profileId): ?bool
    {
        if ($tenant <= 0 || ! $profileId || $profileId <= 0) {
            return null;
        }

        return self::viewMap($tenant, [$profileId => RoleKey::forProfileId($profileId)], self::RECRUITMENT_LINK)[$profileId] ?? null;
    }

    // ── the roster ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The live member rows of this organisation, joined to the person, the department and the person's system role. Filters (all optional): `role` (a label, any case),
     * `active` (a boolean or '1' / '0'; '' and 'all' mean no filter) and `search` (every word must match the name, employee number, e-mail or department).
     *
     * @param  array{role?:mixed, active?:mixed, search?:mixed}  $filters
     * @return Collection<int, object>
     */
    public static function rows(int $tenant, array $filters = []): Collection
    {
        if ($tenant <= 0 || ! self::available()) {
            return collect();
        }

        $role = trim((string) ($filters['role'] ?? ''));
        $active = $filters['active'] ?? null;
        $search = trim((string) ($filters['search'] ?? ''));

        $query = self::query($tenant);

        if ($role !== '' && mb_strtolower($role) !== 'all') {
            $query->whereRaw('LOWER(m.role) = ?', [TalentTeamRoles::fold($role)]);
        }

        if ($active !== null && $active !== '' && $active !== 'all') {
            $query->where('m.active', filter_var($active, FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        }

        foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = '%' . $word . '%';

            $query->where(function ($w) use ($like) {
                $w->where('u.first_name', 'like', $like)
                    ->orWhere('u.last_name', 'like', $like)
                    ->orWhere('u.employee_no', 'like', $like)
                    ->orWhere('u.email', 'like', $like)
                    ->orWhere('d.department', 'like', $like);
            });
        }

        return $query->orderBy('m.role')->orderBy('u.first_name')->orderBy('m.id')->get();
    }

    /**
     * Roster items for a set of rows (from rows(), or find()): the lookups are made once for the whole set.
     *
     * @param  iterable<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    public static function presentMany(int $tenant, iterable $rows): array
    {
        $rows = $rows instanceof Collection ? $rows->all() : (is_array($rows) ? $rows : iterator_to_array($rows, false));
        $context = self::context($tenant, $rows);

        return array_map(static fn ($row) => self::present($row, $context), $rows);
    }

    /**
     * One roster item: the membership plus the person. `$context` is the answer of context() for the set the row belongs to; without one the row is judged alone.
     *
     * @param  array<string, mixed>|null  $context
     * @return array{id:int, user_id:int, name:string, initials:string, employee_no:?string, email:?string, role_id:?int, role:string, role_key:?string, role_active:?bool, can_recruit:bool, can_interview:bool, active:bool, department_id:?int, department:?string, added_on:?string, system_role:?array{id:int, name:string, key:?string}, can_open_recruitment:?bool}
     */
    public static function present(object $row, ?array $context = null): array
    {
        $context ??= self::context((int) $row->sub_institute_id, [$row]);
        $membership = self::membership($row, $context);
        $name = trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? ''));
        $employeeNo = trim((string) ($row->employee_no ?? ''));

        return [
            'id' => $membership['id'],
            'user_id' => (int) $row->user_id,
            'name' => $name !== '' ? $name : 'Unknown employee',
            'initials' => self::initials($name),
            'employee_no' => $employeeNo !== '' ? $employeeNo : null,
            'email' => ($row->email ?? '') !== '' ? $row->email : null,
        ] + array_slice($membership, 1, null, true);
    }

    /** One member row of this organisation by id (live or removed), in the roster's item shape, or null. */
    public static function find(int $tenant, int $id): ?array
    {
        if ($tenant <= 0 || ! self::available()) {
            return null;
        }

        $row = DB::table('talent_team_members as m')
            ->leftJoin('tbluser as u', function ($join) use ($tenant) {
                $join->on('u.id', '=', 'm.user_id')->where('u.sub_institute_id', '=', $tenant);
            })
            ->leftJoin('hrms_departments as d', function ($join) use ($tenant) {
                $join->on('d.id', '=', 'm.department_id')->where('d.sub_institute_id', '=', $tenant);
            })
            ->leftJoin('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
            ->where('m.sub_institute_id', $tenant)
            ->where('m.id', $id)
            ->first(self::columns());

        return $row ? self::present($row, self::context($tenant, [$row])) : null;
    }

    // ── what the signed-in person may do ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Who may READ the roster and the hiring roles, decided EXACTLY as the two GET routes decide (`anyaccess:admin+hr+recruiter,/module/talent-management/administration@edit`):
     * the administrator, HR or recruiter role, or a role that holds EDIT on the Administration screen in Roles & Permissions.
     *
     * VIEW ALONE IS NOT ENOUGH, ON PURPOSE. Many ordinary roles hold View on that row so that they see the menu item (on the dev rights matrix of 21 Dec 2026, 22 of 32 Employee
     * profiles and 13 Department head profiles do), and the roster names individual employees and what they are trusted to do in hiring.
     *
     * @param  object|null  $user  the token's user (needs `user_profile_id`)
     */
    public static function canRead(int $tenant, ?object $user): bool
    {
        if (! $user || $tenant <= 0) {
            return false;
        }

        return RoleKey::satisfies(RoleKey::forUser($user), ['admin', 'hr', 'recruiter'])
            || self::holds($tenant, (int) ($user->user_profile_id ?? 0), self::ADMINISTRATION_LINK, 'edit');
    }

    /**
     * What the caller may WRITE on the Hiring team, decided EXACTLY as the write routes decide (`anyaccess:admin+hr,/module/talent-management/administration@<action>`): the
     * administrator or HR role passes by role key, anybody else needs that right on the Administration screen in Roles & Permissions. The screen uses it to hide buttons the
     * server would refuse; the server still decides. (Whether the caller may read at all is canRead(): the routes refuse a caller who may not before this is ever asked.)
     *
     * `can_manage` is true when the caller may do at least one of the three writes (add: add a member or a role, edit: change one, delete: remove a member).
     *
     * @param  object|null  $user  the token's user (needs `user_profile_id`)
     * @return array{can_manage:bool, can_add:bool, can_edit:bool, can_delete:bool}
     */
    public static function permissionsFor(int $tenant, ?object $user): array
    {
        $none = ['can_manage' => false, 'can_add' => false, 'can_edit' => false, 'can_delete' => false];

        if (! $user || $tenant <= 0) {
            return $none;
        }

        $profileId = (int) ($user->user_profile_id ?? 0);
        $byRole = RoleKey::satisfies(RoleKey::forUser($user), ['admin', 'hr']);
        $held = [];

        foreach (['add', 'edit', 'delete'] as $action) {
            $held[$action] = $byRole || self::holds($tenant, $profileId, self::ADMINISTRATION_LINK, $action);
        }

        return [
            'can_manage' => $held['add'] || $held['edit'] || $held['delete'],
            'can_add' => $held['add'],
            'can_edit' => $held['edit'],
            'can_delete' => $held['delete'],
        ];
    }

    // ── who the flags let through ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The people the hiring team lets through for one flag: ACTIVE, not removed members of this organisation whose ACTIVE role holds the flag (a member of an inactive role never
     * does; a member whose label matches no stored role is judged by the built-in definition of that label). One entry per person, ordered by name.
     *
     * "Assign recruiter" asks for `can_recruit`; the interview panel picker asks for `can_interview`.
     *
     * @param  string  $flag  'can_recruit' or 'can_interview'
     * @return array<int, array{user_id:int, name:string, role:string, role_id:?int}>  keyed by user id
     */
    public static function eligible(int $tenant, string $flag): array
    {
        if ($tenant <= 0 || ! in_array($flag, ['can_recruit', 'can_interview'], true) || ! self::available()) {
            return [];
        }

        $rows = DB::table('talent_team_members as m')
            ->join('tbluser as u', function ($join) use ($tenant) {
                $join->on('u.id', '=', 'm.user_id')->where('u.sub_institute_id', '=', $tenant)->whereNull('u.deleted_at');
            })
            ->where('m.sub_institute_id', $tenant)
            ->whereNull('m.deleted_at')
            ->where('m.active', 1)
            ->orderBy('u.first_name')
            ->orderBy('u.last_name')
            ->orderBy('m.id')
            ->get(['m.id', 'm.user_id', 'm.role', self::roleIdColumn(), 'u.first_name', 'u.last_name']);

        $index = TalentTeamRoles::index($tenant);
        $people = [];

        foreach ($rows as $row) {
            if (isset($people[(int) $row->user_id])) {
                continue;
            }

            $standing = TalentTeamRoles::standing($row, $index);

            if (! $standing[$flag]) {
                continue;
            }

            $people[(int) $row->user_id] = [
                'user_id' => (int) $row->user_id,
                'name' => trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')) ?: 'Unknown employee',
                'role' => $standing['role'],
                'role_id' => $standing['role_id'],
            ];
        }

        return $people;
    }

    // ── the pieces other readers of the same rows need ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The select list of the roster join, so every query that feeds present() reads the same columns.
     *
     * @return list<mixed>
     */
    public static function columns(): array
    {
        return [
            'm.id', 'm.sub_institute_id', 'm.user_id', 'm.department_id', 'm.role', self::roleIdColumn(), 'm.active', 'm.created_at',
            'u.first_name', 'u.last_name', self::employeeNoColumn(), 'u.email', 'u.user_profile_id',
            'd.department as department_name',
            'p.id as profile_id', 'p.name as profile_name', 'p.role_key as profile_role_key',
        ];
    }

    /**
     * The live rows joined as present() reads them (a removed row is never in it). Callers add their own where / order / limit.
     */
    public static function query(int $tenant): \Illuminate\Database\Query\Builder
    {
        return DB::table('talent_team_members as m')
            ->leftJoin('tbluser as u', function ($join) use ($tenant) {
                $join->on('u.id', '=', 'm.user_id')->where('u.sub_institute_id', '=', $tenant);
            })
            ->leftJoin('hrms_departments as d', function ($join) use ($tenant) {
                $join->on('d.id', '=', 'm.department_id')->where('d.sub_institute_id', '=', $tenant);
            })
            ->leftJoin('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
            ->where('m.sub_institute_id', $tenant)
            ->whereNull('m.deleted_at')
            ->select(self::columns());
    }

    /**
     * The lookups a set of rows needs, made once: the organisation's roles, and for each distinct system role among the rows whether it can open Recruitment.
     *
     * @param  iterable<int, object>  $rows  rows from query() / rows() / find()
     * @return array{tenant:int, roles: array{by_id: array<int, object>, by_name: array<string, object>}, recruitment: array<int, ?bool>}
     */
    public static function context(int $tenant, iterable $rows): array
    {
        $profiles = [];

        foreach ($rows as $row) {
            $system = self::systemRoleOf($row);

            if ($system !== null) {
                $profiles[$system['id']] = $system['key'];
            }
        }

        return [
            'tenant' => $tenant,
            'roles' => TalentTeamRoles::index($tenant),
            'recruitment' => self::viewMap($tenant, $profiles, self::RECRUITMENT_LINK),
        ];
    }

    // ── internals ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return mixed `m.role_id`, or a NULL of that name while the column does not exist yet */
    private static function roleIdColumn(): mixed
    {
        return self::hasRoleColumn() ? 'm.role_id' : DB::raw('NULL as role_id');
    }

    /**
     * @return mixed `u.employee_no` (the real employee number: `employee_id` is the link to the person's supervisor), or a NULL of that name on a database that lacks the column.
     *               Every real host has it; a reader asked from a small test world must not fail on it, because the Employee drawer's question never needs the number.
     */
    private static function employeeNoColumn(): mixed
    {
        return RecordSchema::hasColumn('tbluser', 'employee_no') ? 'u.employee_no' : DB::raw('NULL as employee_no');
    }

    /**
     * The membership part of an item (everything except the person).
     *
     * @param  array<string, mixed>  $context
     * @return array{id:int, role_id:?int, role:string, role_key:?string, role_active:?bool, can_recruit:bool, can_interview:bool, active:bool, department_id:?int, department:?string, added_on:?string, system_role:?array{id:int, name:string, key:?string}, can_open_recruitment:?bool}
     */
    private static function membership(object $row, array $context): array
    {
        $standing = TalentTeamRoles::standing($row, $context['roles']);
        $system = self::systemRoleOf($row);

        return [
            'id' => (int) $row->id,
            'role_id' => $standing['role_id'],
            'role' => $standing['role'],
            'role_key' => $standing['role_key'],
            'role_active' => $standing['role_active'],
            'can_recruit' => $standing['can_recruit'],
            'can_interview' => $standing['can_interview'],
            'active' => (bool) $row->active,
            'department_id' => $row->department_id ? (int) $row->department_id : null,
            'department' => ($row->department_name ?? '') !== '' ? $row->department_name : null,
            'added_on' => $row->created_at ? substr((string) $row->created_at, 0, 10) : null,
            'system_role' => $system,
            'can_open_recruitment' => $system !== null ? ($context['recruitment'][$system['id']] ?? null) : null,
        ];
    }

    /**
     * The system role a joined row carries, or null when the person has none (or the profile row is gone).
     *
     * @return array{id:int, name:string, key:?string}|null
     */
    private static function systemRoleOf(object $row): ?array
    {
        $profileId = (int) ($row->user_profile_id ?? 0);

        if ($profileId <= 0 || ($row->profile_id ?? null) === null) {
            return null;
        }

        return [
            'id' => $profileId,
            'name' => (string) ($row->profile_name ?? ''),
            'key' => RoleKey::fromProfile((object) ['role_key' => $row->profile_role_key ?? null, 'name' => $row->profile_name ?? null]),
        ];
    }

    /**
     * Whether each system role may open a screen: an administrator always; anybody else when MenuRight says they hold View on the screen's menu row.
     *
     * @param  array<int, ?string>  $profiles  profile id => its role key
     * @return array<int, ?bool>  profile id => true / false, or null when it cannot be known (no menu row, or the rights tables cannot be read)
     */
    private static function viewMap(int $tenant, array $profiles, string $link): array
    {
        if ($profiles === []) {
            return [];
        }

        try {
            $menuId = MenuRight::idForAccessLink($link);
        } catch (Throwable) {
            $menuId = null;
        }

        $answer = [];

        foreach ($profiles as $profileId => $roleKey) {
            $profileId = (int) $profileId;

            if ($roleKey === 'administrator') {
                $answer[$profileId] = true;

                continue;
            }

            if ($menuId === null) {
                $answer[$profileId] = null;

                continue;
            }

            try {
                $answer[$profileId] = MenuRight::allowed($profileId, $tenant, [(int) $menuId], 'view') !== [];
            } catch (Throwable) {
                $answer[$profileId] = null;
            }
        }

        return $answer;
    }

    /** Does the system role hold this right on the screen? A screen or a rights table that cannot be found answers no, like the gate (which then answers 403). */
    private static function holds(int $tenant, int $profileId, string $link, string $action): bool
    {
        if ($profileId <= 0) {
            return false;
        }

        try {
            $menuId = MenuRight::idForAccessLink($link);

            return $menuId !== null && MenuRight::can($profileId, (int) $menuId, $tenant, $action);
        } catch (Throwable) {
            return false;
        }
    }

    private static function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));

        if (! $parts) {
            return 'EM';
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return mb_strtoupper($first . $last);
    }
}
