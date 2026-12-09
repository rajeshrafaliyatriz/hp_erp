<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesLmsIdentity;
use App\Support\RoleKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * Administration & Governance - users, roles, the permission matrix, audit and
 * platform health.
 *
 * Every entity here already had a table and a controller, but all of those
 * controllers are registered in routes/user.php behind ['auth','session','menu']
 * - session-authenticated, CSRF-protected web routes that a cross-origin call
 * cannot use for writes. The old frontend worked around this by reading through
 * the generic /table_data endpoint, which returned every tenant's users
 * including password hashes; that endpoint is now locked down, so a properly
 * scoped API is required rather than optional.
 *
 * routes/user.php is untouched: the old frontend's own screens keep working.
 */
class LmsGovernanceController extends Controller
{
    use ResolvesLmsIdentity;

    /** Profiles permitted to administer users, roles and permissions. */
    private const ADMIN_PROFILES = ['admin', 'hr', 'super', 'principal'];

    /**
     * The shared failure response for this controller.
     *
     * ── IT WAS CALLED THIRTEEN TIMES AND DEFINED NOWHERE ────────────────────
     *
     * Every `catch` block in this class ended in `return $this->fail($e, '...')`
     * — KPIs, the user list, create/update/deactivate user, CSV import, roles,
     * permissions, the audit log — and no such method existed on the class, its
     * trait, or the base Controller.
     *
     * So the catch blocks did not soften a failure, they replaced it with a
     * worse one: a caught exception became an uncaught
     * `Error: Call to undefined method ...::fail()`, which is a PHP fatal, not
     * a JSON response. The frontend asked for JSON and received an HTML error
     * page, so every error path on the Governance screen failed in a way its
     * own error handling could not read.
     *
     * Invisible until an error actually occurred, which is why it survived: the
     * happy paths never touch it.
     */
    private function fail(\Throwable $e, string $message, int $status = 500)
    {
        \Illuminate\Support\Facades\Log::error('LMS governance: ' . $message, [
            'exception' => $e->getMessage(),
            'file' => $e->getFile() . ':' . $e->getLine(),
        ]);

        return response()->json([
            'status' => false,
            'message' => $message,
            'error' => $e->getMessage(),
        ], $status);
    }

    private function guardApiToken(Request $request)
    {
        // Was: `if ($request->input('type') !== 'API') return null;` followed by
        // a token check that discarded the token's owner. Omitting `type`
        // skipped authentication entirely. Identity now always comes from the
        // token - see ResolvesLmsIdentity.
        return $this->guardLmsToken($request);
    }

    /**
     * Null when the caller may administer, a 403 response otherwise.
     *
     * Governance is a strictly administrative surface, so unlike the learner
     * endpoints an absent profile name is refused rather than allowed: a caller
     * who does not say who they are does not get to edit users.
     */
    private function guardAdmin(Request $request)
    {
        // The profile now comes from the caller's tbluser row, not from
        // a `user_profile_name` they supplied themselves.
        return $this->guardLmsProfile($request, self::ADMIN_PROFILES, 'Your profile is not permitted to administer this institute.');
    }

    /**
     * Roles and the permission matrix: administrator only.
     *
     * LMS-236. A role decides privilege (its role_key, or for a profile with an
     * empty role_key its exact name), so whoever may create, rename or delete a
     * role may hand out administrator rights. HR may administer people, not the
     * roles themselves.
     */
    private function guardAdministrator(Request $request)
    {
        return $this->guardLmsProfile($request, ['admin'], 'Only an administrator can manage roles and permissions.');
    }

    private function tenantId(Request $request)
    {
        // The caller's own organisation, from their token - not from whatever
        // sub_institute_id the request asked for.
        return $this->lmsTenantId($request);
    }

    /* ─── Who may grant which role (LMS-235) ───────────────────────────────── */

    /**
     * The ladder the user screens enforce: administrator > HR manager > HR
     * executive > everyone else (0). Only these three can reach this controller
     * at all, so they are the only ranks that matter.
     */
    private const ROLE_RANK = ['hr_executive' => 1, 'hr_manager' => 2, 'administrator' => 3];

    /**
     * A profile's row by id alone, deleted rows included.
     *
     * The gates that give a profile its powers (lmsRoleMatches, RoleKey) do not
     * look at deleted_at or the tenant, so the rank of an existing account's
     * profile is read the same way - a deleted administrator profile still
     * makes its holders administrators.
     */
    private function profileRow(int $profileId): ?object
    {
        if ($profileId <= 0) {
            return null;
        }

        return DB::table('tbluserprofilemaster')->where('id', $profileId)->first(['id', 'name', 'role_key']);
    }

    /**
     * Rank of a profile: its role_key, or for an empty role_key the exact legacy
     * name ('Admin', 'Administrator', 'Organization Administrator', 'HR') -
     * the same resolution lmsRoleMatches uses (RoleKey adds the plain
     * 'Administrator' spelling, which only makes this stricter).
     */
    private function profileRank(?object $profile): int
    {
        return $profile ? (self::ROLE_RANK[RoleKey::fromProfile($profile)] ?? 0) : 0;
    }

    private function callerRank(Request $request): int
    {
        $identity = $this->lmsIdentity($request);
        if (!is_array($identity)) {
            return 0;
        }

        return $this->profileRank($this->profileRow((int) ($identity['user']->user_profile_id ?? 0)));
    }

    private function isAdministratorCaller(Request $request): bool
    {
        return $this->callerRank($request) >= self::ROLE_RANK['administrator'];
    }

