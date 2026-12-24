<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Talent\HiringStages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The hiring stages, for the Recruitment screen (Master Setup > Hiring stages, 23 Dec 2026): the seven fixed stages in order, what THIS organisation calls each, and which stored statuses
 * read as each. The screen draws its board's column words from it and places a card by `statuses` instead of keeping a list of its own; the work is in `HiringStages`, which the reports and
 * the dashboards ask too, so they can never read a status differently.
 *
 * Who is calling and for which organisation is the token's (`ResolvesApiIdentity`), never the request: nothing a caller sends can name another organisation's words. The route
 * (routes/api.php) carries `profile:admin,hr,recruiter`, the same tier as `/api/job-applications`.
 *
 * Envelope: `{status: 1, message, data: {stages: [{key, label, default_label, statuses, move_status}]}}`.
 */
class HiringStagesController extends Controller
{
    use ResolvesApiIdentity;

    public function __construct(private readonly HiringStages $stages)
    {
    }

    /** GET /api/talent/hiring-stages - the seven stages with this organisation's words. */
    public function index(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return response()->json([
            'status' => 1,
            'message' => 'Hiring stages fetched.',
            'data' => ['stages' => $this->stages->stages($identity['sub_institute_id'])],
        ], 200);
    }
}
