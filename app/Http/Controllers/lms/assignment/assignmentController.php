<?php

namespace App\Http\Controllers\lms\assignment;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesLmsIdentity;
use Illuminate\Http\Request;
use App\Models\lms\assignment\LmsAssignment;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\DB;
use App\Services\Lms\EnrolmentWriter;
use App\Services\Lms\LmsAudit;

class assignmentController extends Controller
{
    use ResolvesLmsIdentity;

    /**
     * Every path that hands somebody a course writes the enrolment through
     * here. Assigning used to write `lms_assignments` alone, which the
     * learner's own course list never reads - so all 58 assignments on live
     * were invisible to the people they were assigned to.
     */
    public function __construct(private readonly EnrolmentWriter $enrolments)
    {
    }

    /**
     * Authenticate the caller. ALWAYS - there is no opt-out.
     *
     * G-LMS-SEC-01. This method used to open with `if ($type == "API")`, so
     * OMITTING the `type` parameter skipped authentication entirely. Verified
     * before the fix: GET /api/lmsAssignment with no token and no type returned
     * HTTP 200 and 20,777 bytes of learner names and course names, and
     * POST /api/lmsAssignment/review/{id} reached the record lookup - it failed
     * only because the id did not exist.
     *
     * These are API routes (routes/api.php:615-625) and none of them carries
     * middleware, so this method was the only control on the endpoint.
     *
     * It is the same defect ResolvesLmsIdentity's own header records as closed
     * for the other LMS controllers, still live here.
     */
    private function validateToken(Request $request)
    {
        return $this->guardLmsToken($request);
    }

    /**
     * The caller's own organisation, from the token.
     *
     * Replaces `$request->sub_institute_id ?? $request->header(...)`, which let
     * any caller read or write another organisation's enrolments by changing one
     * parameter.
     */
    private function tenantId(Request $request): ?int
    {
        return $this->lmsTenantId($request);
    }

    /**
     * Is the caller admin or HR - the people who see the whole register?
     *
     * LMS-138. The read routes (index, stats, enrollments) used to answer every
     * signed-in employee with the whole organisation's register. Admin/HR keep
     * that; anybody else is limited to their OWN rows by the callers below.
     * Decided from the token's user, never from anything in the request.
     */
    private function seesWholeRegister(Request $request): bool
    {
        $identity = $this->lmsIdentity($request);

        return is_array($identity) && $this->lmsRoleMatches($identity['user'], ['admin', 'hr']);
    }

    /**
     * What a status reads as TODAY: `Overdue` when the due date has passed and the learner is not completed, otherwise what is stored (D7, LMS-036).
     *
     * Only the sync (CourseLifecycle) or an audited override changes the stored status; "overdue" is a fact about the calendar, so it is computed here on every read and never written
     * (the daily sweep that was meant to write it had no visible effect: 40 of 60 past-due rows on live said something else). A request that was never approved (pending, rejected)
     * is not a due assignment and is left as stored. "Due today" is not overdue.
     */
    private function statusOnRead($stored, $dueDate, $approvalStatus = null): ?string
    {
        if ($stored === 'Completed' || $dueDate === null || $dueDate === '') {
            return $stored;
        }
        if ($approvalStatus !== null && $approvalStatus !== 'approved') {
            return $stored;
        }

        return substr((string) $dueDate, 0, 10) < now()->toDateString() ? 'Overdue' : $stored;
    }

    /**
     * GET /api/lmsAssignment
     * List all assignments for the current sub_institute.
     *
     * Admin/HR get the organisation's register. Everybody else gets only their
     * own assignments and requests (LMS-138); the response shape is the same.
     */
    public function index(Request $request)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        $subInstituteId = $this->tenantId($request);

        // Join to get learner and course details
        $query = DB::table('lms_assignments as a')
            ->join('sub_std_map as c', 'a.course_id', '=', 'c.id')
            ->join('tbluser as u', 'a.user_id', '=', 'u.id')
            /*
             * The learner's department.
             *
             * LEFT joined because tbluser.department_id is nullable and an
             * assignment for somebody with no department must still appear -
             * an inner join here would silently drop those rows from the queue.
             *
             * Added because the Assignments screen has always had a Department
             * filter and this payload has never carried a department, so the
             * control could not have worked whatever it offered.
             */
            ->leftJoin('hrms_departments as d', 'd.id', '=', 'u.department_id')
            ->where('a.sub_institute_id', $subInstituteId)
            ->whereNull('a.deleted_at')
            // LMS-138: anybody who is not admin/HR sees only their own rows. Applied before the
            // search below, so a search term can never widen it.
            ->when(! $this->seesWholeRegister($request), fn ($q) => $q->where('a.user_id', $this->contextUserId($request)));

