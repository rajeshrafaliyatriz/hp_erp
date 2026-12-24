<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\Validator;
use App\Models\talent\talent_interviewschedules;
use App\Models\talent\talent_jobposting;
use App\Services\Talent\HiringStages;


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
            'location'          => 'nullable|string|max:255',
            'interviewer_id'    => 'required|array',
            'status'            => 'required|in:Scheduled,Completed,Under Review,Pending Review,Rejected,Selected,Accepted,active',
            'rating'            => 'nullable|string|max:255',
            'feedback'          => 'nullable|string|max:100',
            'additional_notes'  => 'nullable|string|max:1000',
            'sub_institute_id'  => 'required|integer',
            'user_id'           => 'required|integer',
            'panel_id'          => 'nullable|integer|exists:talent_interview_panel,id'
        ], [
            'interview_date.after_or_equal' => 'Previous date is not allowed. Please select today or a future date.'
        ]);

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

            if ($objtalent->save()) {
                // Scheduling is what moves the candidate to Interview Scheduled (forward only).
                $candidate->advanceTo('Interview Scheduled');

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
                'location'          => 'nullable|string|max:255',
                'interviewer_id'    => 'required|array',
                'status' => 'required|in:Scheduled,Completed,Under Review,Pending Review,Rejected,Selected,Accepted,active',
                'rating'            => 'nullable|string|max:255',
                'feedback'          => 'nullable|string|max:100',
                'additional_notes'  => 'nullable|string|max:1000',
                'sub_institute_id'  => 'required|integer',
                'user_id'           => 'required|integer',
                'panel_id'          => 'nullable|integer|exists:talent_interview_panel,id'
                ]);
    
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
    
                // 🎯 Dynamic Status Validation
                $allowedStatuses = [
                    'Scheduled',
                    'Completed',
                    'Under Review',
                    'Pending Review',
                    'Rejected',
                    'Selected',
                    'Accepted',
                    'active'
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
                'location'          => 'nullable|string|max:255',
                'interviewer_id'    => 'required|array',
                'status'            => 'required|in:Scheduled,Completed,Under Review,Pending Review,Rejected,Selected,Accepted,active',
                'rating'            => 'nullable|string|max:255',
                'feedback'          => 'nullable|string|max:100',
                'additional_notes'  => 'nullable|string|max:1000',
                'sub_institute_id'  => 'required|integer',
                'user_id'           => 'required|integer',
                'panel_id'          => 'nullable|integer|exists:talent_interview_panel,id'
                ]);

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

                // 🎯 Dynamic Status Validation
                $allowedStatuses = [
                    'Scheduled',
                    'Completed',
                    'Under Review',
                    'Pending Review',
                    'Rejected',
                    'Selected',
                    'Accepted',
                    'active'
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
    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        //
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
     * The interviewers an interview already has, as person numbers. The column holds a JSON list (of numbers, or of digit strings on rows an older form wrote) or, on the oldest rows,
     * comma text; what cannot be read as a number is left out.
     *
     * @return list<int>
     */
    private function interviewersOf(talent_interviewschedules $interview): array
    {
        $raw = $interview->getRawOriginal('interviewer_id');

        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        $entries = is_array($decoded) ? $decoded : explode(',', $raw);

        return array_values(array_map('intval', array_filter($entries, fn ($entry) => is_int($entry) || (is_string($entry) && is_numeric($entry)))));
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
                    $join->on('tja.id','=','tis.applicant_id')
                         ->whereRaw('tis.round_no = (SELECT MAX(round_no) FROM talent_interview_schedules WHERE applicant_id = tja.id)');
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
