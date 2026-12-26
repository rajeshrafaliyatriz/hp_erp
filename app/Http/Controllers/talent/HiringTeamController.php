<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Services\Talent\HiringTeamReader;
use App\Services\Talent\TalentTeamRoles;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The hiring team: who in this institute recruits, screens and interviews.
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────────
 *
 * `talent_team_members` held 0 rows on both hosts and had no controller, no
 * route, no model and no migration - it existed only on the databases. Audit
 * F-59 flagged it as one of five tables with no tenant column, and the proposal
 * was to drop it. The decision was to keep it and make it real, so this is the
 * feature that makes it mean something.
 *
 * ── IT WAS NEVER QUITE DEAD, WHICH MATTERS HERE ─────────────────────────────
 *
 * The table is a registered entry in the department merge/delete engine
 * (Services/Org/DepartmentMergeService.php:89). `impact()` counts rows by
 * department, `merge()` repoints department_id, and `release()` NULLs it when a
 * department is deleted. So `department_id` on these rows is already load-
 * bearing for a screen elsewhere in the product: the delete/merge confirmation
 * dialog lists "N team members" as soon as any exist.
 *
 * That is why department_id is validated against the caller's own tenant rather
 * than accepted as given - a row pointing at another institute's department
 * would surface in that institute's delete dialog.
 *
 * ── TENANCY ─────────────────────────────────────────────────────────────────
 *
 * The token decides. The request is never trusted for identity, the tenant
 * predicate lives INSIDE the id lookup rather than as a fetch-then-compare, and
 * a row belonging to another institute answers 404, not 403 - a 403 would
 * confirm that the row exists.
 *
 * ── ROLES AND RIGHTS (25 Dec 2026, Talent round 2) ──────────────────────────
 *
 * The roles a member can hold are rows of `talent_team_roles` (App\Services\Talent\TalentTeamRoles), edited by HiringRolesController; this controller only GIVES one to
 * a person. Who may read and write the roster is decided by Roles & Permissions (the Administration screen's Edit to read, and Add / Edit / Delete to write; see routes/api.php:
 * View alone is not enough to read), and the answer carries `permissions` so the screen hides what the server would refuse. A hiring role never changes the person's system role: each member is shown with the
 * system role they really have and whether it can open Recruitment (App\Services\Talent\HiringTeamReader).
 */
class HiringTeamController extends Controller
{
    use ResolvesApiIdentity;

    /**
     * The roles the roster offers while this host has no `talent_team_roles` table yet: the three every organisation starts with. Kept as a constant for the callers that name
     * them. The live list is the table (App\Services\Talent\TalentTeamRoles), edited under Manage roles; this was an ENUM on the column until the 2026_09_03_170000 migration and
     * a constant here until the 2027_02_03_100000 one.
     */
    public const ROLES = ['HR Manager', 'Recruiter', 'Interviewer'];

    /** Most employees the Add dialog is shown at once: the person narrows the list by typing, and the answer says how many there are in all. */
    public const ASSIGNABLE_CAP = 50;

    /**
     * GET /api/talent/hiring-team
     *
     * Every fact about a member (the role and whether it is switched on, the person's system role, whether that role can open Recruitment) comes from HiringTeamReader, the same
     * reader the Employee Directory drawer uses, so the two screens cannot disagree.
     */
    public function index(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            return $identity;
        }

        $tenant = $identity['sub_institute_id'];
        $permissions = HiringTeamReader::permissionsFor($tenant, $identity['user']);

        // The three built-in roles are added the first time an organisation opens its hiring team (nothing happens while the table is absent). A failure here must not take
        // the roster down: it then reads the roles that are stored.
        try {
            TalentTeamRoles::ensureFor($tenant);
        } catch (\Throwable $e) {
            report($e);
        }

        $members = HiringTeamReader::presentMany($tenant, HiringTeamReader::rows($tenant, [
            'role' => $request->input('role'),
            'active' => $request->input('active'),
            'search' => $request->input('search'),
        ]));

