<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Talent\HiringTeamReader;
use App\Services\Talent\TalentTeamRoles;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The hiring roles of this organisation: the list a person on the hiring team is given a role from (Administration > Hiring team > Manage roles). 25 Dec 2026, Talent round 2.
 *
 * ── WHAT THIS ENDPOINT CAN AND CANNOT DO, STATED PLAINLY ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A hiring role carries two flags that other screens read (can be assigned as recruiter; sits on interview panels) and an optional link to a system role. It carries NO rights.
 * Roles & Permissions stores rights per system role and per screen, a person has one system role, and giving somebody a hiring role does not change it.
 *
 *   - WHO MAY CALL IT is decided by Roles & Permissions, not by a role name: the reads need Edit on the Administration screen (or the administrator, HR or recruiter role; View alone
 *     is not enough, because many ordinary roles hold View on that row and the list names what people are trusted to do in hiring), the writes need Add (a new role) or Edit
 *     (anything else) on it, or the administrator or HR role. The gates are in routes/api.php; the answer carries `permissions` so the screen hides what the server would refuse.
 *   - A LINKED SYSTEM ROLE must be one of this organisation's standard roles (see TalentTeamRoles::profiles): a role made on the Roles & Permissions screen has no key, fails
 *     every `profile:` and `subject:` gate and would promise access the API refuses.
 *   - A ROLE IS NEVER DELETED. It is switched off (`active` false): it can no longer be given to anybody, the people who hold it keep its name and are shown as holding an
 *     inactive role, and they stop counting for the flags.
 *
 * ── TENANCY ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The token decides the organisation. A role of another organisation answers 404, not 403 (a 403 would confirm that it exists).
 *
 * While `talent_team_roles` does not exist on the host (the migration is applied on its own day) the list answers the three built-in roles, read-only, and the writes answer
 * 409 "This feature is not ready on this server yet."
 */
class HiringRolesController extends Controller
{
    use ResolvesApiIdentity;

    /** GET /api/talent/hiring-roles */
    public function index(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = $identity['sub_institute_id'];
        $ready = TalentTeamRoles::available();

        if ($ready) {
            // the built-in roles are added the first time an organisation opens its hiring roles; a failure here leaves the list as it is stored
            try {
                TalentTeamRoles::ensureFor($tenant);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $permissions = HiringTeamReader::permissionsFor($tenant, $identity['user']);

        if (! $ready) {
            // nothing can be changed until the host has the table, whatever the caller's rights
            $permissions = ['can_manage' => false, 'can_add' => false, 'can_edit' => false, 'can_delete' => false];
        }

        return response()->json([
            'status' => 1,
            'data' => [
                'roles' => $ready ? TalentTeamRoles::all($tenant) : TalentTeamRoles::builtIns(),
                'profiles' => $ready ? TalentTeamRoles::profiles($tenant) : [],
                'permissions' => $permissions,
                'ready' => $ready,
            ],
        ]);
    }

    /** POST /api/talent/hiring-roles */
    public function store(Request $request)
    {
        $tenant = $this->apiTenantId($request);

        if (! $tenant) {
            return response()->json(['status' => 0, 'message' => 'Unauthenticated'], 401);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:100',
            'can_recruit' => 'nullable|boolean',
            'can_interview' => 'nullable|boolean',
            'profile_id' => 'nullable|integer',
        ], ['name.required' => 'Give the role a name.']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        try {
            $role = TalentTeamRoles::create($tenant, $validator->validated());
        } catch (DomainException $refused) {
            return response()->json(['status' => 0, 'message' => $refused->getMessage()], $refused->getCode() ?: 422);
        }

        return response()->json(['status' => 1, 'message' => 'Hiring role added', 'data' => $role], 201);
    }

    /** PUT /api/talent/hiring-roles/{id} */
    public function update(Request $request, $id)
    {
        $tenant = $this->apiTenantId($request);

        if (! $tenant) {
            return response()->json(['status' => 0, 'message' => 'Unauthenticated'], 401);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:100',
            'can_recruit' => 'sometimes|boolean',
            'can_interview' => 'sometimes|boolean',
            'profile_id' => 'sometimes|nullable|integer',
            'active' => 'sometimes|boolean',
            'sort_order' => 'sometimes|integer|min:0|max:65535',
        ], ['name.required' => 'Give the role a name.']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        try {
            $role = TalentTeamRoles::update($tenant, (int) $id, $validator->validated());
        } catch (DomainException $refused) {
            return response()->json(['status' => 0, 'message' => $refused->getMessage()], $refused->getCode() ?: 422);
        }

        return response()->json(['status' => 1, 'message' => 'Hiring role updated', 'data' => $role]);
    }
}
