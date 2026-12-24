<?php

namespace App\Http\Controllers\Api\Leave;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\ChangeSet;
use App\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveAuthority;
use App\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveContext;
use App\Http\Controllers\Controller;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use App\Services\Leave\Policy\LeaveRequestEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Leave type configuration.
 *
 * The annual quota does not live on hrms_leave_types - it lives in
 * hrms_leave_allocation, keyed by (department, employee, leave_type, year).
 * This controller surfaces the department level allocation for the current
 * leave year as "annual_quota" and writes it back to that table, so the two
 * screens (Configuration and Leave Allocation) stay consistent.
 */
class LeaveTypeApiController extends Controller
{
    use ResolvesLeaveContext;
    use ResolvesLeaveAuthority;

    /**
     * GET /api/leave/leave-types
     */
    public function index(Request $request)
    {
        $context = $this->leaveContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $leaveTypes = DB::table('hrms_leave_types')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->get();

        $allocations = DB::table('hrms_leave_allocation as hla')
            ->leftJoin('hrms_departments as hd', 'hd.id', '=', 'hla.department_id')
            ->selectRaw('hla.leave_type_id, hla.department_id, hla.value, COALESCE(hd.department, "") AS department')
            ->where('hla.sub_institute_id', $context['sub_institute_id'])
            ->where('hla.year', $context['year'])
            ->whereNull('hla.deleted_at')
            ->where(function ($q) {
                $q->whereNull('hla.employee_id')->orWhere('hla.employee_id', 0);
            })
            ->get()
            ->groupBy('leave_type_id');

        $data = $leaveTypes->map(function ($type) use ($allocations) {
            $rows = $allocations->get($type->id, collect());
            $values = $rows->pluck('value')->map(fn ($value) => (float) $value)->unique()->values();

            return [
                'id'                  => (int) $type->id,
                'leave_type_id'       => $type->leave_type_id,
                'leave_type'          => $type->leave_type,
                'sort_order'          => (int) ($type->sort_order ?? 0),
                'carry_forward'       => (bool) ($type->carry_forward ?? false),
                'status'              => (int) ($type->status ?? 0),
                // Null when departments disagree - the UI then shows the per-department breakdown.
                'annual_quota'        => $values->count() === 1 ? $values->first() : null,
                'annual_quota_varies' => $values->count() > 1,
                'allocations'         => $rows->map(fn ($row) => [
                    'department_id' => (int) $row->department_id,
                    'department'    => $row->department,
                    'value'         => (float) $row->value,
                ])->values(),
            ];
        });

        return response()->json([
            'status'  => 1,
            'message' => 'Leave types fetched successfully',
            'year'    => $context['year'],
            // Master Setup, Track 1c. While the leave engine is on the days are set in Master Setup > Leave policy: the screen shows "Managed in Leave policy" and goes read-only for the quota and the carry-forward flag.
            'engine'  => LeaveRequestEngine::engineInfo((int) $context['sub_institute_id']),
            'data'    => $data,
        ]);
    }