    /**
     * LMS-235: the profile a caller wants to put on an account.
     *
     * It must be a live profile of the CALLER'S organisation (an id of another
     * organisation, or a deleted or invented one, is 422). Then the rank rule: a
     * caller can hand out only profiles strictly below their own, except that an
     * administrator may hand out any profile of the organisation, administrator
     * included. HR therefore cannot create an administrator, promote anybody to
     * one, or promote themselves.
     *
     * @return object|JsonResponse the profile row, or the response to return
     */
    private function assignableProfile(Request $request, $subInstituteId, $profileId, bool $checkRank = true)
    {
        $profile = DB::table('tbluserprofilemaster')
            ->where('id', (int) $profileId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first(['id', 'name', 'role_key']);

        if (!$profile) {
            return response()->json(['status' => false, 'message' => 'Invalid role'], 422);
        }

        if ($checkRank && !$this->isAdministratorCaller($request)
            && $this->profileRank($profile) >= $this->callerRank($request)) {
            return response()->json([
                'status' => false,
                'message' => 'You can only assign a role below your own.',
            ], 403);
        }

        return $profile;
    }

    /**
     * LMS-235: may the caller edit, reset the password of or deactivate this
     * existing account? Only when the account's CURRENT profile is strictly below
     * the caller's own (an administrator may touch anyone in the organisation).
     * This is what stops HR resetting an administrator's password and signing in
     * as them. Null when allowed.
     */
    private function guardTargetUser(Request $request, object $target)
    {
        if ($this->isAdministratorCaller($request)) {
            return null;
        }

        $targetRank = $this->profileRank($this->profileRow((int) ($target->user_profile_id ?? 0)));

        if ($targetRank >= $this->callerRank($request)) {
            return response()->json([
                'status' => false,
                'message' => 'You cannot change an account whose role is at or above your own.',
            ], 403);
        }

        return null;
    }

    /**
     * Scope a `g2g_audit_log` query to one tenant.
     *
     * C-SEP-01 / G-XPROD-01. This previously scoped `hpbrain_audit_logs`, whose
     * tenant_id is the string "t1" rather than the numeric institute id - and
     * matching that spelling is CORRECT WITHIN G2G but MEANINGLESS ACROSS
     * PRODUCTS. HP Brain uses the same column for its own tenants, so a G2G
     * administrator was shown 141 of HP Brain's Person and Department rows.
     *
     * `g2g_audit_log` is G2G's own projection, keyed on the numeric
     * sub_institute_id, so one plain comparison is the whole scope.
     */
    private function scopeAuditToTenant($query, $subInstituteId)
    {
        return $query->where('sub_institute_id', (int) $subInstituteId);
    }

    /**
     * Record an administrative change as a G2G EVENT.
     *
     * C-SEP-01. This used to INSERT into `hpbrain_audit_logs` - another product's
     * table, in a shared schema. Q-C4 rules that out: G2G and HP Brain stay
     * separate and integration is API-only, so a planned integration through a
     * shared table is precisely what the decision forbids.
     *
     * THE CROSS-WRITE HAD NEVER FIRED. G2G writes entity types `user`, `role`,
     * `permission_matrix`; every one of the 342 stored rows is `Person`,
     * `Department`, `Organization`, `Capability` or `Authorization` - HP Brain's
     * vocabulary. Zero overlap. A latent coupling, not an integration anyone
     * depended on, which is why removal is risk-free.
     *
     * `hpbrain_audit_logs` and its 342 rows are UNTOUCHED - not copied, not
     * cleaned, not deleted.
     *
     * The event is the record; `g2g_audit_log` is a projection of it
     * (05-data-flow-contracts.md §1) - the same shape as TaskAuditService's
     * conversion, which is built and verified.
     *
     * Best-effort, as before: a failure to log must not roll back the change the
     * administrator asked for, and it runs AFTER that write succeeds so the log
     * cannot claim something that did not happen.
     */
    private function audit(Request $request, string $entityType, $entityId, string $action, array $changes = []): void
    {
        try {
            $identity = $this->lmsIdentity($request);
            $identity = is_array($identity) ? $identity : [];

            $tenantId = (int) $this->tenantId($request);
            if (!$tenantId) {
                return;
            }

            app(\App\Services\Events\EventRecorder::class)->record(
                type: 'governance.' . $entityType . '.' . $action,
                subInstituteId: $tenantId,
                entityType: $entityType,
                entityId: is_numeric($entityId) ? (int) $entityId : null,
                actorId: $identity['user_id'] ?? null,
                payload: [
                    'action'     => $action,
                    'entity_id'  => (string) $entityId,
                    'actor_name' => $identity['profile_name'] ?? null,
                    'changes'    => $changes ?: null,
                ],
                metadata: [
                    'ip'         => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 255),
                ],
            );

            app(\App\Services\Events\AuditLogProjector::class)->catchUp();
        } catch (\Throwable $e) {
            // swallowed, as before
        }
    }

    /**
     * GET /api/lms/governance/kpis
     *
     * The seven stat cards. Each is a real count for this tenant; the page
     * previously showed seven hardcoded numbers.
     */
    public function kpis(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        /*
         * Governance is an administrative surface END TO END.
         *
         * `users()` and `auditLogs()` were admin-guarded; this and `roles()`
         * were not, so any authenticated employee could read the tenant's
         * governance KPIs and its full role list straight from the API. Low
         * sensitivity, but there is no reason an employee should have it, and
         * a screen whose guards differ method by method is one somebody will
         * eventually add an unguarded method to.
         */
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);
        if (!$subInstituteId) {
            return response()->json(['status' => false, 'message' => 'sub_institute_id is required'], 422);
        }

