<?php

namespace App\Http\Controllers\Api\Mobility;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Models\Mobility\MobilityApplication;
use App\Models\Mobility\MobilityJob;
use App\Http\Controllers\Api\Mobility\Concerns\ResolvesMobilityContext;
use App\Support\SubjectAuthority;

class MobilityApplicationController extends Controller
{
    use ResolvesMobilityContext;

    public function index(Request $request)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $paging = $this->mobilityPaging($request, 10);

        $query = MobilityApplication::with('job')
            ->where('sub_institute_id', $subInstituteId);

        // S10 - an employee sees their own moves, not the organisation's.
        // Not narrowed at all for an elevated caller. See
        // ResolvesMobilityContext::scopeMobilityToSelf().
        $this->scopeMobilityToSelf($query, $context);

        if ($jobId = $request->input('job_posting_id')) {
            $query->where('job_posting_id', $jobId);
        }

        if ($status = $request->input('status')) {
            if (strtolower($status) !== 'all') {
                $query->where('status', $status);
            }
        }

        $total = $query->count();
        $items = $query->orderBy('applied_on', 'desc')
            ->offset(($paging['page'] - 1) * $paging['per_page'])
            ->limit($paging['per_page'])
            ->get();

        // Load applicant details from directory
        $userIds = $items->pluck('user_id')->all();
        $directory = $this->mobilityDirectory($subInstituteId, $userIds);

        foreach ($items as $item) {
            $item->applicant = $directory[$item->user_id] ?? null;
        }

        return $this->mobilityResponse($items, 'Success', 200, [
            'total' => $total,
            'page' => $paging['page'],
            'per_page' => $paging['per_page'],
        ]);
    }

    public function store(Request $request)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $actorId = $context['user_id'];

        $validator = Validator::make($request->all(), [
            'job_posting_id' => 'required|integer',
            'user_id' => 'nullable|integer',
            'remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $jobId = $request->input('job_posting_id');
        $job = MobilityJob::where('sub_institute_id', $subInstituteId)->find($jobId);
        if (!$job) {
            return $this->mobilityError('Job posting not found', 404);
        }

        if (strcasecmp((string) $job->status, 'Open') !== 0) {
            return $this->mobilityError('Applications are closed for this job posting', 422);
        }

        if ($job->deadline && now()->toDateString() > substr((string) $job->deadline, 0, 10)) {
            return $this->mobilityError('The application deadline has passed', 422);
        }

        // A normal employee may apply only for themselves. The people who MAINTAIN employee records (administrator, hr_manager, hr_executive) may file
        // an application on behalf of a selected employee from the management surface; the request body never grants anybody else a way to attribute an
        // application to somebody else. RECORD_OWNERS, not HR_ELEVATED: that wider tier adds executive and auditor, which exist to read the organisation
        // and "change nothing" (SubjectAuthority). This route used to sit behind profile:admin,hr, so the wider tier was a widening, not a restatement.
        $userId = SubjectAuthority::userSatisfies((int) $actorId, SubjectAuthority::RECORD_OWNERS)
            ? ($request->input('user_id') ?: $actorId)
            : $actorId;
        if (!$userId) {
            return $this->mobilityError('User ID is required', 400);
        }

        // Check if already applied
        $exists = MobilityApplication::where('sub_institute_id', $subInstituteId)
            ->where('job_posting_id', $jobId)
            ->where('user_id', $userId)
            ->exists();

        if ($exists) {
            return $this->mobilityError('You have already applied for this job', 400);
        }

        $app = MobilityApplication::create([
            'sub_institute_id' => $subInstituteId,
            'job_posting_id' => $jobId,
            'user_id' => $userId,
            'applied_on' => now()->toDateString(),
            'status' => 'Applied',
            'remarks' => $request->input('remarks'),
            'created_by' => $actorId,
        ]);

        return $this->mobilityResponse($app, 'Application submitted successfully', 201);
    }

    public function update(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $app = MobilityApplication::where('sub_institute_id', $context['sub_institute_id'])
            ->find($id);

        if (!$app) {
            return $this->mobilityError('Application not found', 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|string|in:Applied,Screening,Interviewing,Offered,Rejected,Closed',
            'remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $app->update([
            'status' => $request->input('status'),
            'remarks' => $request->input('remarks'),
            'updated_by' => $context['user_id'],
        ]);

        return $this->mobilityResponse($app, 'Application status updated successfully');
    }
}
