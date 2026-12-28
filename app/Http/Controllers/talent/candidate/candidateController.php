<?php

namespace App\Http\Controllers\talent\candidate;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use App\Models\talent\talent_interviewschedules;
use App\Models\talent\talent_jobapplication;
use App\Services\Talent\CandidateConsent;

class candidateController extends Controller
{
    use ResolvesApiIdentity;

    public function getCandidate(Request $request)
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
        $sub_institute_id = $this->apiTenantId($request); // Get institute wise data

        // D7 (finish run, 24 Dec 2026): `?consent=not_recorded|recorded` keeps only the candidates whose consent to keep their details is (not) on file. READ ONLY: nothing is written, defaulted or sent.
        $consentFilter = $request->input('consent');
        if (! CandidateConsent::validFilter($consentFilter)) {
            return response()->json(['status' => false, 'message' => 'consent must be one of: ' . implode(', ', CandidateConsent::FILTERS) . '.'], 422);
        }

        $data = DB::table('talent_job_applications as tja')
            ->leftJoin('talent_interview_schedules as tis', function($join){
                // The latest round that was NOT cancelled (finish run of 24 Dec 2026, D2): a cancelled round did not take place, so it is neither the candidate's stage nor their next interview.
                $join->on('tja.id','=','tis.applicant_id')
                     ->whereRaw("tis.round_no = (SELECT MAX(x.round_no) FROM talent_interview_schedules x WHERE x.applicant_id = tja.id AND (x.status IS NULL OR x.status <> 'Cancelled'))")
                     ->whereRaw("(tis.status IS NULL OR tis.status <> 'Cancelled')");
            })
            ->leftJoin('talent_job_postings as tjp', 'tja.job_id', '=', 'tjp.id')
            ->leftJoin('talent_interview_panel as tip', 'tis.panel_id', '=', 'tip.id')
            ->select(
                // Candidate ID
                'tja.id as candidate_id',

                // Candidate Name
                DB::raw("CONCAT(tja.first_name,' ',tja.last_name,' ',tja.email) AS candidate_name"),

                // Position ID
                'tjp.id as position_id',

                // Position / Job Title
                'tjp.title as position',

                // Status
                'tja.status',

                // Stage from Interview Schedules
                'tis.status as stage',

                // Applied Date
                'tja.applied_date',

                // Next Interview
                DB::raw("CONCAT(tis.interview_date,' ',tis.time) AS next_interview"),

                // Score / Rating
                'tis.rating as score',

                // Panel ID
                'tis.panel_id',

                // Panel Name
                'tip.panel_name'
            )
            ->where('tja.sub_institute_id', $sub_institute_id)
            ->get();

        // Consent, per row (`consent_status`) and in the summary. The summary counts EVERY row of the list, before the consent filter, so the figures do not move when the filter is switched.
        $consent = app(CandidateConsent::class);
        $consentByApplication = $consent->forApplications((int) $sub_institute_id, $data->pluck('candidate_id')->all());
        $summary = $consent->summary($consentByApplication);
        foreach ($data as $row) {
            $row->consent_status = $consentByApplication[(int) $row->candidate_id]['status'] ?? CandidateConsent::NOT_RECORDED;
        }
        if ($consentFilter !== null && $consentFilter !== '') {
            $data = $data->filter(fn ($row) => $row->consent_status === $consentFilter)->values();
        }

        return response()->json([
            'status' => true,
            'message' => 'Candidate List',
            'data' => $data,
            'summary' => $summary,
        ], 200);
    }


}
