<?php

namespace App\Http\Controllers\HRMS;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Group\GroupDelegates;
use App\Services\Talent\HiringTeamReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What a person is on the hiring team, for the employee's drawer in Organization > Employee Directory (Talent round 2, 25 Dec 2026, track H-B2).
 *
 *   GET /api/employees-management/{id}/hiring-team      administrator, hr_manager, hr_executive (`profile:admin,hr`, the tier of the hire terms next to it)
 *
 * READ ONLY, and it reads through ONE class: `App\Services\Talent\HiringTeamReader::membershipForUser`, the same reader the roster on Talent > Administration is built from, so the roster and the
 * drawer cannot disagree about who is on the team, which role they hold, whether that role is switched on, what their own system role is, or whether that system role can open Recruitment.
 * Nothing in this controller queries `talent_team_members`, resolves a role or judges a right: it asks the person's id and hands the answer on as the reader gave it.
 *
 *   { status: 1, data: { employee_id, member: null | { id, role_id, role, role_key, role_active, can_recruit, can_interview, active, department_id, department, added_on, system_role, can_open_recruitment } } }
 *
 * `member: null` is "not on the hiring team" (never added, or removed), and also what a host that has not got the Talent tables yet answers: the reader says so, so there is no probe here and never an
 * error for a missing table. `can_open_recruitment: null` means it could not be known: the screen says nothing then, never "no".
 *
 * WHO IS FOUND is exactly who the directory's own single-person lookup finds (`EmployeeDirectoryController::findForTenant`): a person of the CALLER'S organisation (the token's, never the request's), not
 * deleted, and never a group delegate (the marker row of a group administrator, which the directory does not list or open either). Another organisation's employee, a deleted one, a delegate and a
 * number that is nobody are the same 404. A disabled person IS found: the directory lists them too.
 *
 * Every answer is marked `no-store, private`, so nothing keeps who sits on a hiring team in a cache. There is no audit entry: nothing here changes.
 */
class EmployeeHiringTeamController extends Controller
{
    use ResolvesApiIdentity;

    public function show(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];

        if (! $this->isInDirectory($id, $tenantId)) {
            return $this->answer(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        return $this->answer([
            'status' => 1,
            'message' => 'Success',
            'data' => [
                'employee_id' => $id,
                'member' => HiringTeamReader::membershipForUser($tenantId, $id),
            ],
        ]);
    }

    /**
     * The conditions of `EmployeeDirectoryController::findForTenant`, no wider: this organisation, not deleted, not a group delegate. The delegate marker exists only once its migration has run on
     * the host (live is migrated by hand and a deploy can land first), so it is asked for the way every other reader of it does.
     */
    private function isInDirectory(int $id, int $tenantId): bool
    {
        return DB::table('tbluser as u')
            ->where('u.id', $id)
            ->where('u.sub_institute_id', $tenantId)
            ->whereNull('u.deleted_at')
            ->when(GroupDelegates::markerColumnExists(), fn ($w) => $w->whereNull('u.group_home_user_id'))
            ->exists();
    }

    /** @param array<string, mixed> $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store, private');
    }
}
