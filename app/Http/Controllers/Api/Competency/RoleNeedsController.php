<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\RoleNeeds;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * "What this role needs" and "What this task needs", by Knowledge, Ability, Skill, Behaviour, Attitude (FO6, 5 Dec 2026; owner point 7, decision DEC2 = A). READ ONLY.
 *
 *   GET /competency/role-needs?jobrole_id=      a job role of the caller's own organisation (`s_user_jobrole.id`, the id the Role Requirements panel holds)
 *   GET /competency/task-needs?jobrole_task_id= a task of the shared catalogue (`s_jobrole_task.id`, the id the Task Competencies panel holds)
 *
 * GATE: the same as the existing reads of what a role requires (`GET /competency/role-map`, `GET /competency/task-map`) - NO role check at the route. Those are reference data any
 * signed-in person of the organisation may read, and the frozen route list records them as such. What protects them is the ORGANISATION: it comes from the login token inside
 * `competencyContext()` (401 without one) and never from the request, and every read in {@see RoleNeeds} is limited to it. Another organisation's role id is "not found".
 *
 * The rules (what counts, what "the same item" means, why a task has no level) are in {@see RoleNeeds}; this class only asks who is calling and answers in the API's usual shape.
 */
class RoleNeedsController extends Controller
{
    use ResolvesCompetencyContext;

    public function role(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), ['jobrole_id' => 'required|integer|min:1']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $needs = app(RoleNeeds::class)->forRole((int) $context['sub_institute_id'], $request->integer('jobrole_id'));
        if ($needs === null) {
            return response()->json(['status' => 0, 'message' => 'Job role not found.'], 404);
        }

        return response()->json(['status' => 1, 'data' => $needs]);
    }

    public function task(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), ['jobrole_task_id' => 'required|integer|min:1']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $needs = app(RoleNeeds::class)->forTask((int) $context['sub_institute_id'], $request->integer('jobrole_task_id'));
        if ($needs === null) {
            return response()->json(['status' => 0, 'message' => 'Job role task not found.'], 404);
        }

        return response()->json(['status' => 1, 'data' => $needs]);
    }
}