    /**
     * POST /api/leave/leave-types      (create)
     * PUT  /api/leave/leave-types/{id} (update)
     */
    public function store(Request $request, $id = null)
    {
        $context = $this->leaveContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // F-89 / F-90: every write in this controller was ungated. Leave
        // configuration is an organisation-wide setting; the matrix has always
        // said who may change it and nothing read the matrix.
        if ($denied = $this->denyUnlessLeaveCan($context, 'configure_settings', 'You do not have permission to change leave types.')) {
            return $denied;
        }

        $id = $id ?: $request->input('id');

        $validator = Validator::make(array_merge($request->all(), ['id' => $id]), [
            /*
             * F-106. max:191 against a varchar(30) column. Under
             * STRICT_TRANS_TABLES the mismatch is not a truncation - it is a
             * 500 whose body carries the database host, port and schema:
             *
             *   SQLSTATE[22001] 1406 Data too long for column 'leave_type'
             *   (Connection: mysql, Host: 202.47.117.220, Port: 3306, Database: hp_erp, SQL: ...)
             *
             * The number here must be the column's, not a habit. 30.
             */
            'leave_type'    => 'required|string|max:30',
            'sort_order'    => 'nullable|integer|min:0',
            'status'        => 'nullable|boolean',
            'carry_forward' => 'nullable|boolean',
            'annual_quota'  => 'nullable|numeric|min:0|max:365',
            'department_id' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $name = trim($request->input('leave_type'));

        $duplicate = DB::table('hrms_leave_types')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('leave_type', $name)
            ->whereNull('deleted_at')
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->exists();

        if ($duplicate) {
            return response()->json([
                'status'  => 0,
                'message' => 'A leave type with this name already exists',
                'errors'  => ['leave_type' => ['A leave type with this name already exists']],
            ], 422);
        }

        if ($id && ! DB::table('hrms_leave_types')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->exists()) {
            return response()->json(['status' => 0, 'message' => 'Leave type not found'], 404);
        }

        // Master Setup, Track 1c. An organisation whose leave engine is on sets its leave days in Master Setup > Leave policy: the annual quota and the carry-forward flag are not written here
        // (nothing would read them). The name, the order and the on/off of a leave type still are. A save that leaves the flag as it is goes through.
        $engineOn = LeaveEngineSwitch::isOn((int) $context['sub_institute_id']);
        $storedCarry = false;
        if ($engineOn) {
            $storedCarry = $id ? (bool) DB::table('hrms_leave_types')->where('id', $id)->where('sub_institute_id', $context['sub_institute_id'])->value('carry_forward') : false;
            if ($request->filled('annual_quota') || ($request->has('carry_forward') && $request->boolean('carry_forward') !== $storedCarry)) {
                return response()->json(['status' => 0, 'message' => LeaveRequestEngine::MANAGED_MESSAGE], 409);
            }
        }

        $payload = [
            'leave_type'       => $name,
            'sort_order'       => (int) $request->input('sort_order', 0),
            'status'           => $request->boolean('status', true) ? 1 : 0,
            'carry_forward'    => $engineOn ? ($storedCarry ? 1 : 0) : ($request->boolean('carry_forward') ? 1 : 0),
            'sub_institute_id' => $context['sub_institute_id'],
            'deleted_at'       => null,
        ];

        $leaveTypeId = 0;
        $message = '';
        $code = 200;

        // Audit Log: the write, the quota and the event are one transaction. (The old and the new values are the same four columns, read before the update.)
        DB::transaction(function () use ($request, $context, $id, $payload, &$leaveTypeId, &$message, &$code) {
            $audited = ['leave_type', 'sort_order', 'status', 'carry_forward'];
            $before = null;

            if ($id && DB::table('hrms_leave_types')->where('id', $id)->where('sub_institute_id', $context['sub_institute_id'])->exists()) {
                $before = (array) DB::table('hrms_leave_types')->where('id', $id)->first($audited);
                $payload['updated_at'] = now();
                $payload['updated_by'] = $context['user_id'];
                DB::table('hrms_leave_types')->where('id', $id)->update($payload);
                $leaveTypeId = (int) $id;
                $message = 'Leave type updated successfully';
                $code = 200;
            } else {
                $payload['leave_type_id'] = $request->input('leave_type_id') ?: $this->nextLeaveTypeCode($context['sub_institute_id']);
                $payload['created_at']    = now();
                $payload['created_by']    = $context['user_id'];
                $leaveTypeId = (int) DB::table('hrms_leave_types')->insertGetId($payload);
                $message = 'Leave type added successfully';
                $code = 201;
            }

            if ($request->filled('annual_quota')) {
                $this->syncAllocation(
                    $context,
                    $leaveTypeId,
                    (float) $request->input('annual_quota'),
                    $this->activeFilter($request->input('department_id'))
                );
            }

            $after = array_intersect_key($payload, array_flip($audited));
            $entry = Audit::event($before === null ? 'leave.type_created' : 'leave.type_updated')->tenant((int) $context['sub_institute_id'])->actor((int) $context['user_id'])
                ->subject('leave_type', $leaveTypeId, (string) $payload['leave_type'])
                ->with(array_filter(['name' => (string) $payload['leave_type'], 'annual_quota_days' => $request->filled('annual_quota') ? (float) $request->input('annual_quota') : null], fn ($v) => $v !== null));

            if ($before === null) {
                $entry->change([], $after)->idempotency('leave.type_created:' . $leaveTypeId)->write();
            } elseif (ChangeSet::build($before, $after, (array) AuditCatalogue::definition('leave.type_updated')['fields']) !== [] || $request->filled('annual_quota')) {
                $entry->change($before, $after)->write();
            }
        });

        return response()->json([
            'status'  => 1,
            'message' => $message,
            'data'    => ['id' => $leaveTypeId],
        ], $code);
    }

    /**
     * PATCH /api/leave/leave-types/{id}/status
     * Enable / disable without touching any other field.
     */
    public function toggleStatus(Request $request, $id)
    {
        $context = $this->leaveContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // F-89 / F-90: every write in this controller was ungated. Leave
        // configuration is an organisation-wide setting; the matrix has always
        // said who may change it and nothing read the matrix.
        if ($denied = $this->denyUnlessLeaveCan($context, 'configure_settings', 'You do not have permission to change leave types.')) {
            return $denied;
        }

        $leaveType = DB::table('hrms_leave_types')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->first();

        if (!$leaveType) {
            return response()->json(['status' => 0, 'message' => 'Leave type not found'], 404);
        }

        $next = $request->has('status') ? ($request->boolean('status') ? 1 : 0) : ((int) $leaveType->status === 1 ? 0 : 1);

        DB::transaction(function () use ($id, $next, $context, $leaveType) {
            DB::table('hrms_leave_types')->where('id', $id)->update([
                'status'     => $next,
                'updated_at' => now(),
                'updated_by' => $context['user_id'],
            ]);

            // Audit Log, in the same transaction (a toggle to the state it already has writes nothing: there is no change to record).
            if ((int) $leaveType->status !== $next) {
                Audit::event('leave.type_status_changed')->tenant((int) $context['sub_institute_id'])->actor((int) $context['user_id'])
                    ->subject('leave_type', (int) $id, (string) $leaveType->leave_type)
                    ->change(['status' => (int) $leaveType->status], ['status' => $next])
                    ->with(['name' => (string) $leaveType->leave_type, 'action' => $next ? 'enabled' : 'disabled'])->write();
            }
        });

        return response()->json([
            'status'  => 1,
            'message' => $next ? 'Leave type enabled' : 'Leave type disabled',
            'data'    => ['id' => (int) $id, 'status' => $next],
        ]);
    }

    /**
     * DELETE /api/leave/leave-types/{id}
     */
    public function destroy(Request $request, $id)
    {
        $context = $this->leaveContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // F-89 / F-90: every write in this controller was ungated. Leave
        // configuration is an organisation-wide setting; the matrix has always
        // said who may change it and nothing read the matrix.
        if ($denied = $this->denyUnlessLeaveCan($context, 'configure_settings', 'You do not have permission to delete leave types.')) {
            return $denied;
        }

        $leaveType = DB::table('hrms_leave_types')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->first();

        if (!$leaveType) {
            return response()->json(['status' => 0, 'message' => 'Leave type not found'], 404);
        }

        $inUse = DB::table('hrms_emp_leaves')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('leave_type_id', $id)
            ->whereNull('deleted_at')
            ->exists();

        if ($inUse && !$request->boolean('force')) {
            return response()->json([
                'status'  => 0,
                'message' => 'This leave type is used by existing leave requests. Disable it instead, or resend with force=1.',
            ], 409);
        }

        DB::transaction(function () use ($id, $context, $leaveType, $inUse) {
            DB::table('hrms_leave_types')->where('id', $id)->update([
                'deleted_at' => now(),
                'deleted_by' => $context['user_id'],
            ]);

            // Audit Log, in the same transaction. `used_by_requests` says whether it was deleted while leave requests still used it (force=1).
            Audit::event('leave.type_deleted')->tenant((int) $context['sub_institute_id'])->actor((int) $context['user_id'])->subject('leave_type', (int) $id, (string) $leaveType->leave_type)
                ->with(['name' => (string) $leaveType->leave_type, 'used_by_requests' => $inUse ? 'yes' : 'no'])
                ->idempotency('leave.type_deleted:' . (int) $id)->write();
        });

        return response()->json(['status' => 1, 'message' => 'Leave type deleted successfully']);
    }

    /** Next LTY sequence for the institute. */
    private function nextLeaveTypeCode(int $subInstituteId): string
    {
        $last = DB::table('hrms_leave_types')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNotNull('leave_type_id')
            ->orderByDesc('id')
            ->value('leave_type_id');

        $next = $last && preg_match('/(\d+)$/', $last, $matches) ? ((int) $matches[1]) + 1 : 1;

        return 'LTY' . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Write the annual quota into hrms_leave_allocation for the leave year.
     * With no department_id it applies to every active department.
     */
    private function syncAllocation(array $context, int $leaveTypeId, float $value, ?string $departmentId): void
    {
        // Master Setup, Track 1c. store() refuses an annual quota while the leave engine is on; this is the second lock on the same door: nothing is written to the old allocation then.
        if (LeaveEngineSwitch::isOn((int) $context['sub_institute_id'])) {
            return;
        }

        $departmentIds = $departmentId
            ? [(int) $departmentId]
            : DB::table('hrms_departments')
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->pluck('id')
                ->all();

        foreach ($departmentIds as $department) {
            $existing = DB::table('hrms_leave_allocation')
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->where('department_id', $department)
                ->where('leave_type_id', $leaveTypeId)
                ->where('year', $context['year'])
                ->where(function ($q) {
                    $q->whereNull('employee_id')->orWhere('employee_id', 0);
                })
                ->first();

            if ($existing) {
                DB::table('hrms_leave_allocation')->where('id', $existing->id)->update([
                    'value'      => $value,
                    'deleted_at' => null,
                    'updated_at' => now(),
                    'updated_by' => $context['user_id'],
                ]);
            } else {
                DB::table('hrms_leave_allocation')->insert([
                    'department_id'    => $department,
                    'employee_id'      => null,
                    'leave_type_id'    => $leaveTypeId,
                    'year'             => $context['year'],
                    'value'            => $value,
                    'sub_institute_id' => $context['sub_institute_id'],
                    'created_at'       => now(),
                    'created_by'       => $context['user_id'],
                ]);
            }
        }
    }
}
