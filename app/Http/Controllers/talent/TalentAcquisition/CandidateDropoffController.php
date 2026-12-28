<?php

namespace App\Http\Controllers\talent\TalentAcquisition;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Services\Talent\HiringStages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CandidateDropoffController extends Controller
{
    use ResolvesApiIdentity;

    private function maskSensitiveData(array $data): array
    {
        $masked = $data;
        $sensitiveFields = ['token', 'password', 'secret'];

        foreach ($sensitiveFields as $field) {
            if (isset($masked[$field])) {
                $masked[$field] = '***MASKED***';
            }
        }

        return $masked;
    }

    public function getDropoff(Request $request)
    {
        try {
            $identity = $this->resolveApiIdentity($request);
            if (!is_array($identity)) {
                return $identity;
            }

            // Log request safely (payload masked)
            \Illuminate\Support\Facades\Log::info('Talent Acquisition Dropoff request', [
                'payload' => $this->maskSensitiveData($request->all()),
            ]);

            $subInstituteId = $identity['sub_institute_id'];
            $departmentId = $request->input('department_id');
            $experience = $request->input('experience');

            // One count for each STORED status, filtered by sub_institute_id and optionally department_id and experience. Which stage a status is in, and what the stage is called, is not decided
            // here: it is HiringStages' (Master Setup > Hiring stages), the same answer the Recruitment board and the dashboards use.
            $counts = DB::table('talent_job_applications as a')
                ->join('talent_job_postings as jp', 'a.job_id', '=', 'jp.id')
                ->select('a.status', DB::raw('COUNT(*) as total'))
                ->where('a.sub_institute_id', $subInstituteId)
                ->whereNull('a.deleted_at')
                ->whereNull('jp.deleted_at')
                ->whereIn('a.status', array_keys(HiringStages::STATUS_STAGE))
                ->when($departmentId, function ($query) use ($departmentId) {
                    return $query->where('jp.department_id', $departmentId);
                })
                ->when($experience, function ($query) use ($experience) {
                    return $query->where('a.experience', 'like', '%' . $experience . '%');
                })
                ->groupBy('a.status')
                ->get();

            $perStage = array_fill_keys(HiringStages::STAGES, 0);
            foreach ($counts as $row) {
                $perStage[HiringStages::stageOf($row->status)] += (int) $row->total;
            }

            // Every stage is present, even with 0 counts, in the fixed order, under the organisation's own word for it
            $words = app(HiringStages::class)->labels((int) $subInstituteId);
            $stageData = [];
            foreach (HiringStages::STAGES as $stage) {
                $stageData[] = [
                    'stage' => $words[$stage],
                    'voluntary' => 0,
                    'involuntary' => $perStage[$stage],
                ];
            }

            return response()->json([
                'status' => true,
                'data' => $stageData,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to load drop-off data',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getFunnelData(Request $request)
    {
        try {
            $identity = $this->resolveApiIdentity($request);
            if (!is_array($identity)) {
                return $identity;
            }

            // Log request safely (payload masked)
            \Illuminate\Support\Facades\Log::info('Talent Acquisition Funnel request', [
                'payload' => $this->maskSensitiveData($request->all()),
            ]);

            $subInstituteId = $identity['sub_institute_id'];
            $departmentId = $request->input('department_id');
            $experience = $request->input('experience');

            // Build base query with joins to get department filtering
            // an application that was deleted, or whose requisition was, is not a candidate any more
            $baseQuery = DB::table('talent_job_applications as a')
                ->join('talent_job_postings as jp', 'a.job_id', '=', 'jp.id')
                ->where('a.sub_institute_id', $subInstituteId)
                ->whereNull('a.deleted_at')
                ->whereNull('jp.deleted_at');

            // Apply department filter if provided
            if ($departmentId) {
                $baseQuery->where('jp.department_id', $departmentId);
            }

            // Apply experience filter if provided
            if ($experience) {
                $baseQuery->where('a.experience', 'like', '%' . $experience . '%');
            }

            // Query counts from talent_job_applications table with department filter
            $applications = (clone $baseQuery)->count();

            $shortlisted = (clone $baseQuery)
                ->where('a.status', 'Shortlisted')
                ->count();

            $interviewed = (clone $baseQuery)
                ->whereIn('a.status', ['Assessment', 'Interview Scheduled', 'Completed'])
                ->count();

            $offers = (clone $baseQuery)
                ->where('a.status', 'Offered')
                ->count();

            $hired = (clone $baseQuery)
                ->where('a.status', 'Hired')
                ->count();

            // Build funnel response
            $funnel = [
                ['name' => 'Applications', 'value' => $applications],
                ['name' => 'Shortlisted', 'value' => $shortlisted],
                ['name' => 'Interviewed', 'value' => $interviewed],
                ['name' => 'Offers', 'value' => $offers],
                ['name' => 'Hired', 'value' => $hired],
            ];

            return response()->json([
                'success' => true,
                'data' => $funnel,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Server error while fetching recruitment funnel.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getRequisitions(Request $request)
    {
        try {
            $identity = $this->resolveApiIdentity($request);
            if (!is_array($identity)) {
                return $identity;
            }

            // Log request safely (payload masked)
            \Illuminate\Support\Facades\Log::info('Talent Acquisition Requisitions request', [
                'payload' => $this->maskSensitiveData($request->all()),
            ]);

            $subInstituteId = $identity['sub_institute_id'];

            // ---------------------------------------
            // 1. READ QUERY PARAMETERS
            // ---------------------------------------
            $page = $request->get('page', 1);
            $limit = $request->get('limit', 10);

            $department = $request->get('department', 'all-dept');
            $location = $request->get('location', 'all-loc');
            // The recruitment screen does not expose a time-period filter. Do
            // not silently hide older open requisitions from its list; callers
            // that need a bounded report can still request weekly/monthly/
            // quarterly explicitly.
            $timePeriod = $request->get('timePeriod', 'all');
            $jobLevel = $request->get('jobLevel', 'all-level');
            $diversity = $request->get('diversity', 'all-gender');
            $status = $request->get('status', 'active');
            $experience = $request->get('experience', null);

            $sortBy = $request->get('sortBy', 'age');   // age | title | interviewed | offers | hires
            $order = $request->get('order', 'desc');   // asc | desc

            // ---------------------------------------
            // 2. BUILD BASE QUERY
            // ---------------------------------------
            $query = DB::table('talent_job_postings as r')
                ->selectRaw('
                    r.id,
                    r.title,
                    r.positions,
                    r.created_by,
                    r.created_at,
                    d.department as department,
                    r.location,
                    r.priority_level as job_level,
                    r.status,
                    DATEDIFF(CURDATE(), r.created_at) AS age,
                    COUNT(DISTINCT i.id) AS interviewed,
                    COUNT(DISTINCT o.id) AS offers,
                    COUNT(DISTINCT h.id) AS hires
                ')
                ->leftJoin('hrms_departments as d', 'r.department_id', '=', 'd.id')
                // What a deleted requisition took with it is not counted: its interviews and applications carry their own deleted_at, and an offer keeps its row (talent_offers has no
                // deleted_at), so an offer made to an application that was deleted is the one that is left out.
                ->leftJoin('talent_interview_schedules as i', function ($join) {
                    $join->on('i.job_id', '=', 'r.id')->whereNull('i.deleted_at')->where(fn ($q) => $q->whereNull('i.status')->orWhere('i.status', '!=', 'Cancelled'));
                })
                ->leftJoin('talent_offers as o', function ($join) {
                    $join->on('o.job_id', '=', 'r.id')
                        ->whereNotExists(function ($query) {
                            $query->select(DB::raw(1))->from('talent_job_applications as deleted_application')
                                ->whereColumn('deleted_application.id', 'o.application_id')
                                ->whereNotNull('deleted_application.deleted_at');
                        });
                })
                ->leftJoin('talent_job_applications as h', function ($join) {
                    $join->on('h.job_id', '=', 'r.id')
                        ->where('h.status', '=', 'Hired')
                        ->whereNull('h.deleted_at');
                })
                ->where('r.sub_institute_id', $subInstituteId)
                ->whereNull('r.deleted_at')
                ->groupBy('r.id', 'r.positions', 'r.created_by', 'r.created_at', 'd.department', 'r.title', 'r.location', 'r.priority_level', 'r.status');

            // ---------------------------------------
            // 3. APPLY FILTERS
            // ---------------------------------------

            if ($department !== 'all-dept') {
                $query->where('d.department', $department);
            }

            if ($location !== 'all-loc') {
                $query->where('r.location', $location);
            }

            if ($jobLevel !== 'all-level') {
                $query->where('r.priority_level', $jobLevel);
            }

            if (!$request->has('status')) {
                /*
                 * ROUND 5. A requisition AWAITING approval is exactly what
                 * this tab exists to surface, not something to hide behind
                 * the implicit 'active' default — the frontend never sends
                 * a status param, so 'Requested' rows would otherwise be
                 * invisible on the one screen meant to show them. A caller
                 * that explicitly asks for ?status=active (or any other
                 * value) still gets an exact match, unchanged.
                 */
                $query->whereIn('r.status', ['Active', 'Requested']);
            } elseif ($status !== 'all') {
                $query->where('r.status', ucfirst($status)); // Active / Closed / Draft / Inactive / Requested
            }

            if ($experience) {
                $query->where('r.experience', 'like', '%' . $experience . '%');
            }

            // Time period filtering (last 30 days, last 7 days, etc.)
            if ($timePeriod === 'weekly') {
                $query->where('r.created_at', '>=', now()->subDays(7));
            }
            if ($timePeriod === 'monthly') {
                $query->where('r.created_at', '>=', now()->subDays(30));
            }
            if ($timePeriod === 'quarterly') {
                $query->where('r.created_at', '>=', now()->subDays(90));
            }

            // Diversity filter (gender) - commented out as gender field may not exist in talent_job_applications
            // if ($diversity !== 'all-gender') {
            //     $query->leftJoin('talent_job_applications as c', 'c.job_id', '=', 'r.id')
            //           ->where('c.gender', $diversity);
            // }

            // ---------------------------------------
            // 4. APPLY SORTING
            // ---------------------------------------
            $allowedSort = [
                'age' => 'age',
                'title' => 'r.title',
                'interviewed' => 'interviewed',
                'offers' => 'offers',
                'hires' => 'hires',
            ];

            $sortColumn = $allowedSort[$sortBy] ?? 'age';

            // ---------------------------------------
            // 5. PAGINATION
            // ---------------------------------------
            $offset = ($page - 1) * $limit;

            // The listing is grouped because its interview/offer/hire counts
            // are aggregates. Counting that grouped builder directly can
            // return a per-group aggregate instead of one pagination total;
            // count the grouped result as a derived table instead.
            $total = DB::query()
                ->fromSub(clone $query, 'requisitions')
                ->count();

            $query->orderBy($sortColumn, $order);

            $records = $query
                ->offset($offset)
                ->limit($limit)
                ->get();

            /*
             * ROUND 5 FOLLOW-UP. Same read-side addition as every other
             * decision endpoint this and last round — surface the chain a
             * 'Requested' requisition is actually waiting on, so the
             * frontend can offer the real decision endpoint instead of
             * leaving it with no visible way forward. `null` for every row
             * with no active chain.
             */
            $requisitionWorkflow = app(\App\Services\Talent\RequisitionApprovalWorkflow::class);
            foreach ($records as $record) {
                $record->approval = null;
                if (strcasecmp((string) $record->status, 'Requested') !== 0) {
                    continue;
                }
                $steps = $requisitionWorkflow->stepsFor((int) $record->id);
                if ($steps === []) {
                    continue;
                }
                $current = $requisitionWorkflow->currentStep((int) $record->id);
                $record->approval = [
                    'pending' => $current !== null,
                    'step_name' => $current['step_name'] ?? null,
                    'approver_role' => $current['approver_role'] ?? null,
                    'step' => $current['step_order'] ?? null,
                    'of' => count($steps),
                ];
            }

            return response()->json([
                'success' => true,
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'data' => $records,
            ]);

        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch requisitions',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
