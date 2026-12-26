<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\Validator;
use App\Models\talent\talent_interviewschedules;
use App\Models\talent\talent_jobapplication;
use App\Models\talent\talent_jobposting;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Services\Talent\HiringStages;
use App\Services\Talent\InterviewClock;
use App\Services\Talent\InterviewFeedbackState;
use App\Services\Talent\InterviewRoster;


class talent_interviewschedulescontroller extends Controller
{
    use ResolvesApiIdentity;
    use \App\Http\Controllers\Concerns\ResolvesG2gActor;

    public function index(request $request)
    {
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

                // fetch jobrole data from table
                // EVERY interview of the organisation unless one status is asked for (?status=Scheduled). This used to return only 'Scheduled', so on the dev data of
                // 21 Dec 2026 67 of 70 interviews (all the Completed ones) never reached the Interviews tab, the calendar or a candidate's timeline.
                $interview_schedules = DB::table('talent_interview_schedules as a')
                            ->select('*')
                            ->where('a.sub_institute_id',$sub_institute_id)
                            ->whereNull('a.deleted_at')
                            ->when($request->filled('status') && strtolower((string) $request->input('status')) !== 'all',
                                fn ($query) => $query->where('a.status', $request->input('status')))
                            ->orderByDesc('a.interview_date')
                            ->get();

                // The candidate's NAME on each row, read once for all of them. The list used to send only the application's id, so every row of the Interviews tab read "Candidate" and HR could
                // not tell whose interview a guest's access belonged to (found in a real browser run, 26 Dec 2026). The screen already prefers `candidate_name`; a row with no name stays null.
                $applicantIds = $interview_schedules->pluck('applicant_id')->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique()->values()->all();
                $candidateNames = [];
                if ($applicantIds !== []) {
                    foreach (DB::table('talent_job_applications')->where('sub_institute_id', $sub_institute_id)->whereIn('id', $applicantIds)->get(['id', 'first_name', 'middle_name', 'last_name']) as $applicant) {
                        $candidateNames[(int) $applicant->id] = trim((string) preg_replace('/\s+/', ' ', trim($applicant->first_name . ' ' . $applicant->middle_name . ' ' . $applicant->last_name)));
                    }
                }
                $interview_schedules = $interview_schedules->map(function ($row) use ($candidateNames) {
                    $name = $candidateNames[(int) $row->applicant_id] ?? '';
                    $row->candidate_name = $name !== '' ? $name : null;

                    return $row;
                });

                // Wave 2 (slice S4): who is on each interview and where they stand (a tick for a submitted scorecard, a dot for one still to come, a clock for one that is late), from the
                // ONE definition (InterviewFeedbackState). Only on a host that can say: an older host sends the rows exactly as before, with no `participants` key at all.
                if (InterviewFeedbackState::ready()) {
                    $people = InterviewFeedbackState::participantsByInterview((int) $sub_institute_id, $interview_schedules->pluck('id')->map(fn ($id) => (int) $id)->all());
                    // wave 3, slice S5: an outside guest's chip also says where their access stands (`access_state`: active, locked, expired, revoked) and whether they ever opened it (`opened`); never a secret
                    $people = \App\Services\Talent\InterviewGuestLinks::decorate((int) $sub_institute_id, $people);
                    $interview_schedules = $interview_schedules->map(function ($row) use ($people) {
                        $row->participants = $people[(int) $row->id] ?? [];

                        return $row;
                    });
                }


                return response()->json([
                    'message' => ' fetched successfully',
                    'data'    => $interview_schedules
                ], 200);
            }
            return response()->json(['message' => 'Invalid request type'], 400);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }


    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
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

        // From the token, matching index() at :50. Taking it from the request let a
        // caller schedule an interview inside another organisation's tenant.
        $sub_institute_id = $this->apiTenantId($request);
        if (!$sub_institute_id) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

          // Normalize interviewer_id to array
          if (is_string($request->interviewer_id)) {
              $decoded = json_decode($request->interviewer_id, true);
              if (is_array($decoded)) {
                  $request->merge(['interviewer_id' => array_map('intval', $decoded)]);
              } else {
                  $request->merge(['interviewer_id' => array_map('intval', array_map('trim', explode(',', $request->interviewer_id)))]);
              }
          }

          $validator = Validator::make($request->all(), [
            'job_id'            => 'required|integer|exists:talent_job_postings,id',
            'applicant_id'      => 'required|string|max:255',
            // tinyint(4) on both databases, and the backend derives it as max+1 - a
            // string rule let 255 characters reach a column that overflows at 127.
            'round_no'          => 'nullable|integer|min:1|max:127',
            'interview_date'    => 'nullable|date|after_or_equal:today',
            'time'              => 'nullable|string|max:255',
            'duration'          => 'nullable|integer',
            // `location` is VARCHAR(50) on dev and live (SHOW COLUMNS, 26 Dec 2026), so the old 255 let a longer text be cut in half without a word. A meeting link has its own field now.
            'location'          => 'nullable|string|max:50',
            'interviewer_id'    => 'required|array',
            'status'            => 'required|in:Scheduled,Completed,Under Review,Pending Review,Rejected,Selected,Accepted,active',
            'rating'            => 'nullable|string|max:255',
            'feedback'          => 'nullable|string|max:100',
            'additional_notes'  => 'nullable|string|max:1000',
            'sub_institute_id'  => 'required|integer',
            'user_id'           => 'required|integer',
            'panel_id'          => 'nullable|integer|exists:talent_interview_panel,id'
        ] + $this->meetingRules(), [
            'interview_date.after_or_equal' => 'Previous date is not allowed. Please select today or a future date.'
        ] + $this->meetingMessages());

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->messages()->first()
            ], 422);
        }

        if ($refusal = $this->panelRefusal($request->interviewer_id, (int) $sub_institute_id)) {
            return response()->json(['status' => 0, 'message' => $refusal], 422);
        }

        $candidate = \App\Models\talent\talent_jobapplication::where('id', $request->applicant_id)
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        if (!$candidate) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $job = talent_jobposting::where('id', $request->job_id)
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        if (!$job) {
            return response()->json(['message' => 'Job posting not found.'], 404);
        }
        if ((int) $candidate->job_id !== (int) $job->id) {
            return response()->json(['message' => 'Candidate is not associated with this job posting.'], 422);
        }
        if ($request->filled('panel_id') && !DB::table('talent_interview_panel')
            ->where('id', $request->panel_id)
            ->where('sub_institute_id', $sub_institute_id)
            ->exists()) {
            return response()->json(['message' => 'Interview panel not found.'], 404);
        }
        if ($candidate->hasReachedOfferOrHiredStage()) {
            return response()->json([
                'message' => 'An interview cannot be scheduled after an offer has been sent or the candidate has been hired.',
            ], 422);
        }
        if (strcasecmp((string) $candidate->status, 'Rejected') === 0) {
            return response()->json(['message' => 'An interview cannot be scheduled for a rejected candidate.'], 422);
        }

        try {
            $objtalent = new talent_interviewschedules();
            $objtalent->job_id = $request->job_id;
            $objtalent->applicant_id = $request->applicant_id;
            $objtalent->round_no = ((int) talent_interviewschedules::where(
                'applicant_id',
                $request->applicant_id
            )->max('round_no')) + 1;
            $objtalent->interview_date = $request->interview_date;
            $objtalent->time = $request->time;
            $objtalent->duration = $request->duration;
            $objtalent->location = $request->location;
            $objtalent->interviewer_id = $request->interviewer_id;
            $objtalent->status = $request->status;
            $objtalent->rating = $request->rating;
            $objtalent->feedback = $request->feedback;
            $objtalent->additional_notes = $request->additional_notes;
            $objtalent->sub_institute_id = $sub_institute_id;
            $objtalent->created_by = $this->g2gActorId($request);   // the token's owner, never the request body
            $objtalent->panel_id = $request->panel_id;
            $this->setMeeting($objtalent, $request, true);

            if ($objtalent->save()) {
                // Scheduling is what moves the candidate to Interview Scheduled (forward only).
                $candidate->advanceTo('Interview Scheduled');

                // Workflows (finish run D11): an interview was put on the calendar (ids and the round only; never fails the save).
                \App\Services\Talent\RecruitmentEvents::interviewScheduled($objtalent, $objtalent->created_by ? (int) $objtalent->created_by : null, $request);

                return response()->json(['message' => 'added successfully !!','data' => $objtalent], 200);
            }

            return response()->json(['message' => 'Something went wrong !!'], 500);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()]);
        }
    }

    }

    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        $type = $request->type;
    
        if ($type == "API") {
            $token = $request->input('token');
    
            // 🔒 Validate token
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }
    
            $accessToken = PersonalAccessToken::findToken($token);
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }

            // From the token, matching index() at :50.
            $sub_institute_id = $this->apiTenantId($request);
            if (!$sub_institute_id) {
                return response()->json(['message' => 'Invalid token'], 401);
            }

            // Normalize interviewer_id to array
            if (is_string($request->interviewer_id)) {
                $decoded = json_decode($request->interviewer_id, true);
                if (is_array($decoded)) {
                    $request->merge(['interviewer_id' => array_map('intval', $decoded)]);
                } else {
                    $request->merge(['interviewer_id' => array_map('intval', array_map('trim', explode(',', $request->interviewer_id)))]);
                }
            }

            // 🧾 Validation
            $validator = Validator::make($request->all(), [
                'job_id'            => 'nullable|integer|exists:talent_job_postings,id',
                'applicant_id'      => 'nullable|string|max:255',
                // tinyint(4) on both databases, and the backend derives it as max+1 - a
            // string rule let 255 characters reach a column that overflows at 127.
            'round_no'          => 'nullable|integer|min:1|max:127',
                'interview_date'    => 'nullable|date',
                'time'              => 'nullable|string|max:255',
                'duration'          => 'nullable|integer',
                'location'          => 'nullable|string|max:50',   // VARCHAR(50): see store()
                'interviewer_id'    => 'required|array',
                // `Cancelled` is a word the edits accept so that a form that sends back the status of a cancelled interview is not told "invalid"; they never SET it or LEAVE it (cancelledEditRefusal).
                'status' => 'required|in:Scheduled,Completed,Under Review,Pending Review,Rejected,Selected,Accepted,active,Cancelled',
                'rating'            => 'nullable|string|max:255',
                'feedback'          => 'nullable|string|max:100',
                'additional_notes'  => 'nullable|string|max:1000',
                'sub_institute_id'  => 'required|integer',
                'user_id'           => 'required|integer',
                'panel_id'          => 'nullable|integer|exists:talent_interview_panel,id'
                ] + $this->meetingRules(), $this->meetingMessages());
    
            if ($validator->fails()) {
                return response()->json([
                    'status' => 0,
                    'message' => $validator->messages()->first()
                ], 422);
            }
    
            try {
                // 🧠 Find existing application
                $interview_schedules = talent_interviewschedules::where('id', $id)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->first();
    
                if (!$interview_schedules) {
                    return response()->json(['message' => 'interview schedules not found'], 404);
                }

                if ($refusal = $this->cancelledEditRefusal($interview_schedules, (string) $request->status)) {
                    return response()->json(['status' => 0, 'message' => $refusal], 422);
                }

                if ($refusal = $this->panelRefusal($request->interviewer_id, (int) $sub_institute_id, $this->interviewersOf($interview_schedules))) {
                    return response()->json(['status' => 0, 'message' => $refusal], 422);
                }
    
                // 🧩 Update job info if job_id is changed
                if ($request->filled('job_id')) {
                    $jobData = talent_jobposting::where('id', $request->job_id)
                        ->where('sub_institute_id', $sub_institute_id)
                        ->first();
                    if ($jobData) {
                        $interview_schedules->job_id = $jobData->id;
                    } else {
                        return response()->json(['message' => 'Job posting not found'], 404);
                    }
                }

                if ($request->filled('applicant_id') && !DB::table('talent_job_applications')
                    ->where('id', $request->applicant_id)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->exists()) {
                    return response()->json(['message' => 'Candidate not found'], 404);
                }
                if ($request->filled('panel_id') && !DB::table('talent_interview_panel')
                    ->where('id', $request->panel_id)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->exists()) {
                    return response()->json(['message' => 'Interview panel not found'], 404);
                }

                $effectiveApplicantId = $request->input('applicant_id', $interview_schedules->applicant_id);
                $effectiveJobId = $request->input('job_id', $interview_schedules->job_id);
                $applicationJobId = DB::table('talent_job_applications')
                    ->where('id', $effectiveApplicantId)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->value('job_id');
                if ($applicationJobId === null || (int) $applicationJobId !== (int) $effectiveJobId) {
                    return response()->json(['message' => 'Candidate is not associated with this job posting'], 422);
                }
                if ($this->schedulesRejectedCandidate($effectiveApplicantId, (string) $request->status)) {
                    return response()->json(['message' => 'An interview cannot be scheduled for a rejected candidate.'], 422);
                }
    
                // 🧱 Update editable fields
                $interview_schedules->applicant_id = $request->applicant_id ?? $interview_schedules->applicant_id;
                $interview_schedules->round_no = $request->round_no ?? $interview_schedules->round_no;
                $interview_schedules->interview_date = $request->interview_date ?? $interview_schedules->interview_date;
                $interview_schedules->time = $request->time ?? $interview_schedules->time;
                $interview_schedules->duration = $request->duration ?? $interview_schedules->duration;
                $interview_schedules->location = $request->location ?? $interview_schedules->location;
                $interview_schedules->interviewer_id = $request->interviewer_id ?? $interview_schedules->interviewer_id;
                $interview_schedules->status = $request->status ?? $interview_schedules->status;
                $interview_schedules->rating = $request->rating ?? $interview_schedules->rating;
                $interview_schedules->feedback = $request->feedback ?? $interview_schedules->feedback;
                $interview_schedules->additional_notes = $request->additional_notes ?? $interview_schedules->additional_notes;
                $interview_schedules->panel_id = $request->panel_id ?? $interview_schedules->panel_id;
                $this->setMeeting($interview_schedules, $request, false);
    
                // 🎯 Dynamic Status Validation
                $allowedStatuses = [
                    'Scheduled',
                    'Completed',
                    'Under Review',
                    'Pending Review',
                    'Rejected',
                    'Selected',
                    'Accepted',
                    'active',
                    'Cancelled'
                ];
    
                if ($request->filled('status') && in_array($request->status, $allowedStatuses)) {
                    $interview_schedules->status = $request->status;
                }
    
                $interview_schedules->updated_by = $this->g2gActorId($request);   // the token's owner, never the request body
                $interview_schedules->sub_institute_id = $sub_institute_id;
    
                // 💾 Save update
                if ($interview_schedules->save()) {
                    return response()->json([
                        'message' => 'interview schedules updated successfully!',
                        'data' => $interview_schedules
                    ], 200);
                }
    
                return response()->json(['message' => 'Update failed!'], 500);
    
            } catch (\Exception $e) {
                return response()->json(['error' => $e->getMessage()], 500);
            }
        }
    
        return response()->json(['message' => 'Invalid request type'], 400);
    }

    public function customUpdate(Request $request)
    {
        $type = $request->type;

        if ($type == "API") {
            $token = $request->input('token');

            // 🔒 Validate token
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            $accessToken = PersonalAccessToken::findToken($token);
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }

            // From the token, matching index() at :50.
            $sub_institute_id = $this->apiTenantId($request);
            if (!$sub_institute_id) {
                return response()->json(['message' => 'Invalid token'], 401);
            }

            // Normalize interviewer_id to array
            if (is_string($request->interviewer_id)) {
                $decoded = json_decode($request->interviewer_id, true);
                if (is_array($decoded)) {
                    $request->merge(['interviewer_id' => array_map('intval', $decoded)]);
                } else {
                    $request->merge(['interviewer_id' => array_map('intval', array_map('trim', explode(',', $request->interviewer_id)))]);
                }
            }

            // 🧾 Validation
            $validator = Validator::make($request->all(), [
                'id'                => 'required|integer',
                // tinyint(4) on both databases, and the backend derives it as max+1 - a
            // string rule let 255 characters reach a column that overflows at 127.
            'round_no'          => 'nullable|integer|min:1|max:127',
                'interview_date'    => 'nullable|date',
                'time'              => 'nullable|string|max:255',
                'duration'          => 'nullable|integer',
                'location'          => 'nullable|string|max:50',   // VARCHAR(50): see store()
                'interviewer_id'    => 'required|array',
                'status'            => 'required|in:Scheduled,Completed,Under Review,Pending Review,Rejected,Selected,Accepted,active,Cancelled',
                'rating'            => 'nullable|string|max:255',
                'feedback'          => 'nullable|string|max:100',
                'additional_notes'  => 'nullable|string|max:1000',
                'sub_institute_id'  => 'required|integer',
                'user_id'           => 'required|integer',
                'panel_id'          => 'nullable|integer|exists:talent_interview_panel,id'
                ] + $this->meetingRules(), $this->meetingMessages());

            if ($validator->fails()) {
                return response()->json([
                    'status' => 0,
                    'message' => $validator->messages()->first()
                ], 422);
            }

            try {
                // 🧠 Find existing application
                $interview_schedules = talent_interviewschedules::where('id', $request->id)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->first();

                if (!$interview_schedules) {
                    return response()->json(['message' => 'Interview schedule not found'], 404);
                }

                if ($refusal = $this->cancelledEditRefusal($interview_schedules, (string) $request->status)) {
                    return response()->json(['status' => 0, 'message' => $refusal], 422);
                }

                if ($refusal = $this->panelRefusal($request->interviewer_id, (int) $sub_institute_id, $this->interviewersOf($interview_schedules))) {
                    return response()->json(['status' => 0, 'message' => $refusal], 422);
                }
                if ($this->schedulesRejectedCandidate($interview_schedules->applicant_id, (string) $request->status)) {
                    return response()->json(['message' => 'An interview cannot be scheduled for a rejected candidate.'], 422);
                }

                if ($request->filled('panel_id') && !DB::table('talent_interview_panel')
                    ->where('id', $request->panel_id)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->exists()) {
                    return response()->json(['message' => 'Interview panel not found'], 404);
                }

                // 🧱 Update editable fields
                $interview_schedules->round_no = $request->round_no ?? $interview_schedules->round_no;
                $interview_schedules->interview_date = $request->interview_date ?? $interview_schedules->interview_date;
                $interview_schedules->time = $request->time ?? $interview_schedules->time;
                $interview_schedules->duration = $request->duration ?? $interview_schedules->duration;
                $interview_schedules->location = $request->location ?? $interview_schedules->location;
                $interview_schedules->interviewer_id = $request->interviewer_id ?? $interview_schedules->interviewer_id;
                $interview_schedules->status = $request->status ?? $interview_schedules->status;
                $interview_schedules->rating = $request->rating ?? $interview_schedules->rating;
                $interview_schedules->feedback = $request->feedback ?? $interview_schedules->feedback;
                $interview_schedules->additional_notes = $request->additional_notes ?? $interview_schedules->additional_notes;
                $interview_schedules->panel_id = $request->panel_id ?? $interview_schedules->panel_id;
                $this->setMeeting($interview_schedules, $request, false);

                // 🎯 Dynamic Status Validation
                $allowedStatuses = [
                    'Scheduled',
                    'Completed',
                    'Under Review',
                    'Pending Review',
                    'Rejected',
                    'Selected',
                    'Accepted',
                    'active',
                    'Cancelled'
                ];

                if ($request->filled('status') && in_array($request->status, $allowedStatuses)) {
                    $interview_schedules->status = $request->status;
                }

                $interview_schedules->updated_by = $this->g2gActorId($request);   // the token's owner, never the request body
                $interview_schedules->sub_institute_id = $sub_institute_id;

                // 💾 Save update
                if ($interview_schedules->save()) {
                    return response()->json([
                        'message' => 'Interview schedule updated successfully!',
                        'data' => $interview_schedules
                    ], 200);
                }

                return response()->json(['message' => 'Update failed!'], 500);

            } catch (\Exception $e) {
                return response()->json(['error' => $e->getMessage()], 500);
            }
        }

        return response()->json(['message' => 'Invalid request type'], 400);
    }
    // ── cancelling an interview (finish run of 24 Dec 2026, decision D2) ─────────────────────────────────────────────────────────────────────────────────────

    /** The statuses of an interview that is still on the calendar (compared lower-case): `active` is the legacy word the edits still accept for Scheduled. */
    private const ON_THE_CALENDAR = ['scheduled', 'active'];

    /**
     * POST /api/interview-schedules/{id}/cancel: HR cancels an interview that has not started, giving a reason.
     *
     *  - Only a Scheduled interview whose date and time are still ahead can be cancelled (a Completed, a decided, an already Cancelled one or one that has started is a plain 422), and only
     *    with a reason of 3 to 500 characters.
     *  - The row is NOT deleted: the status becomes `Cancelled` and the reason, who cancelled it and when are kept on it (`cancel_reason`, `cancelled_by`, `cancelled_at`; written only on a host
     *    that has the columns). It stays in the lists with its status, and counts nowhere as "scheduled".
     *  - The candidate goes back to `Shortlisted` when this was their only interview on the calendar (talent_jobapplication::fallBackToShortlisted: only from `Interview Scheduled`, never
     *    anywhere else, never when another Scheduled interview of theirs remains).
     *  - The audit line `recruitment.interview_cancelled` is written by the route's declaration (Domain/Audit/Routes/Recruitment.php): it says THAT a reason was given and never what it was
     *    (the catalogue tracks the status and nothing of the request).
     *
     * The organisation is the token's, never the request's: another organisation's interview is a plain 404.
     */
    public function cancel(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenant = (int) $identity['sub_institute_id'];
        $actor = (int) $identity['user_id'];

        $interview = DB::table('talent_interview_schedules')
            ->where('id', $id)
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->first();

        if (!$interview) {
            return response()->json(['status' => 0, 'message' => 'Interview not found.'], 404);
        }

        if ($refusal = $this->cancelRefusal($interview, $tenant)) {
            return response()->json(['status' => 0, 'message' => $refusal], 422);
        }

        $reason = $request->input('reason');
        $reason = is_string($reason) ? trim($reason) : '';
        $validator = Validator::make(['reason' => $reason], ['reason' => 'required|string|min:3|max:500'], [
            'reason.required' => 'A reason is required to cancel an interview (3 to 500 characters).',
            'reason.min' => 'The reason must be at least 3 characters.',
            'reason.max' => 'The reason must not be longer than 500 characters.',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->messages()->first()], 422);
        }

        $kept = [];
        foreach (['cancel_reason' => $reason, 'cancelled_by' => $actor, 'cancelled_at' => now()] as $column => $value) {
            if (Schema::hasColumn('talent_interview_schedules', $column)) {
                $kept[$column] = $value;
            }
        }

        $outcome = DB::transaction(function () use ($interview, $tenant, $actor, $kept, $request) {
            // Compare-and-set: only an interview that is STILL scheduled is changed, so two people cancelling at once cannot both succeed.
            $changed = DB::table('talent_interview_schedules')
                ->where('id', $interview->id)
                ->where('sub_institute_id', $tenant)
                ->whereNull('deleted_at')
                ->whereIn(DB::raw('LOWER(status)'), self::ON_THE_CALENDAR)
                ->update($kept + ['status' => 'Cancelled', 'updated_by' => $actor, 'updated_at' => now()]);

            if ($changed !== 1) {
                return null;
            }

            // a raw query, not a save of the model: the write-through never saw it, so the roster is brought in step by hand (it keeps every row and every scorecard; it never sends anything)
            InterviewRoster::sync((int) $interview->id, $actor);

            $application = talent_jobapplication::where('id', $interview->applicant_id)
                ->where('sub_institute_id', $tenant)
                ->whereNull('deleted_at')
                ->first();

            $movedBack = $application ? $application->fallBackToShortlisted() : false;

            // Workflows (finish run D11): handed to the floor's own line for this request (ids and where the candidate went; never a reason); never fails the cancel.
            \App\Services\Talent\RecruitmentEvents::interviewCancelled($request, $tenant, $actor, $interview, $application?->status, (bool) $movedBack);

            return ['application' => $application, 'moved_back' => $movedBack];
        });

        if ($outcome === null) {
            return response()->json(['status' => 0, 'message' => 'This interview is no longer scheduled, so it cannot be cancelled.'], 422);
        }

        // wave 3, slice S6: everybody on the panel is told it was cancelled, AFTER this response and after the audit floor has written the line of this request (the notice is queued; it never throws
        // and never changes the answer below). The status was changed with a raw query, so the model's own hook never saw it.
        \App\Services\Talent\InterviewNotices::cancelled($interview, $tenant, $actor);

        return response()->json([
            'status' => 1,
            'message' => 'Interview cancelled.',
            'data' => [
                'id' => (int) $interview->id,
                'status' => 'Cancelled',
                'cancel_reason' => array_key_exists('cancel_reason', $kept) ? $reason : null,
                'cancelled_at' => array_key_exists('cancelled_at', $kept) ? $kept['cancelled_at']->toDateTimeString() : null,
                'candidate_id' => (int) $interview->applicant_id,
                'candidate_status' => $outcome['application']?->status,
                'candidate_moved_back' => (bool) $outcome['moved_back'],
            ],
        ], 200);
    }

    /**
     * Why this interview cannot be cancelled, in plain words, or null when it can. Only an interview that is Scheduled and has not started is cancellable; the words say which of the
     * other cases it is, because a Completed interview, one already cancelled and one that has begun need different answers from HR.
     */
    private function cancelRefusal(object $interview, int $tenant): ?string
    {
        $status = strtolower(trim((string) $interview->status));

        if ($status === 'cancelled') {
            return 'This interview is already cancelled.';
        }

        if ($status === 'completed') {
            return 'A completed interview cannot be cancelled.';
        }

        if (!in_array($status, self::ON_THE_CALENDAR, true)) {
            return 'Only a scheduled interview can be cancelled.';
        }

        if ($this->interviewHasStarted($interview, $tenant)) {
            return 'This interview has already started or passed, so it cannot be cancelled.';
        }

        return null;
    }

    /**
     * Has the interview's date and time come? Asked of InterviewClock, which reads the typed date and time in the ORGANISATION's own clock. This compared the typed time with `now()`, which is
     * UTC, so for an Indian organisation an interview at 10:00 was "started" at 04:30 in the morning, and one at 03:00 could still be cancelled five and a half hours after it began.
     * With no time the whole day is still ahead until it is over; a time that cannot be read is treated as no time; a date that cannot be read (or no date at all) is "not started": nothing
     * says otherwise.
     */
    private function interviewHasStarted(object $interview, int $tenant): bool
    {
        return InterviewClock::hasStarted($interview, $tenant);
    }

    /**
     * `Cancelled` has ONE way in (cancel(): it asks for a reason, puts the candidate back and has its own audit line) and none out (a cancelled interview is over: scheduling again is a new
     * interview, which also moves the candidate to Interview Scheduled by itself). The generic edits accept the word, so a form that sends the status of a cancelled interview back is not told
     * "invalid", but they neither set it nor change it. Every other field of a cancelled interview stays as editable as before.
     */
    private function cancelledEditRefusal(object $interview, string $newStatus): ?string
    {
        $isCancelled = strcasecmp(trim((string) $interview->status), 'Cancelled') === 0;
        $becomesCancelled = strcasecmp(trim($newStatus), 'Cancelled') === 0;

        if ($isCancelled && !$becomesCancelled) {
            return 'This interview was cancelled and cannot be scheduled again. Schedule a new interview instead.';
        }

        if (!$isCancelled && $becomesCancelled) {
            return 'To cancel an interview use "Cancel interview": it asks for a reason.';
        }

        return null;
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        //
    }

    /**
     * The three fields wave 2 adds to an interview, as the form sends them: how it is held (`mode`), where to join (`meeting_link`, an http or https address) and what the panel is told
     * (`instructions`, shown to interviewers; `additional_notes` stays HR's own). The rules are the same on a host that has not run the migration (a bad value is refused everywhere); only
     * SAVING them waits for the columns (setMeeting).
     *
     * @return array<string, string>
     */
    private function meetingRules(): array
    {
        return [
            'mode' => 'nullable|string|in:in_person,video,phone',
            'meeting_link' => ['nullable', 'string', 'max:500', 'regex:#^\s*https?://\S+\s*$#i'],
            'instructions' => 'nullable|string|max:4000',
        ];
    }

    /** @return array<string, string> */
    private function meetingMessages(): array
    {
        return [
            'mode.in' => 'Choose how the interview is held: in person, by video or by phone.',
            'meeting_link.regex' => 'The meeting link must be a web address that starts with http:// or https://.',
            'meeting_link.max' => 'The meeting link can be at most 500 characters.',
            'instructions.max' => 'The instructions for the panel can be at most 4000 characters.',
        ];
    }

    /**
     * Put the three fields on the interview, each only on a host that has its column (RecordSchema, never Schema::hasColumn: live is MariaDB 10.1). A field the request does not carry is
     * left as it is on an edit, and null on a new interview; one that is sent empty clears it.
     */
    private function setMeeting(talent_interviewschedules $interview, Request $request, bool $creating): void
    {
        foreach (InterviewRoster::OPTIONAL_COLUMNS as $column) {
            if (! RecordSchema::hasColumn('talent_interview_schedules', $column)) {
                continue;
            }

            if ($request->exists($column)) {
                $value = $request->input($column);
                $interview->{$column} = is_string($value) && trim($value) !== '' ? trim($value) : null;
            } elseif ($creating) {
                $interview->{$column} = null;
            }
        }
    }

    private const PANEL_GENERAL = 'Every interviewer must be a current person of this organisation.';

    /**
     * Why this panel cannot be saved, in the words the screen shows, or null when it can. `interviewer_id` was only required to be an array and was stored as typed, so a person of
     * another organisation, a deleted one or an id that is nobody could be put on a panel. Every entry must be a whole number or a string of digits (what is stored is what was checked: no
     * true, no 1.5, no " 2 "); an entry that is not a person number, or is 0 or negative, is refused with the general sentence. Every number must be somebody of THIS organisation who is
     * not deleted; the ones that are not are NAMED: "Name (#12)" for a person of this organisation who has been deleted, "person #12" for an id that is nobody or belongs to another
     * organisation (a name is never read from another organisation). (The form has already insisted on at least one entry.)
     *
     * `$alreadyOnIt` is the interviewers the interview being edited ALREADY has (its stored list): only the ones that are NEW are asked about. The form sends the chosen panel's stored
     * list with every edit, so an interview whose panel names somebody who has since left could not be edited at all, whatever field was changed; an unchanged list passes, taking
     * the person off the list passes, adding a departed or foreign person is refused. A new interview has no stored list.
     *
     * @param  list<int>  $alreadyOnIt
     */
    private function panelRefusal(mixed $interviewers, int $tenant, array $alreadyOnIt = []): ?string
    {
        $wanted = [];   // the person numbers asked for, in the order given, once each
        foreach (is_array($interviewers) ? $interviewers : [] as $entry) {
            if (!is_int($entry) && !(is_string($entry) && ctype_digit($entry))) {
                return self::PANEL_GENERAL;
            }
            $wanted[(int) $entry] = true;
        }

        $new = array_values(array_diff(array_keys($wanted), $alreadyOnIt));

        if ($new === []) {
            return null;
        }

        if (min($new) < 1) {
            return self::PANEL_GENERAL;
        }

        $here = DB::table('tbluser')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $new)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $missing = array_values(array_diff($new, $here));

        if ($missing === []) {
            return null;
        }

        $departed = DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', $missing)->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $people = array_map(function (int $id) use ($departed) {
            $person = $departed->get($id);
            $name = $person ? trim(trim((string) $person->first_name) . ' ' . trim((string) $person->last_name)) : '';

            return $name !== '' ? $name . ' (#' . $id . ')' : 'person #' . $id;
        }, $missing);

        return 'These interviewers are no longer in your organisation: ' . implode(', ', $people) . '. Remove them from the panel or the list.';
    }

    /**
     * The interviewers an interview already has, as person numbers: the ONE parser of the column (App\Services\Talent\InterviewRoster::parse), which reads a JSON list of numbers or of digit
     * strings, a JSON string, comma text and a lone number, and leaves out what is not a whole positive number. (This was a private copy that read the RAW column and, for a JSON string such as
     * `"12,15"`, split the text with its quotes still on, so the panel read as empty; it also took `12.5` for 12.)
     *
     * @return list<int>
     */
    private function interviewersOf(talent_interviewschedules $interview): array
    {
        return InterviewRoster::parse($interview->getRawOriginal('interviewer_id'));
    }

    /**
     * Putting an interview on the calendar (status Scheduled) for a candidate who has been rejected. Refused when the interview is created, and here when it is moved onto a
     * rejected candidate or edited to stay on the calendar. Closing an interview out (Completed, Rejected ...) is not scheduling: the interviews of a rejected candidate must stay
     * clearable.
     */
    private function schedulesRejectedCandidate(mixed $applicantId, string $status): bool
    {
        if (!in_array(strtolower(trim($status)), ['scheduled', 'active'], true)) {
            return false;
        }

        // the candidate was found inside the caller's organisation by the caller of this method (the interview's own, or the one it is being moved to)
        $current = DB::table('talent_job_applications')->where('id', $applicantId)->value('status');

        return strcasecmp((string) $current, 'Rejected') === 0;
    }

    /**
     * Get candidate details for frontend.
     */
    public function getInterviewDetails(Request $request)
    {
        try {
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
            } else {
                $sub_institute_id = $this->apiTenantId($request) ?? null;
            }

            // Fetch candidate details from database
            $candidates = DB::table('talent_job_applications as tja')
                ->leftJoin('talent_interview_schedules as tis', function($join){
                    // The candidate's latest round that is still a round: a Cancelled interview is not one (finish run of 24 Dec 2026, D2), or a candidate whose newest round was cancelled would
                    // drop out of this list although an earlier round of theirs is still Scheduled.
                    $join->on('tja.id','=','tis.applicant_id')
                         ->whereRaw("tis.round_no = (SELECT MAX(round_no) FROM talent_interview_schedules WHERE applicant_id = tja.id AND (status IS NULL OR status <> 'Cancelled'))");
                })
                ->leftJoin('talent_job_postings as tjp', 'tja.job_id', '=', 'tjp.id')
                ->leftJoin('talent_interview_panel as tip', 'tis.panel_id', '=', 'tip.id')
                ->select(
                    'tja.id as candidate_id',
                    DB::raw("CONCAT_WS(' ', tja.first_name, tja.middle_name, tja.last_name) AS candidate_name"),
                    'tja.email',
                    'tjp.id as position_id',
                    'tjp.title as position',
                    'tja.status',
                    'tis.status as stage',
                    'tja.applied_date',
                    DB::raw("CONCAT(tis.interview_date,' ',tis.time) AS next_interview"),
                    'tis.rating as score',
                    'tis.panel_id',
                    'tis.id as scheduled_id',
                    'tip.panel_name',
                    'tis.location',
                    'tis.duration'
                )
                ->where('tja.sub_institute_id', $sub_institute_id)
                ->where('tis.status', 'Scheduled')
                ->where('tja.status', '!=', 'Hired')
                ->get();

            return response()->json([
                'message' => 'Candidate details fetched successfully',
                'data' => $candidates
            ], 200);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
     public function candidatepipeline(Request $request)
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

                // Define the pipeline stages. The three that are a STATUS take it from Hiring stages, spelled as it is stored: this list held the lowercase words `applied`, `under_review` and
                // `phone_screening`, which no application has ever been given (the stored values are those of talent_jobapplicationcontroller::STATUSES), so those stages read nothing.
                $stages = [
                    'Application Review' => ['status' => HiringStages::statusesOf('applied')],
                    'Phone Screening' => ['status' => HiringStages::statusesOf('screened')],
                    'Technical Interview' => ['round' => 'technical'],
                    'Final Interview' => ['round' => 'final'],
                    'Offer Extended' => ['status' => HiringStages::statusesOf('offer')],
                ];

                $data = [];
                $totalApplications = DB::table('talent_job_applications')
                    ->where('sub_institute_id', $sub_institute_id)
                    ->whereNull('deleted_at')
                    ->count();

                foreach ($stages as $label => $criteria) {
                    $query = DB::table('talent_job_applications as ja')
                        ->where('ja.sub_institute_id', $sub_institute_id)
                        ->whereNull('ja.deleted_at');

                    if (isset($criteria['status'])) {
                        $query->whereIn('ja.status', $criteria['status']);
                    } elseif (isset($criteria['round'])) {
                        $query->join('talent_interview_schedules as tis', 'ja.id', '=', 'tis.applicant_id')
                              ->where('tis.round_no', $criteria['round'])
                              ->where('tis.status', 'scheduled');
                    }

                    $count = $query->count();

                    // Calculate trend (compare with previous week)
                    $previousQuery = clone $query;
                    $previousCount = $previousQuery->where('ja.created_at', '<', now()->subDays(7))->count();
                    $change = $previousCount > 0 ? (($count - $previousCount) / $previousCount) * 100 : 0;

                    $data[] = [
                        'stage' => $label,
                        'count' => $count,
                        'change' => ($change > 0 ? '+' : '') . round($change, 1) . '%',
                    ];
                }

                // Calculate conversion rate (hired / total applications)
                $hiredCount = DB::table('talent_job_applications')
                    ->where('sub_institute_id', $sub_institute_id)
                    ->where('status', 'hired')
                    ->whereNull('deleted_at')
                    ->count();
                $conversionRate = $totalApplications > 0 ? round(($hiredCount / $totalApplications) * 100, 1) . '%' : '0%';

                // Calculate average time to hire
                $avgTimeToHire = DB::select("
                    SELECT AVG(DATEDIFF(ja.updated_at, ja.created_at)) as avg_days
                    FROM talent_job_applications ja
                    WHERE ja.sub_institute_id = ? AND ja.status = 'hired' AND ja.updated_at IS NOT NULL
                ", [$sub_institute_id]);

                $averageTimeToHire = $avgTimeToHire[0]->avg_days ? round($avgTimeToHire[0]->avg_days) . ' days' : 'N/A';

                return response()->json([
                    'message' => 'Candidate pipeline fetched successfully',
                    'data' => [
                        'pipeline' => $data,
                        'conversion_rate' => $conversionRate,
                        'average_time_to_hire' => $averageTimeToHire
                    ]
                ], 200);
            }

            return response()->json(['message' => 'Invalid type'], 400);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

}
