<?php

namespace App\Http\Controllers\Api\Talent;

use App\Http\Controllers\Api\Talent\Concerns\ResolvesTalentContext;
use App\Http\Controllers\Controller;
use App\Services\Talent\CandidateRanking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * THE RANKING OF A POSTING'S CANDIDATES AND THE COMPARISON OF TWO TO FIVE OF THEM, for HR, a recruiter and the administrator (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7a).
 *
 *   GET api/talent/assessment/ranking?job_id=<posting>      every candidate of that posting who sat a test, ranked by the composite of their tests (App\Services\Talent\CandidateRanking)
 *   GET api/talent/assessment/compare?ids=<id,id,...>       two to five candidates of ONE posting side by side
 *
 * Both sit behind `profile:admin,hr,recruiter` (routes/talent_assessment.php) and only READ: nothing is written, so nothing is audited and no menu right is judged (the menu rights judge
 * writes). The organisation is the token owner's and nothing in the request can change it: a posting or a candidate of another organisation, a deleted one and a number that is nothing at all
 * answer the SAME 404 (a 403 would say the row exists). This class decides nothing itself: every rule is the service's.
 */
class CandidateRankingController extends Controller
{
    use ResolvesTalentContext;

    public function __construct(private readonly CandidateRanking $ranking)
    {
    }

    /** GET /api/talent/assessment/ranking?job_id=  (a missing or strange job_id is a plain 422; a posting that is not this organisation's is a 404) */
    public function ranking(Request $request): JsonResponse
    {
        $context = $this->talentContext($request);

        if (! is_array($context)) {
            return $context;
        }

        $jobId = $this->wholeNumber($request->input('job_id'));

        if ($jobId === null) {
            return response()->json(['status' => 0, 'message' => 'Choose a job posting.', 'data' => null], 422);
        }

        $data = $this->ranking->ranking($jobId, (int) $context['sub_institute_id']);

        if ($data === null) {
            return response()->json(['status' => 0, 'message' => 'Job posting not found.', 'data' => null], 404);
        }

        return response()->json(['status' => 1, 'data' => $data], 200);
    }

    /**
     * GET /api/talent/assessment/compare?ids=1,2,3   (`ids[]=1&ids[]=2` is read the same way)
     *
     * Two to five applications of ONE posting. Fewer, more, or a value that is not an id is a 422 with a plain sentence; so are ids of two postings. A missing id, a deleted one and another
     * organisation's are one 404.
     */
    public function compare(Request $request): JsonResponse
    {
        $context = $this->talentContext($request);

        if (! is_array($context)) {
            return $context;
        }

        $ids = $this->idsOf($request->input('ids'));

        if ($ids === null) {
            return response()->json(['status' => 0, 'message' => CandidateRanking::MSG_COUNT, 'data' => null], 422);
        }

        $result = $this->ranking->compare($ids, (int) $context['sub_institute_id']);

        if (! $result['ok']) {
            return response()->json(['status' => 0, 'message' => $result['message'], 'data' => null], $result['code'] === CandidateRanking::NOT_FOUND ? 404 : 422);
        }

        return response()->json(['status' => 1, 'data' => $result['data']], 200);
    }

    /** A whole number of at least 1 from a query value, or null (an array, a word, a decimal, 0 and a negative number are all "not an id"). */
    private function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 1 ? $value : null;
        }

        if (! is_string($value) || preg_match('/^\s*\d{1,18}\s*$/', $value) !== 1) {
            return null;
        }

        $number = (int) trim($value);

        return $number >= 1 ? $number : null;
    }

    /**
     * The application ids of the `ids` value: "1,2,3" or a list. Null when it is neither or when any one entry is not an id; the service then counts and judges them.
     *
     * @return list<int>|null
     */
    private function idsOf(mixed $value): ?array
    {
        $parts = is_array($value) ? $value : (is_string($value) ? explode(',', $value) : null);

        if ($parts === null || $parts === []) {
            return null;
        }

        $ids = [];

        foreach ($parts as $part) {
            $id = $this->wholeNumber(is_string($part) || is_int($part) ? $part : null);

            if ($id === null) {
                return null;
            }

            $ids[] = $id;
        }

        return $ids;
    }
}
