<?php

namespace App\Http\Controllers\Api;

use App\Domain\Intelligence\Access\IntelligenceCaller;
use App\Domain\Intelligence\Access\IntelligenceDenied;
use App\Domain\Intelligence\Access\MenuRightsChecker;
use App\Http\Controllers\Api\Concerns\ResolvesLmsIdentity;
use App\Http\Controllers\Controller;
use App\Services\Lms\EnrolmentWriter;
use App\Services\Lms\LmsAudit;
use App\Services\Lms\TeamLearning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * TEAM LEARNING API (S5 / owner decision D6): what a manager, a department head or HR sees of their people's learning, and the two things they may do about it (remind, request a course).
 * Everything lives under /api/lms/team/ and the ROLE is decided here, not by a route middleware.
 *
 * WHO IS ASKING comes from the token (ResolvesLmsIdentity) and nothing the request says about identity, role, scope or organisation is ever read. The people in scope come from the caller's role on the
 * server (TeamLearning::scopeIds, the Intelligence PeopleScope); a department filter can only NARROW them. A caller who manages nobody (an employee, an auditor, a recruiter, an unresolved role) gets 403
 * "You do not manage anyone". An executive reads TOTALS ONLY (the Intelligence rule for executives): the per-person endpoints refuse with 403. Somebody outside the caller's scope or organisation is 404.
 *
 * Shapes follow the rest of the LMS API: `{status: true, data: ...}`, lists add `meta`, refusals `{status: false, message}`.
 */
class LmsTeamLearningController extends Controller
{
    use ResolvesLmsIdentity;

    public function __construct(private readonly TeamLearning $team)
    {
    }

    /**
     * GET /api/lms/team/summary[?department_id=]
     *
     * data: {scope, people, with_assignments, not_started, in_progress, completed, overdue, due_in_7_days, certificates_expiring_30_days, can_see_people, can_assign_directly, as_of}
     *   - people: active people in the caller's scope (never the caller); with_assignments: of them, people with at least one approved assignment
     *   - not_started / in_progress / completed / overdue: PEOPLE with at least one assignment in that state (so they can add up to more than with_assignments); overdue = not completed and due before today
     *   - due_in_7_days: ASSIGNMENTS not completed and due today up to 7 days ahead; certificates_expiring_30_days: active CERTIFICATES of those people that expire within 30 days
     */
    public function summary(Request $request)
    {
        $caller = $this->caller($request);
        if ($caller instanceof JsonResponse) {
            return $caller;
        }

        return response()->json(['status' => true, 'data' => $this->team->summary($caller, $this->departmentFilter($request))]);
    }

    /**
     * GET /api/lms/team/people?filter=all|overdue|due_soon|not_started|in_progress|completed&search=&page=&per_page=[&department_id=]
     *
     * data: rows {user_id, name, employee_no, department, assigned, not_started, in_progress, completed, overdue, next_due_date, last_activity_at}; meta: {page, per_page, total, last_page, filter, scope}.
     * Everyone in scope is listed (a person with nothing assigned shows zeros); overdue first, then the nearest due date.
     */
    public function people(Request $request)
    {
        $caller = $this->caller($request, true);
        if ($caller instanceof JsonResponse) {
            return $caller;
        }

        $validator = Validator::make($request->all(), [
            'filter' => 'nullable|string|in:' . implode(',', TeamLearning::FILTERS),
            'search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $result = $this->team->people($caller, [
            'filter' => $request->input('filter', 'all'),
            'search' => $request->input('search'),
            'page' => $request->input('page', 1),
            'per_page' => $request->input('per_page', 25),
            'department_id' => $this->departmentFilter($request),
        ]);

        return response()->json([
            'status' => true,
            'data' => $result['rows'],
            'meta' => ['page' => $result['page'], 'per_page' => $result['per_page'], 'total' => $result['total'], 'last_page' => $result['last_page'], 'filter' => $result['filter'], 'scope' => $this->team->scopeName($caller)],
        ]);
    }

    /**
     * GET /api/lms/team/people/{userId}
     *
     * data: {user_id, name, employee_no, department, totals, courses: [{course_id, title, assignment_id, assignment_type, due_date, status, overdue, days_overdue, progress, approval_status, source, requested_by,
     * last_activity_at, certificate: {id, expires_at}|null, version_note|null}]}. status: not_started | in_progress | completed | pending_approval. 404 for anybody outside the caller's scope or organisation.
     */
    public function person(Request $request, int $userId)
    {
        $caller = $this->caller($request, true);
        if ($caller instanceof JsonResponse) {
            return $caller;
        }

        $data = $this->team->person($caller, $userId);
        if ($data === null) {
            return $this->refuse(404, 'That person is not on your team.');
        }

        return response()->json(['status' => true, 'data' => $data]);
    }