        // tbluser has no `name` column - the display name is composed from
        // first_name / last_name (see any other controller that joins tbluser).
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('c.display_name', 'like', "%{$search}%")
                  ->orWhere('u.first_name', 'like', "%{$search}%")
                  ->orWhere('u.last_name', 'like', "%{$search}%")
                  ->orWhere('u.employee_no', 'like', "%{$search}%");
            });
        }

        // The Assignment Queue shows live assignments; the Approval Queue asks
        // for approval_status=pending. Defaults to everything already approved
        // so a pending self-request never looks like an active assignment.
        $approvalStatus = $request->input('approval_status', 'approved');
        if ($approvalStatus !== 'all') {
            $query->where('a.approval_status', $approvalStatus);
        }

        $assignments = $query->select(
            'a.id',
            DB::raw("TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) as learner_name"),
            'c.display_name as course_name',
            'c.subject_type as type',
            'd.department',
            'a.assignment_type',
            'a.due_date',
            'a.status',
            'a.approval_status',
            'a.requested_by',
            'a.reviewed_at',
            'a.review_note',
            'a.progress',
            'a.assigned_by',
            'a.assigned_on',
            /*
             * Provenance. lms_assignments is shared: the Competency module
             * writes rows here with source='competency' when learning is
             * assigned from a development plan, and every row currently in the
             * table came that way. Without these columns the LMS list showed
             * them as if they were its own, so an admin had no way to know that
             * changing one also moves a competency plan.
             */
            'a.source',
            'a.competency_id',
            'a.development_plan_id'
        )->get();

        // Compute initials on the server side
        $assignments->transform(function ($item) {
            $parts = explode(' ', $item->learner_name ?? '');
            $initials = '';
            foreach ($parts as $part) {
                $initials .= strtoupper(substr($part, 0, 1));
            }
            $item->initials = substr($initials, 0, 2);

            // D7 / LMS-036 (S1): Overdue is worked out when the row is read, from the due date, and the stored status is not rewritten.
            // `stored_status` carries what is really stored (the audited override records that as its `from`).
            $item->stored_status = $item->status;
            $item->status = $this->statusOnRead($item->status, $item->due_date, $item->approval_status);

            return $item;
        });

        return response()->json([
            'status' => true,
            'data' => $assignments
        ]);
    }

    /**
     * GET /api/lmsAssignment/stats
     * KPI statistics for the assignment dashboard.
     */
    public function stats(Request $request)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        $subInstituteId = $this->tenantId($request);
        $query = LmsAssignment::where('sub_institute_id', $subInstituteId)->whereNull('deleted_at')
            // LMS-138: the KPI cards of anybody who is not admin/HR count only their own rows.
            ->when(! $this->seesWholeRegister($request), fn ($q) => $q->where('user_id', $this->contextUserId($request)));

        $total = $query->count();
        $inProgress = (clone $query)->where('status', 'In Progress')->count();
        $completed = (clone $query)->where('status', 'Completed')->count();

        // Overdue (D7, LMS-036): the same rule the list reads with (statusOnRead) - status is explicitly 'Overdue', OR the due DAY has passed (due today is not overdue) and the learner is
        // not completed. A request that was never approved is not a due assignment.
        $overdue = (clone $query)->where(function ($q) {
            $q->where('status', 'Overdue')
              ->orWhere(function ($q2) {
                  $q2->whereNotNull('due_date')
                     ->where('due_date', '<', now()->toDateString())
                     ->where(fn ($q3) => $q3->whereNull('status')->orWhere('status', '!=', 'Completed'))
                     ->where(fn ($q3) => $q3->whereNull('approval_status')->orWhere('approval_status', 'approved'));
              });
        })->count();

        // Real count now that approvals exist - this was hardcoded to 0.
        $pendingApproval = (clone $query)->where('approval_status', 'pending')->count();

        return response()->json([
            'status' => true,
            'data' => [
                'total_assigned' => $total,
                'in_progress' => $inProgress,
                'completed' => $completed,
                'overdue' => $overdue,
                'pending_approval' => $pendingApproval
            ]
        ]);
    }

    /**
     * POST /api/lmsAssignment
     * Create one or more assignments (bulk assign to multiple users).
     */
    public function store(Request $request)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        $validator = Validator::make($request->all(), [
            'user_ids' => 'required|array',
            'course_id' => 'required|integer',
            'assignment_type' => 'required|string',
            'due_date' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        /*
         * THE TENANT COMES FROM THE TOKEN, NOT THE BODY.
         *
         * This method validated `sub_institute_id` as required and wrote it
         * straight through, while every other method in this class already
         * resolved it from the token via tenantId(). Any caller holding any
         * valid token could plant assignment rows in any organisation by
         * naming it in the payload.
         */
        $subInstituteId = $this->tenantId($request);
        if (! $subInstituteId) {
            return response()->json(['message' => 'Unable to resolve your organisation', 'status' => false], 401);
        }

        /*
         * And the assigner is whoever the token belongs to.
         *
         * `assigned_by` was looked up from $request->user_id, so the audit
         * trail recorded whichever name the caller chose to send.
         */
        $actingUserId = $this->contextUserId($request);
        $assignedBy = $actingUserId
            ? (DB::table('tbluser')
                ->where('id', $actingUserId)
                ->selectRaw("TRIM(CONCAT_WS(' ', first_name, last_name)) as full_name")
                ->value('full_name') ?: 'Admin')
            : 'Admin';

        // The course must be ours before anybody is assigned to it.
        $courseOwned = DB::table('sub_std_map')
            ->where('id', $request->course_id)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $courseOwned) {
            return response()->json(['message' => 'Course not found', 'status' => false], 404);
        }

        // Only people in this organisation. Ids that are not are dropped and
        // reported rather than written.
        $requested = array_values(array_unique(array_map('intval', (array) $request->user_ids)));
        $validUserIds = DB::table('tbluser')
            ->whereIn('id', $requested)
            ->where('sub_institute_id', $subInstituteId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($validUserIds)) {
            return response()->json([
                'message' => 'None of those employees are in your organisation',
                'status' => false,
            ], 422);
        }

        $assignments = [];
        foreach ($validUserIds as $userId) {
            $assignments[] = [
                'user_id' => $userId,
                'course_id' => $request->course_id,
                'assignment_type' => $request->assignment_type,
                'due_date' => $request->due_date,
                'status' => 'Not Started',
                'progress' => 0,
                'assigned_by' => $assignedBy,
                'assigned_on' => now(),
                'sub_institute_id' => $subInstituteId,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        /*
         * ── ASSIGNING ALSO ENROLS ───────────────────────────────────────────
         *
         * The assignment row alone is invisible to the learner: My Learning
         * reads `lms_course_enroll`, and nothing used to write it here. All 58
         * assignment rows on live were stranded that way.
         *
         * Both writes are one transaction. An assignment the learner cannot
         * see is the bug being fixed; half-fixing it per row would just make
         * the failure harder to spot.
         */
        DB::transaction(function () use ($assignments, $validUserIds, $request, $subInstituteId) {
            LmsAssignment::insert($assignments);

            foreach ($validUserIds as $userId) {
                $this->enrolments->ensureEnrolment(
                    $userId,
                    (int) $request->course_id,
                    $subInstituteId,
                );
            }
        });

        $skipped = count($requested) - count($validUserIds);

        return response()->json([
            'message' => 'Assignments created successfully',
            'status' => true,
            'assigned' => count($validUserIds),
            'skipped' => $skipped,
        ]);
    }

    /**
     * POST /api/lmsAssignment/updateStatus/{id}
     * Update the status of a single assignment.
     *
     * LMS-137 / owner decision D7 (9 Dec 2026): a hand-set status is an AUDITED
     * OVERRIDE. Admin/HR only, a `reason` of 5 to 500 characters, and one audit row
     * with who, from, to and why. It used to need only a token, so any employee
     * could mark a colleague's mandatory course Completed, with no trace.
     */
    public function updateStatus(Request $request, $id)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        if ($denied = $this->guardLmsProfile($request, ['admin', 'hr'],
            'Your profile is not permitted to change an assignment status.')) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            // The same four states as bulkUpdateStatus() and the rest of the module's filters. This was
            // 'required|string', so a typo was written as typed and no filter ever matched the row again.
            'status' => 'required|in:Not Started,In Progress,Completed,Overdue',
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        /*
         * SCOPED TO THE CALLER'S ORGANISATION.
         *
         * This was `LmsAssignment::find($id)` with no tenant predicate and no
         * soft-delete check, so guessing an id was enough to change another
         * organisation's assignment. Its own sibling bulkUpdateStatus() has
         * always got this right and carries a comment explaining why; the
         * single-row version was simply missed.
         *
         * 404 rather than 403 - a 403 would confirm the row exists.
         */
        $subInstituteId = $this->tenantId($request);
        if (! $subInstituteId) {
            return response()->json(['message' => 'Unable to resolve your organisation', 'status' => false], 401);
        }

        $assignment = LmsAssignment::where('id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first();

        if (!$assignment) return response()->json(['message' => 'Not found'], 404);

        $from = $assignment->status;
        $assignment->status = $request->status;
        $assignment->save();

        if ($from !== $assignment->status) {
            LmsAudit::record($request, $subInstituteId, $this->contextUserId($request), 'assignment', $assignment->id, 'status_override',
                ['from' => $from, 'to' => $assignment->status], $request->input('reason'));
        }

        return response()->json(['message' => 'Status updated successfully', 'status' => true]);
    }

    /**
     * POST /api/lmsAssignment/bulkUpdateStatus
     * Batch-update status for multiple assignments at once.
     *
     * Same rule as updateStatus() (LMS-137, D7): admin/HR only, a reason, and one
     * audit row per assignment that changed, each with its own previous status.
     */
    public function bulkUpdateStatus(Request $request)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        if ($denied = $this->guardLmsProfile($request, ['admin', 'hr'],
            'Your profile is not permitted to change an assignment status.')) {
            return $denied;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            // Constrained to the four states the table actually uses. Previously
            // 'required|string' accepted anything, so a typo silently wrote a
            // status neither module's filters would ever match again.
            'status' => 'required|in:Not Started,In Progress,Completed,Overdue',
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        $status = $request->input('status');
        $update = ['status' => $status, 'updated_at' => now()];

        /*
         * Keep `progress` in step with `status`.
         *
         * lms_assignments is shared with the Competency module, which assigns
         * learning from a development plan and reads `progress` back to show
         * plan completion. Its own update() already couples the two - marking
         * an assignment Completed sets progress to 100. This endpoint set only
         * `status`, so a bulk "Completed" here left progress at whatever it was
         * (20-84% on live rows) and the Competency dashboard would report the
         * plan as unfinished forever.
         *
         * Only the unambiguous ends are forced; In Progress and Overdue leave
         * whatever real progress the learner has made alone.
         */
        if ($status === 'Completed') {
            $update['progress'] = 100;
        } elseif ($status === 'Not Started') {
            $update['progress'] = 0;
        }

        // Scoped to the tenant and to live rows. Without this an id from another
        // institute could be updated by guessing it.
        $scope = fn () => LmsAssignment::whereIn('id', $request->ids)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at');

        // What each row was BEFORE the write: the audit row says "from X to Y".
        $before = $scope()->get(['id', 'status', 'progress']);

        $affected = $scope()->update($update);

        $actorId = $this->contextUserId($request);
        foreach ($before as $row) {
            $changes = ['from' => $row->status, 'to' => $status];

            // Completed / Not Started also move `progress`; say so, so a row that was already
            // Completed but at 60% is not recorded as "no change".
            if (isset($update['progress']) && (int) $row->progress !== $update['progress']) {
                $changes['progress_from'] = (int) $row->progress;
                $changes['progress_to'] = $update['progress'];
            }

            if ($row->status === $status && ! isset($changes['progress_from'])) {
                continue;
            }

            LmsAudit::record($request, $subInstituteId, $actorId, 'assignment', $row->id, 'status_override', $changes, $request->input('reason'));
        }

        return response()->json([
            'message' => $affected . ' assignment(s) updated.',
            'status' => true,
            'data' => ['affected' => $affected, 'skipped' => count($request->ids) - $affected],
        ]);
    }

    /**
     * POST /api/lmsAssignment/request
     *
     * A learner asks to take a course. Lands in the Approval Queue rather than
     * becoming an active assignment, which is what distinguishes a self-request
     * from an admin push (store() writes approval_status = approved).
     */
    public function requestEnrollment(Request $request)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        $subInstituteId = $this->tenantId($request);

        /*
         * THE REQUESTER IS THE TOKEN'S OWNER, NEVER THE REQUEST'S CLAIM.
         *
         * This read `$request->user_id ?? $request->header('user_id')`, so the
         * person a request was filed for came from the caller's own body. Any
         * authenticated learner could have requested a course ON BEHALF OF a
         * colleague, and the row would have recorded `requested_by` as that
         * colleague — an approval queue entry nobody asked for, attributed to
         * somebody who never touched it.
         *
         * It went unnoticed because nothing ever called this endpoint: it had
         * no service method and no button. Wiring the client is what makes the
         * gap reachable, so it is closed in the same change.
         *
         * Same rule as review()/bulkReview() below, which already take the
         * actor from contextUserId().
         */
        $userId = $this->contextUserId($request);

        $validator = Validator::make(
            array_merge($request->all(), ['user_id' => $userId, 'sub_institute_id' => $subInstituteId]),
            [
                'user_id'          => 'required|integer',
                'sub_institute_id' => 'required|integer',
                'course_id'        => 'required|integer',
                'due_date'         => 'nullable|date',
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        /*
         * The course has to be one of ours.
         *
         * Without this a learner could file a request against another
         * organisation's course id; the row would be written into their OWN
         * tenant (sub_institute_id comes from the token), so it would surface
         * in their admin's queue naming a course that admin cannot see.
         * 404, not 403 — a course in another organisation does not exist as far
         * as this caller is concerned.
         */
        $courseIsOurs = DB::table('sub_std_map')
            ->where('id', $request->course_id)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->exists();

        if (!$courseIsOurs) {
            return response()->json(['status' => false, 'message' => 'Course not found'], 404);
        }

        $existing = DB::table('lms_assignments')
            ->where('user_id', $userId)
            ->where('course_id', $request->course_id)
            ->whereNull('deleted_at')
            ->whereIn('approval_status', ['approved', 'pending'])
            ->first(['approval_status']);

        if ($existing) {
            return response()->json([
                'status' => false,
                'message' => $existing->approval_status === 'pending'
                    ? 'You already have a pending request for this course.'
                    : 'You are already assigned to this course.',
            ], 422);
        }

        $now = now();
        $id = DB::table('lms_assignments')->insertGetId([
            'user_id' => $userId,
            'course_id' => $request->course_id,
            'assignment_type' => 'Optional',
            'due_date' => $request->due_date,
            'status' => 'Not Started',
            'progress' => 0,
            'approval_status' => 'pending',
            'requested_by' => $userId,
            'assigned_by' => 'Self-requested',
            'assigned_on' => $now,
            'sub_institute_id' => $subInstituteId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Request submitted for approval',
            'data' => DB::table('lms_assignments')->find($id),
        ], 201);
    }

    /**
     * POST /api/lmsAssignment/review/{id}
     *
     * Approve or reject a pending request. Admin/HR only - the same profiles
     * that may author courses.
     */
    public function review(Request $request, $id)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        // The role comes from the TOKEN's user, never from the request, and an
        // unresolvable profile is REFUSED. Previously the profile was read from
        // $request->input('user_profile_name'), so `user_profile_name=admin`
        // granted review rights - and the `$profile !== ''` clause meant that
        // OMITTING the parameter passed the guard altogether. Failure-open.
        if ($denied = $this->guardLmsProfile($request, ['admin', 'hr'],
            'Your profile is not permitted to review enrolment requests.')) {
            return $denied;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make($request->all(), [
            'decision'    => 'required|in:approved,rejected',
            'review_note' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $assignment = DB::table('lms_assignments')
            ->where('id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first();

        if (!$assignment) {
            return response()->json(['status' => false, 'message' => 'Request not found'], 404);
        }

        if ($assignment->approval_status !== 'pending') {
            return response()->json([
                'status' => false,
                'message' => 'That request has already been reviewed.',
            ], 422);
        }

        $this->applyReviewDecision($assignment, $request->decision, $request->review_note, (int) $subInstituteId, $this->contextUserId($request));

        return response()->json([
            'status' => true,
            'message' => $request->decision === 'approved' ? 'Request approved' : 'Request rejected',
            'data' => DB::table('lms_assignments')->find($id),
        ]);
    }

    /**
     * ONE REVIEW DECISION, APPLIED THE SAME WAY BY review() AND bulkReview() (LMS-037).
     *
     * bulkReview() used to write its own UPDATE: it took `reviewed_by` from the
     * request body and never created the enrolment, so a learner whose request was
     * approved in bulk had the approval on file and nothing in My Learning, while
     * the same request approved one by one worked. Both now come through here.
     *
     * A DECISION HAS TO REACH THE LEARNER'S COURSE LIST.
     *
     * Approving only flipped `approval_status`, so the person whose request was
     * granted still had no enrolment and still saw nothing in My Learning - the
     * approval was a note to ourselves. Rejecting had the mirror problem if an
     * enrolment already existed.
     *
     * Both writes go together: the reviewed row and its consequence.
     * $reviewerId is whoever the token belongs to, not whoever the body names.
     */
    private function applyReviewDecision(object $assignment, string $decision, ?string $note, int $subInstituteId, ?int $reviewerId): void
    {
        DB::transaction(function () use ($assignment, $decision, $note, $subInstituteId, $reviewerId) {
            DB::table('lms_assignments')->where('id', $assignment->id)->update([
                'approval_status' => $decision,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'review_note' => $note,
                'updated_at' => now(),
            ]);

            if ($decision === 'approved') {
                $this->enrolments->ensureEnrolment(
                    (int) $assignment->user_id,
                    (int) $assignment->course_id,
                    $subInstituteId,
                );
            } else {
                $this->enrolments->revokeEnrolment(
                    (int) $assignment->user_id,
                    (int) $assignment->course_id,
                    $subInstituteId,
                );
            }
        });
    }

    /**
     * POST /api/lmsAssignment/bulkReview
     *
     * Approve or reject several pending requests at once.
     */
    public function bulkReview(Request $request)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        // The role comes from the TOKEN's user, never from the request, and an
        // unresolvable profile is REFUSED. Previously the profile was read from
        // $request->input('user_profile_name'), so `user_profile_name=admin`
        // granted review rights - and the `$profile !== ''` clause meant that
        // OMITTING the parameter passed the guard altogether. Failure-open.
        if ($denied = $this->guardLmsProfile($request, ['admin', 'hr'],
            'Your profile is not permitted to review enrolment requests.')) {
            return $denied;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make($request->all(), [
            'ids'      => 'required|array|min:1',
            'ids.*'    => 'integer',
            'decision' => 'required|in:approved,rejected',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        // Scoped to the tenant and to rows still pending, so an id from another
        // institute or an already-reviewed row is skipped rather than acted on.
        $pending = DB::table('lms_assignments')
            ->whereIn('id', $request->ids)
            ->where('sub_institute_id', $subInstituteId)
            ->where('approval_status', 'pending')
            ->whereNull('deleted_at')
            ->get();

        // LMS-037: each row goes through the very path the single review() uses - the reviewer is
        // the token's user (this took `$request->user_id`) and an approval creates the enrolment (it
        // never did). All of them or none: half a batch enrolled is hard to see and harder to repair.
        $reviewerId = $this->contextUserId($request);
        DB::transaction(function () use ($pending, $request, $subInstituteId, $reviewerId) {
            foreach ($pending as $assignment) {
                $this->applyReviewDecision($assignment, $request->decision, null, (int) $subInstituteId, $reviewerId);
            }
        });

        $affected = $pending->count();

        return response()->json([
            'status' => true,
            'message' => $affected . ' request(s) ' . $request->decision . '.',
            'data' => ['affected' => $affected, 'skipped' => count($request->ids) - $affected],
        ]);
    }

    /**
     * GET /api/lmsAssignment/enrollments
     *
     * Learner-initiated enrolments, from lms_course_enroll.
     *
     * This is a different entity from an assignment: assignments are pushed by
     * an admin, enrolments are what a learner took up themselves. The
     * Enrollments tab rendered the assignment table, which showed neither.
     *
     * Admin/HR see the organisation's enrolments; everybody else only their own
     * (LMS-138).
     */
    public function enrollments(Request $request)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        $subInstituteId = $this->tenantId($request);

        if (!$subInstituteId) {
            return response()->json(['status' => false, 'message' => 'sub_institute_id is required'], 422);
        }

        $query = DB::table('lms_course_enroll as e')
            ->join('sub_std_map as c', 'e.course_id', '=', 'c.id')
            ->join('tbluser as u', 'e.user_id', '=', 'u.id')
            ->where('e.sub_institute_id', $subInstituteId)
            ->whereNull('e.deleted_at')
            ->when(! $this->seesWholeRegister($request), fn ($q) => $q->where('e.user_id', $this->contextUserId($request)));

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('c.display_name', 'like', "%{$search}%")
                  ->orWhere('u.first_name', 'like', "%{$search}%")
                  ->orWhere('u.last_name', 'like', "%{$search}%")
                  ->orWhere('u.employee_no', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $query->where('e.status', $status);
        }

        $enrollments = $query
            ->orderByDesc('e.created_at')
            ->limit(min(max((int) $request->input('limit', 200), 1), 500))
            ->get([
                'e.id',
                'e.course_id',
                'e.user_id',
                DB::raw("TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) as learner_name"),
                'u.employee_no',
                'c.display_name as course_name',
                'c.subject_type as type',
                'e.status',
                'e.start_date',
                'e.end_date',
                'e.created_at as enrolled_on',
            ])
            ->map(function ($row) {
                $initials = '';
                foreach (explode(' ', $row->learner_name ?? '') as $part) {
                    $initials .= strtoupper(substr($part, 0, 1));
                }
                $row->initials = substr($initials, 0, 2);

                // D7 / LMS-036 (S1): an enrolment that is still open (enrolled or in progress) and whose deadline - `end_date`, which is only a completion date once the learner has
                // completed - has passed reads as Overdue. Computed on read; `stored_status` keeps the real value. A completed or pending enrolment is never overdue.
                $row->stored_status = $row->status;
                if (in_array($row->status, ['enrolled', 'in-progress'], true) && $row->end_date !== null && substr((string) $row->end_date, 0, 10) < now()->toDateString()) {
                    $row->status = 'Overdue';
                }

                return $row;
            });

        return response()->json(['status' => true, 'data' => $enrollments]);
    }

    /**
     * GET /api/lmsAssignment/learners
     *
     * Learner picker for the Assign Learning dialog.
     *
     * /api/attendance/employees returns a similar list, but it is scoped to the
     * attendance module and shaped for that report; borrowing it here would be
     * a cross-module guess. This returns just what the picker needs, from the
     * same tenant.
     *
     * Admin/HR only (LMS-138): it is a searchable directory of every person's
     * employee number and e-mail address, and it used to answer any employee.
     */
    public function learners(Request $request)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        if ($denied = $this->guardLmsProfile($request, ['admin', 'hr'],
            'Your profile is not permitted to search the learner directory.')) {
            return $denied;
        }

        $subInstituteId = $this->tenantId($request);

        if (!$subInstituteId) {
            return response()->json(['status' => false, 'message' => 'sub_institute_id is required'], 422);
        }

        $learners = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->when($request->input('search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('first_name', 'like', "%{$search}%")
                      ->orWhere('last_name', 'like', "%{$search}%")
                      ->orWhere('employee_no', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->orderBy('first_name')
            ->limit(min(max((int) $request->input('limit', 50), 1), 200))
            ->get([
                'id',
                'employee_no',
                'email',
                DB::raw("TRIM(CONCAT_WS(' ', first_name, last_name)) as name"),
            ]);

        return response()->json(['status' => true, 'data' => $learners]);
    }

    /**
     * POST /api/lmsAssignment/import
     *
     * Bulk-create assignments from a CSV.
     *
     * Learner and course are each resolved from whichever identifier the file
     * happens to use, because export formats vary between HR systems:
     *   learner - employee_no | email | numeric tbluser id
     *   course  - subject_code | display_name | numeric sub_std_map id
     *
     * Every row is validated independently and reported back with its line
     * number, so one bad row never silently drops the rest of the file. Nothing
     * is written unless the whole file is importable, or skip_invalid=1 is sent.
     */
    public function import(Request $request)
    {
        $authError = $this->validateToken($request);
        if ($authError) return $authError;

        // LMS-136. Import is Assign Learning in bulk: store() was closed because "an Employee could
        // enrol anyone by calling it", and import() did the same for a whole CSV with no gate at all.
        if ($denied = $this->guardLmsProfile($request, ['admin', 'hr'],
            'Your profile is not permitted to import enrolments.')) {
            return $denied;
        }

        $subInstituteId = $this->tenantId($request);

        $validator = Validator::make(
            array_merge($request->all(), ['sub_institute_id' => $subInstituteId]),
            [
                'sub_institute_id' => 'required|integer',
                'file'             => 'required|file|mimes:csv,txt|max:5120',
                'assignment_type'  => 'nullable|string|max:100',
                'skip_invalid'     => 'nullable|boolean',
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->messages()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $rows = array_map('str_getcsv', file($request->file('file')->getRealPath()));
        $rows = array_values(array_filter($rows, fn ($r) => count(array_filter($r, fn ($v) => trim((string) $v) !== '')) > 0));

        if (count($rows) < 2) {
            return response()->json([
                'status' => false,
                'message' => 'The file needs a header row and at least one data row.',
            ], 422);
        }

        // Header is matched case/format-insensitively so "Employee No" and
        // "employee_no" both work.
        $header = array_map(
            fn ($h) => strtolower(trim(str_replace([' ', '-'], '_', (string) $h))),
            array_shift($rows)
        );

        $columnOf = function (array $candidates) use ($header) {
            foreach ($candidates as $candidate) {
                $index = array_search($candidate, $header, true);
                if ($index !== false) return $index;
            }
            return null;
        };

        $learnerCol = $columnOf(['employee_no', 'employee_number', 'emp_no', 'email', 'user_email', 'user_id', 'learner']);
        $courseCol  = $columnOf(['course_code', 'subject_code', 'course', 'course_name', 'course_id']);
        $dueCol     = $columnOf(['due_date', 'due', 'deadline']);
        $typeCol    = $columnOf(['assignment_type', 'type']);

        if ($learnerCol === null || $courseCol === null) {
            return response()->json([
                'status' => false,
                'message' => 'The file needs a learner column (employee_no, email or user_id) and a course column (course_code or course_name).',
                'data' => ['detected_headers' => $header],
            ], 422);
        }

        $defaultType = $request->input('assignment_type', 'Mandatory');
        $valid = [];
        $errors = [];

        foreach ($rows as $index => $row) {
            $line = $index + 2; // +1 for the header, +1 for 1-based numbering.
            $learnerKey = trim((string) ($row[$learnerCol] ?? ''));
            $courseKey  = trim((string) ($row[$courseCol] ?? ''));

            if ($learnerKey === '' || $courseKey === '') {
                $errors[] = ['line' => $line, 'message' => 'Learner and course are both required.'];
                continue;
            }

            $user = DB::table('tbluser')
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->where(function ($q) use ($learnerKey) {
                    $q->where('employee_no', $learnerKey)
                      ->orWhere('email', $learnerKey);
                    if (ctype_digit($learnerKey)) $q->orWhere('id', (int) $learnerKey);
                })
                ->first(['id']);

            if (!$user) {
                $errors[] = ['line' => $line, 'message' => "No learner matches \"{$learnerKey}\"."];
                continue;
            }

            $course = DB::table('sub_std_map')
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->where(function ($q) use ($courseKey) {
                    $q->where('subject_code', $courseKey)
                      ->orWhere('display_name', $courseKey);
                    if (ctype_digit($courseKey)) $q->orWhere('id', (int) $courseKey);
                })
                ->first(['id']);

            if (!$course) {
                $errors[] = ['line' => $line, 'message' => "No course matches \"{$courseKey}\"."];
                continue;
            }

            $dueDate = null;
            if ($dueCol !== null && ($rawDue = trim((string) ($row[$dueCol] ?? ''))) !== '') {
                // Explicit formats first. Carbon reads an ambiguous slash date
                // as m/d/Y, which would silently turn 03/04/2027 into 4 March
                // instead of 3 April - day-first is the norm for this ERP, so
                // it is tried before falling back to Carbon's own guess.
                foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y'] as $format) {
                    $parsed = \DateTime::createFromFormat('!' . $format, $rawDue);
                    if ($parsed && $parsed->format($format) === $rawDue) {
                        $dueDate = $parsed->format('Y-m-d');
                        break;
                    }
                }

                if ($dueDate === null) {
                    try {
                        $dueDate = \Carbon\Carbon::parse($rawDue)->toDateString();
                    } catch (\Exception $e) {
                        $errors[] = ['line' => $line, 'message' => "Could not read the due date \"{$rawDue}\"."];
                        continue;
                    }
                }
            }

            // A learner already assigned to a course is reported, not duplicated.
            $alreadyAssigned = DB::table('lms_assignments')
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->whereNull('deleted_at')
                ->exists();

            if ($alreadyAssigned) {
                $errors[] = ['line' => $line, 'message' => 'This learner is already assigned to that course.'];
                continue;
            }

            $valid[] = [
                'user_id' => $user->id,
                'course_id' => $course->id,
                'assignment_type' => $typeCol !== null && trim((string) ($row[$typeCol] ?? '')) !== ''
                    ? trim((string) $row[$typeCol])
                    : $defaultType,
                'due_date' => $dueDate,
            ];
        }

        $skipInvalid = filter_var($request->input('skip_invalid', false), FILTER_VALIDATE_BOOLEAN);

        if (!empty($errors) && !$skipInvalid) {
            return response()->json([
                'status' => false,
                'message' => count($errors) . ' row(s) could not be imported. Nothing was saved.',
                'data' => ['valid_rows' => count($valid), 'errors' => $errors],
            ], 422);
        }

        if (empty($valid)) {
            return response()->json([
                'status' => false,
                'message' => 'No importable rows were found.',
                'data' => ['errors' => $errors],
            ], 422);
        }

        try {
            // The assigner is whoever the token belongs to. This read `$request->user_id`, so the
            // name recorded on every imported row was whichever one the caller sent.
            $actingUserId = $this->contextUserId($request);
            $assignedBy = $actingUserId
                ? (DB::table('tbluser')
                    ->where('id', $actingUserId)
                    ->selectRaw("TRIM(CONCAT_WS(' ', first_name, last_name)) as full_name")
                    ->value('full_name') ?: 'Admin')
                : 'Admin';

            $now = now();

            /*
             * IMPORTING ALSO ENROLS, EXACTLY AS store() DOES (LMS-037's side remark).
             *
             * This wrote `lms_assignments` alone, which the learner's own course list never reads - the
             * same stranding that store() was fixed for (58 of 58 assignments on live had no enrolment).
             * So every imported row now goes through EnrolmentWriter::ensureEnrolment with the same
             * defaults store() uses: status 'enrolled', starting today. An existing enrolment is reused
             * and never downgraded. A course whose enrolment rule is 'approval' governs a learner's OWN
             * request; an administrator's assignment is the approval, so store() ignores the rule and so
             * does this.
             *
             * One transaction, as in store(): the assignments and their enrolments are all there or none.
             */
            DB::transaction(function () use ($valid, $assignedBy, $now, $subInstituteId) {
                DB::table('lms_assignments')->insert(array_map(fn ($row) => $row + [
                    'status' => 'Not Started',
                    'progress' => 0,
                    'assigned_by' => $assignedBy,
                    'assigned_on' => $now,
                    'sub_institute_id' => $subInstituteId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $valid));

                foreach ($valid as $row) {
                    $this->enrolments->ensureEnrolment(
                        (int) $row['user_id'],
                        (int) $row['course_id'],
                        (int) $subInstituteId,
                    );
                }
            });

            return response()->json([
                'status' => true,
                'message' => count($valid) . ' assignment(s) imported'
                    . (empty($errors) ? '.' : ', ' . count($errors) . ' row(s) skipped.'),
                'data' => ['imported' => count($valid), 'skipped' => count($errors), 'errors' => $errors],
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to import the assignments',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
