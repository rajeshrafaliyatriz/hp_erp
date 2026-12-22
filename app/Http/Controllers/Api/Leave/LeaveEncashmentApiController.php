<?php

namespace App\Http\Controllers\Api\Leave;

use App\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveAuthority;
use App\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveContext;
use App\Http\Controllers\Controller;
use App\Services\Leave\Policy\LeaveEncashmentEngine;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Cashing in leave days: `/api/leave/encashments` (Master Setup, Track 5B, 22 Dec 2026).
 *
 * The same token, organisation and leave-rights model as `/api/leave/requests`: the token's owner is the caller and the organisation (nothing the caller typed), the leave roles'
 * `approve_leave` right and scope decide who may decide, and nobody decides their own request. A request is always for the CALLER's own days: there is no employee id to send, so there is
 * no one else's days to ask about. A request or person of another organisation, or outside the caller's scope, is "not found", never "forbidden".
 *
 *   GET  /options              what the caller may cash in today (and why nothing, in words)
 *   GET  /                     the caller's own requests; an approver also sees the people in their leave scope
 *   POST /                     ask to cash in `days` of `leave_type_id` (`reason` is optional)
 *   POST /{id}/decision        `status` approved|rejected, `comment` optional
 *   POST /{id}/cancel          the caller's own waiting request
 *
 * The rules and the writes are `LeaveEncashmentEngine`; the money is `LeaveEncashmentPayroll`. This class only checks who is asking and shapes the answer. A database error is never shown to
 * a caller (a `QueryException` is a `RuntimeException`, and the platform's handler would hand a person the SQL and the table names).
 */
class LeaveEncashmentApiController extends Controller
{
    use ResolvesLeaveContext;
    use ResolvesLeaveAuthority;

    private const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    private ?LeaveEncashmentEngine $engine = null;

    private function engine(): LeaveEncashmentEngine
    {
        return $this->engine ??= new LeaveEncashmentEngine();
    }

    /** GET /api/leave/encashments/options */
    public function options(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request): JsonResponse {
            $context = $this->leaveContext($request);
            if (! is_array($context)) {
                return $context;
            }

            return response()->json(['status' => 1, 'data' => $this->engine()->options((int) $context['sub_institute_id'], (int) $context['user_id'])]);
        });
    }

    /** GET /api/leave/encashments */
    public function index(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request): JsonResponse {
            $context = $this->leaveContext($request);
            if (! is_array($context)) {
                return $context;
            }
            $tenant = (int) $context['sub_institute_id'];

            $perPage = min(max((int) $request->input('per_page', 20), 1), 200);
            $page = max((int) $request->input('page', 1), 1);

            $query = $this->rowsQuery($tenant);
            if ($this->leaveCan($context, 'approve_leave')) {
                $this->applyLeaveScope($query, $context, 'e.user_id');   // themselves and the people of their leave scope
            } else {
                $query->where('e.user_id', (int) $context['user_id']);
            }

            $statuses = array_values(array_intersect($this->filterList($request->input('status')), self::STATUSES));
            if ($statuses !== []) {
                $query->whereIn('e.status', $statuses);
            }

            $total = (clone $query)->count('e.id');
            $rows = $query->orderByDesc('e.created_at')->orderByDesc('e.id')->forPage($page, $perPage)->get()->map(fn ($row): array => $this->transform($row))->all();

            return response()->json([
                'status' => 1,
                'data' => $rows,
                'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => (int) max(ceil($total / $perPage), 1)],
            ]);
        });
    }

    /** POST /api/leave/encashments */
    public function store(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request): JsonResponse {
            $context = $this->leaveContext($request);
            if (! is_array($context)) {
                return $context;
            }

            $validator = Validator::make($request->all(), [
                'leave_type_id' => 'required|integer|min:1',
                'days' => 'required|numeric|min:0|max:100000',
                'reason' => 'nullable|string|max:255',
            ], [
                'leave_type_id.required' => 'Choose the leave to cash in.',
                'leave_type_id.integer' => 'Choose the leave to cash in.',
                'leave_type_id.min' => 'Choose the leave to cash in.',
                'days.required' => 'Enter how many days to cash in.',
                'days.numeric' => 'Enter the days to cash in as a number.',
                'days.min' => 'Choose a whole number of days or half days to cash in.',
                'days.max' => 'That is more days than can be cashed in.',
                'reason.max' => 'The reason can be at most 255 characters.',
            ]);
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            $me = (int) $context['user_id'];
            $result = $this->engine()->request(
                (int) $context['sub_institute_id'],
                $me,
                $me,
                (int) $request->input('leave_type_id'),
                (int) round(((float) $request->input('days')) * 100),
                LeaveEncashmentEngine::note($request->input('reason') === null ? null : (string) $request->input('reason'))
            );

            if (isset($result['refusal'])) {
                return $this->refusal($result['refusal']);
            }

            return response()->json(['status' => 1, 'message' => 'Your request to cash in leave was sent.', 'data' => ['id' => $result['id']]], 201);
        });
    }

    /** POST /api/leave/encashments/{id}/decision */
    public function decision(Request $request, $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id): JsonResponse {
            $context = $this->leaveContext($request);
            if (! is_array($context)) {
                return $context;
            }
            $tenant = (int) $context['sub_institute_id'];

            $validator = Validator::make($request->all(), ['status' => 'required|in:approved,rejected', 'comment' => 'nullable|string|max:255'], [
                'status.required' => 'Choose whether to approve or reject the request.',
                'status.in' => 'Choose whether to approve or reject the request.',
                'comment.max' => 'The comment can be at most 255 characters.',
            ]);
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            $row = DB::table(LeaveEncashmentEngine::TABLE)->where('id', (int) $id)->where('sub_institute_id', $tenant)->first(['id', 'user_id']);
            if ($row === null) {
                return $this->notFound();
            }

            // 1. may this role decide at all? (the leave roles' approve_leave)
            if ($denied = $this->denyUnlessLeaveCan($context, 'approve_leave', 'You do not have permission to decide requests to cash in leave.')) {
                return $denied;
            }
            // 2. is the person inside their scope? Not found, not forbidden: a 403 would confirm that a colleague has a request with this number.
            if (! $this->leaveSubjectInScope($context, (int) $row->user_id)) {
                return $this->notFound();
            }
            // 3. nobody decides their own request, whatever their role
            if ((int) $row->user_id === (int) $context['user_id']) {
                return response()->json(['status' => 0, 'message' => 'You cannot decide your own request. Ask your approver.'], 403);
            }

            $result = $this->engine()->decide($tenant, (int) $id, (int) $context['user_id'], (string) $request->input('status'), $request->input('comment') === null ? null : (string) $request->input('comment'));

            if (isset($result['missing'])) {
                return $this->notFound();
            }
            if (isset($result['refusal'])) {
                return $this->refusal($result['refusal']);
            }

            $fresh = $this->rowsQuery($tenant)->where('e.id', (int) $id)->first();

            return response()->json([
                'status' => 1,
                'message' => $request->input('status') === 'approved' ? 'The request was approved.' : 'The request was rejected.',
                'data' => ($fresh === null ? ['id' => (int) $id] : $this->transform($fresh)) + ['note' => $result['note']],
            ]);
        });
    }

    /** POST /api/leave/encashments/{id}/cancel */
    public function cancel(Request $request, $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id): JsonResponse {
            $context = $this->leaveContext($request);
            if (! is_array($context)) {
                return $context;
            }
            $tenant = (int) $context['sub_institute_id'];

            $result = $this->engine()->cancel($tenant, (int) $id, (int) $context['user_id']);
            if (isset($result['missing'])) {
                return $this->notFound();
            }
            if (isset($result['refusal'])) {
                return $this->refusal($result['refusal']);
            }

            $fresh = $this->rowsQuery($tenant)->where('e.id', (int) $id)->first();

            return response()->json(['status' => 1, 'message' => 'Your request was cancelled.', 'data' => $fresh === null ? ['id' => (int) $id] : $this->transform($fresh)]);
        });
    }

    // ── shapes ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The requests of one organisation with the person, the leave type, the department and the decider. Every join carries the organisation. */
    private function rowsQuery(int $tenant)
    {
        return DB::table(LeaveEncashmentEngine::TABLE . ' as e')
            ->join('tbluser as u', function ($join) use ($tenant) {
                $join->on('u.id', '=', 'e.user_id')->where('u.sub_institute_id', '=', $tenant);
            })
            ->leftJoin('hrms_leave_types as t', function ($join) use ($tenant) {
                $join->on('t.id', '=', 'e.leave_type_id')->where('t.sub_institute_id', '=', $tenant);
            })
            ->leftJoin('hrms_departments as d', function ($join) use ($tenant) {
                $join->on('d.id', '=', 'u.department_id')->where('d.sub_institute_id', '=', $tenant);
            })
            ->leftJoin('tbluser as dc', 'dc.id', '=', 'e.decided_by')
            ->where('e.sub_institute_id', $tenant)
            ->select([
                'e.id', 'e.user_id', 'e.leave_type_id', 'e.hundredths', 'e.status', 'e.reason', 'e.created_at', 'e.decided_at', 'e.decision_note', 'e.payroll_month', 'e.payroll_year', 'e.amount',
                'u.first_name', 'u.middle_name', 'u.last_name', 'u.employee_no', 'd.department', 't.leave_type',
                'dc.first_name as decider_first_name', 'dc.last_name as decider_last_name',
            ]);
    }

    /** @return array<string, mixed> */
    private function transform(object $row): array
    {
        $decider = trim(trim((string) ($row->decider_first_name ?? '')) . ' ' . trim((string) ($row->decider_last_name ?? '')));

        return [
            'id' => (int) $row->id,
            'user_id' => (int) $row->user_id,
            'employee_name' => trim(preg_replace('/\s+/', ' ', trim((string) ($row->first_name ?? '')) . ' ' . trim((string) ($row->middle_name ?? '')) . ' ' . trim((string) ($row->last_name ?? ''))) ?? ''),
            'employee_no' => $row->employee_no !== null && $row->employee_no !== '' ? (string) $row->employee_no : null,
            'department' => (string) ($row->department ?? ''),
            'leave_type_id' => (int) $row->leave_type_id,
            'leave_type' => (string) ($row->leave_type ?? ''),
            'days' => round(((int) $row->hundredths) / 100, 2),
            'status' => (string) $row->status,
            'reason' => $row->reason !== null && $row->reason !== '' ? (string) $row->reason : null,
            'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            'decided_by_name' => $decider !== '' ? $decider : null,
            'decided_at' => $row->decided_at !== null ? (string) $row->decided_at : null,
            'decision_note' => $row->decision_note !== null && $row->decision_note !== '' ? (string) $row->decision_note : null,
            'payroll_month' => $row->payroll_month !== null ? (string) $row->payroll_month : null,
            'payroll_year' => $row->payroll_year !== null ? (int) $row->payroll_year : null,
            'amount' => $row->amount !== null ? (int) $row->amount : null,
        ];
    }

    /** @param array{message: string, field: ?string, errors: list<string>, status: int} $refusal */
    private function refusal(array $refusal): JsonResponse
    {
        $body = ['status' => 0, 'message' => $refusal['message']];
        if ((int) $refusal['status'] === 422 && $refusal['field'] !== null) {
            $body['errors'] = [$refusal['field'] => $refusal['errors']];
        }

        return response()->json($body, (int) $refusal['status']);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => 'Request not found'], 404);
    }

    /** A database error is reported and answered in words: the SQL and the table names are never shown. */
    private function guard(callable $do): JsonResponse
    {
        try {
            return $do();
        } catch (QueryException $exception) {
            report($exception);

            return response()->json(['status' => 0, 'message' => 'The request could not be completed.'], 500);
        }
    }
}
