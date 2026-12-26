<?php

namespace App\Http\Controllers\Api\Talent;

use App\Http\Controllers\Api\Talent\Concerns\ResolvesTalentContext;
use App\Http\Controllers\Controller;
use App\Services\Talent\CandidatePack;
use App\Services\Talent\ShortlistVerdict;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The candidate's REPORT and the SHORTLIST DECISION, for HR, a recruiter and the administrator (Talent interviewer programme, wave 1, 26 Dec 2026).
 *
 *   GET  api/talent/applications/{id}/report     the whole picture of one candidate: every test with its result, the decision, the interviews (App\Services\Talent\CandidatePack, HR audience)
 *   POST api/talent/applications/{id}/shortlist  decide (advance / hold / decline) or clear (decision null), with an optional reason (App\Services\Talent\ShortlistVerdict)
 *
 * Both routes sit behind `profile:admin,hr,recruiter` (routes/talent_assessment.php); an employee is refused before this class runs. The organisation is the token owner's and nothing in the
 * request can change it: an application of another organisation, a deleted one and a number that is not an application all answer the SAME 404 (a 403 would say the row exists).
 *
 * This class decides nothing itself: what the report holds is the pack's, and every rule of a decision is the service's.
 */
class CandidateReportController extends Controller
{
    use ResolvesTalentContext;

    public function __construct(private readonly CandidatePack $pack, private readonly ShortlistVerdict $verdicts)
    {
    }

    /** GET /api/talent/applications/{id}/report */
    public function report(Request $request, int $id): JsonResponse
    {
        $context = $this->talentContext($request);

        if (! is_array($context)) {
            return $context;
        }

        $report = $this->pack->for($id, (int) $context['sub_institute_id'], CandidatePack::HR, $context['user_id'] === null ? null : (int) $context['user_id']);

        if ($report === null) {
            return $this->notFound();
        }

        return response()->json(['status' => 1, 'data' => $report], 200);
    }

    /**
     * POST /api/talent/applications/{id}/shortlist   body: { decision: "advance" | "hold" | "decline" | null, reason?: string (at most 500 characters) }
     *
     * A null decision clears the decision (and its reason). The key `decision` must be present: a body without it is a mistake, not a clear.
     */
    public function shortlist(Request $request, int $id): JsonResponse
    {
        $context = $this->talentContext($request);

        if (! is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'decision' => ['present', 'nullable', 'string', Rule::in(ShortlistVerdict::DECISIONS)],
            'reason' => ['nullable', 'string', 'max:' . ShortlistVerdict::REASON_LIMIT],
        ], [
            'decision.present' => 'Choose Move to interview, Hold or Do not move forward, or clear the decision.',
            'decision.in' => 'The decision must be one of: Move to interview, Hold, Do not move forward.',
            'reason.max' => 'The reason can be at most ' . ShortlistVerdict::REASON_LIMIT . ' characters.',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'data' => null], 422);
        }

        $result = $this->verdicts->decide(
            $id,
            (int) $context['sub_institute_id'],
            $request->input('decision'),
            $request->input('reason'),
            (int) ($context['user_id'] ?? 0),
        );

        if (! $result['ok']) {
            return match ($result['code']) {
                'not_found' => $this->notFound(),
                'not_ready' => response()->json(['status' => 0, 'message' => $result['message'], 'data' => null], 409),
                default => response()->json(['status' => 0, 'message' => $result['message'], 'data' => null], 422),
            };
        }

        return response()->json([
            'status' => 1,
            'message' => $result['message'],
            'data' => [
                'verdict' => $result['verdict'],
                'changed' => $result['changed'],
                'moved' => $result['moved'],
                'stage' => $result['stage'],
            ],
        ], 200);
    }

    /** The one answer for "no such application", "somebody else's" and "deleted". */
    private function notFound(): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => 'Application not found.', 'data' => null], 404);
    }
}
