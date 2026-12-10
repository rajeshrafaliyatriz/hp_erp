<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Services\Competency\RoleSkillRequirementSource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class jobrolecontroller extends Controller
{
    use ResolvesApiIdentity;

    public function getJobRolesByDepartment(request $request,$id)
{
     // --- Token Authentication Check ---
        $token = $request->input('token');
        if (!$token) {
            return response()->json(['message' => 'Token not provided'], 401);
        }

        $accessToken = \App\Support\PersonalAccessTokenResolver::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Invalid token'], 401);
        }
        


    $jobRoles = DB::table('s_jobrole')
        ->select('jobrole')
        ->where('track', $id) 
        
        ->get();

    return response()->json(['department' => $id,'job_roles' => $jobRoles], 200);
}


     public function skills(Request $request, $id)
    {

        // Header first, matching the fix already applied in PayrollController -
        // this was reading the token from the URL/query only.
        $token = $request->bearerToken() ?: $request->input('token');
        if (!$token) {
            return response()->json(['message' => 'Token not provided'], 401);
        }

        $accessToken = \App\Support\PersonalAccessTokenResolver::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

        $skills = $this->skillsOfRole($this->apiTenantId($request), $this->roleNameOf($request, $id));

        return response()->json(['jobRoles' =>$id,'skills' => $skills]);

    }

    /**
     * The role name a request asks about: `?role=` when given, else the path segment. A role name that holds a slash ("Computer Systems Engineers/Architects") cannot travel as a path
     * segment (the server decodes the slash and the route no longer matches), so a client sends the exact name in `role` and anything harmless in the path.
     */
    protected function roleNameOf(Request $request, $pathSegment): string
    {
        $named = $request->query('role');

        return is_string($named) && trim($named) !== '' ? $named : (string) $pathSegment;
    }

    /**
     * The skills of a job role found by its NAME, for ONE organisation (L1-C).
     *
     * From the migrated role-skill reference: every entry keeps the old key `skill` (the title) and adds `skill_id`, `proficiency_level` (1-5), `category`, `sub_category`,
     * `description` and `source` = 'reference'. A role the reference has no rows for is answered by the old text table, every entry marked `source` = 'legacy' (title only).
     *
     * @return list<array<string, mixed>>
     */
    protected function skillsOfRole($tenant, string $roleName): array
    {
        $fromReference = RoleSkillRequirementSource::skillsOfRoleName($tenant, $roleName);
        if ($fromReference !== null) {
            return array_map(fn (array $row) => $row + ['source' => 'reference'], $fromReference);
        }

        return DB::table('s_user_skill_jobrole as a')
            ->join('s_users_skills as b', function ($join) use ($tenant) {
                $join->on('b.title', '=', 'a.skill')
                    ->where('b.sub_institute_id', $tenant)
                    ->whereNull('b.deleted_at');
            })
            ->where('a.sub_institute_id', $tenant)
            ->whereNull('a.deleted_at')
            ->where('a.jobrole', $roleName)
            ->groupBy('a.skill')
            ->pluck('a.skill')
            ->map(fn ($skill) => ['skill' => $skill, 'source' => 'legacy'])
            ->all();
    }


    public function searchskills(Request $request)
    {

        
        $token = $request->input('token');
        if (!$token) {
            return response()->json(['message' => 'Token not provided'], 401);
        }

        $accessToken = \App\Support\PersonalAccessTokenResolver::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Invalid token'], 401);
        }
        $skill = $request->input('query');
        $skills = DB::table('s_user_skill_jobrole as a')
                 ->join('s_users_skills as b', function($join) use ($request)
                 {
                    $join->on('b.title', '=', 'a.skill')
                        ->where('b.sub_institute_id',$this->apiTenantId($request))
                        ->whereNull('b.deleted_at');
                            })
                            ->where('a.sub_institute_id',$this->apiTenantId($request))
                            ->whereNull('a.deleted_at')
                            ->where('a.skill', 'LIKE', "%{$skill}%")
                            ->groupBy('a.skill')
                            ->get();


        return response()->json(['status' => 1,'skills' => $skills]);
    
    }
}