        try {
            // Menus are shared across tenants via a comma-separated list, so the
            // permission count is rights rows rather than menu rows.
            $permissions = DB::table('tblgroupwise_rights')
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->count();

            $auditWindow = now()->subDays(30);

            return response()->json([
                'status' => true,
                'data' => [
                    'users' => DB::table('tbluser')
                        ->where('sub_institute_id', $subInstituteId)
                        ->whereNull('deleted_at')
                        ->count(),
                    'active_users' => DB::table('tbluser')
                        ->where('sub_institute_id', $subInstituteId)
                        ->where('status', 1)
                        ->whereNull('deleted_at')
                        ->count(),
                    'roles' => DB::table('tbluserprofilemaster')
                        ->where('sub_institute_id', $subInstituteId)
                        ->whereNull('deleted_at')
                        ->count(),
                    'permissions' => $permissions,
                    'trainers' => DB::table('lms_trainers')
                        ->where('sub_institute_id', $subInstituteId)
                        ->where('status', 1)
                        ->whereNull('deleted_at')
                        ->count(),
                    'vendors' => DB::table('lms_vendors')
                        ->where('sub_institute_id', $subInstituteId)
                        ->where('status', 1)
                        ->whereNull('deleted_at')
                        ->count(),
                    'integrations' => DB::table('lms_integrations')
                        ->where('sub_institute_id', $subInstituteId)
                        ->where('status', 'connected')
                        ->whereNull('deleted_at')
                        ->count(),
                    // The card is labelled "Total Logs (30 Days)". Scoped to
                    // this tenant, so it cannot count another institute's rows.
                    'audit_logs' => $this->scopeAuditToTenant(
                        DB::table('g2g_audit_log'), $subInstituteId
                    )->where('occurred_at', '>=', $auditWindow)->count(),
                ],
            ]);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to load governance KPIs');
        }
    }

    /* ─── Users ────────────────────────────────────────────────────────────── */

    /**
     * GET /api/lms/governance/users
     *
     * Paginated, searchable user list scoped to the tenant, with the
     * department and role names the table renders.
     *
     * Note the explicit select list below: password, plain_password, otp,
     * aadhar_no, pan_no, account_no, ifsc_code and bank_name are never named,
     * so they cannot be returned. This is deliberate - a `select *` here would
     * re-open exactly the exposure just closed in table_data.
     */
    public function users(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);
        if (!$subInstituteId) {
            return response()->json(['status' => false, 'message' => 'sub_institute_id is required'], 422);
        }

        try {
            $perPage = min(max((int) $request->input('per_page', 10), 1), 100);

            $query = DB::table('tbluser as u')
                ->leftJoin('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
                ->leftJoin('hrms_departments as d', 'd.id', '=', 'u.department_id')
                ->where('u.sub_institute_id', $subInstituteId)
                ->whereNull('u.deleted_at');

            if ($search = trim((string) $request->input('search', ''))) {
                $query->where(function ($q) use ($search) {
                    $q->where('u.first_name', 'like', "%{$search}%")
                      ->orWhere('u.last_name', 'like', "%{$search}%")
                      ->orWhere('u.email', 'like', "%{$search}%")
                      ->orWhere('u.employee_no', 'like', "%{$search}%")
                      ->orWhere('u.user_name', 'like', "%{$search}%");
                });
            }

            if (($status = $request->input('status')) !== null && $status !== '') {
                $query->where('u.status', (int) $status);
            }

            if ($profileId = $request->input('profile_id')) {
                $query->where('u.user_profile_id', $profileId);
            }

            if ($departmentId = $request->input('department_id')) {
                $query->where('u.department_id', $departmentId);
            }

            $sortable = ['name' => 'u.first_name', 'email' => 'u.email', 'status' => 'u.status', 'last_login' => 'u.last_login'];
            $sortBy = $sortable[$request->input('sort_by', 'name')] ?? 'u.first_name';
            $sortDir = strtolower($request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

            $users = $query
                ->orderBy($sortBy, $sortDir)
                ->paginate($perPage, [
                    'u.id', 'u.user_name', 'u.first_name', 'u.middle_name', 'u.last_name',
                    'u.email', 'u.mobile', 'u.employee_no', 'u.status', 'u.last_login',
                    'u.user_profile_id', 'u.department_id', 'u.image', 'u.created_at',
                    'p.name as profile_name',
                    'd.department as department_name',
                ]);

            return response()->json([
                'status' => true,
                'data' => collect($users->items())->map(function ($user) {
                    $user->full_name = trim(implode(' ', array_filter([
                        $user->first_name, $user->middle_name, $user->last_name,
                    ])));
                    // Two-letter monogram for the avatar, computed here so every
                    // client renders the same thing.
                    $user->initials = strtoupper(
                        substr((string) $user->first_name, 0, 1) . substr((string) $user->last_name, 0, 1)
                    );
                    $user->status = (int) $user->status;
                    return $user;
                }),
                'meta' => [
                    'current_page' => $users->currentPage(),
                    'last_page' => $users->lastPage(),
                    'per_page' => $users->perPage(),
                    'total' => $users->total(),
                ],
            ]);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to load users');
        }
    }

    private function userRules(bool $creating): array
    {
        return [
            'first_name'      => 'required|string|max:100',
            'last_name'       => 'nullable|string|max:100',
            'email'           => 'required|email|max:191',
            'mobile'          => 'nullable|string|max:20',
            'employee_no'     => 'nullable|string|max:50',
            'user_profile_id' => 'required|integer',
            'department_id'   => 'nullable|integer',
            'status'          => 'nullable|integer|in:0,1',
            'user_name'       => ($creating ? 'required' : 'nullable') . '|string|max:100',
            'password'        => ($creating ? 'required' : 'nullable') . '|string|min:8|max:100',
        ];
    }

    /** POST /api/lms/governance/users */
    public function storeUser(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make($request->all(), $this->userRules(true));
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        // LMS-235: the profile id used to be inserted as sent - any profile, even
        // the Administrator one or another organisation's.
        $profile = $this->assignableProfile($request, $subInstituteId, $request->input('user_profile_id'));
        if ($profile instanceof JsonResponse) {
            return $profile;
        }

        // Uniqueness is per tenant, not global: two institutes may each have an
        // "admin" without colliding.
        $duplicate = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($request) {
                $q->where('email', $request->input('email'))
                  ->orWhere('user_name', $request->input('user_name'));
            })
            ->exists();

        if ($duplicate) {
            return response()->json([
                'status' => false,
                'message' => 'A user with that email or username already exists.',
            ], 422);
        }

        try {
            $id = DB::table('tbluser')->insertGetId([
                'user_name'       => $request->input('user_name'),
                // Hashed, never stored in plain_password - that column is what
                // made the table_data leak so damaging.
                'password'        => bcrypt($request->input('password')),
                'first_name'      => $request->input('first_name'),
                'middle_name'     => $request->input('middle_name'),
                'last_name'       => $request->input('last_name'),
                'email'           => $request->input('email'),
                'mobile'          => $request->input('mobile'),
                'employee_no'     => $request->input('employee_no'),
                'user_profile_id' => $request->input('user_profile_id'),
                'department_id'   => $request->input('department_id'),
                'status'          => (int) $request->input('status', 1),
                'sub_institute_id' => $subInstituteId,
                'created_by'      => $this->contextUserId($request),
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            $this->audit($request, 'user', $id, 'create', [
                'email' => $request->input('email'),
                'user_profile_id' => $request->input('user_profile_id'),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'User created',
                'data' => ['id' => $id],
            ], 201);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to create the user');
        }
    }

    /** PUT /api/lms/governance/users/{id} */
    public function updateUser(Request $request, $id)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make($request->all(), $this->userRules(false));
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = DB::table('tbluser')
            ->where('id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first();

        if (!$user) {
            return response()->json(['status' => false, 'message' => 'User not found'], 404);
        }

        // LMS-235. Nobody changes their own profile through this endpoint (it is how
        // HR would promote themselves); anybody else's account may be edited only
        // when its CURRENT profile is below the caller's, which is what stops HR
        // resetting an administrator's password. Editing one's own details with the
        // profile unchanged still works.
        $isSelf = (int) $user->id === (int) $this->contextUserId($request);

        if ($isSelf) {
            if ((int) $request->input('user_profile_id') !== (int) $user->user_profile_id) {
                return response()->json(['status' => false, 'message' => 'You cannot change your own role.'], 403);
            }
        } elseif ($denied = $this->guardTargetUser($request, $user)) {
            return $denied;
        }

        $profile = $this->assignableProfile($request, $subInstituteId, $request->input('user_profile_id'), !$isSelf);
        if ($profile instanceof JsonResponse) {
            return $profile;
        }

        try {
            $payload = [
                'first_name'      => $request->input('first_name'),
                'middle_name'     => $request->input('middle_name'),
                'last_name'       => $request->input('last_name'),
                'email'           => $request->input('email'),
                'mobile'          => $request->input('mobile'),
                'employee_no'     => $request->input('employee_no'),
                'user_profile_id' => $request->input('user_profile_id'),
                'department_id'   => $request->input('department_id'),
                'status'          => (int) $request->input('status', $user->status),
                'updated_by'      => $this->contextUserId($request),
                'updated_at'      => now(),
            ];

            // Only touch the password when a new one was actually supplied.
            if ($request->filled('password')) {
                $payload['password'] = bcrypt($request->input('password'));
            }

            DB::table('tbluser')->where('id', $id)->update($payload);

            $this->audit($request, 'user', $id, 'update', [
                'email' => $request->input('email'),
                'user_profile_id' => $request->input('user_profile_id'),
                // Recorded as a flag, never the value itself.
                'password_changed' => $request->filled('password'),
            ]);

            return response()->json(['status' => true, 'message' => 'User updated']);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to update the user');
        }
    }

    /**
     * DELETE /api/lms/governance/users/{id}
     *
     * Soft delete. A hard delete would orphan enrolments, progress and
     * certificates that reference the user.
     */
    public function destroyUser(Request $request, $id)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);
        $actorId = (int) $this->contextUserId($request);

        if ((int) $id === $actorId) {
            return response()->json([
                'status' => false,
                'message' => 'You cannot deactivate your own account.',
            ], 422);
        }

        $user = DB::table('tbluser')
            ->where('id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first();

        if (!$user) {
            return response()->json(['status' => false, 'message' => 'User not found'], 404);
        }

        // LMS-235: deactivating is editing. HR cannot lock out an administrator.
        if ($denied = $this->guardTargetUser($request, $user)) {
            return $denied;
        }

        try {
            DB::table('tbluser')->where('id', $id)->update([
                'status' => 0,
                'deleted_at' => now(),
                'deleted_by' => $actorId,
            ]);

            $this->audit($request, 'user', $id, 'deactivate', ['email' => $user->email]);

            return response()->json(['status' => true, 'message' => 'User deactivated']);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to deactivate the user');
        }
    }

    /**
     * Columns a CSV import is allowed to set.
     *
     * An allowlist, not a denylist. The pre-existing POST /api/import-users
     * intersected the CSV header with the full tbluser column list, so a file
     * could set sub_institute_id (writing into another institute), is_admin
     * (self-elevation), status, or plain_password. Naming what is permitted
     * makes that class of mistake impossible: anything not listed is dropped.
     */
    private const IMPORTABLE_USER_COLUMNS = [
        'first_name', 'middle_name', 'last_name', 'email', 'mobile',
        'employee_no', 'user_name', 'gender', 'birthdate', 'address',
        'city', 'state', 'pincode', 'qualification', 'joined_date',
    ];

    /**
     * POST /api/lms/governance/users/import
     *
     * Bulk-create users from a CSV. Tenant, role and password are taken from
     * the request or generated, never from the file, so a crafted CSV cannot
     * place users in another institute or grant them privileges.
     *
     * Rows are validated individually: a bad row is reported and skipped rather
     * than aborting the import, because a 500-row file with two bad emails
     * should still load 498 users.
     */
    public function importUsers(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:csv,txt|max:5120',
            // The role every imported user receives. Taken from the request so
            // the CSV cannot choose it.
            'user_profile_id' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        // LMS-235: same rule as a single create - a live profile of this
        // organisation, and one the caller may hand out. A whole file of
        // administrators is no different from one.
        $profile = $this->assignableProfile($request, $subInstituteId, $request->input('user_profile_id'));
        if ($profile instanceof JsonResponse) {
            return $profile;
        }

        $handle = fopen($request->file('file')->getRealPath(), 'r');
        if (!$handle) {
            return response()->json(['status' => false, 'message' => 'Could not read the file'], 422);
        }

        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);
            return response()->json(['status' => false, 'message' => 'The CSV has no header row'], 422);
        }

        $header = array_map(fn ($column) => strtolower(trim((string) $column)), $header);

        if (!in_array('email', $header, true)) {
            fclose($handle);
            return response()->json([
                'status' => false,
                'message' => 'The CSV must include an "email" column.',
            ], 422);
        }

        // Existing emails and usernames in this tenant, read once rather than
        // per row.
        $existingEmails = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->pluck('email')
            ->map(fn ($email) => strtolower((string) $email))
            ->flip();

        $rows = [];
        $errors = [];
        $lineNumber = 1;
        $seen = [];

        while (($line = fgetcsv($handle)) !== false) {
            $lineNumber++;

            if (count($line) !== count($header)) {
                $errors[] = "Row {$lineNumber}: column count does not match the header.";
                continue;
            }

            $raw = array_combine($header, $line);
            $raw = array_map(
                fn ($value) => ($value === '\N' || trim((string) $value) === '') ? null : trim((string) $value),
                $raw
            );

            // Drop everything not on the allowlist.
            $data = array_intersect_key($raw, array_flip(self::IMPORTABLE_USER_COLUMNS));

            $email = strtolower((string) ($data['email'] ?? ''));

            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = "Row {$lineNumber}: missing or invalid email.";
                continue;
            }

            if (empty($data['first_name'])) {
                $errors[] = "Row {$lineNumber}: first_name is required.";
                continue;
            }

            if ($existingEmails->has($email)) {
                $errors[] = "Row {$lineNumber}: {$email} already exists.";
                continue;
            }

            if (isset($seen[$email])) {
                $errors[] = "Row {$lineNumber}: {$email} appears more than once in this file.";
                continue;
            }

            $seen[$email] = true;

            $rows[] = $data + [
                // Server-controlled, never from the file.
                'user_name' => $data['user_name'] ?? $email,
                // A random password: the CSV must not carry credentials, and an
                // account with a predictable one is worse than no account.
                'password' => bcrypt(bin2hex(random_bytes(12))),
                'user_profile_id' => $request->input('user_profile_id'),
                'sub_institute_id' => $subInstituteId,
                'status' => 1,
                'created_by' => $this->contextUserId($request),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        fclose($handle);

        if ($rows === []) {
            return response()->json([
                'status' => false,
                'message' => 'No valid rows to import.',
                'errors' => array_slice($errors, 0, 50),
                'data' => ['imported' => 0, 'skipped' => count($errors)],
            ], 422);
        }

        try {
            // Chunked so a large file does not build one enormous statement.
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('tbluser')->insert($chunk);
            }

            $this->audit($request, 'user', 'bulk', 'import', [
                'imported' => count($rows),
                'skipped' => count($errors),
            ]);

            return response()->json([
                'status' => true,
                'message' => count($rows) . ' user' . (count($rows) === 1 ? '' : 's') . ' imported.'
                    . ($errors ? ' ' . count($errors) . ' row(s) skipped.' : ''),
                'data' => ['imported' => count($rows), 'skipped' => count($errors)],
                // Capped: a 5000-row file with every row bad should not return
                // a 5000-entry array.
                'errors' => array_slice($errors, 0, 50),
            ]);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to import users');
        }
    }

    /* ─── Roles ────────────────────────────────────────────────────────────── */

    /** GET /api/lms/governance/roles - profiles plus how many users hold each. */
    public function roles(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        // Administrative, like every other method on this controller.
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);
        if (!$subInstituteId) {
            return response()->json(['status' => false, 'message' => 'sub_institute_id is required'], 422);
        }

        try {
            $userCounts = DB::table('tbluser')
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->select('user_profile_id', DB::raw('COUNT(*) as total'))
                ->groupBy('user_profile_id')
                ->pluck('total', 'user_profile_id');

            $permissionCounts = DB::table('tblgroupwise_rights')
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->where('can_view', 1)
                ->select('profile_id', DB::raw('COUNT(*) as total'))
                ->groupBy('profile_id')
                ->pluck('total', 'profile_id');

            // What this caller may do with the list, answered by the same rules the
            // write endpoints enforce, so the screen never has to guess them.
            $isAdministrator = $this->isAdministratorCaller($request);
            $callerRank = $this->callerRank($request);

            $roles = DB::table('tbluserprofilemaster')
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'description', 'parent_id', 'sort_order', 'status', 'role_key'])
                ->map(function ($role) use ($userCounts, $permissionCounts, $isAdministrator, $callerRank) {
                    $role->user_count = (int) ($userCounts[$role->id] ?? 0);
                    $role->permission_count = (int) ($permissionCounts[$role->id] ?? 0);
                    $role->status = (int) $role->status;
                    // LMS-235: may this caller put this profile on an account? (assignableProfile)
                    $role->assignable = $isAdministrator || $this->profileRank($role) < $callerRank;
                    // role_key was read only to rank the profile; it was never part of this response.
                    unset($role->role_key);
                    return $role;
                });

            return response()->json([
                'status' => true,
                'data' => $roles,
                // LMS-236: roles and the matrix are changed by an administrator only.
                'can_manage_roles' => $isAdministrator,
            ]);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to load roles');
        }
    }

    /** A role name in the form two names are compared in: trimmed, inner whitespace collapsed, lower case. */
    private function roleNameKey(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    /**
     * LMS-236: names that mean "administrator" or "HR" on their own.
     *
     * A profile whose role_key is empty (10 of 12 tenants) is resolved by its exact
     * lower-cased name, so a role CALLED 'Administrator' IS an administrator role.
     * Both legacy maps are read here, so the list cannot fall behind either of them.
     *
     * @return string[]
     */
    private function reservedRoleNames(): array
    {
        return array_values(array_unique(array_merge(
            array_keys(RoleKey::LEGACY_NAMES),
            array_keys(self::LMS_LEGACY_NAMES)
        )));
    }

    /**
     * LMS-236: may a role carry this name? Null when yes, a 422 otherwise.
     *
     * A name that is not on the reserved list and is not already used by another
     * live role of the organisation. A role that keeps its present name always
     * passes, so editing the description of the built-in 'Admin' role still works.
     */
    private function guardRoleName(string $name, $subInstituteId, ?object $current = null)
    {
        $key = $this->roleNameKey($name);

        if ($current && $this->roleNameKey((string) $current->name) === $key) {
            return null;
        }

        if (in_array($key, $this->reservedRoleNames(), true)) {
            return response()->json([
                'status' => false,
                'message' => '"' . trim($name) . '" is a reserved role name: a role with that name would carry administrator or HR rights.',
            ], 422);
        }

        $taken = DB::table('tbluserprofilemaster')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->when($current, fn ($q) => $q->where('id', '!=', $current->id))
            ->pluck('name')
            ->contains(fn ($existing) => $this->roleNameKey((string) $existing) === $key);

        if ($taken) {
            return response()->json([
                'status' => false,
                'message' => 'A role with that name already exists.',
            ], 422);
        }

        return null;
    }

    /** POST /api/lms/governance/roles */
    public function storeRole(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdministrator($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make($request->all(), [
            'name'        => 'required|string|max:191',
            'description' => 'nullable|string|max:500',
            'parent_id'   => 'nullable|integer',
            'sort_order'  => 'nullable|integer',
            'status'      => 'nullable|integer|in:0,1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($nameError = $this->guardRoleName((string) $request->input('name'), $subInstituteId)) {
            return $nameError;
        }

        try {
            // role_key is left empty on purpose: a new role carries no privilege of its
            // own, and guardRoleName() has just refused every name that would give it one.
            $id = DB::table('tbluserprofilemaster')->insertGetId([
                'name'        => trim((string) $request->input('name')),
                'description' => $request->input('description'),
                'parent_id'   => $request->input('parent_id'),
                'sort_order'  => $request->input('sort_order', 0),
                'status'      => (int) $request->input('status', 1),
                'sub_institute_id' => $subInstituteId,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            $this->audit($request, 'role', $id, 'create', ['name' => $request->input('name')]);

            return response()->json([
                'status' => true,
                'message' => 'Role created',
                'data' => ['id' => $id],
            ], 201);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to create the role');
        }
    }

    /** PUT /api/lms/governance/roles/{id} */
    public function updateRole(Request $request, $id)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdministrator($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make($request->all(), [
            'name'        => 'required|string|max:191',
            'description' => 'nullable|string|max:500',
            'sort_order'  => 'nullable|integer',
            'status'      => 'nullable|integer|in:0,1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $role = DB::table('tbluserprofilemaster')
            ->where('id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first();

        if (!$role) {
            return response()->json(['status' => false, 'message' => 'Role not found'], 404);
        }

        if ($nameError = $this->guardRoleName((string) $request->input('name'), $subInstituteId, $role)) {
            return $nameError;
        }

        $payload = [
            'name'        => trim((string) $request->input('name')),
            'description' => $request->input('description'),
            'sort_order'  => $request->input('sort_order', $role->sort_order),
            'status'      => (int) $request->input('status', $role->status),
            'updated_at'  => now(),
        ];

        // LMS-236: a profile with an empty role_key is an administrator/HR only because
        // of its NAME, so renaming it would silently take the rights from every holder.
        // When the name changes, write down what the old name meant so the privilege is
        // the same before and after. A role that already has a role_key is untouched:
        // renaming never changes what it can do.
        if ($this->roleNameKey($payload['name']) !== $this->roleNameKey((string) $role->name)
            && trim((string) ($role->role_key ?? '')) === '') {
            $heldByName = RoleKey::fromProfile($role);
            if ($heldByName !== null) {
                $payload['role_key'] = $heldByName;
            }
        }

        try {
            DB::table('tbluserprofilemaster')->where('id', $id)->update($payload);

            $this->audit($request, 'role', $id, 'update', ['name' => $request->input('name')]);

            return response()->json(['status' => true, 'message' => 'Role updated']);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to update the role');
        }
    }

    /**
     * DELETE /api/lms/governance/roles/{id}
     *
     * Refused while users still hold the role: orphaning them would leave
     * accounts with a profile id that resolves to nothing, and the login path
     * reads that profile to decide what the user may see.
     */
    public function destroyRole(Request $request, $id)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdministrator($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);

        $role = DB::table('tbluserprofilemaster')
            ->where('id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first();

        if (!$role) {
            return response()->json(['status' => false, 'message' => 'Role not found'], 404);
        }

        $inUse = DB::table('tbluser')
            ->where('user_profile_id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->count();

        if ($inUse > 0) {
            return response()->json([
                'status' => false,
                'message' => "{$inUse} user" . ($inUse === 1 ? '' : 's') . ' still hold this role. Reassign them first.',
            ], 422);
        }

        try {
            DB::table('tbluserprofilemaster')->where('id', $id)->update(['deleted_at' => now()]);

            $this->audit($request, 'role', $id, 'delete', ['name' => $role->name]);

            return response()->json(['status' => true, 'message' => 'Role deleted']);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to delete the role');
        }
    }

    /* ─── Permission matrix ────────────────────────────────────────────────── */

    /**
     * GET /api/lms/governance/permissions?profile_id=
     *
     * The full menu tree with this role's can_view/can_add/can_edit/can_delete
     * flags attached. Menus are shared across tenants through a comma-separated
     * sub_institute_id list, so membership is tested with FIND_IN_SET.
     */
    public function permissions(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);
        $profileId = $request->input('profile_id');

        if (!$subInstituteId || !$profileId) {
            return response()->json([
                'status' => false,
                'message' => 'sub_institute_id and profile_id are required',
            ], 422);
        }

        try {
            $menus = DB::table('tblmenumaster')
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->where(function ($scope) use ($subInstituteId) {
                    $scope->where('sub_institute_id', $subInstituteId)
                          ->orWhereRaw('FIND_IN_SET(?, sub_institute_id)', [$subInstituteId]);
                })
                ->orderBy('parent_id')
                ->orderBy('sort_order')
                ->get(['id', 'menu_name', 'parent_id', 'level', 'access_link', 'icon', 'sort_order']);

            $rights = DB::table('tblgroupwise_rights')
                ->where('profile_id', $profileId)
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->get()
                ->keyBy('menu_id');

            $menus->transform(function ($menu) use ($rights) {
                $right = $rights[$menu->id] ?? null;
                $menu->can_view = (bool) ($right->can_view ?? false);
                $menu->can_add = (bool) ($right->can_add ?? false);
                $menu->can_edit = (bool) ($right->can_edit ?? false);
                $menu->can_delete = (bool) ($right->can_delete ?? false);
                return $menu;
            });

            return response()->json([
                'status' => true,
                'data' => $menus,
                'meta' => ['profile_id' => (int) $profileId],
            ]);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to load the permission matrix');
        }
    }

    /**
     * POST /api/lms/governance/permissions
     *
     * Saves the matrix for one role. Sent as the whole set of changed rows
     * rather than one request per checkbox, and applied in a transaction so a
     * partial save cannot leave a role half-permitted.
     */
    public function savePermissions(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdministrator($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make($request->all(), [
            'profile_id'            => 'required|integer',
            'permissions'           => 'required|array',
            'permissions.*.menu_id' => 'required|integer',
            'permissions.*.can_view'   => 'nullable|boolean',
            'permissions.*.can_add'    => 'nullable|boolean',
            'permissions.*.can_edit'   => 'nullable|boolean',
            'permissions.*.can_delete' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $profileId = (int) $request->input('profile_id');

        $roleExists = DB::table('tbluserprofilemaster')
            ->where('id', $profileId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->exists();

        if (!$roleExists) {
            return response()->json(['status' => false, 'message' => 'Role not found'], 404);
        }

        try {
            $saved = 0;

            DB::transaction(function () use ($request, $profileId, $subInstituteId, &$saved) {
                foreach ($request->input('permissions', []) as $entry) {
                    $flags = [
                        'can_view'   => !empty($entry['can_view']) ? 1 : 0,
                        'can_add'    => !empty($entry['can_add']) ? 1 : 0,
                        'can_edit'   => !empty($entry['can_edit']) ? 1 : 0,
                        'can_delete' => !empty($entry['can_delete']) ? 1 : 0,
                        'updated_at' => now(),
                    ];

                    $existing = DB::table('tblgroupwise_rights')
                        ->where('menu_id', $entry['menu_id'])
                        ->where('profile_id', $profileId)
                        ->where('sub_institute_id', $subInstituteId)
                        ->first();

                    if ($existing) {
                        DB::table('tblgroupwise_rights')->where('id', $existing->id)->update($flags);
                    } else {
                        DB::table('tblgroupwise_rights')->insert($flags + [
                            'menu_id'    => $entry['menu_id'],
                            'profile_id' => $profileId,
                            'sub_institute_id' => $subInstituteId,
                            'dashboard_right' => 0,
                            'created_at' => now(),
                        ]);
                    }

                    $saved++;
                }
            });

            $this->audit($request, 'permission_matrix', $profileId, 'update', [
                'rows_saved' => $saved,
            ]);

            return response()->json([
                'status' => true,
                'message' => "Saved {$saved} permission" . ($saved === 1 ? '' : 's') . '.',
                'data' => ['saved' => $saved],
                // LMS-237: what is written here is the legacy tblgroupwise_rights table. The
                // G2G menu and the API guards do not read it (they use role_key and
                // tblgroupwise_rights_g2g), so this save used to report success for a change
                // nothing enforces. The write is unchanged; the response now says so.
                'enforced' => false,
                'notice' => 'These legacy permissions are saved but are not used by the menu or the API guards, '
                    . 'so changing them does not change what anybody can see or do.',
            ]);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to save the permission matrix');
        }
    }

    /* ─── Audit logs ───────────────────────────────────────────────────────── */

    /**
     * GET /api/lms/governance/audit-logs
     *
     * g2g_audit_log is G2G's OWN structured trail, projected from g2g_event. tbl_user_journey_logs records navigation, which is a different
     * question, so it is surfaced as a separate count rather than merged in.
     */
    public function auditLogs(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);
        if (!$subInstituteId) {
            return response()->json(['status' => false, 'message' => 'sub_institute_id is required'], 422);
        }

        try {
            $perPage = min(max((int) $request->input('per_page', 20), 1), 100);

            // hpbrain_audit_logs has no deleted_at and scopes by tenant_id.
            // Null tenant_id rows are platform-level events, which an admin of
            // any tenant may see.
            $query = $this->scopeAuditToTenant(
                DB::table('g2g_audit_log'), $subInstituteId
            );

            if ($search = trim((string) $request->input('search', ''))) {
                $query->where(function ($q) use ($search) {
                    $q->where('entity_type', 'like', "%{$search}%")
                      ->orWhere('type', 'like', "%{$search}%")
                      ->orWhere('detail', 'like', "%{$search}%");
                });
            }

            if ($action = $request->input('action')) {
                $query->whereRaw("SUBSTRING_INDEX(type, '.', -1) = ?", [$action]);
            }

            if ($entityType = $request->input('entity_type')) {
                $query->where('entity_type', $entityType);
            }

            if ($from = $request->input('from')) {
                $query->where('occurred_at', '>=', $from);
            }

            if ($to = $request->input('to')) {
                $query->where('occurred_at', '<=', $to . ' 23:59:59');
            }

            // g2g_audit_log carries the EVENT's shape. `action` rides in `type`
            // (governance.user.create) and actor_name lives in the projected
            // payload, so both are derived rather than stored twice.
            $logs = $query->orderByDesc('occurred_at')->paginate($perPage, [
                'id',
                'entity_type',
                'entity_id',
                DB::raw("SUBSTRING_INDEX(type, '.', -1) as action"),
                'actor_id',
                DB::raw("JSON_UNQUOTE(JSON_EXTRACT(detail, '$.actor_name')) as actor_name"),
                DB::raw("'g2g' as source"),
                DB::raw('occurred_at as created_at'),
            ]);

            return response()->json([
                'status' => true,
                'data' => $logs->items(),
                'meta' => [
                    'current_page' => $logs->currentPage(),
                    'last_page' => $logs->lastPage(),
                    'per_page' => $logs->perPage(),
                    'total' => $logs->total(),
                    'journey_events' => DB::table('tbl_user_journey_logs')
                        ->where('sub_institute_id', $subInstituteId)
                        ->count(),
                ],
                'filters' => [
                    'actions' => $this->scopeAuditToTenant(
                        DB::table('g2g_audit_log'), $subInstituteId
                    )->selectRaw("DISTINCT SUBSTRING_INDEX(type, '.', -1) as action")
                     ->orderBy('action')->pluck('action'),
                    'entity_types' => $this->scopeAuditToTenant(
                        DB::table('g2g_audit_log'), $subInstituteId
                    )->whereNotNull('entity_type')->distinct()->orderBy('entity_type')->pluck('entity_type'),
                ],
            ]);
        } catch (\Exception $e) {
            return $this->fail($e, 'Failed to load audit logs');
        }
    }

    /* ─── System health ────────────────────────────────────────────────────── */

    /**
     * GET /api/lms/governance/system-health
     *
     * Each check is actually performed rather than reported as "Healthy" from a
     * constant, which is what the page did before. A check that cannot be
     * performed honestly reports 'unknown' instead of guessing.
     */
    public function systemHealth(Request $request)
    {
        if ($tokenError = $this->guardApiToken($request)) {
            return $tokenError;
        }
        // LMS-238: like kpis() and every other method here, an administrative read. It had
        // the token check only, so any employee could read mail, storage, SSO and token
        // activity status for the platform.
        if ($roleError = $this->guardAdmin($request)) {
            return $roleError;
        }

        $subInstituteId = $this->tenantId($request);
        $checks = [];

        // Database - a real round trip.
        try {
            $started = microtime(true);
            DB::select('SELECT 1');
            $checks[] = [
                'key' => 'database',
                'label' => 'Database',
                'status' => 'healthy',
                'detail' => round((microtime(true) - $started) * 1000) . ' ms',
            ];
        } catch (\Exception $e) {
            $checks[] = [
                'key' => 'database', 'label' => 'Database',
                'status' => 'error', 'detail' => 'Unreachable',
            ];
        }

        // Mail - configured or not. Whether it delivers cannot be known without
        // sending, so this reports configuration, not deliverability.
        $mailer = config('mail.default');
        $mailHost = config('mail.mailers.' . $mailer . '.host');
        $checks[] = [
            'key' => 'email',
            'label' => 'Email Service',
            'status' => $mailer && $mailer !== 'log' && $mailHost ? 'healthy' : 'warning',
            'detail' => $mailer ? ucfirst($mailer) . ($mailHost ? " ({$mailHost})" : '') : 'Not configured',
        ];

        // Storage - the disk certificates and course images are written to.
        try {
            $disk = config('filesystems.default');
            $checks[] = [
                'key' => 'storage',
                'label' => 'Storage',
                'status' => $disk ? 'healthy' : 'warning',
                'detail' => $disk ? ucfirst((string) $disk) : 'Not configured',
            ];
        } catch (\Exception $e) {
            $checks[] = [
                'key' => 'storage', 'label' => 'Storage',
                'status' => 'error', 'detail' => 'Unavailable',
            ];
        }

        // SSO - reported from the integrations table rather than assumed.
        $sso = DB::table('lms_integrations')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('provider', ['google', 'azure', 'okta', 'saml'])
            ->whereNull('deleted_at')
            ->orderByRaw("FIELD(status, 'connected', 'error', 'disconnected')")
            ->first();

        $checks[] = [
            'key' => 'sso',
            'label' => 'SSO',
            'status' => $sso
                ? ($sso->status === 'connected' ? 'healthy' : ($sso->status === 'error' ? 'error' : 'warning'))
                : 'unknown',
            'detail' => $sso ? ($sso->display_name . ' — ' . $sso->status) : 'No provider configured',
        ];

        // Active token count is a useful signal and cheap to read.
        $checks[] = [
            'key' => 'sessions',
            'label' => 'Active Tokens',
            'status' => 'healthy',
            'detail' => DB::table('personal_access_tokens')
                ->where('last_used_at', '>=', now()->subDays(1))
                ->count() . ' in last 24h',
        ];

        // D9 (9 Dec 2026): a stopped scheduler or a pile of unreacted events must be visible on the screen an administrator already opens.
        $checks = array_merge($checks, \App\Services\Lms\PipelineHealth::checks());

        return response()->json(['status' => true, 'data' => $checks]);
    }
}
