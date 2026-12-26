<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Talent\InterviewReminders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HR'S "REMIND" (Talent interviewer programme, wave 3, 26 Dec 2026, slice S6).
 *
 *   POST api/interview-schedules/{id}/participants/{pid}/remind     ask ONE person who still owes a scorecard for it, now
 *
 * `profile:admin,hr,recruiter` (routes/talent_interviews.php), like every other interview route of the Interviews tab. The organisation is the token's, never the request's: another organisation's
 * interview, or a person who is not on this one, is a plain 404. An employee gets the in-app notice, a guest gets the reminder e-mail through InterviewGuestLinks (the one place a guest's mail is built).
 *
 * The answer always says in plain words what happened (`message`), and carries `data: {sent, reason, code, channel}`:
 *   200  `sent: true`   "Reminder sent."
 *   200  `sent: false`  the request was fine and the reminder could not go: "E-mail is off for this organisation, so the reminder was not sent. Copy the details instead." (or the guest mail's own reason)
 *   429                 "A reminder was sent less than 6 hours ago."
 *   422                 no scorecard is owed by this person (already submitted, excused, said they did not attend, taken off the panel, the interview is cancelled or not over yet)
 *   404                 no such interview or person in this organisation
 * It never throws into the caller: a failure is reported and answered with a plain 503.
 *
 * The class sits in `Controllers\talent` because the audit floor files that namespace under Recruitment. Nothing a person wrote in a scorecard, no name and no address is in any answer or line.
 */
class InterviewReminderController extends Controller
{
    use ResolvesApiIdentity;

    /** POST api/interview-schedules/{id}/participants/{pid}/remind */
    public function remind(Request $request, $id, $pid): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        try {
            $result = InterviewReminders::nudge((int) $identity['sub_institute_id'], (int) $id, (int) $pid, (int) $identity['user_id']);
        } catch (\Throwable $e) {
            report($e);

            return $this->answer(false, 503, 'The reminder could not be sent. Try again in a few minutes.', false, 'failed', null);
        }

        if ($result === null) {
            return response()->json(['status' => false, 'message' => 'Interview not found.'], 404)->header('Cache-Control', 'no-store, private');
        }

        return $this->answer($result['ok'], $result['http'], $result['message'], $result['sent'], $result['code'], $result['channel'], $result['reason']);
    }

    private function answer(bool $ok, int $http, string $message, bool $sent, string $code, ?string $channel, ?string $reason = null): JsonResponse
    {
        return response()->json([
            'status' => $ok,
            'message' => $message,
            'data' => ['sent' => $sent, 'reason' => $reason ?? ($sent ? null : $message), 'code' => $code, 'channel' => $channel],
        ], $http)->header('Cache-Control', 'no-store, private');
    }
}
