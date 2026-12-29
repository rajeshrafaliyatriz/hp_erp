<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Talent\InterviewBrief;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * THE HR SIDE OF THE INTERVIEWER PROGRAMME: the debrief of one interview and what HR may do about a person's scorecard (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4).
 *
 *   GET  api/interview-schedules/{id}/brief                               the candidate pack for HR, who is on the interview and where each person stands, every submitted scorecard side by side
 *   POST api/interview-schedules/{id}/participants/{pid}/send-back        clear a submitted scorecard so its author can change it (they are blind again until they submit)
 *   POST api/interview-schedules/{id}/participants/{pid}/waive            excuse a person from giving feedback on this interview
 *   POST api/interview-schedules/{id}/participants/{pid}/resolve          ask a person who said they did not attend, or was excused, for a scorecard again
 *
 * All four carry `profile:admin,hr,recruiter` (routes/talent_interviews.php), like every other interview route of the Interviews tab, and the organisation is the token's, never the request's: another
 * organisation's interview, or a person who is not on this one, is a plain 404. HR reads every scorecard: the blind rule is for the people on the panel and is applied by the employee door
 * (App\Http\Controllers\Api\Me\MyTalentInterviewsController), which an HR person who is also on a panel uses like anyone else.
 *
 * The class sits in `Controllers\talent` because the audit floor files that namespace under Recruitment. Nothing is sent to anyone from here: notices are a later slice.
 */
class InterviewDebriefController extends Controller
{
    use ResolvesApiIdentity;

    public function __construct(private readonly InterviewBrief $briefs)
    {
    }

    /** GET api/interview-schedules/{id}/brief */
    public function brief(Request $request, $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $debrief = $this->briefs->debrief((int) $id, (int) $identity['sub_institute_id'], (int) $identity['user_id']);

        if ($debrief === null) {
            return $this->notFound();
        }

        return response()->json(['status' => true, 'data' => $debrief])->header('Cache-Control', 'no-store, private');
    }

    /** POST api/interview-schedules/{id}/participants/{pid}/send-back */
    public function sendBack(Request $request, $id, $pid): JsonResponse
    {
        return $this->act($request, 'send-back', (int) $id, (int) $pid);
    }

    /** POST api/interview-schedules/{id}/participants/{pid}/waive  (optional body: `note`, up to 191 characters) */
    public function waive(Request $request, $id, $pid): JsonResponse
    {
        return $this->act($request, 'waive', (int) $id, (int) $pid);
    }

    /** POST api/interview-schedules/{id}/participants/{pid}/resolve */
    public function resolve(Request $request, $id, $pid): JsonResponse
    {
        return $this->act($request, 'resolve', (int) $id, (int) $pid);
    }

    private function act(Request $request, string $action, int $interviewId, int $participantId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $result = $this->briefs->participantAction($action, $interviewId, $participantId, (int) $identity['sub_institute_id'], (int) $identity['user_id'], $request->only(['note']));

        if ($result === null) {
            return $this->notFound();
        }

        if (! $result['ok']) {
            return response()->json(['status' => false, 'message' => $result['message'], 'code' => $result['code']], $result['status']);
        }

        return response()->json(['status' => true, 'message' => $result['message'], 'data' => ['changed' => $result['changed']]]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Interview not found.'], 404);
    }
}
