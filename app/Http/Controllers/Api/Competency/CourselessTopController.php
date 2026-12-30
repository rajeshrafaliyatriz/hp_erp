<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\CommandCenterService;
use Illuminate\Http\Request;

/**
 * GET /api/competency/command-center/courseless-top
 *
 * The competencies people are below target on that have no working course - the Dashboard's "Competencies without a course", each with the "Add a course" action.
 *
 * It sits beside the Dashboard read and carries its tier (`subject:record_readers`), but it is a read of its own on purpose: the Dashboard payload's keys are pinned by tests, and this list
 * has its own loading, empty and error states on the screen. The organisation comes from the token (ResolvesCompetencyContext), never from the request, so another organisation's
 * competencies cannot be asked for. It takes no filter: a course for a competency helps the whole organisation, so the list covers the whole organisation.
 *
 * Answer: { rows: [{competency_id, name, required, mandatory, people_below, people_unmeasured, worst_gap, roles_needing}], total_without_course, without_course_with_gap }.
 * When the capability engine cannot be read, 503 with a sentence: an empty list there would say "nothing needs a course", which nobody checked.
 */
class CourselessTopController extends Controller
{
    use ResolvesCompetencyContext;

    /** How many rows the list shows. */
    private const SHOWN = 20;

    public function __construct(private CommandCenterService $service)
    {
    }

    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $data = $this->service->courselessTop((int) $context['sub_institute_id'], self::SHOWN);
        if ($data === null) {
            return response()->json(['status' => 0, 'message' => 'The list could not be measured right now. Try again in a minute.'], 503);
        }

        return response()->json([
            'status'  => 1,
            'message' => '',
            'data'    => $data,
        ]);
    }
}
