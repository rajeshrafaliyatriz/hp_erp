<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use function App\Helpers\is_mobile;
use Illuminate\Support\Facades\Validator;
use App\Models\talent\talent_jobposting;
use App\Models\talent\talent_jobapplication;
use App\Models\talent\talent_interviewschedules;
use App\Models\talent\TalentOffer;
use App\Models\talent\feedback\TalentEvaluationForm;
use App\Services\People\DesignationGrades;
use App\Support\ColumnExists;


class talent_jobpostingcontroller extends Controller
{
    /**
     * Where the work happens. VARCHAR + const, never ENUM: adding a fourth mode
     * must be a deploy, not an ALTER on a live table.
     */
    public const WORK_MODES = ['On-site', 'Hybrid', 'Remote'];

    /**
     * The contract types, matching what the live host already holds as text:
     * Full-Time 38, Part-Time 32, Contract 29, Internship 27.
     *
     * Named here so the public apply form can be validated against the SAME
     * list the posting form offers - a candidate picking "Part-Time" and a
     * recruiter filtering on "Part Time" is how a filter quietly returns zero.
     */
    public const EMPLOYMENT_TYPES = ['Full-Time', 'Part-Time', 'Contract', 'Temporary', 'Internship'];

    /**
     * The two columns of the requisition that name a step of the organisation's own ladder (Master Setup > Designations and grades): the designation and the grade the hire will hold
     * (talent finish run, D4, 24 Dec 2026). Master Setup keeps no table of either: the ladder is one policy version whose steps are named by a server-made CODE (at most 30 characters, it
     * never changes once saved), so both columns hold a code, and the words are read from the caller's ladder every time. See database/migrations/2027_01_29_130000_*.
     */
    private const LADDER_FIELDS = ['designation_id', 'grade_id'];

    use ResolvesApiIdentity;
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


