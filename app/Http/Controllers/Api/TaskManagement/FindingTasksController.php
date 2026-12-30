<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\FindingTaskLookup;
use App\Services\TaskManagement\FindingTaskRight;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Task created" on the "Needs your attention" card (30 Dec 2026): for up to ten findings, the key their "Create task" must use and the task that key already made.
 *
 *     GET /api/task-management/finding-tasks?fingerprints=a:b:c,d:e:f
 *       -> {status: 1, data: {items: {"a:b:c": {key, task: null | {id, title, status, due_date}}, ...}, can_create: bool}}
 *
 * `can_create` says whether the card may offer this person "Create task": an administrator, or a role that holds Add on the Task Management Dashboard row of Role and Permissions
 * (FindingTaskRight). It is the same answer for every finding of the call, it is read fresh on every call (a tick in Role and Permissions shows on the next dashboard load), and it is
 * only about the offer: the tasks a person already made from a finding are still shown to them whatever their right is now.
 *
 * WHO ASKS IS THE TOKEN, AND NOTHING ELSE. The person and the organisation come from the owner of the bearer token (ResolvesApiIdentity), never from a request field: a `user_id` or
 * `sub_institute_id` in the address is not read. The client sends FINGERPRINTS (a finding's own key without its date) and never a key, so there is no key to guess: the key is made
 * here from the organisation, the person, the fingerprint and the week (FindingTaskKey), and only the person's own create ever writes a row under it. A manager therefore sees
 * "Task created" only for a task that THEY created from that finding this week.
 *
 * READ-ONLY. Nothing is written, so there is no audit line to declare; the route is limited per person (routes/finding_tasks.php).
 */
class FindingTasksController extends Controller
{
    use ResolvesApiIdentity;

    public const MAX_FINGERPRINTS = 10;

    /**
     * What a finding's fingerprint looks like: the detector's id, a colon, and the rest of its key (letters, digits, dots, dashes, underscores and colons). It always has a colon, so it is
     * never a bare number (which PHP would turn into a list index and JSON into a list). The comma that separates fingerprints in the address is not allowed inside one.
     */
    private const SHAPE = '/^[A-Za-z0-9._-]{1,80}:[A-Za-z0-9._:-]{0,160}$/';

    public function index(Request $request, FindingTaskLookup $lookup, FindingTaskRight $right): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $raw = $request->query('fingerprints');

        if (! is_string($raw) || trim($raw) === '') {
            return $this->refuse('Send the findings to look up, separated by commas.');
        }

        $fingerprints = [];

        foreach (explode(',', $raw) as $piece) {
            $piece = trim($piece);

            if ($piece === '') {
                continue;
            }

            if (preg_match(self::SHAPE, $piece) !== 1) {
                return $this->refuse('One of the findings is not written the way a finding is.');
            }

            $fingerprints[$piece] = $piece;
        }

        if ($fingerprints === []) {
            return $this->refuse('Send the findings to look up, separated by commas.');
        }

        if (count($fingerprints) > self::MAX_FINGERPRINTS) {
            return $this->refuse('Look up at most ' . self::MAX_FINGERPRINTS . ' findings at a time.');
        }

        // The caller's own task titles: not for a browser cache or a proxy to keep.
        return response()->json(['status' => 1, 'data' => [
            'items' => $lookup->forFingerprints($identity['sub_institute_id'], $identity['user_id'], array_values($fingerprints), now()),
            'can_create' => $right->holds($identity['user'], $identity['sub_institute_id']),
        ]], 200, ['Cache-Control' => 'no-store, private']);
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message], 422);
    }
}
