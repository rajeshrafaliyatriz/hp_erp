<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Controller;
use App\Services\Talent\InterviewBrief;
use App\Services\Talent\InterviewGuestLinks;
use App\Services\Talent\InterviewGuestSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * THE PUBLIC DOOR OF AN OUTSIDE GUEST INTERVIEWER (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5; plan Pillar 3, "Door 2"):
 *
 *   POST api/interview-guest/open               {access_id, passcode}   -> {session, session_expires_at, organisation, guest, brief}
 *   POST api/interview-guest/brief              {session}               -> {organisation, guest, brief}
 *   POST api/interview-guest/resume-link        {session}               -> {url, expires_at}  (a short-lived signed address, never the stored public one)
 *   POST api/interview-guest/scorecard          {session, ratings, recommendation, comments, strengths, concerns}   save a draft (or amend inside the window)
 *   POST api/interview-guest/scorecard/submit   {session, ...the same}     submit it
 *   POST api/interview-guest/attendance         {session, attended}         "I did not attend" (attended false, the default) / "I did attend"
 *
 * A guest may read the brief of exactly ONE interview (the one their access names), open the resume, save a draft, submit, amend inside the window and say "I did not attend". NOTHING ELSE:
 * there is no route here that changes a stage, reads another interview, another candidate, another interviewer's scorecard or anything of HR's, and nothing in the request names an interview,
 * a participant or an organisation: they all come from the guest's own row, found by the ID or by the signed session.
 *
 * HOW A REFUSAL LOOKS. Every way the door can stay shut (an unknown ID, a wrong passcode, an access that has ended, been switched off or locked, a session that is forged, old or killed by "Make
 * new details", an interview that was cancelled, a host that cannot keep guests) is the SAME answer: HTTP 403 and the one sentence InterviewGuestLinks::GENERIC_FAILURE, with no reason code. A
 * scorecard refusal that comes AFTER the guest is let in (a rule of the form: "Rate at least one criterion") is the scorecard service's own plain sentence with 422 / 409: it tells a person who
 * has already proved who they are what to fix, not whether an ID exists. A limit is 429 (App\Http\Middleware\ThrottleByGuestLink).
 *
 * THE SESSION travels in the BODY (field `session`) and is read from the body only: a `?session=` in the address does nothing. EVERY answer says `Cache-Control: no-store, private`.
 *
 * AUDIT. These routes carry no bearer token, so the audit floor cannot see them (the header of Domain/Audit/Routes/Recruitment.php says so). The lines THIS door writes are "a guest opened the
 * brief" (once per guest per day) and, in InterviewGuestLinks, the lock; a save, a submission, an amendment and "did not attend" are typed lines InterviewScorecardService writes itself, so none
 * is written twice here. A guest's NAME is in the lines and never their e-mail or the passcode.
 */
class InterviewGuestController extends Controller
{
    private const NO_STORE = 'no-store, private';

    public function __construct(private readonly InterviewGuestLinks $links, private readonly InterviewBrief $briefs)
    {
    }

    /** POST api/interview-guest/open */
    public function open(Request $request): JsonResponse
    {
        $result = $this->links->resolve($request->post('access_id'), $request->post('passcode'));

        if (! $result['ok']) {
            return $this->refused();
        }

        $row = $result['participant'];
        $brief = $this->briefs->forParticipant((int) $row->interview_id, (int) $row->sub_institute_id, (int) $row->id);

        if ($brief === null) {
            return $this->refused();
        }

        $this->links->auditOpened($row);
        $issued = InterviewGuestSession::issue($row);

        return $this->ok($this->page($row, $brief) + ['session' => $issued['session'], 'session_expires_at' => $issued['expires_at']]);
    }

    /** POST api/interview-guest/brief */
    public function brief(Request $request): JsonResponse
    {
        $live = $this->live($request);

        if ($live === null) {
            return $this->refused();
        }

        $row = $live['participant'];
        $brief = $this->briefs->forParticipant((int) $row->interview_id, (int) $row->sub_institute_id, (int) $row->id);

        return $brief === null ? $this->refused() : $this->ok($this->page($row, $brief));
    }

    /** POST api/interview-guest/resume-link */
    public function resumeLink(Request $request): JsonResponse
    {
        $live = $this->live($request);

        if ($live === null) {
            return $this->refused();
        }

        $link = $this->briefs->resumeLinkOf($live['schedule'], (int) $live['participant']->sub_institute_id);

        if ($link === null) {
            return $this->refused();
        }

        if ($link['url'] === null) {
            return $this->fail('The resume could not be opened. It may not be on file. Ask the hiring team for it.', 404);
        }

        return $this->ok($link);
    }

    /** POST api/interview-guest/scorecard */
    public function saveScorecard(Request $request): JsonResponse
    {
        return $this->scorecard($request, false);
    }

    /** POST api/interview-guest/scorecard/submit */
    public function submitScorecard(Request $request): JsonResponse
    {
        return $this->scorecard($request, true);
    }

    /** POST api/interview-guest/attendance */
    public function attendance(Request $request): JsonResponse
    {
        $live = $this->live($request);

        if ($live === null) {
            return $this->refused();
        }

        $row = $live['participant'];
        $attended = $request->post('attended') !== null ? filter_var($request->post('attended'), FILTER_VALIDATE_BOOLEAN) : false;

        return $this->answer($this->briefs->attendanceAsGuest((int) $row->interview_id, (int) $row->sub_institute_id, (int) $row->id, $attended));
    }

    // ---- the parts ----------------------------------------------------------------------------------------------------------------------------------------------

    private function scorecard(Request $request, bool $submit): JsonResponse
    {
        $live = $this->live($request);

        if ($live === null) {
            return $this->refused();
        }

        $row = $live['participant'];
        // only the keys of a scorecard are read, and only from the body: nothing else in the request can reach the service
        $input = Arr::only((array) $request->post(), ['ratings', 'recommendation', 'comments', 'strengths', 'concerns']);

        return $this->answer($this->briefs->saveAsGuest((int) $row->interview_id, (int) $row->sub_institute_id, (int) $row->id, $input, $submit));
    }

    /**
     * The guest behind a session, if they still have the right to be there (a signature that is ours, not run out, the same nonce, not switched off, not ended).
     *
     * @return array{participant: object, schedule: object}|null
     */
    private function live(Request $request): ?array
    {
        $read = InterviewGuestSession::read($request->post('session'));

        return $read === null ? null : $this->links->stillLive($read['participant_id'], $read['fragment']);
    }

    /**
     * What the page shows: the organisation's name, the guest's own name and when their access ends, and the brief.
     *
     * @param  array<string, mixed>  $brief
     * @return array<string, mixed>
     */
    private function page(object $row, array $brief): array
    {
        return [
            'organisation' => $this->links->organisationName((int) $row->sub_institute_id),
            'guest' => [
                'name' => trim((string) $row->guest_name),
                'access_ends_at' => $row->access_expires_at !== null ? \Carbon\CarbonImmutable::parse((string) $row->access_expires_at, 'UTC')->toIso8601String() : null,
            ],
            'brief' => $brief,
        ];
    }

    /**
     * The answer of a scorecard action: null is "the guest's row is gone" (the one refusal); a refusal after that says why in the service's own plain sentence with the code it carries (409 when
     * this server cannot keep scorecards yet, 422 for the rest); success carries the form as it now stands.
     *
     * @param  array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}|null  $result
     */
    private function answer(?array $result): JsonResponse
    {
        if ($result === null) {
            return $this->refused();
        }

        if (! $result['ok']) {
            return response()->json(['status' => false, 'message' => $result['message'], 'code' => $result['code']], $result['status'])->header('Cache-Control', self::NO_STORE);
        }

        return $this->envelope(['status' => true, 'message' => $result['message'], 'data' => ['changed' => $result['changed'], 'scorecard' => $result['scorecard']]], 200);
    }

    /** The ONE refusal: the same status and the same sentence for every reason the door stays shut. */
    private function refused(): JsonResponse
    {
        return $this->fail(InterviewGuestLinks::GENERIC_FAILURE, 403);
    }

    private function ok(mixed $data): JsonResponse
    {
        return $this->envelope(['status' => true, 'data' => $data], 200);
    }

    private function fail(string $message, int $code): JsonResponse
    {
        return $this->envelope(['status' => false, 'message' => $message], $code);
    }

    /** @param array<string, mixed> $body */
    private function envelope(array $body, int $code): JsonResponse
    {
        return response()->json($body, $code)->header('Cache-Control', self::NO_STORE);
    }
}
