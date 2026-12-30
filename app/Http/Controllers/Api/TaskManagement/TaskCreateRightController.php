<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\TaskCreateRight;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "May I create a task?" for the screens that open the Assign Task form to create one: the Task Management Dashboard, the Task Calendar and a project's backlog (30 Dec 2026).
 *
 *     GET /api/task-management/create-right  ->  {status: 1, data: {can_create: bool}}
 *
 * The answer is Role and Permissions' (TaskCreateRight): Add on the Task Management Dashboard row, an administrator always. The screen hides its "Assign Task" button when this says no.
 * It is the same answer the "Needs your attention" card gets with its task lookup.
 *
 * WHO ASKS IS THE TOKEN, AND NOTHING ELSE (ResolvesApiIdentity): the person and the organisation are the owner of the bearer token's own, never a request field. READ-ONLY: nothing is
 * written, so there is no audit line to declare. The answer is the caller's own and is not for a browser cache or a proxy to keep; the route is limited per person
 * (routes/finding_tasks.php).
 */
class TaskCreateRightController extends Controller
{
    use ResolvesApiIdentity;

    public function show(Request $request, TaskCreateRight $right): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        return response()->json(
            ['status' => 1, 'data' => ['can_create' => $right->holds($identity['user'], $identity['sub_institute_id'])]],
            200,
            ['Cache-Control' => 'no-store, private'],
        );
    }
}
