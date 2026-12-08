<?php

namespace App\Http\Controllers\user;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Services\Competency\RoleSkillRequirementSource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class UserSkillController extends Controller
{
    use ResolvesApiIdentity;

    /**
     * The skills mapped to a job role of ONE organisation, as {id, skill_name}; null when nothing is mapped.
     *
     * The reference (`role_skill_reference`, migrated from the old role-skill rows) answers first. A role it has no rows for falls back to the old JD-parser library map
     * (`s_library_map`), now read for THIS organisation only: the old query named the role id alone, so another organisation's map row of the same id could answer.
     *
     * @return list<array{id: int, skill_name: string}>|null
     */
    protected function skillsOfRoleId($subInstituteId, $jobroleId): ?array
    {
        $fromReference = RoleSkillRequirementSource::skillsOfRoleId($subInstituteId, $jobroleId);
        if ($fromReference !== null) {
            return $fromReference;
        }

        $library = DB::table('s_library_map')
            ->where('type', 'jobrole')
            ->where('type_id', $jobroleId)
            ->where('sub_institute_id', $subInstituteId)
            ->first();

        if (!$library || empty($library->skill_ids)) {
            return null;
        }

        return DB::table('s_users_skills')
            ->whereIn('id', explode(',', $library->skill_ids))
            ->where('sub_institute_id', $subInstituteId)
            ->select('id', 'title as skill_name')
            ->get()
            ->map(fn ($row) => ['id' => (int) $row->id, 'skill_name' => (string) $row->skill_name])
            ->all();
    }

    public function getUserSkills(Request $request, $user_id)
    {
        try {

            /* =========================================
             * 0️⃣ API Security Validation
             * ========================================= */

            $type        = $request->type;
            $token           = $request->token;
            $sub_institute_id = $this->apiTenantId($request);

            // Check Required Params
            if (!$type || !$token || !$sub_institute_id) {
                return response()->json([
                    'status_code' => 0,
                    'message' => 'Missing API security parameters'
                ]);
            }

            // Validate Token (Sanctum)
            $accessToken = PersonalAccessToken::findToken($token);

            if (!$accessToken) {
                return response()->json([
                    'status_code' => 0,
                    'message' => 'Invalid Token'
                ]);
            }

            // OPTIONAL: If you want to verify sub_institute_id from token user
            $tokenUser = $accessToken->tokenable;

            if ($tokenUser->sub_institute_id != $sub_institute_id) {
                return response()->json([
                    'status_code' => 0,
                    'message' => 'Invalid sub institute access'
                ]);
            }

            /* =========================================
             * 1️⃣ Get allocated_standard (Jobrole ID)
             * ========================================= */
            $user = DB::table('tbluser')
                ->select('allocated_standards')
                ->where('id', $user_id)
                ->where('sub_institute_id', $sub_institute_id)
                ->first();

            if (!$user || empty($user->allocated_standards)) {
                return response()->json([
                    'status_code' => 0,
                    'message' => 'Jobrole not allocated to user'
                ]);
            }

            $jobrole_id = $user->allocated_standards;

            /* =========================================
             * 2️⃣ The skills mapped to that job role.
             *    L1-C: from the migrated role-skill reference; the old JD-parser
             *    library map answers only for a role the reference has no rows for.
             * ========================================= */
            $skills = $this->skillsOfRoleId($sub_institute_id, $jobrole_id);

            if ($skills === null) {
                return response()->json([
                    'status_code' => 0,
                    'message' => 'No skills mapped with this jobrole'
                ]);
            }
            /* =========================================
             * 5️⃣ Response
             * ========================================= */
            return response()->json([
                'status_code' => 1,
                'message' => 'Skills fetched successfully',
                'data' => $skills
            ]);

        } catch (\Exception $e) {

            return response()->json([
                'status_code' => 0,
                'message' => $e->getMessage()
            ]);
        }
    }
}
