<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Talent\InterviewGuestLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * THE HR SIDE OF THE OUTSIDE-GUEST DOOR: add a guest to an interview, read their details, make new ones, switch them off, send them again (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5).
 *
 *   POST api/interview-schedules/{id}/guests                          profile:admin,hr,recruiter   {name, email, send_email?}  -> the participant and `email_sent` with its reason. NEVER the passcode.
 *   POST api/interview-schedules/{id}/participants/{pid}/access       profile:admin,hr             -> {access_id, passcode, expires_at, state, last_opened_at, ...}. A typed audit line EVERY time.
 *   POST api/interview-schedules/{id}/participants/{pid}/regenerate   profile:admin,hr             -> new details (the old passcode and every session stop working at once)
 *   POST api/interview-schedules/{id}/participants/{pid}/revoke       profile:admin,hr             -> the access is switched off
 *   POST api/interview-schedules/{id}/participants/{pid}/resend       profile:admin,hr,recruiter   -> e-mails the details again through InterviewGuestLinks::sendAccessMail; `{sent, reason}`
 *
 * WHO MAY SEE WHAT. A recruiter may add a guest and send the e-mail, but only an administrator or HR is let near the PASSCODE (read it, make a new one, switch the access off): the gate is on the
 * ROUTE (`profile:admin,hr`), so a recruiter is refused with 403 before this class runs, and the passcode is in no other answer. The organisation is the token's, never the request's: an interview
 * or a participant of another organisation is the plain 404 of a missing one. A participant who is an EMPLOYEE answers 422, "This person signs in with their own account.", on every one of these.
 *
 * Every answer says `Cache-Control: no-store, private`: a passcode must not be kept by a cache.
 *
 * The class sits in `Controllers\talent` because the audit floor files that namespace under Recruitment. The e-mail is InterviewGuestLinks' (the gate, the unreachable-link guard, the text): nothing
 * here builds a message, and nothing is sent unless the organisation's mail gate is open.
 */
class InterviewParticipantsController extends Controller
{
    use ResolvesApiIdentity;

    private const NO_STORE = 'no-store, private';

    public function __construct(private readonly InterviewGuestLinks $links)
    {
    }

    /** POST api/interview-schedules/{id}/guests */
    public function addGuest(Request $request, $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = (int) $identity['sub_institute_id'];
        $result = $this->links->addGuest($tenant, (int) $id, $request->input('name'), $request->input('email'), (int) $identity['user_id']);

        if (! $result['ok']) {
            return $this->refusal($result);
        }

        // the e-mail goes unless the caller said `send_email: false`, and only if every guard of sendAccessMail lets it; either way HR is told, and the details can be copied from Access details
        $wanted = filter_var($request->input('send_email', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
        $mail = $wanted
            ? $this->links->emailFor((object) ['id' => (int) $result['data']['participant']['id']], (int) $identity['user_id'], false)
            : ['sent' => false, 'reason' => 'The e-mail was not sent, as you asked. Open the access details to copy them.'];

        return $this->envelope([
            'status' => true,
            'message' => $mail['sent'] ? 'Guest added and the details were e-mailed.' : 'Guest added. The details were not e-mailed.',
            'data' => ['participant' => $result['data']['participant'], 'email_sent' => $mail['sent'], 'email_reason' => $mail['reason']],
        ], 201);
    }

    /** POST api/interview-schedules/{id}/participants/{pid}/access */
    public function access(Request $request, $id, $pid): JsonResponse
    {
        return $this->act($request, 'reveal', (int) $id, (int) $pid);
    }

    /** POST api/interview-schedules/{id}/participants/{pid}/regenerate */
    public function regenerate(Request $request, $id, $pid): JsonResponse
    {
        return $this->act($request, 'regenerate', (int) $id, (int) $pid);
    }

    /** POST api/interview-schedules/{id}/participants/{pid}/revoke */
    public function revoke(Request $request, $id, $pid): JsonResponse
    {
        return $this->act($request, 'revoke', (int) $id, (int) $pid);
    }

    /** POST api/interview-schedules/{id}/participants/{pid}/resend */
    public function resend(Request $request, $id, $pid): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = (int) $identity['sub_institute_id'];
        $found = $this->links->guestOf($tenant, (int) $id, (int) $pid);

        if (isset($found['error'])) {
            return $this->refusal($found['error']);
        }

        $mail = $this->links->emailFor($found['row'], (int) $identity['user_id'], true);

        return $this->envelope([
            'status' => true,
            'message' => $mail['sent'] ? 'The details were e-mailed.' : 'The details were not e-mailed.',
            'data' => ['sent' => $mail['sent'], 'reason' => $mail['reason']],
        ], 200);
    }

    // ---- the parts ----------------------------------------------------------------------------------------------------------------------------------------------

    /** One of the three actions that need the administrator or HR (the route's gate has already said who may). */
    private function act(Request $request, string $action, int $interviewId, int $participantId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $result = $this->links->{$action}((int) $identity['sub_institute_id'], $interviewId, $participantId, (int) $identity['user_id']);

        if (! $result['ok']) {
            return $this->refusal($result);
        }

        return $this->envelope(['status' => true, 'message' => $result['message'], 'data' => $result['data']], $result['status']);
    }

    /** @param array{ok: bool, status: int, code: string|null, message: string, data: array<string, mixed>} $result */
    private function refusal(array $result): JsonResponse
    {
        return $this->envelope(['status' => false, 'message' => $result['message'], 'code' => $result['code']] + ($result['data'] !== [] ? ['data' => $result['data']] : []), $result['status']);
    }

    /** @param array<string, mixed> $body */
    private function envelope(array $body, int $code): JsonResponse
    {
        return response()->json($body, $code)->header('Cache-Control', self::NO_STORE);
    }
}
