<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\DutyLinks;
use App\Support\Performance\PerformanceTeam;
use App\Support\RoleKey;
use App\Support\SubjectAuthority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * TASKS AND THE JOB-ROLE DUTIES THEY ARE INSTANCES OF (S1, 30 Dec 2026, item B): suggestions while a task is made, and the "Duty links" list for a manager to go through. The rules and the words are in
 * App\Services\TaskManagement\DutyLinks; this class only checks who is asking.
 *
 *   GET  api/task-management/duty-suggestions?title=&assignee_id=   up to three duties of the assignee's roles that look like the title (anybody who may create a task; reads only)
 *   GET  api/task-management/duty-link-proposals                    the tasks with no duty and the duty each looks like (managers and HR, for the people they reach; reads only)
 *   POST api/task-management/duty-link-proposals/approve            {items: [{task_id, duty_id}]}  a person said yes: one task, one duty, one audit entry each (at most 50)
 *   POST api/task-management/duty-link-proposals/skip              {items: [{task_id}]}           a person said no: the task leaves the list; nothing else changes
 *
 * THE ORGANISATION AND THE PERSON COME FROM THE TOKEN, never from the request. Nothing is ever written without a person's POST, and a POST names the task and the duty explicitly: the server does not
 * "approve what it proposed". A task of another organisation does not exist for the caller (404). A task of a person the caller does not reach is refused (403), as is a caller whose role is not one of
 * SubjectAuthority::TASK_PRIVILEGED (a plain employee, an auditor).
 */
class DutyLinksController extends Controller
{
    use ResolvesApiIdentity;

    /** The most items one approve or skip call takes. */
    private const BATCH = 50;

    public function __construct(private readonly DutyLinks $links)
    {
    }

    public function suggestions(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenant = (int) $identity['sub_institute_id'];

        $title = trim((string) $request->input('title', ''));
        $assignee = (int) $request->input('assignee_id', 0);
        if ($title === '' || $assignee <= 0) {
            return response()->json(['status' => 1, 'message' => 'Success', 'data' => []]);   // still typing: nothing to look for yet
        }
        if (! DB::table('tbluser')->where('id', $assignee)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists()) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        return response()->json(['status' => 1, 'message' => 'Success', 'data' => $this->links->suggest($tenant, mb_substr($title, 0, 255), $assignee)]);
    }

    public function proposals(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (! $this->mayManage((int) $identity['user_id'])) {
            return $this->refusal();
        }

        $limit = max(1, min(50, (int) $request->input('limit', 25)));
        $offset = max(0, (int) $request->input('offset', 0));
        $out = $this->links->proposals((int) $identity['sub_institute_id'], (int) $identity['user_id'], $limit, $offset);

        return response()->json([
            'status' => 1, 'message' => 'Success', 'data' => $out['items'],
            'meta' => ['more' => $out['more'], 'scanned' => $out['scanned'], 'next_offset' => $offset + count($out['items']), 'threshold' => DutyLinks::PROPOSAL_THRESHOLD],
        ]);
    }

    public function approve(Request $request): JsonResponse
    {
        return $this->decide($request, true);
    }

    public function skip(Request $request): JsonResponse
    {
        return $this->decide($request, false);
    }

    private function decide(Request $request, bool $approve): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenant = (int) $identity['sub_institute_id'];
        $caller = (int) $identity['user_id'];
        if (! $this->mayManage($caller)) {
            return $this->refusal();
        }

        $rules = ['items' => 'required|array|min:1|max:' . self::BATCH, 'items.*.task_id' => 'required|integer|min:1'];
        if ($approve) {
            $rules['items.*.duty_id'] = 'required|integer|min:1';
        }
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $results = [];
        foreach ((array) $request->input('items') as $item) {
            $taskId = (int) $item['task_id'];
            $dutyId = $approve ? (int) $item['duty_id'] : 0;

            // the task: in this organisation, alive; its assignee: somebody the caller reaches
            $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['id', 'task_allocated_to']);
            if ($task === null) {
                $results[] = ['task_id' => $taskId, 'duty_id' => $dutyId, 'status' => 'not_found'];
            } elseif (! PerformanceTeam::includes($caller, $tenant, (int) $task->task_allocated_to)) {
                $results[] = ['task_id' => $taskId, 'duty_id' => $dutyId, 'status' => 'forbidden'];
            } elseif ($approve) {
                $results[] = $this->links->link($tenant, $caller, $taskId, $dutyId, 'proposal');
            } else {
                $this->links->skip($tenant, $caller, $taskId);
                $results[] = ['task_id' => $taskId, 'duty_id' => 0, 'status' => 'skipped'];
            }
        }

        // One item answers with its own HTTP status (so a screen and a test can tell a refusal from a success); a batch is a 200 with a status for each.
        if (count($results) === 1) {
            $http = ['not_found' => 404, 'forbidden' => 403, 'no_task' => 404, 'no_duty' => 422][$results[0]['status']] ?? 200;
            if ($http !== 200) {
                return response()->json(['status' => 0, 'message' => $this->wording($results[0]['status']), 'data' => $results], $http);
            }
        }

        return response()->json(['status' => 1, 'message' => $approve ? 'Done.' : 'Skipped.', 'data' => $results]);
    }

    private function mayManage(int $callerId): bool
    {
        return SubjectAuthority::roleSatisfies(RoleKey::forUserId($callerId), SubjectAuthority::TASK_PRIVILEGED);
    }

    private function refusal(): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => 'Duty links are for managers and HR.'], 403);
    }

    private function wording(string $status): string
    {
        return match ($status) {
            'not_found', 'no_task' => 'Task not found.',
            'forbidden' => 'That task belongs to somebody you do not manage.',
            'no_duty' => 'That duty is not on your organisation\'s list.',
            default => 'Done.',
        };
    }
}