    public function index(request $request)
    {
        try {
            $type = $request->type; // API or web

            if ($type == 'API') {
                // validate token
                $token = $request->input('token');
                if (!$token) {
                    return response()->json(['message' => 'Token not provided'], 401);
                }

                $accessToken = PersonalAccessToken::findToken($token);
                if (!$accessToken) {
                    return response()->json(['message' => 'Invalid token'], 401);
                }

                // validate required params
                $validator = Validator::make($request->all(), [
                    'sub_institute_id' => 'required',
                ]);

                if ($validator->fails()) {
                    return response()->json([
                        'status_code' => 0,
                        'message' => $validator->errors()->first()
                    ], 400);
                }

                $sub_institute_id = $this->apiTenantId($request);

                /*
                 * Auto-close postings whose deadline has PASSED.
                 *
                 * now() is a datetime, so comparing a DATE deadline against it
                 * closed a posting at 00:00 on its own closing day - a role
                 * advertised "apply by 7 September" was gone for the whole of
                 * the 7th. The public careers page uses ,
                 * which keeps that day open, so the two disagreed and a posting
                 * the candidate had every right to see was already Inactive.
                 * toDateString() makes the sweep agree with the page it feeds.
                 */
                DB::table('talent_job_postings')
                    ->where('sub_institute_id', $sub_institute_id)
                    ->where('status', 'active')
                    ->whereNotNull('deadline')
                    ->where('deadline', '<', now()->toDateString())
                    ->update(['status' => 'inactive', 'updated_at' => now()]);

                // fetch jobrole data from table
                $talent = DB::table('talent_job_postings as a')
                            ->leftJoin('hrms_departments as d', 'a.department_id', '=', 'd.id')
                            ->select('a.*', 'd.department as department_name')
                            ->where('a.sub_institute_id',$sub_institute_id)
                            ->whereNull('a.deleted_at')
                            ->get();

                /*
                 * D4 (talent finish run, 24 Dec 2026): the designation and the grade each requisition is for, in words. `designation_id` and `grade_id` are codes of a step of THIS organisation's
                 * ladder (Master Setup > Designations and grades); the names are read from the caller's own ladder, so another organisation's words are never shown. A requisition with neither (and
                 * a host that does not have the columns yet) reads null in all four, as every field here reads when it is not stated. The ladder itself is handed over as `grade_ladder` (empty
                 * until the organisation saves one) so the form can offer it without a second call.
                 */
                $ladder = $this->ladderOf((int) $sub_institute_id);
                foreach ($talent as $posting) {
                    $this->addLadderWords($posting, $ladder);
                }

                /*
                 * ROUND 5 FOLLOW-UP. Same read-side addition as the offer/
                 * mobility/offboarding controllers last round: surface the
                 * chain a 'Requested' posting is actually waiting on, so the
                 * frontend can offer decideRequisition() instead of leaving
                 * a gated requisition with no visible way forward. `null`
                 * for every posting with no active chain.
                 */
                $requisitionWorkflow = app(\App\Services\Talent\RequisitionApprovalWorkflow::class);
                foreach ($talent as $posting) {
                    $posting->approval = null;
                    if (strcasecmp((string) $posting->status, 'Requested') !== 0) {
                        continue;
                    }
                    $steps = $requisitionWorkflow->stepsFor((int) $posting->id);
                    if ($steps === []) {
                        continue;
                    }
                    $current = $requisitionWorkflow->currentStep((int) $posting->id);
                    $posting->approval = [
                        'pending' => $current !== null,
                        'step_name' => $current['step_name'] ?? null,
                        'approver_role' => $current['approver_role'] ?? null,
                        'step' => $current['step_order'] ?? null,
                        'of' => count($steps),
                    ];
                }

                return response()->json([
                    'message' => ' fetched successfully',
                    'data'    => $talent,
                    'grade_ladder' => $ladder,
                ], 200);
            }
            $res['talent'] = DB::table('talent_job_postings')
                    ->select('id', 'sub_institute_id', 'status')
                    ->whereNull('deleted_at')
                    ->get();
            return is_mobile($type, 'talent.index', $res, 'view');

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
         $type = $request->type;

    if ($type == "API") {
        $token = $request->input('token');

        if (!$token) {
            return response()->json(['message' => 'Token not provided'], 401);
        }

        $accessToken = PersonalAccessToken::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

        // From the token, matching index() at :68. Taking it from the request let a
        // caller create a job posting inside another organisation's tenant, where it
        // would be invisible to its real owner.
        $sub_institute_id = $this->apiTenantId($request);
        if (!$sub_institute_id) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

          $validator = Validator::make($request->all(), [
            /*
             * EVERY FIELD IS OPTIONAL EXCEPT THIS ONE.
             *
             * A posting can now be saved as a draft with almost nothing filled
             * in - department, location, type, positions and status were all
             * `required` and blocked that. talent_job_postings allows NULL on
             * every one of them, so nothing here was protecting the database.
             *
             * `title` stays required because the COLUMN is NOT NULL with no
             * default: an empty one is rejected by MySQL, and a posting with no
             * title cannot be found or advertised anyway. That is a constraint,
             * not a preference.
             */
            'title'            => 'required|string|max:255',
            'department_id'    => 'nullable|integer',
            /*
             * THE COLUMN EXISTED AND NOTHING EVER WROTE IT.
             *
             * `talent_job_postings.jobrole_id` was NULL on all 127 postings in
             * the installation, because neither store() nor update() accepted
             * it. That is not cosmetic: candidate assessment resolves its exam
             * template through this column, so every invitation failed with
             * "No assessment blueprint matches this role" no matter how many
             * templates HR created. Optional, so existing callers still work.
             */
            /*
             * s_user_jobrole, NOT s_jobrole. See resolveJobroleId() below - the
             * whole point of this column is to join jobrole_competency_map,
             * and RoleCompetencyMapController validates ITS jobrole_id against
             * s_user_jobrole. A global-catalogue id passes `exists` and then
             * matches nothing.
             */
            'jobrole_id'       => 'nullable|integer',
            'location'         => 'nullable|string|max:255',
            'employment_type'  => 'nullable|string|max:100',
            /*
             * WHERE the work happens, which is a separate question from the
             * contract - a role can be Full-Time AND Remote. Kept out of
             * employment_type so "remote internship" stays representable.
             * Optional: NULL reads as "not stated", never as On-site.
             */
            'work_mode'        => 'nullable|string|in:' . implode(',', self::WORK_MODES),
            'experience'       => 'nullable|string|max:255',
            'education'        => 'nullable|string|max:255',
            'priority_level'   => 'nullable|string|max:100',
            'positions'        => 'nullable|integer|min:1',
            'min_salary'       => 'nullable|numeric|min:0',
            'max_salary'       => 'nullable|numeric|min:0',
            /*
             * The application window. start_date is when applications OPEN;
             * deadline is when they close, so one cannot follow the other.
             * Both nullable: a posting with neither is open from the moment it
             * is published, which is how all 127 existing ones behave.
             */
            'start_date'       => 'nullable|date',
            'deadline'         => 'nullable|date|after_or_equal:start_date',
            'skills'           => 'nullable|string',
            'certifications'   => 'nullable|string',
            'benefits'         => 'nullable|string',
            'description'      => 'nullable|string',
            // draft: "save for later" - the column holds Draft (SHOW COLUMNS); 'Requested' stays reserved for the approval chain.
            'status'           => 'nullable|in:active,inactive,draft',
            'hiring_manager_id' => 'nullable|integer',
            // D4: the step of THIS organisation's ladder the requisition is for (checked against the caller's own ladder below).
            'designation_id'   => 'nullable|string|max:30',
            'grade_id'         => 'nullable|string|max:30',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->messages()->first()
            ], 422);
        }

        try {
            $objtalent = new talent_jobposting();
            $objtalent->title = $request->title;
            $objtalent->department_id = $this->resolveDepartmentId($request, (int) $sub_institute_id);
            // Nullable: a posting without a role still saves, it just
            // cannot be assessed until one is chosen.
            $objtalent->jobrole_id = $this->resolveJobroleId($request);
            if ($request->filled('jobrole_id') && $objtalent->jobrole_id === null) {
                return response()->json(['status' => 0, 'message' => 'Job role not found in this organisation.'], 422);
            }
            // The person this requisition's hire will report to, chosen once here and carried to the offer and the employee record. Only a live person of THIS organisation.
            if ($request->filled('hiring_manager_id')) {
                $hiringManager = $this->resolveHiringManagerId($request, (int) $sub_institute_id);
                if ($hiringManager === null) {
                    return response()->json(['status' => 0, 'message' => 'Reporting manager not found in this organisation.'], 422);
                }
                if (self::postingsHaveHiringManager()) {
                    $objtalent->hiring_manager_id = $hiringManager;
                }
            }
            // D4: the designation and the grade the hire will hold. Only a step of THIS organisation's ladder (else a plain 422), written only where the columns exist on this host.
            $ladder = $this->ladderOf((int) $sub_institute_id);
            [$ladderChanges, $ladderRefusal] = $this->ladderChanges($request, $ladder, $this->postingLadderColumns());
            if ($ladderRefusal !== null) {
                return response()->json(['status' => 0, 'message' => $ladderRefusal], 422);
            }
            foreach ($ladderChanges as $ladderField => $ladderValue) {
                $objtalent->{$ladderField} = $ladderValue;
            }
            $objtalent->location = $request->location;
            $objtalent->employment_type = $request->employment_type;
            $objtalent->work_mode = $request->filled('work_mode') ? $request->input('work_mode') : null;
            $objtalent->experience = $request->experience;
            $objtalent->education = $request->education;
            $objtalent->priority_level = $request->priority_level;
            $objtalent->positions = $request->positions;
            $objtalent->min_salary = $request->min_salary;
            $objtalent->max_salary = $request->max_salary;
            $objtalent->start_date = $request->filled('start_date') ? $request->input('start_date') : null;
            $objtalent->deadline = $request->deadline;
            $objtalent->skills = $request->skills;
            $objtalent->certifications = $request->certifications;
            $objtalent->benefits = $request->benefits;
            $objtalent->description = $request->description;
            $objtalent->sub_institute_id = $sub_institute_id;
            $objtalent->created_by = $this->g2gActorId($request);   // the token's owner, never the request body: the offer letter's signer is derived from this

            /*
             * ROUND 5. talent.recruitment.requisition — checked BEFORE the
             * status decision, not after. Every other tenant is completely
             * unchanged: omitted still means a live posting, exactly as
             * before. A tenant with an active chain here creates the
             * posting 'Requested' instead, with a real requester, and the
             * chain opened once the row (and its id) exists.
             */
            $requisitionWorkflow = app(\App\Services\Talent\RequisitionApprovalWorkflow::class);
            $departmentIdForContext = $objtalent->department_id;
            $chainApplies = $requisitionWorkflow->wouldApply(
                (int) $sub_institute_id,
                (is_numeric($departmentIdForContext) ? ['department_id' => (float) $departmentIdForContext] : [])
            );

            if ($chainApplies) {
                /*
                 * A configured chain always wins over any client-supplied
                 * status - the same discipline
                 * MobilityTransferController::store() uses, for the same
                 * reason: a client-supplied status let a caller skip review
                 * entirely, which is exactly the hole a chain exists to
                 * close.
                 */
                $objtalent->status = 'Requested';
                $objtalent->requested_by = $this->g2gActorId($request);
            } else {
                // Omitted means a live posting, which is what Create means here.
                $objtalent->status = $request->filled('status') ? $request->status : 'active';
            }

            if ($objtalent->save()) {
                // the answer carries the designation and the grade in words too (not saved: attributes of this answer only)
                $this->addLadderWords($objtalent, $ladder);

                if ($chainApplies) {
                    $requisitionWorkflow->openFor(
                        (int) $objtalent->id,
                        (int) $sub_institute_id,
                        $requisitionWorkflow->conditionContextFor((int) $objtalent->id, (int) $sub_institute_id)
                    );

                    return response()->json([
                        'message' => 'Requisition submitted and awaiting approval before it goes live.',
                        'data' => $objtalent,
                    ], 200);
                }

                return response()->json(['message' => 'added successfully !!','data' => $objtalent], 200);
            }

            return response()->json(['message' => 'Something went wrong !!'], 500);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()]);
        }
    }
    }

    /**
     * POST /job-postings/{id}/decision
     *
     * The internal sign-off talent.recruitment.requisition declares. Only
     * does anything when a real approval step is open for this posting
     * (posting.status === 'Requested' with steps actually configured) - a
     * tenant with no active chain never has one, since store() only opens
     * one when a chain is active in the first place.
     */
    public function decideRequisition(Request $request, $id)
    {
        $type = $request->input('type');
        if ($type !== 'API') {
            return response()->json(['message' => 'Invalid request type'], 400);
        }

        $token = $request->input('token');
        if (!$token) {
            return response()->json(['message' => 'Token not provided'], 401);
        }

        $accessToken = PersonalAccessToken::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

        $sub_institute_id = $this->apiTenantId($request);
        if (!$sub_institute_id) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

        $validator = Validator::make($request->all(), [
            'decision' => 'required|in:approve,reject',
            'remarks' => 'nullable|string|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $posting = talent_jobposting::where('id', $id)->where('sub_institute_id', $sub_institute_id)->first();
        if (!$posting) {
            return response()->json(['status' => 0, 'message' => 'Job posting not found'], 404);
        }

        $workflow = app(\App\Services\Talent\RequisitionApprovalWorkflow::class);
        $current = $workflow->currentStep((int) $id);

        if ($current === null) {
            return response()->json([
                'status' => 0,
                'message' => 'This requisition has no approval step awaiting a decision.',
            ], 422);
        }

        $actorId = $this->g2gActorId($request);
        $actorRoleKey = \App\Support\RoleKey::forUserId((int) $actorId);

        if (!$workflow->roleMayDecide($current, $actorRoleKey, (int) $actorId)) {
            return response()->json([
                'status' => 0,
                'message' => 'You are not the approver for this step.',
            ], 403);
        }

        // Owner's rule (21 Dec 2026, D4): the department head approves, and the administrator may approve any requisition too.
        // A department head decides for THEIR OWN department only, and nobody (except the administrator) approves a requisition they raised themselves.
        if ($actorRoleKey !== 'administrator') {
            if ($actorRoleKey === 'department_head') {
                $actorDepartment = DB::table('tbluser')->where('id', (int) $actorId)->where('sub_institute_id', $sub_institute_id)->value('department_id');
                if (!$actorDepartment || (int) $actorDepartment !== (int) $posting->department_id) {
                    return response()->json(['status' => 0, 'message' => 'This requisition belongs to another department, so you cannot decide it.'], 403);
                }
            }
            if (!empty($posting->requested_by) && (int) $posting->requested_by === (int) $actorId) {
                return response()->json(['status' => 0, 'message' => 'You raised this requisition, so someone else has to approve it.'], 403);
            }
        }

        $decision = $request->input('decision') === 'approve' ? 'approved' : 'rejected';

        $progress = $workflow->recordDecision(
            (int) $id,
            $current,
            $decision,
            ['user_id' => (int) $actorId],
            $request->input('remarks')
        );

        if (!empty($progress['conflict'])) {
            return response()->json([
                'status' => 0,
                'message' => 'Somebody else just decided this step. Refresh and try again.',
            ], 409);
        }

        // Workflows (finish run D11): a step of the approval was decided (the word, the step, whether it was the last; never the remarks; never fails the decision). An approval of the LAST step
        // is recorded below, after the posting has gone live.
        $stepDecided = [(int) ($progress['step'] ?? 0), (int) ($progress['of'] ?? 0)];

        if (!$progress['final']) {
            \App\Services\Talent\RecruitmentEvents::requisitionDecided($posting, $decision, false, $stepDecided[0], $stepDecided[1], $actorId ? (int) $actorId : null, (string) $posting->status, (string) $posting->status, $request);

            return response()->json([
                'status' => 1,
                'message' => "Step {$progress['step']} of {$progress['of']} decided. Now awaiting {$progress['next']}.",
            ]);
        }

        if ($decision === 'rejected') {
            \App\Services\Talent\RecruitmentEvents::requisitionDecided($posting, $decision, true, $stepDecided[0], $stepDecided[1], $actorId ? (int) $actorId : null, (string) $posting->status, (string) $posting->status, $request);

            /*
             * No dedicated 'Rejected' enum member, and this posting has no
             * activity log to record the decision in either way (unlike
             * offboarding's case log). Same choice offboarding/mobility make
             * on their own rejections: leave status exactly where it is
             * ('Requested') rather than inventing a terminal state that
             * would read as "closed" when it is really "needs revision."
             */
            return response()->json([
                'status' => 1,
                'message' => 'Requisition rejected. It was not published.',
                'data' => $posting,
            ]);
        }

        $statusBeforeApproval = (string) $posting->status;
        $posting->status = 'Active';
        $posting->save();

        \App\Services\Talent\RecruitmentEvents::requisitionDecided($posting, $decision, true, $stepDecided[0], $stepDecided[1], $actorId ? (int) $actorId : null, $statusBeforeApproval, (string) $posting->status, $request);

        return response()->json([
            'status' => 1,
            'message' => 'Requisition approved. The posting is now live.',
            'data' => $posting,
        ]);
    }

    public function getHiringStatus(Request $request)
    {
        try {
            $type = $request->type; // API or web

            if ($type == 'API') {
                // validate token
                $token = $request->input('token');
                if (!$token) {
                    return response()->json(['message' => 'Token not provided'], 401);
                }

                $accessToken = PersonalAccessToken::findToken($token);
                if (!$accessToken) {
                    return response()->json(['message' => 'Invalid token'], 401);
                }

                // validate required params
                $validator = Validator::make($request->all(), [
                    'sub_institute_id' => 'required',
                ]);

                if ($validator->fails()) {
                    return response()->json([
                        'status_code' => 0,
                        'message' => $validator->errors()->first()
                    ], 400);
                }

                $sub_institute_id = $this->apiTenantId($request);

                /*
                 * Auto-close postings whose deadline has PASSED.
                 *
                 * now() is a datetime, so comparing a DATE deadline against it
                 * closed a posting at 00:00 on its own closing day - a role
                 * advertised "apply by 7 September" was gone for the whole of
                 * the 7th. The public careers page uses ,
                 * which keeps that day open, so the two disagreed and a posting
                 * the candidate had every right to see was already Inactive.
                 * toDateString() makes the sweep agree with the page it feeds.
                 */
                DB::table('talent_job_postings')
                    ->where('sub_institute_id', $sub_institute_id)
                    ->where('status', 'active')
                    ->whereNotNull('deadline')
                    ->where('deadline', '<', now()->toDateString())
                    ->update(['status' => 'inactive', 'updated_at' => now()]);

                // Execute the query
                $data = DB::select("
                    SELECT
                        d.department AS department_name,
                        COUNT(DISTINCT jp.id) AS total_positions,
                        COUNT(CASE WHEN ja.status = 'hired' THEN ja.id END) AS hired
                    FROM talent_job_postings jp
                    LEFT JOIN hrms_departments d
                        ON jp.department_id = d.id
                    LEFT JOIN talent_job_applications ja
                        ON ja.job_id = jp.id AND ja.deleted_at IS NULL
                    WHERE jp.sub_institute_id = ? AND jp.deleted_at IS NULL
                    GROUP BY d.id, d.department
                ", [$sub_institute_id]);

                // Fetch recent team updates dynamically
                $recentTeamUpdates = [];

                // Recent hires
                $recentHires = DB::select("
                    SELECT CONCAT(ja.first_name, ' ', ja.last_name) as candidate_name, d.department
                    FROM talent_job_applications ja
                    JOIN talent_job_postings jp ON ja.job_id = jp.id
                    JOIN hrms_departments d ON jp.department_id = d.id
                    WHERE ja.status = 'hired' AND ja.sub_institute_id = ? AND ja.deleted_at IS NULL AND jp.deleted_at IS NULL AND ja.updated_at >= ?
                    ORDER BY ja.updated_at DESC
                    LIMIT 5
                ", [$sub_institute_id, now()->subDays(30)->toDateTimeString()]);

                foreach ($recentHires as $hire) {
                    $recentTeamUpdates[] = $hire->candidate_name . ' joined ' . $hire->department . ' team';
                }

                // Open positions
                $openPositionsCount = DB::select("
                    SELECT COUNT(*) as count FROM talent_job_postings
                    WHERE status = 'active' AND sub_institute_id = ? AND deleted_at IS NULL
                ", [$sub_institute_id])[0]->count;

                if ($openPositionsCount > 0) {
                    $recentTeamUpdates[] = $openPositionsCount . ' position(s) still open';
                }

                // Positions needing attention (deadline within 7 days)
                $attentionPositions = DB::select("
                    SELECT title FROM talent_job_postings
                    WHERE status = 'active' AND sub_institute_id = ? AND deadline <= ? AND deleted_at IS NULL
                    LIMIT 3
                ", [$sub_institute_id, now()->addDays(7)->toDateTimeString()]);

                foreach ($attentionPositions as $pos) {
                    $recentTeamUpdates[] = $pos->title . ' role needs attention';
                }

                // Upcoming interviews
                $upcomingInterviews = DB::select("
                    SELECT COUNT(*) as count FROM talent_interview_schedules
                    WHERE sub_institute_id = ? AND deleted_at IS NULL AND interview_date >= ? AND status = 'scheduled'
                ", [$sub_institute_id, now()->toDateString()])[0]->count;

                if ($upcomingInterviews > 0) {
                    $recentTeamUpdates[] = $upcomingInterviews . ' interview(s) scheduled';
                }

                // Tomorrow's interviews
                $tomorrowInterviews = DB::select("
                    SELECT jp.title FROM talent_interview_schedules tis
                    JOIN talent_job_postings jp ON tis.job_id = jp.id
                    WHERE tis.sub_institute_id = ? AND tis.deleted_at IS NULL AND jp.deleted_at IS NULL AND tis.interview_date = ? AND tis.status = 'scheduled'
                    LIMIT 3
                ", [$sub_institute_id, now()->addDay()->toDateString()]);

                foreach ($tomorrowInterviews as $interview) {
                    $recentTeamUpdates[] = $interview->title . ' candidate tomorrow';
                }

                return response()->json([
                    'message' => 'Hiring status fetched successfully',
                    'data' => $data,
                    'recent_team_updates' => $recentTeamUpdates
                ], 200);
            }

            // For web, perhaps return view or something, but since it's API focused, maybe just API
            return response()->json(['message' => 'Invalid type'], 400);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }


    /**
     * A live person of THIS organisation, or null. tbluser.status is 1 for active (it is not a word: `= 'active'` would match nobody).
     */
    private function resolveHiringManagerId(Request $request, int $tenantId): ?int
    {
        $id = (int) $request->input('hiring_manager_id');
        if ($id <= 0) {
            return null;
        }

        return DB::table('tbluser')
            ->where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('status', 1)
            ->exists() ? $id : null;
    }

    /**
     * Whether `talent_job_postings.hiring_manager_id` exists on this database. A deploy that reaches a host before the migration does must keep saving postings,
     * so the column is written only where it exists. SHOW COLUMNS, not Schema::hasColumn() (that throws error 1054 on the live MariaDB 10.1 host); asked once per process.
     */
    private static function postingsHaveHiringManager(): bool
    {
        static $has = null;

        return $has ??= (bool) DB::select("SHOW COLUMNS FROM `talent_job_postings` LIKE 'hiring_manager_id'");
    }

    /**
     * D4. Which of `designation_id` and `grade_id` this host's `talent_job_postings` has. A deploy that reaches a host before the migration must keep saving requisitions, so the two are written
     * only where they exist. Asked once per call and never remembered between calls (the answer changes the moment the migration runs, and a test builds a new database for each test).
     * SHOW COLUMNS on MariaDB, not Schema::hasColumn() (that throws error 1054 on the live 10.1 host): App\Support\ColumnExists.
     *
     * @return list<string>
     */
    private function postingLadderColumns(): array
    {
        $have = array_map('strtolower', ColumnExists::all('talent_job_postings'));

        return array_values(array_filter(self::LADDER_FIELDS, fn (string $field) => in_array($field, $have, true)));
    }

    /**
     * D4. The caller's organisation's own ladder (Master Setup > Designations and grades), in order: `[{code, grade, designation}]`, empty until the organisation saves one. Another
     * organisation's ladder is never read: the tenant is the caller's own, taken from the token.
     *
     * @return list<array{code: string, grade: string, designation: ?string}>
     */
    private function ladderOf(int $tenant): array
    {
        return app(DesignationGrades::class)->steps($tenant);
    }

    /**
     * D4. What a request says about the designation and the grade of a requisition, checked against the caller's own ladder.
     *
     * Only a field the request carries is looked at (a partial update must not blank what it did not mention, F-69b). A blank value clears the field. A value must be the CODE of a step of the
     * ladder (and, for the designation, of a step that HAS a designation), else the answer is the sentence of a plain 422 and nothing is written: a code that exists only in another
     * organisation's ladder, a made-up one, or any code while the organisation has no ladder, are all "not found in this organisation". A value the requisition already holds (`$current`, an
     * update) is accepted as it is: the organisation may have rewritten its ladder since, and an edit of the title must not be refused for a grade nobody touched.
     *
     * The values to write are only those for columns this host has (`$columns`).
     *
     * @param  list<array{code: string, grade: string, designation: ?string}>  $ladder
     * @param  list<string>  $columns
     * @return array{0: array<string, ?string>, 1: ?string}  [field => value to write, the sentence of the refusal or null]
     */
    private function ladderChanges(Request $request, array $ladder, array $columns, ?object $current = null): array
    {
        $changes = [];

        foreach (self::LADDER_FIELDS as $field) {
            if (! $request->has($field)) {
                continue;
            }

            $sent = $request->input($field);
            $code = is_string($sent) ? trim($sent) : '';
            if ($code === '') {
                $changes[$field] = null;

                continue;
            }

            if ($current !== null && (string) ($current->{$field} ?? '') === $code) {
                $changes[$field] = $code;

                continue;
            }

            $step = null;
            foreach ($ladder as $candidate) {
                if ($candidate['code'] === $code) {
                    $step = $candidate;
                    break;
                }
            }

            if ($field === 'designation_id' && ($step === null || ($step['designation'] ?? null) === null)) {
                return [[], 'Designation not found in this organisation.'];
            }
            if ($field === 'grade_id' && $step === null) {
                return [[], 'Grade not found in this organisation.'];
            }

            $changes[$field] = $code;
        }

        return [array_intersect_key($changes, array_flip($columns)), null];
    }

    /**
     * D4. Put `designation_id`, `grade_id`, `designation_name` and `grade_name` on a requisition for an ANSWER (nothing is saved): the codes as stored (null when the requisition has none, or the
     * host has no such column yet) and the words of those steps in the caller's own ladder (null when the code is not on it any more).
     *
     * @param  list<array{code: string, grade: string, designation: ?string}>  $ladder
     */
    private function addLadderWords(object $posting, array $ladder): void
    {
        $stored = $posting instanceof \Illuminate\Database\Eloquent\Model ? $posting->getAttributes() : get_object_vars($posting);
        $designationCode = is_string($stored['designation_id'] ?? null) && trim($stored['designation_id']) !== '' ? trim($stored['designation_id']) : null;
        $gradeCode = is_string($stored['grade_id'] ?? null) && trim($stored['grade_id']) !== '' ? trim($stored['grade_id']) : null;

        $designation = null;
        $grade = null;
        foreach ($ladder as $step) {
            if ($designationCode !== null && $step['code'] === $designationCode) {
                $designation = $step['designation'];
            }
            if ($gradeCode !== null && $step['code'] === $gradeCode) {
                $grade = $step['grade'];
            }
        }

        $words = ['designation_id' => $designationCode, 'grade_id' => $gradeCode, 'designation_name' => $designation, 'grade_name' => $grade];
        foreach ($words as $key => $value) {
            if ($posting instanceof \Illuminate\Database\Eloquent\Model) {
                $posting->setAttribute($key, $value);
            } else {
                $posting->{$key} = $value;
            }
        }
    }

    /**
     * The department row this posting really belongs to.
     *
     * ── WHY THE SENT ID CANNOT BE TRUSTED ───────────────────────────────────
     *
     * The posting form builds its department dropdown from `s_user_jobrole`
     * grouped by department, and falls back to the ROLE ROW'S id when a role
     * carries no department_id. So `department_id` has been receiving job-role
     * ids: measured on tenant 6, 12 of 13 postings point at a row that is not a
     * department of that organisation at all - ids 131-144, which resolve to
     * another tenant's "Manufacturing" roles. The Careers page and the openings
     * table both render the department by joining on it, so they render blank.
     *
     * ── HOW IT IS RESOLVED INSTEAD ──────────────────────────────────────────
     *
     * A valid id wins. Otherwise the TITLE - which is a job role name chosen
     * from the same dropdown - is matched against this tenant's roles to get a
     * department NAME, and that name against hrms_departments. All 13 tenant-6
     * postings resolve this way.
     *
     * An explicit foreign/unknown id is refused by the caller; it is never
     * copied across tenants merely because the integer exists somewhere.
     */
    private function resolveDepartmentId(Request $request, int $subInstituteId): ?int
    {
        $sent = $request->filled('department_id') ? (int) $request->input('department_id') : null;

        if ($sent && DB::table('hrms_departments')
            ->where('id', $sent)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->exists()) {
            return $sent;
        }

        $title = trim((string) $request->input('title'));

        if ($title !== '') {
            $department = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->where('jobrole', $title)
                ->value('department');

            if ($department) {
                $resolved = DB::table('hrms_departments')
                    ->where('sub_institute_id', $subInstituteId)
                    ->where('department', $department)
                    ->whereNull('deleted_at')
                    ->value('id');

                if ($resolved) {
                    return (int) $resolved;
                }
            }
        }

        return null;
    }

    /**
     * The catalogue job role this posting is for.
     *
     * Prefers an explicit jobrole_id. Falls back to matching the TITLE against
     * the catalogue, because the posting form is already a job-role picker - it
     * just sends the role's NAME as the title and throws the id away.
     *
     * ── WHY IT CANNOT SIMPLY FORWARD THE PICKER'S ID ────────────────────────
     *
     * The picker reads `s_user_jobrole`, this column references `s_jobrole`, and
     * the two are different id spaces: 269 tenant rows against 3,347 catalogue
     * rows, with ids that collide meaninglessly. Forwarding the picker's id
     * would point every posting at an unrelated role. The NAMES do correspond -
     * all 269 tenant role names exist in the catalogue - so the name is the only
     * safe bridge between them.
     *
     * Null when nothing matches: a posting with no role still saves, it simply
     * cannot be assessed until one is chosen.
     */
    private function resolveJobroleId(Request $request): ?int
    {
        if ($request->filled('jobrole_id')) {
            $tenant = $this->apiTenantId($request);
            $id = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $tenant)
                ->where('id', (int) $request->input('jobrole_id'))
                ->whereNull('deleted_at')
                ->value('id');

            return $id ? (int) $id : null;
        }

        $title = trim((string) $request->input('title'));

        if ($title === '') {
            return null;
        }

        /*
         * THE TENANT'S OWN LIBRARY FIRST, AND IT IS THE ONLY ONE THAT COUNTS.
         *
         * This resolved against `s_jobrole` - the global catalogue - and that
         * is the wrong table for what this column is for. The id written here
         * exists to join `jobrole_competency_map`, and
         * RoleCompetencyMapController validates that table's jobrole_id
         * against `s_user_jobrole` (line 122). A catalogue id therefore stores
         * cleanly, passes `exists`, looks right in the row, and matches
         * nothing - so the assessment lookup returns no competencies and the
         * invitation fails with "no blueprint matches this role".
         *
         * Measured on live before this change: 125 postings carried a
         * jobrole_id, all 125 were catalogue ids, and 0 of them had a
         * competency mapping. Not one posting in the installation could be
         * assessed.
         *
         * It worked by coincidence for most roles because 266 of tenant 6's
         * 270 roles happen to share a NAME with a catalogue row. The four that
         * do not are the ones somebody authored in the Capability Library -
         * exactly the case that gets reported as "I added the role and it does
         * not work".
         *
         * Scoped to the tenant, because two organisations may both have a
         * "Sales Manager" and they are different roles with different
         * competencies.
         */
        $subInstituteId = $this->apiTenantId($request);

        $id = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $subInstituteId)
            ->where('jobrole', $title)
            ->whereNull('deleted_at')
            ->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $sub_institute_id = $this->apiTenantId($request);
    
        // Check if record exists
        $exists = talent_jobposting::where([
            'sub_institute_id' => $sub_institute_id,
            'id' => $id
        ])->exists();
    
        if(!$exists){
            return response()->json([
                'message' => 'No talent record found for this department',
                'data' => $id
            ], 404);
        }

        /*
         * Only the fields the caller actually sent are written (F-69b).
         *
         * This used to assign every column unconditionally from $request->x, so
         * a partial update - a status-only PUT, say - blanked the whole posting:
         * title, salary, description and the rest all became null. Executed by
         * accident on the 128.199 host during the live re-audit, it emptied
         * posting 216, which then showed a blank title on the public careers
         * page. Restored from the app-DB copy.
         *
         * `filled` covers the normal case; `has` lets a field be deliberately
         * cleared to an empty string. A field that is simply absent keeps its
         * stored value.
         */
        /*
         * update() validated NOTHING before this - it wrote whatever it was
         * handed. Harmless for free text, not for jobrole_id: a bad id is
         * accepted, stored, and then silently matches no exam template, which
         * reads on screen as "no template for this role" for a role that does
         * not exist. Only the referential fields are checked here; widening it
         * to every column would reject the partial updates F-69b exists to allow.
         */
        $validator = Validator::make($request->all(), [
            // s_user_jobrole for the same reason as store().
            'jobrole_id'    => 'nullable|integer',
            'department_id' => 'nullable|integer',
            // Same window rule as store(). Only checked when BOTH are sent, so a
            // partial update that touches one of them still works (F-69b).
            'start_date'    => 'nullable|date',
            'deadline'      => 'nullable|date|after_or_equal:start_date',
            'work_mode'     => 'nullable|string|in:' . implode(',', self::WORK_MODES),
            'hiring_manager_id' => 'nullable|integer',
            // D4: the step of THIS organisation's ladder the requisition is for (checked against the caller's own ladder below, and only when sent).
            'designation_id' => 'nullable|string|max:30',
            'grade_id'      => 'nullable|string|max:30',
            // The column is ENUM('Active','Draft','Closed','Inactive','Requested') (SHOW COLUMNS on live and dev). Any other word used to reach the database and end as a 500;
            // 'Requested' is deliberately not accepted from a client: it is set by the approval chain, never chosen.
            'status'        => 'nullable|in:active,inactive,draft,closed',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        // A requisition still waiting for its internal sign-off cannot be pushed live (or closed) by editing its status: the approval is the only way out of 'Requested'.
        if ($request->filled('status')) {
            $currentStatus = DB::table('talent_job_postings')->where('id', $id)->where('sub_institute_id', $sub_institute_id)->value('status');
            if (strcasecmp((string) $currentStatus, 'Requested') === 0
                && app(\App\Services\Talent\RequisitionApprovalWorkflow::class)->currentStep((int) $id) !== null) {
                return response()->json([
                    'status' => 0,
                    'message' => 'This requisition is waiting for approval and its status cannot be changed until it has been decided.',
                ], 422);
            }
        }

        if ($request->filled('jobrole_id') && $this->resolveJobroleId($request) === null) {
            return response()->json([
                'status' => 0,
                'message' => 'Job role not found in this organisation.',
            ], 422);
        }

        $editable = [
            'title', 'location', 'employment_type', 'work_mode', 'experience', 'department_id',
            // jobrole_id joins this list for the same reason it joined store():
            // candidate assessment resolves its exam template through it.
            'jobrole_id',
            'education', 'priority_level', 'positions', 'min_salary', 'max_salary',
            'start_date', 'deadline', 'skills', 'certifications', 'benefits', 'description', 'status',
        ];

        $changes = ['updated_by' => $this->g2gActorId($request), 'updated_at' => now()];

        foreach ($editable as $field) {
            if ($request->has($field)) {
                $changes[$field] = $request->input($field);
            }
        }

        /*
         * If the caller sent a title but no jobrole_id, resolve one from the
         * title. Only when the title is actually changing, so a status-only PUT
         * still writes nothing else - the whole point of the $editable list.
         */
        if ($request->has('title') && !$request->filled('jobrole_id')) {
            $resolved = $this->resolveJobroleId($request);
            if ($resolved !== null) {
                $changes['jobrole_id'] = $resolved;
            }
        }

        // Same repair on edit, and only when department_id is in the payload -
        // a status-only PUT still writes nothing else (F-69b).
        if ($request->has('department_id')) {
            $changes['department_id'] = $this->resolveDepartmentId($request, (int) $sub_institute_id);
            if ($request->filled('department_id') && $changes['department_id'] === null) {
                return response()->json([
                    'status' => 0,
                    'message' => 'Department not found in this organisation.',
                ], 422);
            }
        }

        // The hiring manager: only when sent. A blank clears it; a value must be a live person of this organisation.
        if ($request->has('hiring_manager_id') && self::postingsHaveHiringManager()) {
            if ($request->filled('hiring_manager_id')) {
                $hiringManager = $this->resolveHiringManagerId($request, (int) $sub_institute_id);
                if ($hiringManager === null) {
                    return response()->json(['status' => 0, 'message' => 'Reporting manager not found in this organisation.'], 422);
                }
                $changes['hiring_manager_id'] = $hiringManager;
            } else {
                $changes['hiring_manager_id'] = null;
            }
        }

        // D4: the designation and the grade the hire will hold: only when sent; a blank clears one; a value must be a step of THIS organisation's ladder (else a plain 422), and a value the
        // requisition already holds is kept as it is even if the ladder has since lost that step, so an edit of anything else is never blocked by it. Written only where the columns exist.
        if ($request->has('designation_id') || $request->has('grade_id')) {
            $ladderColumns = $this->postingLadderColumns();
            $current = $ladderColumns === []
                ? null
                : DB::table('talent_job_postings')->where('id', $id)->where('sub_institute_id', $sub_institute_id)->first($ladderColumns);
            [$ladderChanges, $ladderRefusal] = $this->ladderChanges($request, $this->ladderOf((int) $sub_institute_id), $ladderColumns, $current);
            if ($ladderRefusal !== null) {
                return response()->json(['status' => 0, 'message' => $ladderRefusal], 422);
            }
            $changes = array_merge($changes, $ladderChanges);
        }

        // Perform update
        $updated = talent_jobposting::where([
            'sub_institute_id' => $sub_institute_id,
            'id' => $id
        ])->update($changes);
    
        return response()->json([
            'message' => $updated ? 'Updated successfully' : 'Failed to update',
            'data' => $id
        ], $updated ? 200 : 400);
    }
    
    /**
     * Remove the specified resource from storage.
     */
    public function destroy(request $request ,string $id)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
        if ($type == "API") {
            $token = $request->input('token');  // get token from input field 'token'

            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // From the token, matching index() at :68. The delete below is scoped by
            // sub_institute_id, so a request-supplied value chose which organisation's
            // posting was deleted.
            $sub_institute_id = $this->apiTenantId($request);
            if (!$sub_institute_id) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
        }

        $refusedLate = null;

        try {
            // Check if the job posting exists and belongs to the sub_institute and not already deleted
            $exists = talent_jobposting::where([
                'id' => $id,
                'sub_institute_id' => $sub_institute_id
            ])->whereNull('deleted_at')->exists();

            if (!$exists) {
                return response()->json(['message' => 'Job posting not found or already deleted'], 404);
            }

            // A requisition that has hired people is closed, never deleted (its applications, offers and the employee records that came out of them would be left without it), and one
            // with an offer that was sent and not answered is not deleted either (the candidate may still answer it today): the sentence says who, or how many.
            $refusal = $this->requisitionDeleteRefusal((int) $id, (int) $sub_institute_id);
            if ($refusal !== null) {
                return response()->json(['status' => 0, 'message' => $refusal], 422);
            }

            $actor = $this->g2gActorId($request);

            // ONE transaction: a failure anywhere leaves the posting and everything under it exactly as it was (the delete used to soft-delete the feedback, the
            // interviews and the applications and then fail on its last statement, leaving a live posting with nothing in it).
            $deleted = DB::transaction(function () use ($id, $sub_institute_id, $actor, &$refusedLate) {
                $now = now();

                // The posting first, and only if it is still there: two deletes at once cannot both go on to delete what is under it.
                $claimed = talent_jobposting::where('id', $id)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->whereNull('deleted_at')
                    ->update(['deleted_at' => $now, 'deleted_by' => $actor]);

                if (!$claimed) {
                    return false;
                }

                // THE SECOND LOOK. The first one was made before this transaction began and nothing held it: an acceptance (or a sent offer) that committed in between would be a hire behind a
                // deleted requisition. Asked again here, with the posting claimed, and answered with the same sentence; the throw rolls the claim back with everything else.
                $refusedLate = $this->requisitionDeleteRefusal((int) $id, (int) $sub_institute_id);
                if ($refusedLate !== null) {
                    throw new \RuntimeException('The requisition changed while it was being deleted.');
                }

                // Soft delete related records
                TalentEvaluationForm::where('job_id', $id)->whereNull('deleted_at')->update([
                    'deleted_at' => $now,
                ]);

                talent_interviewschedules::where('job_id', $id)->whereNull('deleted_at')->update([
                    'deleted_at' => $now,
                ]);

                talent_jobapplication::where('job_id', $id)->whereNull('deleted_at')->update([
                    'deleted_at' => $now,
                ]);

                // An offer keeps its row: it is the record of what was offered, and talent_offers has no deleted_at column (dev and live). An offer that is still open is
                // closed, as a newer offer closes an older one: the candidate's link answers it by id, so it would otherwise still hire somebody through a requisition that
                // is gone. Whatever sign-off was waiting on it, or on the requisition itself, is closed with it.
                $open = TalentOffer::where('job_id', $id)->whereIn('status', ['draft', 'sent'])->pluck('id');
                if ($open->isNotEmpty()) {
                    TalentOffer::whereIn('id', $open)->update(['status' => 'expired']);
                    foreach ($open as $offerId) {
                        app(\App\Services\Talent\OfferApprovalWorkflow::class)->closeOpenSteps((int) $offerId);
                    }
                }
                app(\App\Services\Talent\RequisitionApprovalWorkflow::class)->closeOpenSteps((int) $id);

                return true;
            });

            if ($deleted) {
                return response()->json(['message' => 'Job posting and related data deleted successfully'], 200);
            }

            return response()->json(['message' => 'Job posting not found or already deleted'], 404);
        } catch (\Exception $e) {
            if ($refusedLate !== null) {
                return response()->json(['status' => 0, 'message' => $refusedLate], 422);
            }

            \Illuminate\Support\Facades\Log::error('talent.job_posting.delete_failed', ['job_id' => $id, 'exception' => $e::class, 'message' => $e->getMessage()]);

            return response()->json(['status' => 0, 'message' => 'The job posting could not be deleted. Nothing was changed.'], 500);
        }
    }

    /**
     * Has this requisition hired anybody? An accepted answer to one of its offers (or for one of its applications), an application that reads Hired, or an onboarding journey that names
     * one of its offers or applications. Every one of them is looked up inside the caller's organisation, and an answer or a journey that was itself deleted does not count.
     *
     * The applications and offers considered are ALL of the requisition's, deleted or not: the only way an application is deleted under a live posting is a delete that failed
     * halfway (the one this replaces), and a person hired through one of those is still hired.
     */
    private function requisitionHasHires(int $jobId, int $tenant): bool
    {
        $offers = fn () => DB::table('talent_offers')->select('id')->where('job_id', $jobId)->where('sub_institute_id', $tenant);
        $applications = fn () => DB::table('talent_job_applications')->select('id')->where('job_id', $jobId)->where('sub_institute_id', $tenant);

        $accepted = DB::table('talent_offer_acceptances')
            ->where('sub_institute_id', $tenant)
            ->where('decision', 'accepted')
            ->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereIn('offer_id', $offers())->orWhereIn('application_id', $applications()))
            ->exists();

        if ($accepted) {
            return true;
        }

        $hiredLabel = $applications()->whereRaw('LOWER(status) = ?', ['hired'])->exists();

        if ($hiredLabel) {
            return true;
        }

        return DB::table('talent_onboarding_journeys')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereIn('offer_id', $offers())->orWhereIn('application_id', $applications()))
            ->exists();
    }

    /**
     * Why this requisition may not be deleted, in the words the screen shows, or null when nothing stands in the way. Asked twice by destroy(): before the transaction, and again inside it
     * right after the posting is claimed (an acceptance can commit between the two).
     *
     * Hired people come first (they cannot be undone by anybody here). Then offers that were SENT and have no answer yet: the candidate may still answer today, and a delete used to
     * close that offer behind their back. An offer that was never sent (a draft) does not stand in the way, nor does one that was answered; the delete closes those.
     */
    private function requisitionDeleteRefusal(int $jobId, int $tenant): ?string
    {
        if ($this->requisitionHasHires($jobId, $tenant)) {
            $people = $this->hiredPeopleOf($jobId, $tenant);

            if ($people['named'] === []) {
                return 'This requisition has hired people. Close it instead of deleting it.';
            }

            $more = $people['count'] - count($people['named']);

            return 'This requisition has hired people: ' . implode(', ', $people['named']) . ($more > 0 ? ' and ' . $more . ' more' : '') . '.'
                . ' If one of them was not really hired, move that candidate out of Hired first; otherwise close the requisition instead of deleting it.';
        }

        $waiting = $this->unansweredSentOffers($jobId, $tenant);

        if ($waiting > 0) {
            return 'This requisition still has offers that were sent and not answered (' . $waiting . '). Withdraw them first, or close the requisition instead of deleting it.';
        }

        return null;
    }

    /**
     * The offers of this requisition that were sent and that nobody has answered: no accepted or declined answer of this organisation, not deleted (a pending row is the link that was
     * minted: the candidate has not decided). The same definition the Talent dashboard's "Offer approvals" count uses.
     */
    private function unansweredSentOffers(int $jobId, int $tenant): int
    {
        // "Sent and not answered" is "sent, not past its last day (an offer is valid for 14 days) and no answer": an offer that ran out can be answered by nobody, so it does not stand in the way.
        return \App\Services\Talent\OfferStatus::whereStillValid(
            DB::table('talent_offers as o')
                ->where('o.job_id', $jobId)
                ->where('o.sub_institute_id', $tenant)
                ->where('o.status', 'sent'),
            'o.expires_at'
        )
            ->whereNotExists(function ($query) use ($tenant) {
                $query->select(DB::raw(1))->from('talent_offer_acceptances as x')
                    ->whereColumn('x.offer_id', 'o.id')
                    ->where('x.sub_institute_id', $tenant)
                    ->whereIn('x.decision', ['accepted', 'declined'])
                    ->whereNull('x.deleted_at');
            })
            ->count();
    }

    /**
     * WHO the requisition hired, for the sentence of the refusal. Every way requisitionHasHires() finds a hire names an application: an accepted answer (the application it names, or else
     * the application of the offer it names), an application that reads Hired, a live onboarding journey (the application it names, or else the application of its offer). Each application is
     * counted once, however many ways prove it. The names are read inside the caller's organisation only: an application of another organisation, or one that is nowhere, is counted but never
     * named. At most three are named, by application id; a candidate with no name is "candidate #N".
     *
     * @return array{named: list<string>, count: int}
     */
    private function hiredPeopleOf(int $jobId, int $tenant): array
    {
        $offers = fn () => DB::table('talent_offers')->select('id')->where('job_id', $jobId)->where('sub_institute_id', $tenant);
        $applications = fn () => DB::table('talent_job_applications')->select('id')->where('job_id', $jobId)->where('sub_institute_id', $tenant);
        $offerOf = fn ($join, string $column) => $join->on('o.id', '=', $column)->where('o.sub_institute_id', '=', $tenant);

        $hired = [];   // application id => true; 0 stands for a hire that names no application at all

        $answers = DB::table('talent_offer_acceptances as x')
            ->leftJoin('talent_offers as o', fn ($join) => $offerOf($join, 'x.offer_id'))
            ->where('x.sub_institute_id', $tenant)
            ->where('x.decision', 'accepted')
            ->whereNull('x.deleted_at')
            ->where(fn ($query) => $query->whereIn('x.offer_id', $offers())->orWhereIn('x.application_id', $applications()))
            ->get(['x.application_id as named', 'o.application_id as offered']);
        foreach ($answers as $answer) {
            $hired[(int) ($answer->named ?: $answer->offered)] = true;
        }

        foreach ($applications()->whereRaw('LOWER(status) = ?', ['hired'])->pluck('id') as $applicationId) {
            $hired[(int) $applicationId] = true;
        }

        $journeys = DB::table('talent_onboarding_journeys as j')
            ->leftJoin('talent_offers as o', fn ($join) => $offerOf($join, 'j.offer_id'))
            ->where('j.sub_institute_id', $tenant)
            ->whereNull('j.deleted_at')
            ->where(fn ($query) => $query->whereIn('j.offer_id', $offers())->orWhereIn('j.application_id', $applications()))
            ->get(['j.application_id as named', 'o.application_id as offered']);
        foreach ($journeys as $journey) {
            $hired[(int) ($journey->named ?: $journey->offered)] = true;
        }

        $ids = array_values(array_filter(array_keys($hired), fn ($id) => $id > 0));
        $named = $ids === [] ? [] : DB::table('talent_job_applications')
            ->where('sub_institute_id', $tenant)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->limit(3)
            ->get(['id', 'first_name', 'last_name'])
            ->map(function ($person) {
                $name = trim(trim((string) $person->first_name) . ' ' . trim((string) $person->last_name));

                return $name !== '' ? $name : 'candidate #' . $person->id;
            })
            ->all();

        return ['named' => $named, 'count' => count($hired)];
    }


}
