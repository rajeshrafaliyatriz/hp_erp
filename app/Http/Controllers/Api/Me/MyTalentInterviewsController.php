<?php

namespace App\Http\Controllers\Api\Me;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Talent\InterviewBrief;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "My interviews": what an employee on an interview panel may read about the interviews they are on (Talent interviewer programme, wave 1, 26 Dec 2026).
 *
 * Read-only. THE RULE THE WHOLE FILE RESTS ON (the same as MyTalentController): nothing in the request names a person. The caller is the owner of the token and the organisation is the one
 * written on that account; an interview is looked up by its number AND that organisation AND the caller being on its panel, so an interview that is not theirs, one that belongs to another
 * organisation and one that does not exist are the SAME answer: 404 with ONE body. The routes carry `api.token` and nothing else on purpose (routes/talent_interviews.php): no role is asked for,
 * because "I am on this panel" is the whole right, and it is decided per interview, in InterviewBrief.
 *
 * The class is named `MyTalent...` because `tests/Unit/Audit/AuditScopeTest` files `Api\Me\MyTalent*` under the Talent audit module; a name outside that pattern fails it.
 *
 * Nothing is written, nothing is sent. The resume link is a GET on purpose: it changes nothing, and the signed address it returns is never written to a log or a database.
 *
 * Envelope (the same as MyTalentController): `{status: true, data}` on success, `{status: false, message}` on refusal.
 */
class MyTalentInterviewsController extends Controller
{
    use ResolvesApiIdentity;

    /** The one sentence for "not yours" and "not there", so the two cannot be told apart. */
    private const NOT_FOUND = 'This interview was not found.';

    /** Candidate details and a signed address must not be kept by a browser cache or a proxy. */
    private const NO_STORE = 'no-store, private';

    public function __construct(private readonly InterviewBrief $briefs)
    {
    }

    /** GET /api/me/talent/interviews?page=1&q= - the interviews the caller is on, upcoming first. */
    public function index(Request $request): JsonResponse
    {
        $me = $this->caller($request);

        if ($me instanceof JsonResponse) {
            return $me;
        }

        $page = max(1, (int) $request->query('page', 1));
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        return $this->ok($this->briefs->listFor($me['tenant'], $me['user_id'], $page, $search));
    }

    /** GET /api/me/talent/interviews/{id} - the brief of one interview the caller is on. */
    public function show(Request $request, $id): JsonResponse
    {
        $me = $this->caller($request);

        if ($me instanceof JsonResponse) {
            return $me;
        }

        $brief = $this->briefs->for((int) $id, $me['tenant'], $me['user_id']);

        return $brief === null ? $this->notFound() : $this->ok($brief);
    }

    /** GET /api/me/talent/interviews/{id}/resume-link - `{url, expires_at}`: a signed address that works for a few minutes. */
    public function resumeLink(Request $request, $id): JsonResponse
    {
        $me = $this->caller($request);

        if ($me instanceof JsonResponse) {
            return $me;
        }

        $link = $this->briefs->resumeLink((int) $id, $me['tenant'], $me['user_id']);

        if ($link === null) {
            return $this->notFound();
        }

        // The interview is the caller's, but there is nothing to hand out: say so in words the screen can print.
        if ($link['url'] === null) {
            return $this->fail('The resume could not be opened. It may not be on file. Ask HR for it.', 404);
        }

        return $this->ok($link);
    }

    // ---- identity and envelope --------------------------------------------------------------------------------------------------------------------------------------

    /** @return array{tenant:int, user_id:int}|JsonResponse */
    private function caller(Request $request): array|JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            // the same refusal (401 / 400) as every other `me` endpoint, in this envelope
            $body = $identity->getData(true);

            return $this->fail((string) ($body['message'] ?? 'You are not signed in.'), $identity->getStatusCode());
        }

        return ['tenant' => $identity['sub_institute_id'], 'user_id' => $identity['user_id']];
    }

    private function notFound(): JsonResponse
    {
        return $this->fail(self::NOT_FOUND, 404);
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $data])->header('Cache-Control', self::NO_STORE);
    }

    private function fail(string $message, int $code): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $code)->header('Cache-Control', self::NO_STORE);
    }
}
