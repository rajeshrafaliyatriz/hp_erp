<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Services\Competency\GraphRagRetriever;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;
use App\Models\school_setup\sub_std_mapModel;
use App\Models\front_desk\taskModel;
use App\Models\lms\contentModel;
use App\Models\libraries\userSkills;
use App\Models\libraries\skillJobroleMap;

class SkillMatchingController extends Controller
{
    use ResolvesApiIdentity;
    // Reused, not reimplemented - see ResolvesCompetencyGap's own header on
    // why a second implementation of this comparison once produced an 85.9%
    // wrong-answer rate. This is the SAME trait CompetencyGapController uses.
    use ResolvesCompetencyGap;

    public function __construct(
        private readonly GraphRagRetriever $graph,
        private readonly DeepSeekService $ai
    ) {
    }

    public function getUserRejectedTasks(Request $request)
    {
        try {
            $userId = $request->input('user_id');
            $subInstituteId = $this->apiTenantId($request);

            if (!$userId || !$subInstituteId) {
                return response()->json([
                    'status' => 0,
                    'message' => 'user_id and sub_institute_id are required'
                ], 400);
            }

            $tasks = taskModel::where('task_allocated_to', $userId)
                ->where('sub_institute_id', $subInstituteId)
                ->where('approve_status', 'Rejected')
                ->whereNull('deleted_at')
                ->get()
                ->makeHidden(['created_by', 'updated_by', 'deleted_by', 'created_at', 'updated_at', 'deleted_at']);

            if ($tasks->isEmpty()) {
                return response()->json([
                    'status' => 0,
                    'message' => 'No rejected tasks found for this user'
                ], 404);
            }

            // The person's skills (titles): the engine's skill ratings, the old matrix only for a skill the engine has no rating for (L1-C)
            $userSkillsList = $this->userSkillTitles($userId, $subInstituteId);

            $userSkillsLower = array_map('strtolower', array_map('trim', $userSkillsList));

            // For each task → analyze skills & find matching courses
            foreach ($tasks as $task) {
                $skillIds = [];
                if ($task->skill_id) {
                    $skillIds = explode(',', $task->skill_id);
                    $skillIds = array_filter(array_map('trim', $skillIds));
                }

                $foundCourses = collect();
                $matchedSkills = [];
                $unmatchedSkills = [];
                $skillDetails = [];

                if (!empty($skillIds)) {
                    foreach ($skillIds as $skillId) {
                        $skillMatch = null;
                        $skillName = $skillId;
                        $skillDbId = null;

                        // Try to resolve skill name / ID
                        if (is_numeric($skillId)) {
                            $skillMatch = userSkills::find($skillId);
                        } else {
                            $skillMatch = userSkills::where(DB::raw('LOWER(TRIM(title))'), strtolower(trim($skillId)))
                                ->first();
                        }

                        if ($skillMatch) {
                            $skillName = $skillMatch->title;
                            $skillDbId = $skillMatch->id;
                        }

                        $normalizedSkill = strtolower(trim($skillName));
                        $userHasSkill = in_array($normalizedSkill, $userSkillsLower);

                        $skillDetails[] = [
                            'skill_id'         => $skillDbId,
                            'skill_name'       => $skillName,
                            'is_user_skill'    => $userHasSkill,
                            'match_percentage' => $userHasSkill ? 100 : 0,
                        ];

                        if ($userHasSkill) {
                            $matchedSkills[] = $skillName;
                        } else {
                            $unmatchedSkills[] = $skillName;
                        }

                        // ───────────────────────────────────────────────
                        // Find courses from sub_std_map only
                        // ───────────────────────────────────────────────
                        $courses = collect();

                        $searchStrategies = [
                            // 0: Exact match on display_name (best)
                            [
                                'type' => 'exact_display',
                                'closure' => fn($q) => $q->where(DB::raw('LOWER(TRIM(ssm.display_name))'), $normalizedSkill)
                            ],
                            // 1: Contains display_name
                            [
                                'type' => 'like_display',
                                'closure' => fn($q) => $q->where(DB::raw('LOWER(ssm.display_name)'), 'like', "%{$normalizedSkill}%")
                            ],
                        ];

                        foreach ($searchStrategies as $strategy) {
                            if ($courses->isNotEmpty()) break;

                            $query = DB::table('sub_std_map as ssm')
                                ->where('ssm.sub_institute_id', $subInstituteId)
                                ->whereNull('ssm.deleted_at')
                                ->select([
                                    'ssm.id as course_id',
                                    'ssm.standard_id',
                                    'ssm.subject_id',
                                    'ssm.display_name as title',
                                ]);

                            $query->where(function ($q) use ($strategy) {
                                $strategy['closure']($q);
                            });

                            $result = $query->get();

                            if ($result->isNotEmpty()) {
                                $courses = $result;
                                $skillDetails[count($skillDetails) - 1]['course_strategy'] = $strategy['type'];
                                $skillDetails[count($skillDetails) - 1]['courses_found'] = $courses->count();
                            }
                        }

                        // Very last resort: if numeric skill ID and no match yet → try as subject_id
                        if ($courses->isEmpty() && is_numeric($skillId) && $skillDbId) {
                            $courses = DB::table('sub_std_map as ssm')
                                ->where('ssm.subject_id', $skillDbId)
                                ->where('ssm.sub_institute_id', $subInstituteId)
                                ->whereNull('ssm.deleted_at')
                                ->select([
                                    'ssm.id as course_id',
                                    'ssm.standard_id',
                                    'ssm.subject_id',
                                    'ssm.display_name as title',
                                ])
                                ->get();

                            if ($courses->isNotEmpty()) {
                                $skillDetails[count($skillDetails) - 1]['course_strategy'] = 'direct_subject_id';
                                $skillDetails[count($skillDetails) - 1]['courses_found'] = $courses->count();
                            }
                        }

                        $foundCourses = $foundCourses->merge($courses);
                    }
                }

                // Overall match percentage
                $totalSkills = count($skillDetails);
                $matchedCount = count($matchedSkills);
                $matchPercentage = $totalSkills > 0 ? round(($matchedCount / $totalSkills) * 100, 2) : 0;

                // $task->skill_details = $skillDetails;
                // $task->matched_skills = $matchedSkills;
                // $task->unmatched_skills = $unmatchedSkills;
                // $task->skill_match_percentage = $matchPercentage;
                $task->courses = $foundCourses->unique('course_id');
                $task->total_courses_found = $task->courses->count();
            }

            return response()->json([
                'status' => 1,
                'message' => 'User rejected tasks retrieved successfully',
                'data' => $tasks
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status'  => 0,
                'message' => 'Error retrieving tasks and courses',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * The titles of the skills a person has a level for, in the organisation given. Read through SkillLevelSource, so a skill another organisation owns is never named.
     *
     * @return list<string>
     */
    protected function userSkillTitles($userId, $subInstituteId): array
    {
        return \App\Services\Competency\SkillLevelSource::table('sm', $subInstituteId)
            ->join('s_users_skills as sus', 'sm.skill_id', '=', 'sus.id')
            ->where('sm.user_id', $userId)
            ->whereNull('sus.deleted_at')
            ->orderBy('sus.id')
            ->pluck('sus.title')
            ->toArray();
    }

    public function getCoursesForUserRejectedTasksSkills(Request $request)
    {
        // This method remains unchanged — or can be deprecated if the first method is sufficient
        // Keeping it as-is for backward compatibility
        try {
            $userId = $request->input('user_id');
            $subInstituteId = $this->apiTenantId($request);

            if (!$userId || !$subInstituteId) {
                return response()->json([
                    'status' => 0,
                    'message' => 'user_id and sub_institute_id are required'
                ], 400);
            }

            $tasks = taskModel::where('task_allocated_to', $userId)
                ->where('sub_institute_id', $subInstituteId)
                ->where('approve_status', 'Rejected')
                ->whereNull('deleted_at')
                ->get();

            if ($tasks->isEmpty()) {
                return response()->json([
                    'status' => 0,
                    'message' => 'No rejected tasks found for this user'
                ], 404);
            }

            $allSkillIds = [];
            foreach ($tasks as $task) {
                if ($task->skill_id) {
                    $skillIds = explode(',', $task->skill_id);
                    $allSkillIds = array_merge($allSkillIds, $skillIds);
                }
            }
            $allSkillIds = array_unique(array_filter($allSkillIds));

            if (empty($allSkillIds)) {
                return response()->json([
                    'status' => 0,
                    'message' => 'No skills found in rejected tasks'
                ], 400);
            }

            $courses = DB::table('sub_std_map as ssm')
                ->whereIn('ssm.subject_id', $allSkillIds)
                ->where('ssm.sub_institute_id', $subInstituteId)
                ->whereNull('ssm.deleted_at')
                ->select([
                    'ssm.id as course_id',
                    'ssm.standard_id',
                    'ssm.subject_id',
                    'ssm.display_name as title',
                ])
                ->get();

            if ($courses->isEmpty()) {
                return response()->json([
                    'status' => 0,
                    'message' => 'No course found for these skills'
                ], 404);
            }

            return response()->json([
                'status' => 1,
                'message' => 'Courses found for the skills in rejected tasks',
                'data' => $courses
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 0,
                'message' => 'Error retrieving courses',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * GET /skill-matching/explain?user_id=&jobrole_id= — Phase 7.4.
     *
     * A SEPARATE, NEW ENDPOINT, NOT A CHANGE TO ANYTHING ABOVE. Neither
     * existing method on this controller ranks a person against a job role
     * - they match a rejected task's skills to courses - so there is no
     * existing deterministic ranking here to "leave unchanged"; the
     * deterministic number this endpoint explains is `competencyGapFor()`,
     * the SAME required-vs-measured comparison `CompetencyGapController`
     * already uses (via the `ResolvesCompetencyGap` trait, not a second
     * implementation of it - see that trait's own header).
     *
     * SHORT AND BOUNDED, BY DESIGN: the system prompt below caps this at 2-3
     * sentences, mirroring `CompetencyGapController::narrativeSystemPrompt()`'s
     * "3-5 sentences" discipline - this is answering one narrower question
     * ("why did/didn't this person match"), so it gets a narrower answer.
     *
     * THE GRAPH ONLY EXPLAINS; IT NEVER RE-RANKS. `GraphRagRetriever` (Phase
     * 7.4, shared with `CompetencyGapController::narrative()`) supplies the
     * KASBA-item detail under each requirement and this person's own RATED
     * edges; the match quality itself is entirely the SQL gap computation's
     * `state`/`gap` values, unchanged.
     */
    public function explainMatch(Request $request)
    {
        $sid = $this->apiTenantId($request);
        if (!$sid) {
            return response()->json(['status' => 0, 'message' => 'sub_institute_id is required'], 400);
        }

        $validator = Validator::make($request->all(), [
            'user_id'    => 'required|integer',
            'jobrole_id' => 'required|integer',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $userId = $request->integer('user_id');
        $jobroleId = $request->integer('jobrole_id');

        // Tenant ownership, same two checks GraphRagRetriever itself makes
        // before touching the graph - re-checked here too because this
        // controller's own route has no `competencySubject()`-style guard.
        $userOwned = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $sid)->exists();
        $jobroleOwned = DB::table('s_user_jobrole')->where('id', $jobroleId)->where('sub_institute_id', $sid)->whereNull('deleted_at')->exists();

        if (!$userOwned || !$jobroleOwned) {
            return response()->json(['status' => 0, 'message' => 'Employee or job role not found.'], 404);
        }

        // THE DETERMINISTIC NUMBER - unchanged, reused from the one place
        // this comparison lives.
        $gap = $this->competencyGapFor($sid, $userId, $jobroleId);

        if ($gap['competencies'] === []) {
            return response()->json([
                'status' => 1,
                'data'   => ['user_id' => $userId, 'jobrole_id' => $jobroleId, 'gap_summary' => $gap, 'explanation' => null],
                'message' => 'This job role has no competency requirements defined yet.',
            ]);
        }

        if (!$this->ai->isConfigured()) {
            return response()->json(['status' => 0, 'message' => 'No AI model is configured.'], 503);
        }

        try {
            $graphContext = $this->graph->contextFor($sid, $userId, $jobroleId);
        } catch (Throwable $e) {
            $graphContext = null; // graph outage degrades to gap-only grounding, never fails the endpoint
        }

        try {
            $explanation = $this->ai->chat([
                ['role' => 'system', 'content' => $this->matchExplanationSystemPrompt()],
                ['role' => 'user', 'content' => $this->matchExplanationUserPrompt($gap, $graphContext)],
            ]);
        } catch (Throwable $e) {
            return response()->json(['status' => 0, 'message' => 'The explanation could not be generated.'], 502);
        }

        return response()->json([
            'status' => 1,
            'data'   => [
                'user_id' => $userId,
                'jobrole_id' => $jobroleId,
                'gap_summary' => $gap,
                'explanation' => trim($explanation),
            ],
        ]);
    }

    private function matchExplanationSystemPrompt(): string
    {
        return 'You are explaining, to a hiring manager, WHY one employee does or does not match one job '
            . 'role\'s competency requirements. Use only the facts given in the message - never invent a '
            . 'competency name, rating, or requirement that is not present in the input. Lead with mandatory '
            . 'requirements that are not met, since those are the most consequential finding. A "Graph '
            . 'context" section, if present, is for explaining WHY using the KASBA items behind a '
            . 'requirement - never for a new number or a different verdict than the gap data above it. '
            . 'Keep the answer to 2-3 sentences of plain language.';
    }

    /**
     * @param array{competencies:array,mandatory_below_required:array,coverage:array} $gap
     * @param array{required_competencies:array,person_ratings:array}|null $graphContext
     */
    private function matchExplanationUserPrompt(array $gap, ?array $graphContext): string
    {
        $lines = [];

        foreach ($gap['competencies'] as $c) {
            $lines[] = sprintf(
                '- %s: required %d, %s%s',
                $c['competency_name'],
                $c['required_proficiency'],
                $c['state'],
                $c['measured_level'] !== null ? sprintf(', measured %.1f', $c['measured_level']) : ''
            );
        }

        if ($gap['mandatory_below_required'] !== []) {
            $lines[] = '';
            $lines[] = 'Mandatory requirements not met:';
            foreach ($gap['mandatory_below_required'] as $m) {
                $lines[] = sprintf('- %s / %s: rated %d, required %d', $m['competency_name'], $m['kasba_type'], $m['rating'], $m['required']);
            }
        }

        if ($graphContext !== null && $graphContext['required_competencies'] !== []) {
            $lines[] = '';
            $lines[] = 'Graph context (for explanation only, not for new numbers):';
            foreach ($graphContext['required_competencies'] as $rc) {
                $lines[] = sprintf('- %s has %d KASBA item(s) behind it', $rc['name'] ?: ('competency #' . $rc['competency_id']), count($rc['kasba_items']));
            }
        }

        return implode("\n", $lines);
    }
}