        $roles = $this->activeRoles($tenant);

        // Counts per role, for the roster header. Every ACTIVE role appears even at zero, so the header does not change shape as people are added.
        $counts = [];
        foreach ($roles as $role) {
            $counts[$role['name']] = 0;
        }
        foreach ($members as $member) {
            if (array_key_exists($member['role'], $counts)) {
                $counts[$member['role']]++;
            }
        }

        // Only a person who may add somebody is shown the employees who could be added: a recruiter, or a role that holds Edit on the screen, may read the roster without it.
        $assignable = $permissions['can_add']
            ? $this->assignable($tenant, trim((string) $request->input('q')))
            : ['items' => [], 'total' => 0];

        return response()->json([
            'status' => 1,
            'data' => [
                'members' => $members,
                'summary' => [
                    'total' => count($members),
                    'active' => count(array_filter($members, fn (array $member) => $member['active'])),
                    'by_role' => (object) $counts,
                ],
                'roles' => $roles,
                'assignable' => $assignable['items'],
                'assignable_total' => $assignable['total'],
                'assignable_capped' => $assignable['total'] > count($assignable['items']),
                'departments' => $this->departments($tenant),
                'permissions' => $permissions,
            ],
        ]);
    }

    /**
     * The roles a member can be given now: the switched-on roles of the organisation, or the three built-in ones (read-only, no id) while the table is absent.
     *
     * @return list<array<string, mixed>>
     */
    private function activeRoles(int $tenant): array
    {
        if (!TalentTeamRoles::available()) {
            return TalentTeamRoles::builtIns();
        }

        return array_values(array_filter(TalentTeamRoles::all($tenant), fn (array $role) => $role['active']));
    }

    /**
     * Active employees of this organisation who are not already on the team, narrowed by `q` (every word must match the name, the employee number or the e-mail), at most
     * ASSIGNABLE_CAP of them, and how many there are in all.
     *
     * Served with the roster rather than from a separate directory call so the picker can only ever offer a valid choice: the alternative is a form that lets you select
     * somebody the endpoint will then refuse. ACTIVE means `tbluser.status = 1` (the column is 1 / 0, never the word 'active') and not deleted. The employee number is
     * `tbluser.employee_no`: `employee_id` is the link to the person's supervisor, not a number.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function assignable(int $tenant, string $q): array
    {
        $taken = HiringTeamReader::available()
            ? DB::table('talent_team_members')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->pluck('user_id')->all()
            : [];

        $query = DB::table('tbluser as u')
            ->leftJoin('hrms_departments as d', function ($join) use ($tenant) {
                $join->on('d.id', '=', 'u.department_id')->where('d.sub_institute_id', '=', $tenant);
            })
            ->where('u.sub_institute_id', $tenant)
            ->whereNull('u.deleted_at')
            ->where('u.status', 1)
            ->when($taken !== [], fn ($users) => $users->whereNotIn('u.id', $taken));

        foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = '%' . $word . '%';

            $query->where(function ($match) use ($like) {
                $match->where('u.first_name', 'like', $like)
                    ->orWhere('u.last_name', 'like', $like)
                    ->orWhere('u.employee_no', 'like', $like)
                    ->orWhere('u.email', 'like', $like);
            });
        }

        $total = (clone $query)->count();

        $items = $query
            ->orderBy('u.first_name')
            ->orderBy('u.last_name')
            ->orderBy('u.id')
            ->limit(self::ASSIGNABLE_CAP)
            ->get(['u.id', 'u.first_name', 'u.last_name', 'u.employee_no', 'u.department_id', 'd.department'])
            ->map(fn ($u) => [
                'id' => (int) $u->id,
                'name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: 'Unknown employee',
                'employee_no' => trim((string) $u->employee_no) !== '' ? trim((string) $u->employee_no) : null,
                'department_id' => $u->department_id ? (int) $u->department_id : null,
                'department' => $u->department ?: null,
            ])
            ->all();

        return ['items' => $items, 'total' => $total];
    }

    private function departments(int $tenant): array
    {
        return DB::table('hrms_departments')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->orderBy('department')
            ->get(['id', 'department'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'name' => $d->department])
            ->all();
    }

    /** POST /api/talent/hiring-team */
    public function store(Request $request)
    {
        $tenant = $this->apiTenantId($request);

        if (!$tenant) {
            return response()->json(['status' => 0, 'message' => 'Unauthenticated'], 401);
        }

        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer',
            'department_id' => 'nullable|integer',
            // The hiring role: `role_id` (an id from the roles list) or, from an older screen, the role's name. Either way the NAME is what is stored on the row, as a label copy.
            'role' => ['nullable', 'string', 'max:100'],
            'role_id' => ['nullable', 'integer'],
            'active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $data = $validator->validated();

        if (blank($data['role'] ?? null) && blank($data['role_id'] ?? null)) {
            return response()->json(['status' => 0, 'message' => 'Choose a role for this person.'], 422);
        }

        try {
            $role = TalentTeamRoles::resolveForMember($tenant, $data['role_id'] ?? null, $data['role'] ?? null);
        } catch (DomainException $refused) {
            return response()->json(['status' => 0, 'message' => $refused->getMessage()], $refused->getCode() ?: 422);
        }

        /*
         * The subject must belong to the caller's tenant.
         *
         * Sprint 1b found this exact hole in the mobility controllers: the
         * tenant guard lived only in the WHERE of the write, so a foreign
         * user_id passed validation and inserted a row attributed to the
         * caller's institute. Check the subject, not just the writer.
         */
        $subject = DB::table('tbluser')
            ->where('sub_institute_id', $tenant)
            ->where('id', $data['user_id'])
            ->whereNull('deleted_at')
            ->first(['id', 'department_id']);

        if (!$subject) {
            return response()->json(['status' => 0, 'message' => 'Selected employee not found'], 404);
        }

        $departmentId = $this->resolveDepartment($tenant, $data['department_id'] ?? null, $subject->department_id);

        if ($departmentId === false) {
            return response()->json(['status' => 0, 'message' => 'Selected department not found'], 404);
        }

        // One roster entry per person. Re-adding somebody already on the team is
        // a mistake worth naming rather than a silent second row.
        $existing = DB::table('talent_team_members')
            ->where('sub_institute_id', $tenant)
            ->where('user_id', $subject->id)
            ->whereNull('deleted_at')
            ->exists();

        if ($existing) {
            return response()->json([
                'status' => 0,
                'message' => 'That person is already on the hiring team.',
            ], 422);
        }

        $row = [
            'sub_institute_id' => $tenant,
            'user_id' => $subject->id,
            'department_id' => $departmentId,
            'role' => $role['label'],
            'active' => array_key_exists('active', $data) ? (int) $data['active'] : 1,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // the id of the role, once this host has the column (before that the label alone says which role it is)
        if (HiringTeamReader::hasRoleColumn()) {
            $row['role_id'] = $role['role_id'];
        }

        $id = DB::transaction(fn () => DB::table('talent_team_members')->insertGetId($row));

        return response()->json([
            'status' => 1,
            'message' => 'Added to the hiring team',
            'data' => HiringTeamReader::find($tenant, (int) $id),
        ], 201);
    }

    /** PUT /api/talent/hiring-team/{id} */
    public function update(Request $request, $id)
    {
        $tenant = $this->apiTenantId($request);

        if (!$tenant) {
            return response()->json(['status' => 0, 'message' => 'Unauthenticated'], 401);
        }

        // Tenant predicate inside the lookup, so another institute's row is
        // indistinguishable from one that does not exist.
        $member = DB::table('talent_team_members')
            ->where('sub_institute_id', $tenant)
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first();

        if (!$member) {
            return response()->json(['status' => 0, 'message' => 'Team member not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'department_id' => 'nullable|integer',
            'role' => ['sometimes', 'nullable', 'string', 'max:100'],
            'role_id' => ['sometimes', 'nullable', 'integer'],
            'active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $data = $validator->validated();
        $changes = ['updated_at' => now()];

        if (array_key_exists('role', $data) || array_key_exists('role_id', $data)) {
            if (blank($data['role'] ?? null) && blank($data['role_id'] ?? null)) {
                return response()->json(['status' => 0, 'message' => 'Choose a role for this person.'], 422);
            }

            // Saving the role a person already holds is not a change, so it is not refused when that role has since been switched off.
            $heldId = $member->role_id ?? null;
            $same = !blank($data['role_id'] ?? null)
                ? $heldId !== null && (int) $data['role_id'] === (int) $heldId
                : TalentTeamRoles::fold((string) $data['role']) === TalentTeamRoles::fold((string) $member->role);

            if (!$same) {
                try {
                    $role = TalentTeamRoles::resolveForMember($tenant, $data['role_id'] ?? null, $data['role'] ?? null);
                } catch (DomainException $refused) {
                    return response()->json(['status' => 0, 'message' => $refused->getMessage()], $refused->getCode() ?: 422);
                }

                $changes['role'] = $role['label'];

                if (HiringTeamReader::hasRoleColumn()) {
                    $changes['role_id'] = $role['role_id'];
                }
            }
        }

        if (array_key_exists('active', $data)) {
            $changes['active'] = (int) $data['active'];
        }

        if (array_key_exists('department_id', $data)) {
            $departmentId = $this->resolveDepartment($tenant, $data['department_id'], null);

            if ($departmentId === false) {
                return response()->json(['status' => 0, 'message' => 'Selected department not found'], 404);
            }

            $changes['department_id'] = $departmentId;
        }

        DB::transaction(fn () => DB::table('talent_team_members')->where('id', $member->id)->update($changes));

        return response()->json([
            'status' => 1,
            'message' => 'Hiring team updated',
            'data' => HiringTeamReader::find($tenant, (int) $member->id),
        ]);
    }

    /** DELETE /api/talent/hiring-team/{id} */
    public function destroy(Request $request, $id)
    {
        $tenant = $this->apiTenantId($request);

        if (!$tenant) {
            return response()->json(['status' => 0, 'message' => 'Unauthenticated'], 401);
        }

        $member = DB::table('talent_team_members')
            ->where('sub_institute_id', $tenant)
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first(['id']);

        if (!$member) {
            return response()->json(['status' => 0, 'message' => 'Team member not found'], 404);
        }

        /*
         * Soft delete. The `deleted_at` column arrived with this feature's
         * migration for exactly this reason - the audit's complaint about
         * s_mobility_talent_pool_members was that removeMember() hard deletes
         * with no audit trail. Removing somebody from a hiring team is a record
         * worth keeping.
         */
        DB::table('talent_team_members')->where('id', $member->id)->update([
            'deleted_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 1, 'message' => 'Removed from the hiring team']);
    }

    /* ------------------------------------------------------------------ */

    /**
     * A department id that belongs to this tenant, or the fallback, or false.
     *
     * False, not null, because "not found" and "deliberately none" are different
     * answers and the caller has to be able to tell them apart.
     *
     * @return int|null|false
     */
    private function resolveDepartment(int $tenant, $requested, $fallback)
    {
        $candidate = $requested !== null && $requested !== '' ? (int) $requested : null;

        if ($candidate === null) {
            // The person's own department, but only if it is really this
            // tenant's - tbluser.department_id has dangling values in this data.
            if (!$fallback) {
                return null;
            }

            $ownDepartmentIsOurs = DB::table('hrms_departments')
                ->where('sub_institute_id', $tenant)
                ->where('id', $fallback)
                ->whereNull('deleted_at')
                ->exists();

            return $ownDepartmentIsOurs ? (int) $fallback : null;
        }

        $ok = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenant)
            ->where('id', $candidate)
            ->whereNull('deleted_at')
            ->exists();

        return $ok ? $candidate : false;
    }
}
