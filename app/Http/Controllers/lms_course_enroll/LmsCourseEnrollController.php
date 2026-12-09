<?php

namespace App\Http\Controllers\lms_course_enroll;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesLmsIdentity;
use App\Models\lms_course_enroll\LmsCourseEnroll;
use App\Services\Lms\LmsAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class LmsCourseEnrollController extends Controller
{
    // ResolvesLmsIdentity brings ResolvesApiIdentity with it, plus lmsRoleMatches() for the admin/HR test.
    use ResolvesLmsIdentity;
    use \App\Http\Controllers\Concerns\ResolvesG2gActor;

    /**
     * The ACTING user, resolved from the token and never from the request.
     *
     * G-SEC-12. created_by / updated_by were taken from request input, so a caller
     * could attribute their own write to another user and the audit trail would
     * record it as fact. A leak exposes data; this corrupts the record of who did
     * what - the evidence you would rely on when investigating a leak.
     *
     * Blocks the event store: actor_id on every event has to be trustworthy or the
     * store inherits a corrupted audit trail on day one.
     *
     * Same shape as payrollActorId (D-004): token first, session fallback.
     */


    /*
     * Authentication used to be opt-in: every method ran its token check
     * only `if ($type == "API")`, so omitting one parameter skipped it.
     * The organisation was read from the request too, which let an
     * enrolment be created against another tenant's course.
     *
     * WHO the enrolment is about (LMS-038, LMS-039, LMS-076, owner go 9 Dec 2026).
     * `user_id` used to be taken from the request on every method, bounded only by
     * the tenant, so any signed-in user could create, complete, delete or list the
     * enrolments of any colleague. The rule now:
     *
     *   - the learner is the token's user;
     *   - a `user_id` naming somebody else counts only when the caller is admin or
     *     HR (lmsRoleMatches, the same vocabulary as every LMS gate), and that person
     *     must belong to the caller's organisation;
     *   - a learner can only ASK to enrol (the course rules decide 'enrolled' or
     *     'pending'); 'in-progress' and 'completed' follow the lessons, so setting
     *     them by hand (POST or PUT) is admin/HR only, and a hand-set 'completed'
     *     needs a reason and leaves an audit row (LmsAudit);
     *   - a person has one live enrolment per course in any status; a second POST
     *     is a 409 that names the existing row (a removed one does not count).
     */

    public function index(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $subInstituteId = $identity['sub_institute_id'];

        // LMS-039: the token's user, unless admin/HR names someone else in their own organisation.
        $userId = $this->readSubjectId($request, $identity);
        if (!is_int($userId)) {
            return $userId;
        }

        // Get user's jobrole
        $userJobrole = DB::table('tbluser as u')
            ->leftJoin('s_user_jobrole as j', 'u.allocated_standards', '=', 'j.id')
            ->where('u.id', $userId)
            ->select('j.jobrole')
            ->first();
        
        // Get the latest enrollment for each course. Soft-deleted rows are
        // excluded so that a course the learner has unenrolled from (destroy()
        // sets deleted_at) actually disappears from their list.
        $latestEnrollments = DB::table('lms_course_enroll')
            ->select('course_id', DB::raw('MAX(created_at) as latest_enrolled_at'))
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->groupBy('course_id');

        // A course's title is sub_std_map.display_name - the same column that
        // lms/course_master aliases as `subject_name`. sub_std_map.subject_id is
        // polymorphic (it points at a task, skill or jobrole row depending on
        // subject_category) and does NOT reference the `subject` table, so it is
        // deliberately not joined. standard_id references hrms_departments, not
        // `standard`, which is likewise how courseController resolves it.
        $course = DB::table('lms_course_enroll as e')
            ->join('sub_std_map as s', 'e.course_id', '=', 's.id')
            ->leftJoin('hrms_departments as d', 'd.id', '=', 's.standard_id')
            ->joinSub($latestEnrollments, 'latest', function ($join) {
                $join->on('e.course_id', '=', 'latest.course_id')
                     ->on('e.created_at', '=', 'latest.latest_enrolled_at');
            })
            ->where('e.user_id', $userId)
            /*
             * SCOPED. $subInstituteId was resolved at the top of this method
             * from the token's owner and then never used, so passing any
             * user_id returned that person's enrolments regardless of which
             * organisation either of you belonged to.
             *
             * Filtered on the COURSE's tenant: sub_std_map.sub_institute_id is
             * NOT NULL and is the authority on ownership, while
             * lms_course_enroll.sub_institute_id is nullable. Same reasoning,
             * and the same ordering, as LmsLearningController::courses().
             */
            ->where('s.sub_institute_id', $subInstituteId)
            ->whereNull('e.deleted_at')
            ->select(
                's.*',
                // The enrolment row id - required to PUT /api/enroll/{id}. `s.*`
                // only exposes sub_std_map.id (the course id), so without this
                // the client cannot address its own enrolment record.
                'e.id as enrollment_id',
                'd.department as standard_name',
                'e.status as enrollment_status',
                'e.start_date',
                'e.end_date',
                'e.created_at as enrolled_at'
            )
            ->get();
        
        return response()->json([
            'status' => true,
            'data' => $course,
        ]);
    }

    /**
     * Courses the learner can enrol in.
     *
     * lms/course_master already lists the catalogue, but it sits behind the
     * ['auth','session','menu'] web middleware, so a token-authenticated client
     * cannot reach it. This exposes the same sub_std_map catalogue over the
     * token contract the rest of /api/enroll* uses, annotated with the caller's
     * current enrolment state so the picker can hide or mark what they already
     * have. Read-only and additive - no existing route or response changes.
     */
    public function available(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $subInstituteId = $identity['sub_institute_id'];

        // LMS-039: same rule as index(); the "already enrolled" flags are the token user's own unless admin/HR asks about someone.
        $userId = $this->readSubjectId($request, $identity);
        if (!is_int($userId)) {
            return $userId;
        }

        if (!$subInstituteId) {
            return response()->json([
                'status' => false,
                'message' => 'sub_institute_id is required'
            ], 422);
        }

        // Course ids the learner already holds an active enrolment for.
        $enrolledCourseIds = DB::table('lms_course_enroll')
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->distinct()
            ->pluck('course_id')
            ->all();

        // standard_id references hrms_departments, matching courseController.
        $query = DB::table('sub_std_map as s')
            ->leftJoin('hrms_departments as d', 'd.id', '=', 's.standard_id')
            ->where('s.sub_institute_id', $subInstituteId)
            ->whereNull('s.deleted_at')
            ->where('s.status', 1);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('s.display_name', 'like', "%{$search}%")
                  ->orWhere('s.subject_category', 'like', "%{$search}%")
                  ->orWhere('s.jobrole', 'like', "%{$search}%");
            });
        }

        // Default to only what the learner can still enrol in; pass
        // exclude_enrolled=0 to get the whole catalogue with flags instead.
        $excludeEnrolled = $request->input('exclude_enrolled', '1') !== '0';
        if ($excludeEnrolled && !empty($enrolledCourseIds)) {
            $query->whereNotIn('s.id', $enrolledCourseIds);
        }

        $limit = min(max((int) $request->input('limit', 50), 1), 200);

        $courses = $query
            ->orderBy('s.display_name')
            ->limit($limit)
            ->get([
                's.id',
                's.display_name',
                's.display_image',
                's.subject_type',
                's.subject_category',
                's.jobrole',
                's.proficiency',
                's.standard_id',
                'd.department as standard_name',
            ])
            ->map(function ($course) use ($enrolledCourseIds) {
                $course->is_enrolled = in_array($course->id, $enrolledCourseIds);
                return $course;
            })
            ->values();

        return response()->json([
            'status' => true,
            'data' => $courses,
        ]);
    }

    /**
     * Decide whether a learner may enrol on a course, and how.
     *
     * The Course Builder writes availability, visibility, department/role
     * restrictions, prerequisites and the open-vs-approval rule to
     * lms_course_settings and lms_course_prerequisites. Until now nothing read
     * them back, so a course marked "Approval Required" or restricted to one
     * department still enrolled anyone instantly - the builder's settings were
     * recorded but not enforced.
     *
     * Returns:
     *   ['allowed' => bool, 'reason' => ?string, 'status' => 'enrolled'|'pending']
     *
     * A course with no settings row behaves exactly as it did before: open
     * enrolment, no restrictions. That keeps every pre-existing course working.
     */
    private function checkEnrolmentEligibility($courseId, $userId, $subInstituteId): array
    {
        $open = ['allowed' => true, 'reason' => null, 'status' => 'enrolled'];

        $settings = DB::table('lms_course_settings')
            ->where('course_id', $courseId)
            ->whereNull('deleted_at')
            ->first();

        $prerequisites = DB::table('lms_course_prerequisites as p')
            ->join('sub_std_map as s', 's.id', '=', 'p.prerequisite_course_id')
            ->where('p.course_id', $courseId)
            ->whereNull('p.deleted_at')
            ->whereNull('s.deleted_at')
            ->pluck('s.display_name', 'p.prerequisite_course_id');

        // Prerequisites are checked even when there is no settings row: they
        // live in their own table and are meaningful on their own.
        if ($prerequisites->isNotEmpty()) {
            $completed = DB::table('lms_course_enroll')
                ->where('user_id', $userId)
                ->whereIn('course_id', $prerequisites->keys())
                ->where('status', 'completed')
                ->whereNull('deleted_at')
                ->pluck('course_id')
                ->all();

            $missing = $prerequisites->except($completed);

            if ($missing->isNotEmpty()) {
                return [
                    'allowed' => false,
                    'reason' => 'Complete ' . $missing->implode(', ') . ' first.',
                    'status' => null,
                ];
            }
        }

        if (!$settings) {
            return $open;
        }

        // Availability window.
        $today = now()->startOfDay();

        if ($settings->available_from && $today->lt(\Carbon\Carbon::parse($settings->available_from))) {
            return [
                'allowed' => false,
                'reason' => 'This course opens on '
                    . \Carbon\Carbon::parse($settings->available_from)->format('d M Y') . '.',
                'status' => null,
            ];
        }

        if ($settings->available_until && $today->gt(\Carbon\Carbon::parse($settings->available_until))) {
            return [
                'allowed' => false,
                'reason' => 'Enrolment for this course closed on '
                    . \Carbon\Carbon::parse($settings->available_until)->format('d M Y') . '.',
                'status' => null,
            ];
        }

        // Department and role restrictions only bite when visibility is
        // 'restricted' - an admin can list departments while leaving the course
        // open, and that should stay open.
        if ($settings->visibility === 'restricted') {
            $learner = DB::table('tbluser')
                ->where('id', $userId)
                ->first(['department_id', 'user_profile_id']);

            $departments = $settings->restrict_departments
                ? json_decode($settings->restrict_departments, true)
                : null;

            if (is_array($departments) && $departments !== []) {
                if (!$learner || !in_array((int) $learner->department_id, array_map('intval', $departments), true)) {
                    return [
                        'allowed' => false,
                        'reason' => 'This course is restricted to specific departments.',
                        'status' => null,
                    ];
                }
            }

            $roles = $settings->restrict_roles ? json_decode($settings->restrict_roles, true) : null;

            if (is_array($roles) && $roles !== []) {
                $profileName = $learner
                    ? DB::table('tbluserprofilemaster')->where('id', $learner->user_profile_id)->value('name')
                    : null;

                $matches = collect($roles)->contains(
                    fn ($role) => $profileName && strcasecmp(trim((string) $role), trim($profileName)) === 0
                );

                if (!$matches) {
                    return [
                        'allowed' => false,
                        'reason' => 'This course is restricted to specific roles.',
                        'status' => null,
                    ];
                }
            }
        }

        // Approval-required courses enrol as 'pending' rather than being
        // refused: the learner has asked, an admin decides.
        return [
            'allowed' => true,
            'reason' => null,
            'status' => $settings->enrollment_rule === 'approval' ? 'pending' : 'enrolled',
        ];
    }

    /**
     * Does this course belong to the caller's organisation?
     *
     * `exists:sub_std_map,id` — which is what both write methods used to rely
     * on — asks whether the course exists ANYWHERE. On a shared table that is
     * not a check, it is a formality: every tenant's courses satisfy it. A
     * caller holding a valid tenant-A token could post a tenant-B course_id and
     * the enrolment was written, carrying the caller's own sub_institute_id, so
     * the row looked entirely legitimate afterwards (F-71).
     *
     * Answered separately from validation because the answer is 404, not 422:
     * a course in another organisation does not exist as far as this caller is
     * concerned, and saying "that course is not yours" confirms it is real.
     * Same reasoning, and the same shape, as assignAudience().
     */
    private function courseInTenant($courseId, $subInstituteId): bool
    {
        return DB::table('sub_std_map')
            ->where('id', $courseId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * Is this learner one of ours?
     *
     * The class comment says user_id is "bounded by the tenant instead" — it
     * was not. store() accepts an arbitrary user_id so an administrator can
     * enrol somebody else, which is a real requirement, but nothing confined
     * that somebody to the caller's organisation. Both halves of the pair have
     * to be checked or the pair is still cross-tenant.
     */
    private function userInTenant($userId, $subInstituteId): bool
    {
        return DB::table('tbluser')
            ->where('id', $userId)
            ->where('sub_institute_id', $subInstituteId)
            ->exists();
    }

    /**
     * Admin or HR, by the one vocabulary every LMS gate uses (also covers a profile whose role_key is empty, by exact
     * legacy name). The caller's role comes from their own tbluser row, never from anything in the request.
     */
    private function isAdminOrHr(array $identity): bool
    {
        return $this->lmsRoleMatches($identity['user'], ['admin', 'hr']);
    }

    /**
     * The `user_id` the request names, or null when it names nobody (absent, blank or not a number).
     * The header form is what the read endpoints have always accepted as well.
     */
    private function namedUserId(Request $request, bool $orHeader = false): ?int
    {
        $named = $request->input('user_id');
        if (($named === null || $named === '') && $orHeader) {
            $named = $request->header('user_id');
        }

        return is_numeric($named) && (int) $named > 0 ? (int) $named : null;
    }

    /**
     * LMS-039. Whose enrolments a READ is about: the token's user, unless admin/HR names someone else.
     *
     * Naming yourself, or nobody, is the ordinary case (the dashboard sends its own id). A caller who is not admin/HR
     * and names somebody else gets 403: answering with their own list instead would hand back data under another
     * person's name, which is how an AI assistant asked about a colleague would mislabel it. Returns the user id, or
     * the refusal, or a 404 when admin/HR names a person outside their own organisation.
     *
     * @return int|\Illuminate\Http\JsonResponse
     */
    private function readSubjectId(Request $request, array $identity)
    {
        $named = $this->namedUserId($request, true);

        if ($named === null || $named === $identity['user_id']) {
            return $identity['user_id'];
        }

        if (!$this->isAdminOrHr($identity)) {
            return response()->json([
                'status' => false,
                'message' => 'Only an administrator or HR can view the courses of another person.'
            ], 403);
        }

        if (!$this->userInTenant($named, $identity['sub_institute_id'])) {
            return response()->json(['status' => false, 'message' => 'User not found'], 404);
        }

        return $named;
    }

    /**
     * The reason an admin/HR must give for setting an enrolment to 'completed' by hand (contract rule 4): 5 to 500
     * characters. Null when it is acceptable, otherwise the message for the 422.
     */
    private function completionReasonError(Request $request): ?string
    {
        $length = mb_strlen(trim((string) $request->input('reason', '')));

        return ($length < 5 || $length > 500)
            ? 'A reason of 5 to 500 characters is required to set an enrolment to completed by hand.'
            : null;
    }

     public function store(Request $request)
    {
    $identity = $this->resolveApiIdentity($request);
    if (!is_array($identity)) {
        return $identity;
    }
    $subInstituteId = $identity['sub_institute_id'];

    $callerId = $identity['user_id'];
    $privileged = $this->isAdminOrHr($identity);

    // ✅ VALIDATION
    $validator = Validator::make($request->all(), [
        // Optional since LMS-076: the enrolled user is the token's user unless admin/HR names someone else.
        'user_id' => 'nullable|integer',
        'course_id' => 'required|integer|exists:sub_std_map,id',
        'status' => 'required|in:completed,in-progress,enrolled,pending',
        'start_date' => 'nullable|date',
        'end_date' => 'nullable|date',
        'sub_institute_id' => 'nullable|integer',
        'reason' => 'nullable|string|max:500',
    ]);

    if ($validator->fails()) {
        return response()->json([
            'status' => 0,
            'message' => $validator->messages()->first()
        ], 422);
    }

    // LMS-076. Who is being enrolled. Naming somebody else is refused (not quietly turned into an
    // enrolment of the caller, which is not what was asked) unless the caller is admin or HR.
    $subjectId = $this->namedUserId($request) ?? $callerId;

    if ($subjectId !== $callerId && !$privileged) {
        return response()->json([
            'status' => 0,
            'message' => 'Only an administrator or HR can enrol someone else.'
        ], 403);
    }

    // LMS-076. A learner can only ASK to enrol; the course rules below decide 'enrolled' or 'pending'.
    // 'in-progress' and 'completed' come from the lessons and the quiz, so a request for them is
    // refused, not stored. (Before this, every status except 'enrolled' skipped every course rule.)
    if (!$privileged && !in_array($request->status, ['enrolled', 'pending'], true)) {
        return response()->json([
            'status' => 0,
            'message' => 'Only an administrator or HR can set an enrolment to in-progress or completed. Enrol in the course and the course rules decide the rest.'
        ], 422);
    }

    // F-71. Both ends of the pair must be inside the caller's organisation.
    // Checked before eligibility, because eligibility reads the course's own
    // settings and there is no reason to read another tenant's rules at all.
    if (!$this->courseInTenant($request->course_id, $subInstituteId)) {
        return response()->json(['status' => 0, 'message' => 'Course not found'], 404);
    }

    if (!$this->userInTenant($subjectId, $subInstituteId)) {
        return response()->json(['status' => 0, 'message' => 'User not found'], 404);
    }

    // One live enrolment per person and course, in ANY status (LMS-005 family). A second row used to be
    // inserted and, because the lists show the latest row, a completed course reappeared as 'enrolled'. Refused
    // for admin/HR too; the body names the row that is already there. A removed (soft-deleted) enrolment does
    // not count, so re-enrolling after removal still works.
    $existing = LmsCourseEnroll::where('user_id', $subjectId)
        ->where('course_id', $request->course_id)
        ->whereNull('deleted_at')
        ->orderBy('id')
        ->first(['id', 'status']);

    if ($existing) {
        $self = $subjectId === $callerId;
        $message = match ($existing->status) {
            'completed' => $self ? 'You have already completed this course.' : 'This person has already completed this course.',
            'pending' => $self ? 'Your enrolment in this course is already waiting for approval.' : 'The enrolment of this person in this course is already waiting for approval.',
            default => ($self ? 'You are' : 'This person is') . " already enrolled in this course (status: {$existing->status}).",
        };

        return response()->json([
            'status' => 0,
            'message' => $message,
            'existing' => ['id' => (int) $existing->id, 'status' => $existing->status],
        ], 409);
    }

    // Contract rule 4 / decision D7: an admin or HR recording a completion by hand gives a reason, and it is
    // audited below. 'in-progress' by admin/HR needs no reason.
    $reason = null;
    if ($privileged && $request->status === 'completed') {
        if ($error = $this->completionReasonError($request)) {
            return response()->json(['status' => 0, 'message' => $error], 422);
        }
        $reason = trim((string) $request->input('reason'));
    }

    /*
     * Enforce the Course Builder's rules before creating the enrolment.
     *
     * Applied to every learner request (LMS-076: only 'enrolled' used to be checked, so asking for
     * any other status skipped availability, prerequisites, restrictions and approval) and to an
     * admin/HR 'enrolled' as before. An admin recording a completion or an in-progress state is
     * correcting the record, not requesting access, so gating that would block legitimate admin edits.
     */
    if (!$privileged || $request->status === 'enrolled') {
        $eligibility = $this->checkEnrolmentEligibility(
            $request->course_id,
            $subjectId,
            $subInstituteId
        );

        if (!$eligibility['allowed']) {
            return response()->json([
                'status' => 0,
                'message' => $eligibility['reason'],
                'eligibility' => $eligibility,
            ], 422);
        }

        // 'pending' when the course requires approval.
        $request->merge(['status' => $eligibility['status']]);
    }

    try {
        $objcourse = new LmsCourseEnroll();
        $objcourse->user_id = $subjectId;
        $objcourse->course_id = $request->course_id;
        $objcourse->status = $request->status;
        /*
         * `start_date` is `date NOT NULL` with NO database default, so a
         * caller that omits it makes the insert fail outright — a 500, not a
         * validation message.
         *
         * That is exactly what the catalogue's Enrol button did: it sends the
         * learner, the course and the status, because those are the only
         * things a person choosing to take a course actually decides. The
         * validation rule below says `nullable`, which was true of the request
         * and untrue of the column.
         *
         * Today is the honest default: an enrolment starts when it is made.
         * `end_date` really is nullable — an open-ended enrolment is the
         * normal case, and inventing a deadline nobody set is worse than
         * having none. Same rule as EnrolmentWriter, which hit this first.
         */
        $objcourse->start_date = $request->start_date ?: now()->toDateString();
        $objcourse->end_date = $request->end_date;
        $objcourse->sub_institute_id = $subInstituteId;

        if ($objcourse->save()) {
            if ($privileged && $objcourse->status === 'completed') {
                LmsAudit::record($request, $subInstituteId, $callerId, 'enrolment', $objcourse->id, 'status_override', [
                    'from' => null,
                    'to' => 'completed',
                    'user_id' => $subjectId,
                    'course_id' => (int) $request->course_id,
                ], $reason);

                // S1: a hand-set completion still owes the record its completed_at and one history row.
                app(\App\Services\Lms\CourseLifecycle::class)->recordOverride((int) $subInstituteId, (int) $subjectId, (int) $request->course_id, null, (int) $objcourse->id);
            }

            return response()->json([
                // The learner must be told when the request is awaiting
                // approval rather than active, or they will wait for access
                // that never silently arrives.
                'message' => $objcourse->status === 'pending'
                    ? 'Enrolment requested. An administrator will review it.'
                    : 'Course Enroll added successfully!',
                'data' => $objcourse,
                'requires_approval' => $objcourse->status === 'pending',
            ], 200);
        }

        return response()->json(['message' => 'Something went wrong!'], 500);

    } catch (\Exception $e) {
        return response()->json(['error' => $e->getMessage()], 500);
    }
}


    public function show()
    {
        //
    }

    public function update(Request $request, string $id)
{
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $subInstituteId = $identity['sub_institute_id'];

    // LMS-038. Setting an enrolment's status by hand is an administrator's override, not a learner action:
    // a learner's state follows the lessons and the quiz, so not even the owner of the enrolment may do it
    // (it used to be open to every signed-in user, for their own row and for any colleague's). Checked
    // before the payload so a refused caller learns nothing about which enrolment ids exist.
    if (!$this->isAdminOrHr($identity)) {
        return response()->json([
            'message' => 'Only an administrator or HR can change an enrolment status. Progress follows the lessons and the quiz.'
        ], 403);
    }

    // Validate required fields
    $validator = Validator::make($request->all(), [
        'user_id' => 'required|integer',
        'course_id' => 'required|integer|exists:sub_std_map,id',
        'status' => 'required|in:completed,in-progress',
        'start_date' => 'nullable|date',
        'end_date' => 'nullable|date',
        'sub_institute_id' => 'required|integer',
        'reason' => 'nullable|string|max:500',
    ]);

    if ($validator->fails()) {
        return response()->json([
            'message' => 'Validation failed',
            'errors' => $validator->errors()
        ], 422);
    }

    // F-71, the same hole on the update path: without this, an enrolment could
    // be *moved* onto another tenant's course after the fact.
    if (!$this->courseInTenant($request->course_id, $subInstituteId)) {
        return response()->json(['message' => 'Course not found'], 404);
    }

    if (!$this->userInTenant($request->user_id, $subInstituteId)) {
        return response()->json(['message' => 'User not found'], 404);
    }

    // Find existing course enrollment record, scoped to the requesting user
    // AND to the caller's tenant. Looking it up by id alone let any caller
    // mutate another learner's enrolment by guessing the id; user_id is
    // already validated as required, and the row's own sub_institute_id keeps
    // an id from another organisation out of reach even when the guesser also
    // knows whose it is.
    $courseEnroll = LmsCourseEnroll::where([
        'id'      => $id,
        'user_id' => $request->user_id,
    ])->where('sub_institute_id', $subInstituteId)
      ->whereNull('deleted_at')->first();

    if (!$courseEnroll) {
        return response()->json([
            'message' => 'Enrollment record not found',
            'data' => $id
        ], 404);
    }

    // Contract rule 4 / decision D7: a completion set by hand needs a reason. Asked after the row is found,
    // so an unknown or foreign id is still a plain 404.
    $reason = null;
    if ($request->status === 'completed') {
        if ($error = $this->completionReasonError($request)) {
            return response()->json(['message' => 'Validation failed', 'errors' => ['reason' => [$error]]], 422);
        }
    }
    if (trim((string) $request->input('reason', '')) !== '') {
        $reason = trim((string) $request->input('reason'));
    }
    $from = $courseEnroll->status;

    // Update fields
    $update = $courseEnroll->update([
        'user_id' => $request->user_id,
        'course_id' => $request->course_id,
        'status' => $request->status,
        'start_date' => $request->start_date,
        'end_date' => $request->end_date,
        'sub_institute_id' => $subInstituteId,
        'updated_by' => $this->g2gActorId($request),
        'updated_at' => now()
    ]);

    if ($update) {
        // Every hand-set status leaves a trace: from, to, who (the actor, from the token) and why.
        LmsAudit::record($request, $subInstituteId, $identity['user_id'], 'enrolment', $courseEnroll->id, 'status_override', [
            'from' => $from,
            'to' => $request->status,
            'user_id' => (int) $request->user_id,
            'course_id' => (int) $request->course_id,
        ], $reason);

        // S1: a hand-set completion still owes the record its completed_at and one history row.
        if ($request->status === 'completed') {
            app(\App\Services\Lms\CourseLifecycle::class)->recordOverride((int) $subInstituteId, (int) $request->user_id, (int) $request->course_id, $from, (int) $courseEnroll->id);
        }

        return response()->json([
            'message' => 'Course enrollment updated successfully',
            'data' => $courseEnroll
        ], 200);
    }

    return response()->json([
        'message' => 'Failed to update course enrollment',
        'data' => $id
    ], 400);
}


     public function destroy(Request $request, string $id)
{
    $identity = $this->resolveApiIdentity($request);
    if (!is_array($identity)) {
        return $identity;
    }
    $subInstituteId = $identity['sub_institute_id'];

    // --------------------------
    // 🛂 Required Validation
    // --------------------------
    // user_id and sub_institute_id are optional since LMS-038: the learner is the token's user and the
    // organisation is the token's own, so a learner has nothing to send. Admin/HR name the person.
    $validator = Validator::make($request->all(), [
        'user_id'           => 'nullable|integer',
        'sub_institute_id'  => 'nullable|integer'
    ]);

    if ($validator->fails()) {
        return response()->json([
            'message' => 'Validation failed',
            'errors'  => $validator->errors()
        ], 422);
    }

    $sub_institute_id = $subInstituteId;
    $callerId = $identity['user_id'];
    $privileged = $this->isAdminOrHr($identity);

    // LMS-038. A learner removes only their OWN enrolment. Naming somebody else is refused unless the caller
    // is admin/HR (and then the person must be in the caller's organisation); it is not quietly turned into
    // the removal of the caller's own enrolment.
    $subjectId = $this->namedUserId($request) ?? $callerId;

    if ($subjectId !== $callerId) {
        if (!$privileged) {
            return response()->json([
                'message' => 'Only an administrator or HR can remove the enrolment of another person.',
                'data' => $id
            ], 403);
        }

        if (!$this->userInTenant($subjectId, $subInstituteId)) {
            return response()->json(['message' => 'User not found'], 404);
        }
    }

    // --------------------------
    // 🔎 Find Enrollment Record
    // --------------------------
    // Scoped to the subject: without user_id in the lookup this picked
    // whichever row matched the course first, so one learner unenrolling could
    // soft-delete a different learner's enrolment in the same course.
    // Already-deleted rows are skipped so a repeat call 404s instead of
    // re-stamping deleted_at.
    $courseEnroll = LmsCourseEnroll::where([
        'sub_institute_id' => $sub_institute_id,
        'course_id'        => $id,
        'user_id'          => $subjectId,
    ])->whereNull('deleted_at')->first();

    if (!$courseEnroll) {
        return response()->json([
            'message' => 'Enrollment record not found',
            'data' => $id
        ], 404);
    }

    // LMS-038. A completed enrolment carries the learner's certificate record, so a learner cannot remove it;
    // an administrator can (and it is audited below). Any active completed row for this course counts, in
    // case a duplicate sits behind the one found first.
    $removingCompleted = $courseEnroll->status === 'completed'
        || LmsCourseEnroll::where([
            'sub_institute_id' => $sub_institute_id,
            'course_id'        => $id,
            'user_id'          => $subjectId,
            'status'           => 'completed',
        ])->whereNull('deleted_at')->exists();

    if ($removingCompleted && !$privileged) {
        return response()->json([
            'message' => 'A completed course cannot be removed because it holds your certificate record. Ask an administrator if it must go.',
            'data' => $id
        ], 409);
    }

    // --------------------------
    // 🗑 Soft Delete Record
    // --------------------------
    $delete = $courseEnroll->update([
        'deleted_at' => now(),
        'deleted_by' => $this->g2gActorId($request),
        'updated_at' => now()
    ]);

    if ($delete) {
        // An administrator removing somebody else's enrolment, or any completed one, leaves a trace.
        if ($privileged && ($subjectId !== $callerId || $removingCompleted)) {
            LmsAudit::record($request, $sub_institute_id, $callerId, 'enrolment', $courseEnroll->id, 'removed', [
                'from' => $courseEnroll->status,
                'to' => null,
                'user_id' => $subjectId,
                'course_id' => (int) $id,
            ]);
        }

        return response()->json([
            'message' => 'Course enrollment deleted successfully',
            'data'    => $courseEnroll
        ], 200);
    }

    return response()->json([
        'message' => 'Failed to delete course enrollment',
        'data'    => $id
    ], 400);
}
}
