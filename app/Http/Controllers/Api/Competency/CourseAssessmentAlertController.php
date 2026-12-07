<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Lms\CourseAlerts;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * THE CAPABILITY GAP INBOX'S FOURTH TAB: "NEEDS AN ASSESSMENT" (Track EV-B, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md section 3.2 point 4).
 *
 * A course with lessons and no valid assessment is one row here (App\Services\Lms\CourseAlerts has every rule). This controller is the READ and the three ACTIONS an administrator
 * or HR takes on such a row: dismiss it with a reason, reopen a dismissed one, and link an existing assessment to the course. It never creates an alert, never certifies anybody and never
 * touches a rating: alerts are raised only by CourseAssessmentGate::sync().
 *
 * THE LIST is the EXISTING `GET /competency/course-requests` with `kind=assessment` (CapabilityCourseRequestController::index delegates to index() here), so the screen keeps one
 * endpoint for its two kinds of row.
 *
 * R20 - THE CHAIN THIS RELIES ON:
 *   route       `profile:admin,hr`, the same lock as the rest of the Inbox (the lead adds the routes; REQUESTS in the track HANDOFF)
 *   second lock the role is checked here too, through RoleKey, so the controller is safe on a route that forgot its middleware
 *   tenant      the caller's own organisation from the token (resolveApiIdentity), never a request field; another organisation's alert, paper or course answers 404
 *   actor       the same; reviewer_id / resolved_by are never taken from the body
 */
class CourseAssessmentAlertController extends Controller
{
    use ResolvesApiIdentity;

    /** @return array{tenant:int, user:int}|\Illuminate\Http\JsonResponse */
    private function staff(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (! RoleKey::satisfies(RoleKey::forUser($identity['user']), ['admin', 'hr'])) {
            return response()->json(['status' => 0, 'message' => 'Only administrators and HR can manage assessment alerts.'], 403);
        }

        return ['tenant' => (int) $identity['sub_institute_id'], 'user' => (int) $identity['user_id']];
    }

    /** GET /competency/course-requests?kind=assessment&status=open|resolved|dismissed|all */
    public function index(Request $request)
    {
        $who = $this->staff($request);
        if (! is_array($who)) {
            return $who;
        }

        $status = (string) $request->input('status', 'open');
        $status = in_array($status, ['open', 'resolved', 'dismissed', 'all'], true) ? $status : 'open';
        $list = app(CourseAlerts::class)->listFor($who['tenant'], $status);

        return response()->json([
            'status' => 1,
            'kind' => 'assessment',
            'data' => $list['rows'],
            'summary' => $list['summary'],
            'ready' => $list['ready'],
            'empty_is_expected' => $list['rows'] === [],
            'suggested_pass_mark' => CourseAlerts::SUGGESTED_PASS_MARK,
        ]);
    }

    /** POST /competency/course-requests/assessment-alerts/{id}/dismiss - with a reason, always. */
    public function dismiss(Request $request, $id)
    {
        $who = $this->staff($request);
        if (! is_array($who)) {
            return $who;
        }

        $validator = Validator::make($request->all(), ['reason' => 'required|string|max:191']);
        if ($validator->fails() || trim((string) $request->input('reason')) === '') {
            return response()->json(['status' => 0, 'message' => 'Say why this course needs no assessment.'], 422);
        }

        $done = app(CourseAlerts::class)->dismiss($who['tenant'], (int) $id, $who['user'], (string) $request->input('reason'));

        return $done
            ? response()->json(['status' => 1, 'message' => 'Alert dismissed.'])
            : response()->json(['status' => 0, 'message' => 'Alert not found, or it is not open.'], 404);
    }

    /** POST /competency/course-requests/assessment-alerts/{id}/reopen */
    public function reopen(Request $request, $id)
    {
        $who = $this->staff($request);
        if (! is_array($who)) {
            return $who;
        }

        $done = app(CourseAlerts::class)->reopen($who['tenant'], (int) $id, $who['user']);

        return $done
            ? response()->json(['status' => 1, 'message' => 'Alert reopened.'])
            : response()->json(['status' => 0, 'message' => 'Alert not found, or it is not dismissed.'], 404);
    }

    /** GET /competency/course-requests/assessment-alerts/{id}/papers?search= - the assessments this organisation could link to the course. */
    public function papers(Request $request, $id)
    {
        $who = $this->staff($request);
        if (! is_array($who)) {
            return $who;
        }

        $alerts = app(CourseAlerts::class);
        $papers = $alerts->linkablePapers($who['tenant'], (int) $id, (string) $request->input('search', ''));

        // an unknown, resolved or other organisation's alert is "not found", not an empty list
        if ($papers === [] && ! $this->alertIsOpen($who['tenant'], (int) $id)) {
            return response()->json(['status' => 0, 'message' => 'Alert not found, or it is not open.'], 404);
        }

        return response()->json(['status' => 1, 'data' => $papers]);
    }

    /** POST /competency/course-requests/assessment-alerts/{id}/link  { paper_id } */
    public function link(Request $request, $id)
    {
        $who = $this->staff($request);
        if (! is_array($who)) {
            return $who;
        }

        $validator = Validator::make($request->all(), ['paper_id' => 'required|integer|min:1']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => 'Choose the assessment to link.'], 422);
        }

        $result = app(CourseAlerts::class)->linkPaper($who['tenant'], (int) $id, (int) $request->input('paper_id'), $who['user']);

        if (! $result['ok']) {
            return response()->json(['status' => 0, 'message' => $result['message']], $result['http']);
        }

        return response()->json([
            'status' => 1,
            'message' => $result['message'],
            'data' => ['paper_id' => $result['paper_id'], 'valid' => $result['valid'], 'reason' => $result['reason']],
        ]);
    }

    private function alertIsOpen(int $tenant, int $id): bool
    {
        return \Illuminate\Support\Facades\DB::table(CourseAlerts::TABLE)
            ->where('id', $id)->where('sub_institute_id', $tenant)->where('kind', CourseAlerts::KIND)->where('status', 'open')->whereNull('deleted_at')->exists();
    }
}