    /**
     * POST /api/lms/team/people/{userId}/remind  {course_id?, message?(max 300)}
     *
     * One in-app note to that person's bell, never an e-mail. At most one reminder per person per course per day (429 with the reason); audited.
     */
    public function remind(Request $request, int $userId)
    {
        $caller = $this->caller($request, true);
        if ($caller instanceof JsonResponse) {
            return $caller;
        }

        $validator = Validator::make($request->all(), ['course_id' => 'nullable|integer|min:1', 'message' => 'nullable|string|max:300']);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $courseId = $request->filled('course_id') ? (int) $request->input('course_id') : null;
        $result = $this->team->remind($caller, $userId, $courseId, $request->input('message'));
        if (! $result['ok']) {
            return $this->refuse($result['status'], $result['message']);
        }

        LmsAudit::record($request, $caller->tenantId, $caller->userId, 'team', $userId, 'reminder_sent', ['course_id' => $courseId, 'notification_id' => $result['data']['notification_id']], $request->input('message') ? mb_substr(strip_tags((string) $request->input('message')), 0, 300) : null);

        return response()->json(['status' => true, 'message' => $result['message'], 'data' => $result['data']], 201);
    }

    /**
     * POST /api/lms/team/request-course  {user_id, course_id, due_date?, note?, approve?, assignment_type?}
     *
     * Creates an assignment for somebody on the caller's team with approval_status 'pending', requested_by = the caller, source 'manager': it shows in the Assignments Approval Queue where HR decides. A course
     * the person already has is 409, a person outside the scope 404. HR and administrators may send approve = true to assign directly (approved assignment + the learner's enrolment, like the Assignments
     * screen); anyone else sending it is refused 403. Audited.
     */
    public function requestCourse(Request $request)
    {
        $caller = $this->caller($request, true);
        if ($caller instanceof JsonResponse) {
            return $caller;
        }

        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|min:1',
            'course_id' => 'required|integer|min:1',
            'due_date' => 'nullable|date|after_or_equal:today',
            'note' => 'nullable|string|max:500',
            'approve' => 'nullable|boolean',
            'assignment_type' => 'nullable|string|in:' . implode(',', TeamLearning::TYPES),
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $result = $this->team->requestCourse($caller, [
            'user_id' => (int) $request->input('user_id'),
            'course_id' => (int) $request->input('course_id'),
            'due_date' => $request->input('due_date'),
            'note' => $request->input('note'),
            'approve' => $request->boolean('approve'),
            'assignment_type' => $request->input('assignment_type'),
        ], app(EnrolmentWriter::class));
        if (! $result['ok']) {
            return $this->refuse($result['status'], $result['message']);
        }

        $data = $result['data'];
        LmsAudit::record(
            $request, $caller->tenantId, $caller->userId, 'assignment', $data['assignment_id'], $data['approval_status'] === 'approved' ? 'manager_assigned' : 'manager_requested',
            ['user_id' => $data['user_id'], 'course_id' => $data['course_id'], 'due_date' => $data['due_date'], 'approval_status' => $data['approval_status']],
            $request->input('note') ? mb_substr(strip_tags((string) $request->input('note')), 0, 500) : null,
        );

        return response()->json(['status' => true, 'message' => $result['message'], 'data' => $data], 201);
    }

    // ------------------------------------------------------------------ plumbing

    /**
     * The caller as the Intelligence layer sees them (organisation, person, profile, role from the token owner's own rows), or the refusal to return. Fail closed: a missing or expired token is 401, an account
     * that is not an active employee or has no organisation is 403, a role that manages nobody is 403. `$people` also refuses the roles that see totals only.
     */
    private function caller(Request $request, bool $people = false): IntelligenceCaller|JsonResponse
    {
        $identity = $this->lmsIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        $user = $identity['user'];
        $active = ((int) ($user->status ?? 0) === 1 || ! empty($user->group_home_user_id ?? null)) && empty($user->terminated_date ?? null) && empty($user->deleted_at ?? null);
        if (! $active) {
            return $this->refuse(403, 'Team Learning is not available for this account.');
        }

        try {
            $caller = IntelligenceCaller::fromUser($user, IntelligenceCaller::roleKeyForProfile((int) ($user->user_profile_id ?? 0)), new MenuRightsChecker);
        } catch (IntelligenceDenied) {
            return $this->refuse(403, 'Team Learning is not available for this account.');
        }

        if (! $this->team->mayUse($caller)) {
            return $this->refuse(403, 'You do not manage anyone.');
        }
        if ($people && ! $this->team->mayReadPeople($caller)) {
            return $this->refuse(403, 'Your role sees the organisation totals only, not individual people.');
        }

        return $caller;
    }

    /** The optional department filter: a whole number, and it can only narrow what the caller already sees. */
    private function departmentFilter(Request $request): ?int
    {
        $value = $request->input('department_id');

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function refuse(int $status, string $message): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $status);
    }

    private function invalid($validator): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $validator->messages()->first(), 'errors' => $validator->errors()], 422);
    }
}
