<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\DB;
use App\Models\talent\talent_jobapplication;
use App\Models\talent\feedback\TalentEvaluationForm;

class InterviewController extends Controller
{
    use ResolvesApiIdentity;

    public function getPositions(Request $request)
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

        $positions = DB::table('talent_job_postings')
                    ->where('sub_institute_id', $subInstituteId)
                    ->select('id','title')
                    ->distinct()
                    ->get();

        return response()->json([
            'status' => 1,
            'data' => $positions
        ]);
    }

    public function getInterviewers(Request $request)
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
        
        
        $candidates = DB::table('talent_job_applications')
        ->whereRaw('status = "Shortlisted"')        // ✅ only shortlisted
        ->where('sub_institute_id', $subInstituteId)
        ->select(
            'id',
            'job_id',
            DB::raw("CONCAT(first_name, ' ', last_name) as candidate_name"),
            'email',
            'mobile'
        )
        ->get();
        return response()->json([
            'status' => 1,
            'data' => $candidates
        ]);
    }

    public function recordDecision(Request $request, $id)
    {
        $type = $request->type;

        if ($type == "API") {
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

        /*
         * ── THE CONTRACT, AND ITS THREE FAULTS ──────────────────────────────
         *
         * The hiring decision screen has never worked. It sends
         * { decision: 'hired' | 'rejected' } to POST /interviews/{id}/decision,
         * and this method disagreed with it in three separate ways:
         *
         *   1. it required a field called `status`, so `required` always failed;
         *   2. its `in:` list was Title Case, so even renamed the value failed;
         *   3. the {id} in the path is an INTERVIEW id, and it was looked up as a
         *      TalentEvaluationForm id - so a correct call would still 404.
         *
         * The route name is the honest one, so the id is resolved as an interview
         * and the evaluation form is found through it. Both field names and either
         * casing are accepted: the client is not wrong to say "decision".
         */
        $decision = $request->input('decision', $request->input('status'));
        $decision = is_string($decision) ? ucwords(strtolower(trim($decision))) : $decision;
        $request->merge(['decision' => $decision]);

        $validator = Validator::make($request->all(), [
            'decision' => 'required|in:Hired,Rejected,Under Review,Completed',
            'notes'    => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        // The path id is an interview. Fall back to an evaluation-form id so any
        // caller built against the old (broken) shape keeps working.
        $interview = \App\Models\talent\talent_interviewschedules::where('id', $id)
            ->where('sub_institute_id', $subInstituteId)
            ->first();

        $evaluation = $interview
            ? TalentEvaluationForm::where('candidate_id', $interview->applicant_id)
                ->where('sub_institute_id', $subInstituteId)
                ->latest('id')
                ->first()
            : TalentEvaluationForm::where('id', $id)
                ->where('sub_institute_id', $subInstituteId)
                ->first();

        $candidateId = $interview->applicant_id ?? $evaluation->candidate_id ?? null;

        if (!$candidateId) {
            return response()->json([
                'status' => false,
                'message' => 'Interview not found'
            ], 404);
        }

        // A cancelled interview did not take place: no hiring decision is recorded on it (finish run of 24 Dec 2026, D2). The old fallback (an evaluation-form id) has no interview to check.
        if ($interview && strcasecmp((string) $interview->status, 'Cancelled') === 0) {
            return response()->json(['status' => false, 'message' => 'This interview was cancelled, so a decision cannot be recorded on it.'], 422);
        }

        // A candidate whose offer was accepted is an employee: a decision can no longer change their application.
        $decided = talent_jobapplication::where('id', $candidateId)->where('sub_institute_id', $subInstituteId)->first();

        // A rejecting decision moves the application by the same rule as rejecting it on the board (a hire whose offer was accepted is frozen, and says why).
        if ($decision === 'Rejected' && $decided && ($refusal = $decided->statusChangeRefusal('Rejected'))) {
            return response()->json(['status' => false, 'message' => $refusal], 422);
        }

        if ($decided && $decided->hasAcceptedOffer()) {
            return response()->json([
                'status' => false,
                'message' => 'This candidate has already been hired, so the decision can no longer be changed.',
            ], 422);
        }

        DB::transaction(function () use ($evaluation, $decided, $candidateId, $decision, $request, $subInstituteId) {
            if ($evaluation) {
                $updateData = ['status' => $decision];
                if ($request->has('notes')) {
                    $updateData['notes'] = $request->notes;
                }
                $evaluation->update($updateData);
            }

            // The decision is always recorded on the evaluation above; what it does to the APPLICATION is a separate question.
            //
            // A decision to HIRE is not the hire. The application becomes Hired when the offer is accepted (which is also what creates the employee), so 'Hired' is never
            // written to it from here: it used to be, which is how applications became Hired with nobody behind them.
            //
            // Rejected rejects, at any point (the refusal above has already said no to a frozen hire). Under Review and Completed only ever move the candidate FORWARD
            // (talent_jobapplication::advanceTo): they used to be written straight in, so "Under Review" pulled an Offered candidate back and brought a Rejected one back to life.
            // Tenant-scoped: the update carried no tenant predicate once, so a decision recorded against a foreign candidate id would have written to it.
            if ($decided && $decision === 'Rejected') {
                talent_jobapplication::where('id', $candidateId)
                    ->where('sub_institute_id', $subInstituteId)
                    ->update(['status' => 'Rejected', 'updated_at' => now()]);
            } elseif ($decided && $decision !== 'Hired') {
                $decided->advanceTo($decision);
            }
        });

        return response()->json([
            'status'  => true,
            'message' => $decision === 'Hired'
                ? 'Hiring decision recorded. Create the offer next: the candidate becomes Hired when the offer is accepted.'
                : 'Hiring decision recorded successfully',
            'data'    => [
                'candidate_id' => (int) $candidateId,
                'decision'     => $decision,
            ],
        ], 200);
    }
}
