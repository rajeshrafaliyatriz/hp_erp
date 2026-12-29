<?php

namespace App\Http\Controllers\talent\feedback;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\DB;
use App\Models\auth\tbluserModel;
use App\Models\talent\talent_interviewschedules;
use App\Models\talent\interview_panel\talent_interviewpanel;
use App\Models\talent\talent_jobapplication;
use App\Models\talent\feedback\TalentEvaluationForm;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Services\Talent\InterviewBrief;
use App\Services\Talent\InterviewFeedbackState;
use App\Services\Talent\InterviewRoster;
use App\Services\Talent\InterviewScorecardService;
use App\Support\RoleKey;


class feedbackController extends Controller
{
    use ResolvesApiIdentity;

    public function getAllFeedback(Request $request)
    {
        // G-SEC-23, CHAIN A. Two defects, and both had to go:
        //
        //   1. Authentication was gated on `if ($type == "API")` - G-SEC-18's
        //      form 1, so omitting `type` skipped it. The route carries the
        //      `api` group but NO auth middleware, so this was the only control.
        //   2. $subInstituteId was RESOLVED and then never used: the query
        //      filtered on candidate_id alone. An Employee in tenant 7 read
        //      tenant 3's feedback, including the candidate's email address.
        //
        // Auth alone would leave any authenticated user reading every tenant's
        // feedback; a tenant clause alone would leave it open. Both, per G-SEC-15.
        $subInstituteId = $this->apiTenantId($request);

        if (!$subInstituteId) {
            return response()->json(['status' => false, 'message' => 'Unauthenticated.'], 401);
        }
        $data = DB::table('talent_evaluation_form as tef')
            ->leftJoin('talent_job_postings as tjp', 'tef.job_id', '=', 'tjp.id')
            ->leftJoin('talent_job_applications as tja', 'tef.candidate_id', '=', 'tja.id')
            ->leftJoin('talent_interview_panel as tip', 'tef.panel_id', '=', 'tip.id')
            ->select(
                'tef.*',
                'tjp.title as job_title',
                DB::raw("CONCAT(tja.first_name, ' ', COALESCE(tja.middle_name, ''), ' ', tja.last_name) as candidate_name"),
                'tja.email as candidate_email',
                'tip.panel_name',
                'tja.status as status'
            )
            ->where('tef.sub_institute_id', $subInstituteId)
            ->orderBy('tef.created_at', 'DESC')
            ->get();

        if ($data->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'No feedback found'
            ], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Feedback Found',
            'data' => $data
        ], 200);
    }

    public function getFeedback(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $subInstituteId = $identity['sub_institute_id'];
        $data = DB::table('talent_evaluation_form as tef')
            ->leftJoin('talent_job_postings as tjp', 'tef.job_id', '=', 'tjp.id')
            ->leftJoin('talent_job_applications as tja', 'tef.candidate_id', '=', 'tja.id')
            ->leftJoin('talent_interview_panel as tip', 'tef.panel_id', '=', 'tip.id')
            ->select(
                'tef.*',
                'tjp.title as job_title',
                DB::raw("CONCAT(tja.first_name, ' ', COALESCE(tja.middle_name, ''), ' ', tja.last_name) as candidate_name"),
                'tja.email as candidate_email',
                'tip.panel_name',
                'tja.status as status'
            )
            ->where('tef.candidate_id', $id)
            ->where('tef.sub_institute_id', $subInstituteId)
            ->orderBy('tef.created_at', 'DESC') // latest feedback
            ->first();

        if (!$data) {
            return response()->json([
                'status' => false,
                'message' => 'No feedback found for this candidate'
            ], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Feedback Found',
            'data' => $data
        ], 200);
    }
    public function storeFeedback(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        // 🔐 API Token Validation
        $subInstituteId = $identity['sub_institute_id'];

        // The scorecard of ONE interview (wave 2): the same action, the same `api.token` gate, a different body. With an `interview_id` this is the new service (a scorecard with an author,
        // one per person per interview); without it the legacy path below runs as it always did. The legacy validation is for the legacy body and must not see this one.
        if ($request->filled('interview_id')) {
            return $this->storeScorecard($request, $identity);
        }

        // 📥 Convert JSON string to array if needed
        if (is_string($request->evaluation_criteria)) {
            $request->merge(['evaluation_criteria' => json_decode($request->evaluation_criteria, true)]);
        }

        // ✅ Validation
        $request->validate([
            'job_id'                      => 'required|integer',
            'candidate_id'                => 'required|integer',
            'panel_id'              => 'required|integer',

            'evaluation_criteria'         => 'required|array',
            'evaluation_criteria.*.name'  => 'required|string',
            'evaluation_criteria.*.score' => 'required|numeric|min:1|max:10',

            'recommendation'              => 'nullable|string',
            'key_strengths'               => 'nullable|string',
            'areas_of_concern'            => 'nullable|string',
            'additional_comments'         => 'nullable|string',
            'notes'                       => 'nullable|string',
            // 'Hired' is the fifth member of the column's enum and holds the
            // MAJORITY of rows - 69 of 124 on the app database, 70 of 124 on
            // live. Validating without it meant the most common stored value
            // could not be sent back, so any edit of a Hired row had to either
            // omit status or be rejected.
            'status'                      => 'nullable|in:draft,submitted,approved,rejected,Hired',
        ]);

        $jobExists = DB::table('talent_job_postings')
            ->where('id', $request->job_id)
            ->where('sub_institute_id', $subInstituteId)
            ->exists();
        $candidateExists = DB::table('talent_job_applications')
            ->where('id', $request->candidate_id)
            ->where('sub_institute_id', $subInstituteId)
            ->exists();
        $panelExists = DB::table('talent_interview_panel')
            ->where('id', $request->panel_id)
            ->where('sub_institute_id', $subInstituteId)
            ->exists();

        if (!$jobExists || !$candidateExists || !$panelExists) {
            return response()->json(['status' => false, 'message' => 'Interview feedback context not found'], 404);
        }

        // The interview this feedback is about: the candidate's latest one for this role and panel. A cancelled interview did not take place, so the latest one that is NOT cancelled wins; only
        // when every one of them was cancelled is the latest of those the match (as it always was).
        $matching = fn () => talent_interviewschedules::query()
            ->where('job_id', $request->job_id)
            ->where('applicant_id', $request->candidate_id)
            ->where('panel_id', $request->panel_id)
            ->where('sub_institute_id', $subInstituteId);
        $schedule = $matching()->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'Cancelled'))->latest('id')->first()
            ?? $matching()->latest('id')->first();

        if (!$schedule) {
            return response()->json(['status' => false, 'message' => 'No matching interview schedule found'], 422);
        }

        $roleKey = RoleKey::forUser($identity['user']);
        $isRecruitingOperator = RoleKey::satisfies($roleKey, ['admin', 'hr', 'recruiter']);
        $isAssignedInterviewer = $this->containsUserId($schedule->interviewer_id, $identity['user_id']);   // the roster's one parser, see containsUserId()

        if (!$isRecruitingOperator && !$isAssignedInterviewer) {
            return response()->json(['status' => false, 'message' => 'You are not assigned to this interview panel'], 403);
        }
        // No conversion needed, store as array (will be JSON in DB due to cast)

        // 💾 Save into database
        $evaluation = TalentEvaluationForm::create([
            'job_id'               => $request->job_id,
            'candidate_id'         => $request->candidate_id,
            'panel_id'       => $request->panel_id,
            'evaluation_criteria'  => $request->evaluation_criteria, // array, will be stored as JSON
            'recommendation'       => $request->recommendation,
            'key_strengths'        => $request->key_strengths,
            'areas_of_concern'     => $request->areas_of_concern,
            'additional_comments'  => $request->additional_comments,
            'sub_institute_id'     => $subInstituteId,
            'notes'                => $request->notes,
            'status'               => $request->status ?? 'draft',
        ]);

        // On a host that has run the wave 2 migration the row says which interview it was about and who typed it; the author stays "not recorded" (no participant), so it never counts as a
        // submitted scorecard. Written after the create, only where the columns exist: the model's fillable list is untouched and an older host does exactly what it did.
        $link = [];
        foreach (['interview_id' => (int) $schedule->id, 'entered_by' => (int) $identity['user_id']] as $column => $value) {
            if (RecordSchema::hasColumn('talent_evaluation_form', $column)) {
                $link[$column] = $value;
            }
        }
        if ($link !== []) {
            DB::table('talent_evaluation_form')->where('id', $evaluation->id)->update($link);
        }

        // Update status in talent_interview_schedules. ONLY THE INTERVIEW THIS FEEDBACK IS ABOUT is settled. It used to mark EVERY non-cancelled interview of the candidate for the role
        // Completed (an earlier round, and one still to come), and then move the card to the Completed column, which the board maps to Hired.
        talent_interviewschedules::where('id', $schedule->id)
            ->where('sub_institute_id', $subInstituteId)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'Cancelled'))   // a cancelled interview stays cancelled (finish run of 24 Dec 2026, D2)
            ->update(['status' => 'Completed']);

        // that update is a query, not a save of the model, so the roster is told by hand (the model's write-through never saw it)
        InterviewRoster::sync((int) $schedule->id, (int) $identity['user_id']);

        // Feedback completes the INTERVIEW stage; it never pulls a candidate back out of Offered / Hired / Rejected. It moves the card only when NO interview of the candidate is still on the
        // calendar: a second round that is still Scheduled keeps the candidate at Interview Scheduled. (The status words and HiringStages are unchanged: the move to `Completed` still lands in
        // the Hired column by today's mapping, which is a decision for the owner and not for this fix.)
        $application = talent_jobapplication::where('id', $request->candidate_id)
            ->where('sub_institute_id', $subInstituteId)
            ->first();

        if ($application !== null && ! $application->hasLiveScheduledInterview()) {
            $application->advanceTo('Completed');
        }

        // 📤 Response
        return response()->json([
            'status' => true,
            'message' => 'Feedback saved successfully'
        ], 200);
    }

    /**
     * Is this person on the interview's list? There used to be three copies of this parser; the ONE parser is now App\Services\Talent\InterviewRoster::parse(), which reads every shape the
     * column has ever held (a JSON list of numbers or of digit strings, a JSON string, comma text, a lone number) and never mistakes 12 for 112.
     *
     * @param mixed $value
     */
    private function containsUserId($value, int $userId): bool
    {
        return $userId > 0 && in_array($userId, InterviewRoster::parse($value), true);
    }

    /**
     * POST /evaluation with an `interview_id`: the scorecard of ONE interview (wave 2, slice S4). The caller's OWN scorecard (they must be on the panel), saved as a draft or, with
     * `status: submitted`, submitted. HR, a recruiter and the administrator may also enter one FOR a person on the panel, by naming their `participant_id` (the person stays the author, the
     * caller is the typist). The body is the scorecard's, not the old one's: `ratings` (or `evaluation_criteria`) of `{key, level, note}`, `recommendation`, `comments` (or
     * `additional_comments`), `strengths` (or `key_strengths`), `concerns` (or `areas_of_concern`).
     *
     * The same 404 for "not yours" and "not there" (an outsider learns nothing); a refusal is the service's own plain sentence.
     */
    private function storeScorecard(Request $request, array $identity)
    {
        $tenant = (int) $identity['sub_institute_id'];
        $userId = (int) $identity['user_id'];
        $interviewId = (int) $request->input('interview_id');
        $status = $request->input('status');

        if ($status !== null && ! in_array($status, ['draft', 'submitted'], true)) {
            return response()->json(['status' => false, 'message' => 'A scorecard is either a draft or submitted.', 'code' => 'invalid'], 422);
        }

        $submit = $status === 'submitted';
        $input = $request->only(['ratings', 'evaluation_criteria', 'recommendation', 'comments', 'additional_comments', 'strengths', 'key_strengths', 'concerns', 'areas_of_concern']);
        $briefs = app(InterviewBrief::class);

        if ($request->filled('participant_id')) {
            if (!RoleKey::satisfies(RoleKey::forUser($identity['user']), ['admin', 'hr', 'recruiter'])) {
                return response()->json(['status' => false, 'message' => 'Only HR can enter feedback for somebody else.', 'code' => 'forbidden'], 403);
            }

            $result = $briefs->saveFor($interviewId, $tenant, (int) $request->input('participant_id'), $userId, $input, $submit);
        } else {
            $result = $submit
                ? $briefs->submitScorecard($interviewId, $tenant, $userId, $input)
                : $briefs->saveScorecard($interviewId, $tenant, $userId, $input);
        }

        if ($result === null) {
            return response()->json(['status' => false, 'message' => 'This interview was not found, or you are not on its panel.'], 404);
        }

        if (!$result['ok']) {
            return response()->json(['status' => false, 'message' => $result['message'], 'code' => $result['code']], $result['status']);
        }

        return response()->json(['status' => true, 'message' => $result['message'], 'data' => ['changed' => $result['changed'], 'scorecard' => $result['scorecard']]], 200);
    }

    /** A feedback row that has an author (a participant of an interview) is the interviewer's own record: HR cannot edit or delete it, only send it back. */
    private function hasAuthor(?TalentEvaluationForm $evaluation): bool
    {
        return $evaluation !== null && InterviewScorecardService::hasAuthor((object) $evaluation->getAttributes());
    }

    public function updateFeedback(Request $request, $id)
    {
        $type = $request->type;

        // 🔐 API Token Validation
        if ($type === "API") {

            $token = $request->bearerToken()
                ?? $request->input('token');

            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            $accessToken = PersonalAccessToken::findToken($token);

            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
        }

        $subInstituteId = $this->apiTenantId($request);

        // 📥 Convert JSON string to array if needed
        if (is_string($request->evaluation_criteria)) {
            $request->merge(['evaluation_criteria' => json_decode($request->evaluation_criteria, true)]);
        }

        // ✅ Validation
        $request->validate([
            'job_id'                      => 'required|integer',
            'candidate_id'                => 'required|integer',
            'panel_id'              => 'required|integer',

            'evaluation_criteria'         => 'required|array',
            'evaluation_criteria.*.name'  => 'required|string',
            'evaluation_criteria.*.score' => 'required|numeric|min:1|max:10',

            'recommendation'              => 'nullable|string',
            'key_strengths'               => 'nullable|string',
            'areas_of_concern'            => 'nullable|string',
            'additional_comments'         => 'nullable|string',
            'notes'                       => 'nullable|string',
            // 'Hired' is the fifth member of the column's enum and holds the
            // MAJORITY of rows - 69 of 124 on the app database, 70 of 124 on
            // live. Validating without it meant the most common stored value
            // could not be sent back, so any edit of a Hired row had to either
            // omit status or be rejected.
            'status'                      => 'nullable|in:draft,submitted,approved,rejected,Hired',
        ]);

        // Find the feedback record
        // Tenant predicate inside the lookup: ::find($id) alone let a caller edit
        // another organisation's interview feedback by id.
        $evaluation = TalentEvaluationForm::where('id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->first();
        if (!$evaluation) {
            return response()->json([
                'status' => false,
                'message' => 'Feedback not found'
            ], 404);
        }

        if ($this->hasAuthor($evaluation)) {
            return response()->json([
                'status' => false,
                'message' => 'This scorecard was written by an interviewer, so it cannot be edited here. Use "Send back" so they can change it.',
                'code' => 'has_author',
            ], 422);
        }

        // 💾 Update the database
        $evaluation->update([
            'job_id'               => $request->job_id,
            'candidate_id'         => $request->candidate_id,
            'panel_id'       => $request->panel_id,
            'evaluation_criteria'  => $request->evaluation_criteria,
            'recommendation'       => $request->recommendation,
            'key_strengths'        => $request->key_strengths,
            'areas_of_concern'     => $request->areas_of_concern,
            'additional_comments'  => $request->additional_comments,
            'sub_institute_id'     => $subInstituteId,
            'notes'                => $request->notes,
            /*
             * KEEP THE STORED VALUE when the request omits status.
             *
             * This was `$request->status` with no fallback, so any edit that
             * did not resend status wrote NULL - and that is the actual
             * producer of the null-status rows the list filter could never
             * match. `config/database.php` has `'strict' => false`, so the
             * write succeeded silently instead of erroring on the enum.
             *
             * The create path two hundred lines up already defaults to 'draft';
             * an update has something better to fall back to, which is what is
             * already there.
             */
            'status'               => $request->status ?? $evaluation->status ?? 'draft',
        ]);

        // 📤 Response
        return response()->json([
            'status' => true,
            'message' => 'Feedback updated successfully'
        ], 200);
    }

    public function getPendingFeedback(Request $request)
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
        }

        $subInstituteId = $this->apiTenantId($request);

        // THE ONE DEFINITION (wave 2, slice S4): an interview is listed when somebody on it still owes a scorecard (InterviewFeedbackState). One row per interview, the same shape as ever, with
        // the people who owe one added. A host that has not run the two migrations cannot say who owes what, so it keeps the answer it always gave (below): every interview whose status is not
        // Completed.
        $pending = InterviewFeedbackState::pendingByInterview((int) $subInstituteId);

        if ($pending !== null) {
            return $this->pendingResponse((int) $subInstituteId, $pending);
        }

        $data = DB::table('talent_interview_schedules as tis')
            ->leftJoin('talent_job_postings as tjp', 'tis.job_id', '=', 'tjp.id')
            ->leftJoin('talent_job_applications as tja', 'tis.applicant_id', '=', 'tja.id')
            ->leftJoin('talent_interview_panel as tip', 'tis.panel_id', '=', 'tip.id')
            ->select(
                'tis.*',
                'tjp.title as job_title',
                DB::raw("CONCAT(tja.first_name, ' ', COALESCE(tja.middle_name, ''), ' ', tja.last_name) as candidate_name"),
                'tja.email as candidate_email',
                'tip.panel_name'
            )
            ->where('tis.sub_institute_id', $subInstituteId)
            ->where('tis.status', '!=', 'Completed')
            ->orderBy('tis.created_at', 'DESC')
            ->get();

        $count = $data->count();

        if ($data->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'No pending feedback found',
                'count' => 0
            ], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Pending feedback found',
            'count' => $count,
            'data' => $data
        ], 200);
    }

    /**
     * The pending list on a host that can say who owes a scorecard: the schedule rows with the names the screen shows (`job_title`, `candidate_name`, `candidate_email`, `panel_name`: HR
     * only, as before) and, new, `pending_interviewers` (who owes one, each with `overdue`) and `overdue` (somebody does and it is more than a day late). Empty is the same 404 as before.
     *
     * @param  array<int, array{interview: object, pending: list<array<string, mixed>>}>  $pending
     */
    private function pendingResponse(int $subInstituteId, array $pending)
    {
        // `tracks_scorecards` says THIS server can tell who owes a scorecard: an older server answers 404 for "none" and never carries it, so the screen can tell "nobody owes anything" from "this
        // server cannot say" (the 404 of an older server would otherwise read as the first). A 200 with an empty list is understood by every screen that read the 404 as an empty list.
        if ($pending === []) {
            return response()->json(['status' => true, 'message' => 'No pending feedback found', 'count' => 0, 'data' => [], 'tracks_scorecards' => true], 200);
        }

        $rows = DB::table('talent_interview_schedules as tis')
            ->leftJoin('talent_job_postings as tjp', 'tis.job_id', '=', 'tjp.id')
            ->leftJoin('talent_job_applications as tja', 'tis.applicant_id', '=', 'tja.id')
            ->leftJoin('talent_interview_panel as tip', 'tis.panel_id', '=', 'tip.id')
            ->select('tis.*', 'tjp.title as job_title', 'tja.first_name as _first', 'tja.middle_name as _middle', 'tja.last_name as _last', 'tja.email as candidate_email', 'tip.panel_name')
            ->where('tis.sub_institute_id', $subInstituteId)
            ->whereIn('tis.id', array_keys($pending))
            ->orderBy('tis.created_at', 'DESC')
            ->get();

        $data = $rows->map(function ($row) use ($pending) {
            $line = (array) $row;
            $name = trim(implode(' ', array_filter([trim((string) ($line['_first'] ?? '')), trim((string) ($line['_middle'] ?? '')), trim((string) ($line['_last'] ?? ''))], fn ($part) => $part !== '')));
            unset($line['_first'], $line['_middle'], $line['_last']);

            $owing = $pending[(int) $row->id]['pending'] ?? [];
            $line['candidate_name'] = $name;
            $line['pending_interviewers'] = $owing;
            $line['overdue'] = in_array(true, array_column($owing, 'overdue'), true);

            return (object) $line;
        })->values();

        return response()->json([
            'status' => true,
            'message' => 'Pending feedback found',
            'count' => $data->count(),
            'data' => $data,
            'tracks_scorecards' => true,
        ], 200);
    }

    /**
     * Delete a piece of interview feedback.
     *
     * The frontend has had a destructive, confirmed Delete button wired to
     * DELETE /api/feedback/{id} (interview-tools-drawer.tsx) since the drawer was
     * built. No such route existed and this method did not exist either, so the
     * user confirmed a deletion and got a 405. The choice was build it or remove
     * the button; the button is a reasonable thing for a recruiter to want.
     *
     * Soft delete, because interview feedback is evidence for a hiring decision
     * and TalentEvaluationForm carries SoftDeletes for exactly that reason.
     */
    public function deleteFeedback(Request $request, $id)
    {
        $type = $request->type;

        if ($type === "API") {
            $token = $request->bearerToken() ?? $request->input('token');

            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            $accessToken = PersonalAccessToken::findToken($token);

            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
        }

        $subInstituteId = $this->apiTenantId($request);
        if (!$subInstituteId) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

        $evaluation = TalentEvaluationForm::where('id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->first();

        if (!$evaluation) {
            return response()->json([
                'status'  => false,
                'message' => 'Feedback not found',
            ], 404);
        }

        if ($this->hasAuthor($evaluation)) {
            return response()->json([
                'status'  => false,
                'message' => 'A scorecard written by an interviewer cannot be deleted: it is the record of the interview. Use "Send back" if it needs to change.',
                'code'    => 'has_author',
            ], 422);
        }

        $evaluation->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Feedback deleted successfully',
        ], 200);
    }
}
