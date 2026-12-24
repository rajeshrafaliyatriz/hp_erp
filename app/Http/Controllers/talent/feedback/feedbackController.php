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

        $schedule = talent_interviewschedules::query()
            ->where('job_id', $request->job_id)
            ->where('applicant_id', $request->candidate_id)
            ->where('panel_id', $request->panel_id)
            ->where('sub_institute_id', $subInstituteId)
            ->latest('id')
            ->first();

        if (!$schedule) {
            return response()->json(['status' => false, 'message' => 'No matching interview schedule found'], 422);
        }

        $roleKey = RoleKey::forUser($identity['user']);
        $isRecruitingOperator = RoleKey::satisfies($roleKey, ['admin', 'hr', 'recruiter']);
        $isAssignedInterviewer = $this->containsUserId($schedule->interviewer_id, $identity['user_id']);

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

        // Feedback completes the INTERVIEW stage; it never pulls a candidate back out of Offered / Hired / Rejected (it used to overwrite whatever the status was).
        talent_jobapplication::where('id', $request->candidate_id)
            ->where('sub_institute_id', $subInstituteId)
            ->first()?->advanceTo('Completed');

        // Update status in talent_interview_schedules
        talent_interviewschedules::where('applicant_id', $request->candidate_id)
            ->where('job_id', $request->job_id)
            ->where('sub_institute_id', $subInstituteId)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'Cancelled'))   // a cancelled interview stays cancelled (finish run of 24 Dec 2026, D2)
            ->update(['status' => 'Completed']);

        // 📤 Response
        return response()->json([
            'status' => true,
            'message' => 'Feedback saved successfully'
        ], 200);
    }

    /** @param mixed $value */
    private function containsUserId($value, int $userId): bool
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        }

        if (!is_array($value)) {
            return false;
        }

        return in_array((string) $userId, array_map(static fn ($item) => trim((string) $item), $value), true);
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

        $evaluation->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Feedback deleted successfully',
        ], 200);
    }
}
