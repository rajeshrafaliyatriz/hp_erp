<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Support\RoleKey;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * THE HIRING ROLES OF ONE ORGANISATION (25 Dec 2026, Talent round 2, track H-B1).
 *
 * Until now the roles a hiring team member could hold were a constant in two places (HiringTeamController::ROLES and the front end's HIRING_TEAM_ROLES). They now live in
 * `talent_team_roles`, one list per organisation, and the three the screen always had are seeded lazily the way StandardRoles::ensureFor seeds the nine system roles.
 *
 * ── WHAT A HIRING ROLE IS, AND WHAT IT IS NOT ──────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A hiring role carries two FLAGS that other parts of the product read (`can_recruit`: may be chosen in "Assign recruiter"; `can_interview`: is listed first in the interview
 * panel picker) and an optional LINK to a system role (`profile_id`, one of the nine standard roles of the same organisation). It does NOT carry rights: Roles & Permissions
 * stores rights per system role and per screen only, a person has ONE system role, and adding somebody to a hiring role never changes it. The link is shown next to each member
 * so a person can see at once when a member's own system role cannot open Recruitment.
 *
 * ── THE RULES ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   - `role_key` is minted from the first name, never changes and is unique per organisation (a rename keeps it). It is for code, `name` is for people.
 *   - A role is DEACTIVATED, never deleted. An inactive role cannot be given to anybody; people who already hold it keep the label and stop counting for the flags.
 *   - `talent_team_members.role` stays as the label copy of the role's name (live is non-strict and truncates silently, so the name is validated to 30 characters first).
 *     A rename rewrites that copy for the role's members in the same transaction.
 *   - A member row that has no `role_id` (every row that existed before this feature) is matched to a role BY LABEL, case-insensitively. No data is updated by the migration.
 *   - Every method is tolerant of the table not existing yet (the migration is applied on each host on its own day): reads answer empty, writes refuse with one plain 409.
 *
 * ── ERRORS ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The writers throw a DomainException whose message is a plain English sentence for the person and whose code is the HTTP status the controller answers with (404, 409, 422).
 */
final class TalentTeamRoles
{
    public const TABLE = 'talent_team_roles';

    /** The longest role name: the label copy on a member row is varchar(30). */
    public const NAME_MAX = 30;

    public const NOT_READY = 'This feature is not ready on this server yet.';

    /**
     * The roles every organisation starts with, in the order they are listed.
     *
     * `system_key` is the standard system role the role is linked to when the organisation has one (the link is a convenience the administrator can change);
     * `hr_manager` and `recruiter` are keys of App\Support\RoleKey::ALL.
     *
     * @var array<string, array{name:string, can_recruit:bool, can_interview:bool, system_key:?string, sort_order:int}>
     */
    public const DEFAULTS = [
        'hr_manager' => ['name' => 'HR Manager', 'can_recruit' => true, 'can_interview' => true, 'system_key' => 'hr_manager', 'sort_order' => 10],
        'recruiter' => ['name' => 'Recruiter', 'can_recruit' => true, 'can_interview' => true, 'system_key' => 'recruiter', 'sort_order' => 20],
        'interviewer' => ['name' => 'Interviewer', 'can_recruit' => false, 'can_interview' => true, 'system_key' => null, 'sort_order' => 30],
    ];

    // ── reading ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Has this host the table yet? */
    public static function available(): bool
    {
        return RecordSchema::hasTable(self::TABLE);
    }

    /**
     * The raw rows of one organisation in list order; empty when the table is absent.
     *
     * @return list<object>
     */
    public static function rows(int $tenant, bool $activeOnly = false): array
    {
        if ($tenant <= 0 || ! self::available()) {
            return [];
        }

        return DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)
            ->when($activeOnly, fn ($q) => $q->where('active', 1))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** A label as compared: trimmed, inner runs of white space collapsed, lower case. */
    public static function fold(?string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $text) ?? ''), 'UTF-8');
    }

    /**
     * The built-in role a label names, or null. This is what a member whose label matches no stored role (the table is absent, or this organisation has not been seeded yet) is
     * judged by, so "Assign recruiter" keeps working before the migration or the first visit to the roster.
     *
     * @return array{role_key:string, name:string, can_recruit:bool, can_interview:bool, system_key:?string, sort_order:int}|null
     */
    public static function defaultFor(?string $label): ?array
    {
        $needle = self::fold($label);

        if ($needle === '') {
            return null;
        }

        foreach (self::DEFAULTS as $key => $definition) {
            if (self::fold($definition['name']) === $needle) {
                return ['role_key' => $key] + $definition;
            }
        }

        return null;
    }

    /**
     * The organisation's roles indexed for the two ways a member names one. THE one place that rule is written: a member holds the role its `role_id` points at; a member
     * with no (or a dangling) `role_id` holds the role whose NAME is its label.
     *
     * @return array{by_id: array<int, object>, by_name: array<string, object>}
     */
    public static function index(int $tenant): array
    {
        $byId = [];
        $byName = [];

        foreach (self::rows($tenant) as $role) {
            $byId[(int) $role->id] = $role;
            $byName[self::fold((string) $role->name)] ??= $role;
        }

        return ['by_id' => $byId, 'by_name' => $byName];
    }

    /**
     * The stored role a member row holds, or null when it holds none (a label this organisation never stored).
     *
     * @param  object  $member  needs `role`, and `role_id` when the column exists
     * @param  array{by_id: array<int, object>, by_name: array<string, object>}  $index  from index()
     */
    public static function roleOf(object $member, array $index): ?object
    {
        $id = isset($member->role_id) && $member->role_id !== null ? (int) $member->role_id : null;

        if ($id !== null && isset($index['by_id'][$id])) {
            return $index['by_id'][$id];
        }

        return $index['by_name'][self::fold((string) ($member->role ?? ''))] ?? null;
    }

    /**
     * What a member row is worth to the rest of the product: its role, whether that role is switched on, and the two flags. The flags are false for an inactive role, and
     * come from the built-in definition when no stored role matches.
     *
     * @param  array{by_id: array<int, object>, by_name: array<string, object>}  $index
     * @return array{role_id:?int, role:string, role_key:?string, role_active:?bool, can_recruit:bool, can_interview:bool}
     */
    public static function standing(object $member, array $index): array
    {
        $role = self::roleOf($member, $index);

        if ($role !== null) {
            $active = (int) $role->active === 1;

            return [
                'role_id' => (int) $role->id,
                'role' => (string) $role->name,
                'role_key' => (string) $role->role_key,
                'role_active' => $active,
                'can_recruit' => $active && (int) $role->can_recruit === 1,
                'can_interview' => $active && (int) $role->can_interview === 1,
            ];
        }

        $label = trim((string) ($member->role ?? ''));
        $default = self::defaultFor($label);

        return [
            'role_id' => null,
            'role' => $label,
            'role_key' => $default['role_key'] ?? null,
            'role_active' => null,
            'can_recruit' => $default['can_recruit'] ?? false,
            'can_interview' => $default['can_interview'] ?? false,
        ];
    }

    /**
     * The organisation's roles as the screen lists them, with how many live members hold each.
     *
     * @return list<array{id:int, role_key:string, name:string, can_recruit:bool, can_interview:bool, profile_id:?int, profile_name:?string, sort_order:int, active:bool, member_count:int}>
     */
    public static function all(int $tenant): array
    {
        $rows = self::rows($tenant);

        if ($rows === []) {
            return [];
        }

        $counts = self::memberCounts($tenant);
        $names = self::profileNames(array_map(static fn ($role) => $role->profile_id, $rows));

        return array_map(static fn ($role) => self::present($role, $counts[(int) $role->id] ?? 0, $names), $rows);
    }

    /**
     * One role as the API answers it.
     *
     * @param  array<int, string>  $profileNames  profile id => name
     * @return array{id:int, role_key:string, name:string, can_recruit:bool, can_interview:bool, profile_id:?int, profile_name:?string, sort_order:int, active:bool, member_count:int}
     */
    public static function present(object $role, int $memberCount, array $profileNames): array
    {
        $profileId = $role->profile_id !== null ? (int) $role->profile_id : null;

        return [
            'id' => (int) $role->id,
            'role_key' => (string) $role->role_key,
            'name' => (string) $role->name,
            'can_recruit' => (int) $role->can_recruit === 1,
            'can_interview' => (int) $role->can_interview === 1,
            'profile_id' => $profileId,
            'profile_name' => $profileId !== null ? ($profileNames[$profileId] ?? null) : null,
            'sort_order' => (int) $role->sort_order,
            'active' => (int) $role->active === 1,
            'member_count' => $memberCount,
        ];
    }

    /**
     * The built-in roles in the shape the API answers when the table is absent (read-only: nobody can change them until the migration has been applied).
     *
     * @return list<array{id:null, role_key:string, name:string, can_recruit:bool, can_interview:bool, profile_id:null, profile_name:null, sort_order:int, active:bool, member_count:int}>
     */
    public static function builtIns(): array
    {
        $out = [];

        foreach (self::DEFAULTS as $key => $definition) {
            $out[] = [
                'id' => null,
                'role_key' => $key,
                'name' => $definition['name'],
                'can_recruit' => $definition['can_recruit'],
                'can_interview' => $definition['can_interview'],
                'profile_id' => null,
                'profile_name' => null,
                'sort_order' => $definition['sort_order'],
                'active' => true,
                'member_count' => 0,
            ];
        }

        return $out;
    }

    /**
     * The system roles a hiring role may be linked to: the live roles of THIS organisation that resolve to one of the nine standard keys. A role made on the Roles &
     * Permissions screen has no `role_key`, fails every `profile:` and `subject:` gate, and would promise access the API refuses, so it is not offered.
     *
     * DECIDED IN PHP, NEVER IN SQL: `tbluserprofilemaster.role_key` is EMPTY on live (measured 25 Dec 2026), so a filter on it returns nothing. Each profile is resolved with
     * RoleKey::fromProfile (the stored key, else the exact legacy name such as "HR" or "Admin"); a profile that does not resolve is not offered.
     *
     * @return list<array{id:int, name:string, role_key:string}>
     */
    public static function profiles(int $tenant): array
    {
        if ($tenant <= 0) {
            return [];
        }

        $out = [];

        $rows = DB::table('tbluserprofilemaster')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereNull('status')->orWhereIn('status', [1, '1']);
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'role_key']);

        foreach ($rows as $profile) {
            $key = RoleKey::fromProfile($profile);

            if ($key !== null && in_array($key, RoleKey::ALL, true)) {
                $out[] = ['id' => (int) $profile->id, 'name' => (string) $profile->name, 'role_key' => $key];
            }
        }

        return $out;
    }

    // ── seeding ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Make sure this organisation has the three built-in roles. Idempotent and safe to call on every request: it asks for the keys it holds, adds only the missing ones, and a
     * second request that seeds the same key first is refused by the UNIQUE(sub_institute_id, role_key) index, which is the outcome wanted. A no-op while the table is absent.
     * It never changes a role that exists (a renamed, switched-off or re-flagged default stays as the administrator left it).
     *
     * @return bool true when it added at least one role
     */
    public static function ensureFor(int $tenant): bool
    {
        if ($tenant <= 0 || ! self::available()) {
            return false;
        }

        $held = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->pluck('role_key')->map(static fn ($key) => (string) $key)->all();
        $added = false;
        $profiles = null;

        foreach (self::DEFAULTS as $key => $definition) {
            if (in_array($key, $held, true)) {
                continue;
            }

            // Read once, and only when a default is really being added. The link is decided in PHP (RoleKey::fromProfile), never by an SQL filter on role_key: that column is empty on live.
            $profiles ??= self::linkableProfiles($tenant);

            try {
                DB::table(self::TABLE)->insert([
                    'sub_institute_id' => $tenant,
                    'role_key' => $key,
                    'name' => $definition['name'],
                    'can_recruit' => $definition['can_recruit'] ? 1 : 0,
                    'can_interview' => $definition['can_interview'] ? 1 : 0,
                    'profile_id' => self::firstProfileWithKey($profiles, $definition['system_key']),
                    'sort_order' => $definition['sort_order'],
                    'active' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $added = true;
            } catch (QueryException) {
                // another request seeded this key between the read above and the insert: the unique index refused the duplicate, which is the outcome wanted
            }
        }

        return $added;
    }

    // ── writing ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Add a role.
     *
     * @param  array{name?:mixed, can_recruit?:mixed, can_interview?:mixed, profile_id?:mixed}  $in
     * @return array{id:int, role_key:string, name:string, can_recruit:bool, can_interview:bool, profile_id:?int, profile_name:?string, sort_order:int, active:bool, member_count:int}
     *
     * @throws DomainException 409 when the table is absent, 422 for a refused value
     */
    public static function create(int $tenant, array $in): array
    {
        self::requireTable();
        self::ensureFor($tenant);

        $name = self::cleanName($in['name'] ?? null);
        self::assertNameFree($tenant, $name, null);
        $profileId = self::checkedProfile($tenant, $in['profile_id'] ?? null);

        try {
            $id = (int) DB::table(self::TABLE)->insertGetId([
                'sub_institute_id' => $tenant,
                'role_key' => self::mintKey($tenant, $name),
                'name' => $name,
                'can_recruit' => self::flag($in['can_recruit'] ?? false),
                'can_interview' => self::flag($in['can_interview'] ?? false),
                'profile_id' => $profileId,
                'sort_order' => (int) DB::table(self::TABLE)->where('sub_institute_id', $tenant)->max('sort_order') + 10,
                'active' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException) {
            throw new DomainException('That role could not be saved. Please try again.', 409);
        }

        return self::one($tenant, $id);
    }

    /**
     * Change a role: any of name, the two flags, the system role link, active and sort_order. A rename keeps `role_key` and rewrites the label copy of the role's members in
     * the same transaction.
     *
     * @param  array<string, mixed>  $in
     * @return array{id:int, role_key:string, name:string, can_recruit:bool, can_interview:bool, profile_id:?int, profile_name:?string, sort_order:int, active:bool, member_count:int}
     *
     * @throws DomainException 404 for a role of another organisation (or none), 409 when the table is absent, 422 for a refused value
     */
    public static function update(int $tenant, int $id, array $in): array
    {
        self::requireTable();
        self::ensureFor($tenant);

        $role = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('id', $id)->first();

        if (! $role) {
            throw new DomainException('That hiring role was not found.', 404);
        }

        $changes = [];
        $renamedFrom = null;

        if (array_key_exists('name', $in)) {
            $name = self::cleanName($in['name']);

            if ($name !== (string) $role->name) {
                self::assertNameFree($tenant, $name, $id);
                $changes['name'] = $name;
                $renamedFrom = (string) $role->name;
            }
        }

        foreach (['can_recruit', 'can_interview', 'active'] as $column) {
            if (array_key_exists($column, $in)) {
                $changes[$column] = self::flag($in[$column]);
            }
        }

        if (array_key_exists('profile_id', $in)) {
            $wanted = self::checkedProfile($tenant, $in['profile_id'], $role->profile_id !== null ? (int) $role->profile_id : null);
            $changes['profile_id'] = $wanted;
        }

        if (array_key_exists('sort_order', $in)) {
            $changes['sort_order'] = max(0, min(65535, (int) $in['sort_order']));
        }

        if ($changes !== []) {
            $changes['updated_at'] = now();

            DB::transaction(function () use ($tenant, $id, $changes, $renamedFrom): void {
                DB::table(self::TABLE)->where('id', $id)->update($changes);

                if ($renamedFrom !== null) {
                    self::rewriteLabelCopy($tenant, $id, $renamedFrom, (string) $changes['name']);
                }
            });
        }

        return self::one($tenant, $id);
    }

    /**
     * The role a member is being given, from what the request named: the role's id, or (an older screen) its label. Returns what to store on the member row.
     *
     * An unknown role is refused, and so is an inactive one. While the table is absent only the three built-in labels are accepted and no role id is stored.
     *
     * @return array{role_id:?int, label:string}
     *
     * @throws DomainException 422
     */
    public static function resolveForMember(int $tenant, mixed $roleId, mixed $label): array
    {
        $label = trim((string) $label);

        if (! self::available()) {
            $default = self::defaultFor($label);

            if ($default === null) {
                throw new DomainException('Choose one of the hiring roles on the list.', 422);
            }

            return ['role_id' => null, 'label' => $default['name']];
        }

        self::ensureFor($tenant);
        $index = self::index($tenant);

        if ($roleId !== null && $roleId !== '') {
            $role = $index['by_id'][(int) $roleId] ?? null;
        } else {
            $role = $index['by_name'][self::fold($label)] ?? null;
        }

        if ($role === null) {
            throw new DomainException('Choose one of the hiring roles on the list.', 422);
        }

        if ((int) $role->active !== 1) {
            throw new DomainException('The role "' . $role->name . '" is switched off. Choose another role, or switch it on under Manage roles.', 422);
        }

        return ['role_id' => (int) $role->id, 'label' => (string) $role->name];
    }

    // ── internals ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private static function requireTable(): void
    {
        if (! self::available()) {
            throw new DomainException(self::NOT_READY, 409);
        }
    }

    /** @return array{id:int, role_key:string, name:string, can_recruit:bool, can_interview:bool, profile_id:?int, profile_name:?string, sort_order:int, active:bool, member_count:int} */
    private static function one(int $tenant, int $id): array
    {
        foreach (self::all($tenant) as $role) {
            if ($role['id'] === $id) {
                return $role;
            }
        }

        throw new DomainException('That hiring role was not found.', 404);
    }

    private static function cleanName(mixed $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name) ?? '');

        if ($name === '') {
            throw new DomainException('Give the role a name.', 422);
        }

        if (mb_strlen($name) > self::NAME_MAX) {
            throw new DomainException('A role name can have at most ' . self::NAME_MAX . ' characters.', 422);
        }

        return $name;
    }

    private static function assertNameFree(int $tenant, string $name, ?int $exceptId): void
    {
        foreach (self::rows($tenant) as $role) {
            if ((int) $role->id !== $exceptId && self::fold((string) $role->name) === self::fold($name)) {
                throw new DomainException('There is already a role called "' . $role->name . '". Choose a different name.', 422);
            }
        }
    }

    /** The key minted from the first name: lower case words joined by underscores, unique inside the organisation, never changed afterwards. */
    private static function mintKey(int $tenant, string $name): string
    {
        $base = Str::slug($name, '_');
        $base = $base !== '' ? substr($base, 0, 34) : 'role';
        $taken = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->pluck('role_key')->map(static fn ($key) => (string) $key)->all();
        $key = $base;

        for ($n = 2; in_array($key, $taken, true); $n++) {
            $key = $base . '_' . $n;
        }

        return $key;
    }

    private static function flag(mixed $value): int
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }

    /**
     * A system role id that may be linked, or null for "none". A value equal to the one already stored is accepted as it is (a role whose link went stale can still be saved).
     *
     * @throws DomainException 422
     */
    private static function checkedProfile(int $tenant, mixed $profileId, ?int $current = null): ?int
    {
        if ($profileId === null || $profileId === '' || $profileId === false) {
            return null;
        }

        if (! is_numeric($profileId)) {
            throw new DomainException('Choose a system role from the list, or None.', 422);
        }

        $profileId = (int) $profileId;

        if ($current !== null && $profileId === $current) {
            return $profileId;
        }

        foreach (self::profiles($tenant) as $profile) {
            if ($profile['id'] === $profileId) {
                return $profileId;
            }
        }

        throw new DomainException('That system role cannot be linked. Only the standard roles of this organisation can be.', 422);
    }

    /**
     * profiles(), for the seed: the link is a convenience, so a database that cannot answer (a profile table without these columns) simply means "no link".
     *
     * @return list<array{id:int, name:string, role_key:string}>
     */
    private static function linkableProfiles(int $tenant): array
    {
        try {
            return self::profiles($tenant);
        } catch (QueryException) {
            return [];
        }
    }

    /**
     * The lowest-numbered of these profiles that resolves to the standard key, or null (the link is optional). Pure: the list came from profiles(), where every profile was
     * resolved by RoleKey::fromProfile.
     *
     * @param  list<array{id:int, name:string, role_key:string}>  $profiles
     */
    private static function firstProfileWithKey(array $profiles, ?string $systemKey): ?int
    {
        if ($systemKey === null) {
            return null;
        }

        $found = null;

        foreach ($profiles as $profile) {
            if ($profile['role_key'] === $systemKey && ($found === null || $profile['id'] < $found)) {
                $found = $profile['id'];
            }
        }

        return $found;
    }

    /**
     * The label copy follows a rename: every member row of the organisation that holds the role (by id, or by the old label when it has no id yet) gets the new name, and the
     * role's id when the column exists, so the next lookup no longer depends on the label.
     */
    private static function rewriteLabelCopy(int $tenant, int $roleId, string $oldName, string $newName): void
    {
        if (! RecordSchema::hasTable('talent_team_members')) {
            return;
        }

        $hasRoleId = RecordSchema::hasColumn('talent_team_members', 'role_id');
        $old = self::fold($oldName);

        $query = DB::table('talent_team_members')->where('sub_institute_id', $tenant)->where(function ($w) use ($hasRoleId, $roleId, $old) {
            if ($hasRoleId) {
                $w->where('role_id', $roleId)->orWhere(function ($legacy) use ($old) {
                    $legacy->whereNull('role_id')->whereRaw('LOWER(role) = ?', [$old]);
                });
            } else {
                $w->whereRaw('LOWER(role) = ?', [$old]);
            }
        });

        $query->update(['role' => $newName] + ($hasRoleId ? ['role_id' => $roleId] : []));
    }

    /**
     * Live members per role id.
     *
     * @return array<int, int>
     */
    private static function memberCounts(int $tenant): array
    {
        if (! RecordSchema::hasTable('talent_team_members')) {
            return [];
        }

        $hasRoleId = RecordSchema::hasColumn('talent_team_members', 'role_id');
        $index = self::index($tenant);
        $counts = [];

        $members = DB::table('talent_team_members')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->get($hasRoleId ? ['role', 'role_id'] : ['role']);

        foreach ($members as $member) {
            $role = self::roleOf($member, $index);

            if ($role !== null) {
                $counts[(int) $role->id] = ($counts[(int) $role->id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param  list<mixed>  $ids
     * @return array<int, string>  profile id => name
     */
    private static function profileNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn ($id) => $id !== null ? (int) $id : 0, $ids))));

        if ($ids === []) {
            return [];
        }

        $names = [];

        foreach (DB::table('tbluserprofilemaster')->whereIn('id', $ids)->get(['id', 'name']) as $profile) {
            $names[(int) $profile->id] = (string) $profile->name;
        }

        return $names;
    }
}
