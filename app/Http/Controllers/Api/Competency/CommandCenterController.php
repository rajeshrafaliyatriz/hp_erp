<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\CommandCenterService;
use App\Support\Competency\TeamScope;
use Illuminate\Http\Request;

/**
 * Competency Command Center dashboard.
 *
 * GET /api/competency/command-center          -> the full dashboard payload (optional `scope=my_reports`: the figures are about the caller's direct reports only; a view, not a right)
 * GET /api/competency/command-center/filters  -> options for the filters (the five role filters + Centers)
 *
 * Token authenticated + tenant scoped via ResolvesCompetencyContext. `location_id` is a CENTER (tbluser.location_id), not the free-text `location` role
 * filter; it must be a plain integer or it is ignored, and a center that belongs to another institute simply matches nobody here.
 */
class CommandCenterController extends Controller
{
    use ResolvesCompetencyContext;

    public function __construct(private CommandCenterService $service) {}

    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $center = $this->activeFilter($request->input('location_id'));
        $filters = $this->competencyFilters($request) + [
            'location_id' => $center !== null && ctype_digit($center) ? (int) $center : null,
            // DA4: `scope=my_reports` narrows what is SHOWN to the caller's direct reports. It grants nothing (the route gate is unchanged) and any other value is the whole organisation.
            'scope'       => TeamScope::requested($request->input('scope')),
        ];

        $data = $this->service->dashboard(
            $context['sub_institute_id'],
            $context['user_id'],
            $filters
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Competency command center fetched successfully',
            'data'    => $data,
        ]);
    }

    public function filters(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Competency filters fetched successfully',
            'data'    => $this->service->filterOptions($context['sub_institute_id']),
        ]);
    }
}
