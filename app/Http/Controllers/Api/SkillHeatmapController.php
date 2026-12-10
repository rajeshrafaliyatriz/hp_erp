<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Concerns\VerifiesGraphTenantOwnership;
use App\Services\Competency\RoleSkillRequirementSource;
use App\Services\Competency\SkillLevelSource;
use App\Services\Neo4jService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SkillHeatmapController extends Controller
{
    use ResolvesApiIdentity;
    use VerifiesGraphTenantOwnership;

    /**
     * GET /api/heatmap?sub_institute_id=1
     *
     * Returns department × level counts for the SkillsF Heatmap grid.
     *
     * Response:
     * {
     *   "departments": [
     *     {
     *       "department_id": 5,
     *       "department": "Admin & Maintenance Department",
     *       "levels": { "1": 3, "2": 7, "3": 2, "4": 0, "5": 0, "6": 0 }
     *     },
     *     ...
     *   ]
     * }
     */
    public function heatmap(Request $request)
    {
        $request->validate([
            'sub_institute_id' => 'required|integer',
        ]);

        $subInstituteId = $this->apiTenantId($request);

        // Step 1: Get all departments where parent_id > 0 (exclude top-level with parent_id = 0)
        $departments = DB::table('hrms_departments')
            ->where('sub_institute_id', $subInstituteId)
            ->where('parent_id', '>', 0)
            ->orderBy('department')
            ->get(['id as department_id', 'department']);

        if ($departments->isEmpty()) {
            return response()->json(['departments' => []]);
        }

        $deptIds = $departments->pluck('department_id')->toArray();

        // Step 2: Get all users in these departments
        $users = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('department_id', $deptIds)
            ->get(['id as user_id', 'department_id', 'allocated_standards as jobrole_id']);

        // Initialize level counts for every department
        $deptLevelCounts = [];
        foreach ($departments as $dept) {
            $deptLevelCounts[$dept->department_id] = [
                1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0,
            ];
        }

        if ($users->isEmpty()) {
            return response()->json([
                'departments' => $this->shapeDeptResponse($departments, $deptLevelCounts),
            ]);
        }

        $userIds = $users->pluck('user_id')->toArray();

        // Map user_id → department_id for quick lookup
        $userDeptMap = $users->pluck('department_id', 'user_id')->toArray();

        // Step 3: Fetch rating details for all users
        $ratings = DB::table('user_rating_details')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'skill_ids']);

        // Step 4: count per department per level. L1-C: the engine's skill ratings win for a skill; the old rating details
        // (skill_ids JSON, one row per person) fill the skills the engine has no rating for.
        $levelsOf = [];
        foreach ($ratings as $rating) {
            $levelsOf[$rating->user_id] = array_replace($levelsOf[$rating->user_id] ?? [], $this->parseSkillIds($rating->skill_ids));
        }
        foreach (SkillLevelSource::levelsByUser($subInstituteId, $userIds, false) as $personId => $engineLevels) {
            $levelsOf[$personId] = array_replace($levelsOf[$personId] ?? [], $engineLevels);
        }

        foreach ($levelsOf as $personId => $skillMap) {
            $deptId   = $userDeptMap[$personId] ?? null;

            if (!$deptId || !isset($deptLevelCounts[$deptId])) {
                continue;
            }

            foreach ($skillMap as $level) {
                $level = (int) $level;
                if ($level >= 1 && $level <= 6) {
                    $deptLevelCounts[$deptId][$level]++;
                }
            }
        }

        return response()->json([
            'departments' => $this->shapeDeptResponse($departments, $deptLevelCounts),
        ]);
    }

    /**
     * GET /api/heatmap/drill?sub_institute_id=1&department_id=5&level=2
     *
     * Returns drill-down detail for a clicked heatmap cell.
     *
     * Response:
     * {
     *   "department": "Admin & Maintenance Department",
     *   "level": 2,
     *   "total_count": 7,
     *   "jobroles": [
     *     {
     *       "jobrole_id": 3154,
     *       "jobrole": "Software Engineer",
     *       "skills": [
     *         {
     *           "skill_id": 2551,
     *           "skill_title": "React",
     *           "proficiency_level": 3,
     *           "users_at_this_level": [
     *             { "user_id": 6, "name": "John Doe", "rated_level": 2 }
     *           ]
     *         }
     *       ]
     *     }
     *   ]
     * }
     */
    public function drill(Request $request)
    {
        $request->validate([
            'sub_institute_id' => 'required|integer',
            'department_id'    => 'required|integer',
            'level'            => 'required|integer|min:1|max:6',
        ]);

        $subInstituteId = $this->apiTenantId($request);
        $departmentId   = $request->department_id;
        $targetLevel    = (int) $request->level;

        // Get department name
        $dept = DB::table('hrms_departments')
            ->where('id', $departmentId)
            ->where('sub_institute_id', $subInstituteId)
            ->first(['id', 'department']);

        if (!$dept) {
            return response()->json(['error' => 'Department not found'], 404);
        }

        // Get users in this department with their basic info
        $users = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId)
            ->where('department_id', $departmentId)
            ->get([
                'id as user_id',
                'allocated_standards as jobrole_id',
                DB::raw("CONCAT(first_name, ' ', last_name) as name"),
                'email',
                'mobile',
            ]);

        // Debug info
        $debugInfo = [
            'users_count' => $users->count(),
            'user_ids' => $users->pluck('user_id')->toArray(),
        ];

        if ($users->isEmpty()) {
            return response()->json([
                'department'  => $dept->department,
                'level'       => $targetLevel,
                'total_count' => 0,
                'jobroles'    => [],
                'debug'       => $debugInfo,
            ]);
        }

        $userIds = $users->pluck('user_id')->toArray();
        $userMap = $users->keyBy('user_id'); // user_id → user object

        // Fetch rating details for these users - this contains jobrole_id and skill ratings
        $ratings = DB::table('user_rating_details')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'jobrole_id', 'skill_ids']);

        // L1-C: the engine's skill ratings win for a skill; the old rating details fill the rest. A person the engine rates but who has no
        // rating-details row is listed under the role on their record.
        $ratings = $this->ratingsWithEngineLevels($ratings, $users, $subInstituteId);

        $debugInfo['ratings_count'] = $ratings->count();
        $debugInfo['rating_jobrole_ids'] = $ratings->pluck('jobrole_id')->filter()->unique()->toArray();
        $debugInfo['sample_rating'] = $ratings->first() ? $ratings->first()->skill_ids : null;

        if ($ratings->isEmpty()) {
            return response()->json([
                'department'  => $dept->department,
                'level'       => $targetLevel,
                'total_count' => 0,
                'jobroles'    => [],
                'debug'       => $debugInfo,
            ]);
        }

        // Get unique jobrole IDs from ratings
        $ratingJobroleIds = $ratings->pluck('jobrole_id')->filter()->unique()->toArray();

        // Fetch jobrole names from s_user_jobrole
        $jobroleMap = [];
        if (!empty($ratingJobroleIds)) {
            $jobroleMap = DB::table('s_user_jobrole')
                ->whereIn('id', $ratingJobroleIds)
                ->where('sub_institute_id', $subInstituteId)
                ->pluck('jobrole', 'id')
                ->toArray();
        }

        // Fetch expected skills per jobrole from s_user_skill_jobrole
        // The jobrole field stores the jobrole ID, skill stores skill ID, proficiency_level is expected level
        $jobroleSkillMap = []; // jobrole_id → [ skill_id → proficiency_level from s_user_skill_jobrole ]
        $debugInfo['jobrole_ids_to_query'] = $ratingJobroleIds;
        
        // L1-C: what a role expects comes from the migrated reference (role id -> skill id -> level), by key. It only supplies the
        // EXPECTED level shown beside a skill; which skills are listed stays "every skill the person was rated on".
        $expectedLevels = RoleSkillRequirementSource::byRoleIds($subInstituteId, $ratingJobroleIds);
        $debugInfo['expected_skills_count'] = array_sum(array_map('count', $expectedLevels));

        if (!empty($ratingJobroleIds) && !RoleSkillRequirementSource::available()) {
            // an older database without the reference table: the old text table, as before
            // Convert to strings for query since jobrole might be stored as string
            $ratingJobroleIdsStr = array_map('strval', $ratingJobroleIds);

            $jSkills = DB::table('s_user_skill_jobrole')
                ->whereIn('jobrole', $ratingJobroleIdsStr)
                ->get(['jobrole', 'skill', 'proficiency_level']);

            $debugInfo['expected_skills_count'] = $jSkills->count();
            $debugInfo['expected_skills'] = $jSkills->toArray();

            foreach ($jSkills as $row) {
                // Store with both string and int keys for flexibility
                // Use proficiency_level from s_user_skill_jobrole table as the expected level
                $jobroleSkillMap[$row->jobrole][$row->skill] = $row->proficiency_level;
                $jobroleSkillMap[(int)$row->jobrole][$row->skill] = $row->proficiency_level;
                $jobroleSkillMap[$row->jobrole][(int)$row->skill] = $row->proficiency_level;
                $jobroleSkillMap[(int)$row->jobrole][(int)$row->skill] = $row->proficiency_level;
            }
        }

        // Collect all skill IDs from jobrole skills
        $allSkillIds = [];
        foreach ($jobroleSkillMap as $skills) {
            foreach ($skills as $skillId => $expectedLevel) {
                $allSkillIds[] = $skillId;
            }
        }
        // Also add skills from the ratings
        foreach ($ratings as $rating) {
            $skillMap = $this->parseSkillIds($rating->skill_ids);
            foreach ($skillMap as $skillId => $level) {
                $allSkillIds[] = $skillId;
            }
        }
        $allSkillIds = array_unique($allSkillIds);

        $debugInfo['all_skill_ids'] = $allSkillIds;
        $debugInfo['jobrole_skill_map'] = $jobroleSkillMap;

        // Fetch skill titles from s_users_skills
        $skillTitleMap = [];
        $skillProficiencyMap = []; // skill_id → proficiency_level from s_users_skills
        if (!empty($allSkillIds)) {
            // Convert string skill IDs to int for lookup
            $intSkillIds = array_map('intval', array_filter($allSkillIds, 'is_numeric'));
            if (!empty($intSkillIds)) {
                $skillData = DB::table('s_users_skills')
                    ->whereIn('id', $intSkillIds)
                    ->where('sub_institute_id', $subInstituteId)
                    ->get(['id', 'title', 'proficiency_level']);
                
                foreach ($skillData as $skill) {
                    $skillTitleMap[$skill->id] = $skill->title;
                    // Store proficiency_level from s_users_skills table
                    $skillProficiencyMap[$skill->id] = $skill->proficiency_level;
                }
                
                $debugInfo['skill_titles_found'] = $skillTitleMap;
                $debugInfo['skill_proficiency_found'] = $skillProficiencyMap;
            }
        }

        // Build drill-down result
        // Structure: jobrole_id → skill_id → [ ...users ]
        $result     = [];
        $totalCount = 0;

        foreach ($ratings as $rating) {
            $user = $userMap[$rating->user_id] ?? null;
            if (!$user) continue;

            $skillMap = $this->parseSkillIds($rating->skill_ids);
            $jobroleId = $rating->jobrole_id;
            
            if (!$jobroleId) continue;

            // Try all possible key combinations to get expected skills
            $expectedSkills = 
                $jobroleSkillMap[$jobroleId] ?? 
                $jobroleSkillMap[(int)$jobroleId] ?? 
                $jobroleSkillMap[(string)$jobroleId] ?? 
                [];

            $debugInfo['lookup_keys_tried'] = [$jobroleId, (int)$jobroleId, (string)$jobroleId];
            $debugInfo['expectedSkills_found'] = $expectedSkills;

            $hasExpectedSkills = !empty($expectedSkills);

            // If expected skills are defined, use them; otherwise use all skills from rating
            $skillsToCheck = $hasExpectedSkills ? $expectedSkills : $skillMap;

            foreach ($skillsToCheck as $skillId => $expectedLevel) {
                // skill_ids keys may be int or string — check both
                $ratedLevel = null;
                if (isset($skillMap[$skillId])) {
                    $ratedLevel = (int) $skillMap[$skillId];
                } elseif (isset($skillMap[(string)$skillId])) {
                    $ratedLevel = (int) $skillMap[(string)$skillId];
                } elseif (isset($skillMap[(int)$skillId])) {
                    $ratedLevel = (int) $skillMap[(int)$skillId];
                }

                // Only include users at the target level
                if ($ratedLevel !== $targetLevel) {
                    continue;
                }

                // Initialize jobrole bucket
                if (!isset($result[$jobroleId])) {
                    $result[$jobroleId] = [
                        'jobrole_id' => $jobroleId,
                        'jobrole'    => $jobroleMap[$jobroleId] ?? "Jobrole #{$jobroleId}",
                        'skills'     => [],
                    ];
                }

                // Initialize skill bucket
                $skillKey = is_numeric($skillId) ? (int)$skillId : $skillId;
                
                // Get proficiency_level from s_users_skills table first, fallback to jobrole skill
                $proficiencyLevel = null;
                if (isset($skillProficiencyMap[$skillKey])) {
                    $proficiencyLevel = $skillProficiencyMap[$skillKey];
                } elseif ($hasExpectedSkills) {
                    $proficiencyLevel = (int) $expectedLevel;
                } elseif (isset($expectedLevels[(int) $jobroleId][(int) $skillKey])) {
                    $proficiencyLevel = (int) $expectedLevels[(int) $jobroleId][(int) $skillKey];
                }
                
                if (!isset($result[$jobroleId]['skills'][$skillKey])) {
                    $result[$jobroleId]['skills'][$skillKey] = [
                        'skill_id'            => $skillKey,
                        'skill_title'         => $skillTitleMap[$skillKey] ?? (is_numeric($skillId) ? "Skill #{$skillId}" : $skillId),
                        'proficiency_level'   => $proficiencyLevel, // Get from s_users_skills table
                        'users_at_this_level' => [],
                    ];
                }

                $result[$jobroleId]['skills'][$skillKey]['users_at_this_level'][] = [
                    'user_id'     => $user->user_id,
                    'name'        => $user->name,
                    'email'       => $user->email ?? null,
                    'mobile'      => $user->mobile ?? null,
                    'rated_level' => $ratedLevel,
                ];

                $totalCount++;
            }
        }

        // Re-index skills arrays (remove associative keys for JSON output)
        $jobrolesOut = array_values(array_map(function ($jr) {
            $jr['skills'] = array_values($jr['skills']);
            return $jr;
        }, $result));

        return response()->json([
            'department'  => $dept->department,
            'level'       => $targetLevel,
            'total_count' => $totalCount,
            'jobroles'    => $jobrolesOut,
        ]);
    }

    /**
     * GET /api/heatmap/drill-graph?sub_institute_id=1&department_id=5&level=2
     *
     * Phase 9, item 4 - the ONE part of the Heatmap feature the governing
     * doc flags as graph-worthy: drill() above stays exactly as it is
     * (aggregation stays in SQL, untouched). This is a SEPARATE, ADDITIVE
     * endpoint grounding the same cell in the projected role-competency
     * graph instead of the legacy `user_rating_details.skill_ids` JSON blob -
     * JobRole-[:REQUIRES_SKILL]->KasbaItem for what the role expects, and
     * Person-[:RATED]->KasbaItem for what was actually measured.
     *
     * DEPENDS ON Person-[:WORKS_IN]->Department (Phase 9, item 6), which is
     * ONLY wired from `MobilityTransferController::completeTransferInProfile()`
     * today - an employee who has never been moved through Mobility &
     * Succession carries no WORKS_IN edge yet, so this will legitimately
     * return few or no rows on most tenants right now. That is reported as
     * `empty_is_expected`, never as an error - same discipline the SQL
     * drill() above already applies to an unmapped jobrole.
     *
     * Every person/jobrole the graph returns is RE-VERIFIED against the
     * caller's tenant in SQL before use (`GraphRagRetriever`'s own
     * discipline): no node here carries a sub_institute_id property, so the
     * graph itself cannot be asked to filter by tenant.
     */
    public function drillGraph(Request $request, Neo4jService $neo4j)
    {
        $request->validate([
            'sub_institute_id' => 'required|integer',
            'department_id'    => 'required|integer',
            'level'            => 'required|integer|min:1|max:5',
        ]);

        $subInstituteId = $this->apiTenantId($request);
        $departmentId   = $request->integer('department_id');
        $targetLevel    = $request->integer('level');

        // G-10: this used to feed $subInstituteId straight into
        // ->where('sub_institute_id', $subInstituteId) with no guard - unlike
        // JobRoleGraphController/DepartmentGraphController/
        // OrganizationGraphController, which all guard this. Laravel's query
        // builder treats where($col, null) as whereNull($col), so an
        // unresolved caller would have matched every untagged row instead of
        // matching nothing. tenantOwnsRecord() refuses a null tenant before
        // it ever reaches a query, same as those three.
        $dept = $this->tenantOwnsRecord('hrms_departments', $departmentId, $subInstituteId)
            ? DB::table('hrms_departments')->where('id', $departmentId)->first(['id', 'department'])
            : null;

        if (!$dept) {
            return response()->json(['status' => 0, 'message' => 'Department not found'], 404);
        }

        $rows = $neo4j->getClient()->run(
            'MATCH (d:Department {deptId: $deptId})<-[:WORKS_IN]-(p:Person)-[:HOLDS_JOBROLE]->(jr:JobRole)-[:REQUIRES_SKILL]->(k:KasbaItem {kasbaType: "skill"})
             OPTIONAL MATCH (p)-[r:RATED]->(k)
             RETURN p.personId AS personId, jr.jobRoleId AS jobroleId, k.itemId AS skillId,
                    r.rating AS rating
             LIMIT 2000',
            ['deptId' => $departmentId]
        );

        // Re-verify every id against THIS tenant before it is used for
        // anything - the graph has no sub_institute_id to filter on.
        $personIds = [];
        $jobroleIds = [];
        $skillIds = [];
        foreach ($rows as $row) {
            $personIds[] = (int) $row->get('personId');
            $jobroleIds[] = (int) $row->get('jobroleId');
            $skillIds[] = (int) $row->get('skillId');
        }

        $ownedPeople = $this->tenantOwnedIds('tbluser', $personIds, $subInstituteId);

        $jobroleNames = $jobroleIds === [] ? [] : DB::table('s_user_jobrole')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('id', array_unique($jobroleIds))
            ->pluck('jobrole', 'id')->all();

        $skillTitles = $skillIds === [] ? [] : DB::table('s_users_skills')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('id', array_unique($skillIds))
            ->pluck('title', 'id')->all();

        $userNames = $ownedPeople === [] ? [] : DB::table('tbluser')
            ->whereIn('id', $ownedPeople)
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''))])
            ->all();

        $byJobrole = [];
        $totalCount = 0;

        foreach ($rows as $row) {
            $personId = (int) $row->get('personId');
            $jobroleId = (int) $row->get('jobroleId');
            $skillId = (int) $row->get('skillId');
            $rating = $row->get('rating');

            // Tenant ownership is the gate: a person or role the graph
            // returned that does not resolve inside THIS tenant is dropped,
            // not trusted.
            if (!in_array($personId, $ownedPeople, true) || !isset($jobroleNames[$jobroleId])) {
                continue;
            }

            if ($rating === null || (int) $rating !== $targetLevel) {
                continue;
            }

            if (!isset($byJobrole[$jobroleId])) {
                $byJobrole[$jobroleId] = [
                    'jobrole_id' => $jobroleId,
                    'jobrole'    => $jobroleNames[$jobroleId],
                    'skills'     => [],
                ];
            }
            if (!isset($byJobrole[$jobroleId]['skills'][$skillId])) {
                $byJobrole[$jobroleId]['skills'][$skillId] = [
                    'skill_id'            => $skillId,
                    'skill_title'         => $skillTitles[$skillId] ?? ("Skill #{$skillId}"),
                    'users_at_this_level' => [],
                ];
            }

            $byJobrole[$jobroleId]['skills'][$skillId]['users_at_this_level'][] = [
                'user_id'     => $personId,
                'name'        => $userNames[$personId] ?? "User #{$personId}",
                'rated_level' => (int) $rating,
            ];
            $totalCount++;
        }

        $jobrolesOut = array_values(array_map(function ($jr) {
            $jr['skills'] = array_values($jr['skills']);
            return $jr;
        }, $byJobrole));

        return response()->json([
            'status'      => 1,
            'department'  => $dept->department,
            'level'       => $targetLevel,
            'total_count' => $totalCount,
            'jobroles'    => $jobrolesOut,
            'source'      => 'graph',
            'empty_is_expected' => $totalCount === 0,
            'empty_reason' => $totalCount === 0
                ? 'No graph-projected WORKS_IN/RATED data for this department and level yet - WORKS_IN is currently only written when an employee is moved through Mobility & Succession.'
                : null,
        ]);
    }

    // ─── PRIVATE HELPERS ──────────────────────────────────────────────────────

    /**
     * Parse skill_ids column.
     * It is stored as a JSON object: { "skill_id": "level", ... }
     * mysql2/Laravel may return it as a string or already-decoded stdClass/array.
     *
     * Returns associative array: [ skill_id => level ]
     */
    /**
     * The rating rows of the drill-down with the engine's skill levels laid over each person's old levels (the engine wins per skill), and a row added for a person the engine rates
     * but who has no rating-details row, under the role on that person's record. A row's `skill_ids` is then an array (parseSkillIds returns it as it is).
     */
    private function ratingsWithEngineLevels($ratings, $users, $subInstituteId)
    {
        $engine = SkillLevelSource::levelsByUser($subInstituteId, $users->pluck('user_id')->all(), false);
        $rows = [];
        $seen = [];

        foreach ($ratings as $rating) {
            $levels = $this->parseSkillIds($rating->skill_ids);
            if (isset($engine[$rating->user_id])) {
                $levels = array_replace($levels, $engine[$rating->user_id]);
            }
            $seen[$rating->user_id] = true;
            $rows[] = (object) ['user_id' => $rating->user_id, 'jobrole_id' => $rating->jobrole_id, 'skill_ids' => $levels];
        }

        foreach ($engine as $personId => $levels) {
            if (isset($seen[$personId])) {
                continue;
            }
            $person = $users->firstWhere('user_id', $personId);
            $rows[] = (object) ['user_id' => $personId, 'jobrole_id' => $person->jobrole_id ?? null, 'skill_ids' => $levels];
        }

        return collect($rows);
    }

    private function parseSkillIds($raw): array
    {
        if (empty($raw)) return [];

        if (is_array($raw)) return $raw;

        if (is_object($raw)) return (array) $raw;

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Shape the final departments response array.
     */
    private function shapeDeptResponse($departments, array $deptLevelCounts): array
    {
        return $departments->map(function ($dept) use ($deptLevelCounts) {
            return [
                'department_id' => $dept->department_id,
                'department'    => $dept->department,
                'levels'        => $deptLevelCounts[$dept->department_id] ?? [
                    1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0,
                ],
            ];
        })->toArray();
    }
}