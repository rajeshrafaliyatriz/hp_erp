<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Models\SuggestedCourse;
use App\Services\Competency\GraphRagRetriever;
use App\Services\Competency\ProficiencyService;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class SuggestedCourseController extends Controller
{
    use ResolvesApiIdentity;
    // The SAME job-role resolver (jobtitle_id, then allocated_standards) every
    // other Phase 7.4 explain()/narrative() reads through - see its own
    // docblock on why jobtitle_id alone is not enough.
    use ResolvesEmployeeJobRole;

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'employee_id' => 'required|integer|exists:tbluser,id',
            'task_id' => 'required|integer',
            'course_id' => 'required|integer',
            'course_name' => 'required|string',
            'sub_institute_id' => 'nullable|integer',
            'created_by' => 'nullable|integer',
        ]);

        $courseSuggestion = SuggestedCourse::firstOrCreate(
            [
                'employee_id' => $request->employee_id,
                'task_id'     => $request->task_id,
                'course_id'   => $request->course_id,
            ],
            [
                'course_name'      => $request->course_name,
                'sub_institute_id' => $this->apiTenantId($request),
                // G-SEC-12: the acting user comes from the token, never the request.
                'created_by'       => $this->apiUserId($request),
            ]
        );

        return response()->json([
            'status' => true,
            'message' => $courseSuggestion->wasRecentlyCreated
                ? 'Course suggestion saved successfully'
                : 'Course suggestion Already exist',
            'data' => $courseSuggestion,
        ], 201);
    }

    /**
     * GET /employee/course-suggestions/{id}/explain
     *
     * "Skill gap -> course -> competency" - Phase 7.4. Explains WHY a stored
     * suggestion connects the employee to that course, by walking the one
     * chain that actually exists in the schema:
     *
     *   course_competency_map   which competencies THIS course builds (Phase 3
     *                           foundation migration - the only table that
     *                           joins a course id to a competency id)
     *   ProficiencyService      what the employee has actually measured on
     *                           those SAME competencies - the one named
     *                           roll-up (see its own header), never a second
     *                           arithmetic path
     *
     * This is deliberately NOT competencyGapFor()/ResolvesCompetencyGap: that
     * trait compares a JOB ROLE's requirements, and a suggested course is not
     * required to sit inside the employee's formal role requirements to be a
     * useful suggestion. The classification below (met/gap/unmeasured) mirrors
     * that trait's own states for consistency, applied to the course's own
     * target level instead of a role's.
     *
     * GraphRagRetriever (Phase 7.4) still needs a job role to retrieve
     * against, so it is used only as ADDITIONAL, best-effort grounding via the
     * employee's own resolved role; no role resolved, or a graph outage, both
     * degrade to chain-only grounding and never fail the endpoint.
     *
     * No course_competency_map rows for this course -> 200 with explanation
     * null (there is no chain to explain, not an error). No AI configured ->
     * 503. The AI call itself failing -> 502. Never a fabricated chain.
     */
    public function explain(Request $request, $id, DeepSeekService $ai, GraphRagRetriever $graph)
    {
        $sid = $this->apiTenantId($request);
        if (!$sid) {
            return response()->json(['status' => false, 'message' => 'sub_institute_id is required'], 400);
        }

        $suggestion = SuggestedCourse::where('id', $id)->where('sub_institute_id', $sid)->first();
        if (!$suggestion) {
            return response()->json(['status' => false, 'message' => 'Course suggestion not found'], 404);
        }

        // Tenant ownership re-check in SQL before any Cypher runs, same
        // discipline SkillMatchingController::explainMatch() applies - the
        // suggestion row is already tenant-scoped above, but the employee id
        // it carries is re-verified rather than trusted.
        $employee = DB::table('tbluser')->where('id', $suggestion->employee_id)
            ->where('sub_institute_id', $sid)
            ->first(['id', 'jobtitle_id', 'allocated_standards']);

        if (!$employee) {
            return response()->json(['status' => false, 'message' => 'Employee not found'], 404);
        }

        // THE CHAIN'S MIDDLE LINK: which competencies this course builds.
        $courseCompetencies = DB::table('course_competency_map as m')
            ->join('competency as c', 'c.id', '=', 'm.competency_id')
            ->where('m.sub_institute_id', $sid)
            ->where('m.course_id', $suggestion->course_id)
            ->get(['m.competency_id', 'm.proficiency_level', 'm.is_primary', 'c.name', 'c.code']);

        if ($courseCompetencies->isEmpty()) {
            return response()->json([
                'status' => true,
                'data' => [
                    'suggestion_id' => (int) $suggestion->id,
                    'employee_id' => (int) $suggestion->employee_id,
                    'course_id' => (int) $suggestion->course_id,
                    'course_name' => $suggestion->course_name,
                    'competencies' => [],
                    'explanation' => null,
                ],
                'message' => 'This course is not mapped to any competency yet, so there is no skill-gap chain to explain.',
            ], 200);
        }

        // THE CHAIN'S FIRST LINK: what the employee has measured on those same
        // competencies - ProficiencyService, the one named roll-up, never a
        // second arithmetic path.
        $levels = app(ProficiencyService::class)->rollUp(
            $sid,
            (int) $suggestion->employee_id,
            $courseCompetencies->pluck('competency_id')->all()
        );

        $competencies = $courseCompetencies->map(function ($c) use ($levels) {
            $competencyId = (int) $c->competency_id;
            $roll = $levels[$competencyId] ?? null;
            $level = $roll['level'] ?? null;
            $target = $c->proficiency_level !== null ? (int) $c->proficiency_level : null;

            // Same three states ResolvesCompetencyGap uses, applied here to
            // the COURSE's own target rather than a job role's.
            $state = match (true) {
                $level === null  => 'unmeasured',
                $target === null => 'no_target',
                $level >= $target => 'met',
                default           => 'gap',
            };

            return [
                'competency_id' => $competencyId,
                'competency_name' => $c->name,
                'competency_code' => $c->code,
                'course_target_level' => $target,
                'is_primary' => (bool) $c->is_primary,
                'measured_level' => $level,
                'state' => $state,
                'gap' => $state === 'gap' ? round($target - $level, 2) : null,
            ];
        })->all();

        if (!$ai->isConfigured()) {
            return response()->json(['status' => false, 'message' => 'No AI model is configured.'], 503);
        }

        // Best-effort ADDITIONAL grounding only - GraphRagRetriever is keyed
        // by job role, which this chain does not otherwise need. Degrades to
        // chain-only grounding when no role resolves or the graph is
        // unavailable; it never fails the endpoint over it.
        $jobroleId = $this->resolveJobRoleId($employee);
        $graphContext = null;
        if ($jobroleId) {
            $jobroleOwned = DB::table('s_user_jobrole')->where('id', $jobroleId)
                ->where('sub_institute_id', $sid)->whereNull('deleted_at')->exists();
            if ($jobroleOwned) {
                try {
                    $graphContext = $graph->contextFor($sid, (int) $suggestion->employee_id, $jobroleId);
                } catch (Throwable $e) {
                    $graphContext = null;
                }
            }
        }

        try {
            $explanation = $ai->chat([
                ['role' => 'system', 'content' => $this->courseChainSystemPrompt()],
                ['role' => 'user', 'content' => $this->courseChainUserPrompt($suggestion, $competencies, $graphContext)],
            ]);
        } catch (Throwable $e) {
            return response()->json(['status' => false, 'message' => 'The explanation could not be generated.'], 502);
        }

        return response()->json([
            'status' => true,
            'data' => [
                'suggestion_id' => (int) $suggestion->id,
                'employee_id' => (int) $suggestion->employee_id,
                'course_id' => (int) $suggestion->course_id,
                'course_name' => $suggestion->course_name,
                'competencies' => $competencies,
                'explanation' => trim($explanation),
            ],
        ], 200);
    }

    private function courseChainSystemPrompt(): string
    {
        return 'You are explaining, to an employee, WHY a specific course was suggested to them - the chain '
            . 'from their measured skill gap, through this course, to the competency it builds. Use only the '
            . 'facts given in the message - never invent a competency name, level, or course detail not '
            . 'present in the input. Lead with any competency where the course targets a level above what is '
            . 'measured, since that is the gap the course exists to close; if a competency is unmeasured, say '
            . 'so rather than treating it as a gap. A "Graph context" section, if present, is for explaining '
            . 'WHY using KASBA items behind a requirement - never for a new number. Keep the answer to 2-4 '
            . 'sentences of plain language.';
    }

    /**
     * @param array<int,array<string,mixed>> $competencies
     * @param array{required_competencies:array,person_ratings:array}|null $graphContext
     */
    private function courseChainUserPrompt($suggestion, array $competencies, ?array $graphContext): string
    {
        $lines = [sprintf('Suggested course: "%s".', $suggestion->course_name)];

        $lines[] = '';
        $lines[] = 'Competencies this course builds:';
        foreach ($competencies as $c) {
            $lines[] = sprintf(
                '- %s (%s)%s: course targets level %s, %s%s',
                $c['competency_name'],
                $c['competency_code'] ?: 'no code',
                $c['is_primary'] ? ', primary' : '',
                $c['course_target_level'] ?? 'not set',
                $c['state'],
                $c['measured_level'] !== null ? sprintf(', measured %.1f', $c['measured_level']) : ''
            );
        }

        if ($graphContext !== null && $graphContext['required_competencies'] !== []) {
            $lines[] = '';
            $lines[] = 'Graph context (for explanation only, not for new numbers):';
            foreach ($graphContext['required_competencies'] as $rc) {
                $lines[] = sprintf(
                    '- %s has %d KASBA item(s) behind it',
                    $rc['name'] ?: ('competency #' . $rc['competency_id']),
                    count($rc['kasba_items'])
                );
            }
        }

        return implode("\n", $lines);
    }
}
