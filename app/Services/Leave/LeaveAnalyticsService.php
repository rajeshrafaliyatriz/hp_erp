<?php

namespace App\Services\Leave;

use App\Services\Leave\Policy\LeaveBalance;
use App\Services\Leave\Policy\LeaveCycle;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use function App\Helpers\countDays;

/**
 * Single home for the Leave Management business rules that were previously
 * duplicated across LeaveSummaryReportController, LeaveReportController and
 * LeaveAuthorisationController:
 *
 *  - the leave year is April 1 {Y} to March 31 {Y+1}
 *  - entitlement comes from hrms_leave_allocation, employee rows overriding
 *    department rows for Casual (LTY001) and Earned (LTY009) leave, and only
 *    while the employee is still inside probation_period_to
 *  - 'approved' and 'pending' consume balance; 'approved_lwp' accrues into a
 *    synthetic "Leave Without Pay" bucket instead
 *  - entitlement is capped at 180.00 days
 *
 * MASTER SETUP, LEAVE POLICY (Track 1c). For an organisation whose leave engine is ON (`LeaveEngineSwitch::isOn`) the leave year starts in the policy's `cycle_start_month` and the
 * three balance readers below give the engine's numbers for every leave type the policy has a rule for (`LeaveBalance::*Shape`), and today's numbers for every other leave type. For every
 * other organisation nothing here changes: same query, same number. An organisation that has HAD the engine (its settings exist) also has an employee-level allocation row honoured for
 * every leave type, because that is what turning the engine off writes.
 */
class LeaveAnalyticsService
{
    public const MAX_OPENING_LEAVE = 180.00;
    public const LWP_BUCKET = 'Leave Without Pay';

    /** Statuses that draw down the balance. */
    public const CONSUMING_STATUSES = ['approved', 'pending'];

    /**
     * The first and last day of the leave year that STARTS in `$year`. April to March, always, unless `$tenant` is given and that organisation's leave engine is on: then the leave year starts in
     * the month its leave policy says (`LeaveCycle::startMonthFor`). Without a tenant, or for an organisation whose engine is off, the answer is the one this method has always given.
     */
    public function leaveYearBounds(int $year, ?int $tenant = null): array
    {
        $month = $tenant === null ? LeaveCycle::DEFAULT_START_MONTH : LeaveCycle::startMonthFor($tenant);
        if ($month !== LeaveCycle::DEFAULT_START_MONTH) {
            $window = LeaveCycle::bounds($month, sprintf('%04d-%02d-01', $year, $month));

            return [$window['start'], $window['end']];
        }

        return [$year . '-04-01', ($year + 1) . '-03-31'];
    }

    /** Active leave types for the institute, in display order. */
    public function leaveTypes(int $subInstituteId)
    {
        return DB::table('hrms_leave_types')
            ->where('sub_institute_id', $subInstituteId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * Resolve the numeric primary key of a leave type from its LTY code.
     * The legacy report hardcoded 1 and 9; falling back to those keeps parity
     * on the standard dataset without breaking institutes that differ.
     */
    public function leaveTypeIdByCode(int $subInstituteId, string $code, int $fallback): int
    {
        $row = DB::table('hrms_leave_types')
            ->where('sub_institute_id', $subInstituteId)
            ->where('leave_type_id', $code)
            ->whereNull('deleted_at')
            ->first();

        return (int) ($row->id ?? $fallback);
    }

    /**
     * Days consumed per leave type, per employee, inside the leave year.
     *
     * @return array<string, array<int, float>> [leave_type_name][user_id] => days
     */
    public function consumedByType(int $subInstituteId, int $year, ?int $departmentId = null, ?int $employeeId = null): array
    {
        $consumed = $this->legacyConsumedByType($subInstituteId, $year, $departmentId, $employeeId);

        // Engine organisation: the engine's days used (approved + pending) replace the old ones for the leave types its policy has a rule for.
        return LeaveEngineSwitch::isOn($subInstituteId)
            ? (new LeaveBalance())->consumedShape($subInstituteId, $year, $departmentId, $employeeId, $consumed)
            : $consumed;
    }

    /** @return array<string, array<int, float>> [leave_type_name][user_id] => days, as this function has always computed it */
    private function legacyConsumedByType(int $subInstituteId, int $year, ?int $departmentId, ?int $employeeId): array
    {
        [$from, $to] = $this->leaveYearBounds($year, $subInstituteId);

        $rows = DB::table('hrms_emp_leaves as hel')
            ->join('tbluser as u', 'u.id', '=', 'hel.user_id')
            ->leftJoin('hrms_leave_types as hlt', function ($join) use ($subInstituteId) {
                $join->on('hlt.id', '=', 'hel.leave_type_id')
                     ->where('hlt.sub_institute_id', '=', $subInstituteId);
            })
            ->selectRaw('hel.user_id, hel.from_date, hel.to_date, hel.day_type, hel.chargeable_days, hel.status, hlt.leave_type')
            ->where('hel.sub_institute_id', $subInstituteId)
            ->whereNull('hel.deleted_at')
            ->where('u.status', 1)
            ->where('hel.from_date', '>=', $from)
            ->where('hel.to_date', '<=', $to)
            ->whereIn('hel.status', array_merge(self::CONSUMING_STATUSES, ['approved_lwp']))
            ->when($departmentId, fn ($q) => $q->where('u.department_id', $departmentId))
            ->when($employeeId, fn ($q) => $q->where('hel.user_id', $employeeId))
            ->get();

        $consumed = [];

        foreach ($rows as $row) {
            $bucket = $row->status === 'approved_lwp'
                ? self::LWP_BUCKET
                : ($row->leave_type ?: 'Unassigned');

            // F-95: was countDays(..., '') - calendar days, ignoring the tenant's
            // own weekly-off pattern and holidays. The corrected figure is
            // computed once by LeaveDayCounter when the request is saved and
            // stored on the row, so this reads it rather than re-deriving a
            // third version of it. COALESCE only for a row whose dates could not
            // be parsed at backfill time.
            $days = (float) ($row->chargeable_days ?? 0);

            $userId = (int) $row->user_id;
            $consumed[$bucket][$userId] = round(($consumed[$bucket][$userId] ?? 0) + $days, 2);
        }

        return $consumed;
    }

    /**
     * Entitlement per leave type, per employee, for the leave year.
     *
     * @return array<string, array<int, float>> [leave_type_name][user_id] => days
     */
    public function entitlementByType(int $subInstituteId, int $year, ?int $departmentId = null, ?int $employeeId = null): array
    {
        $entitlement = $this->legacyEntitlementByType($subInstituteId, $year, $departmentId, $employeeId);

        // Engine organisation: what a person can use so far this leave year (opening + grants - expired) replaces the allocation for the leave types its policy has a rule for.
        return LeaveEngineSwitch::isOn($subInstituteId)
            ? (new LeaveBalance())->entitlementShape($subInstituteId, $year, $departmentId, $employeeId, $entitlement)
            : $entitlement;
    }

    /** @return array<string, array<int, float>> [leave_type_name][user_id] => days, as this function has always computed it */
    private function legacyEntitlementByType(int $subInstituteId, int $year, ?int $departmentId, ?int $employeeId): array
    {
        $leaveTypes = $this->leaveTypes($subInstituteId);

        if ($leaveTypes->isEmpty()) {
            return [];
        }

        $employees = DB::table('tbluser')
            ->select('id', 'department_id', 'probation_period_to')
            ->where('sub_institute_id', $subInstituteId)
            ->where('status', 1)
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->when($employeeId, fn ($q) => $q->where('id', $employeeId))
            ->get();

        if ($employees->isEmpty()) {
            return [];
        }

        $earnedTypeId = $this->leaveTypeIdByCode($subInstituteId, 'LTY009', 9);
        $casualTypeId = $this->leaveTypeIdByCode($subInstituteId, 'LTY001', 1);

        // One pass over the allocation table instead of 3 queries per employee per type.
        $allocations = DB::table('hrms_leave_allocation')
            ->where('sub_institute_id', $subInstituteId)
            ->where('year', $year)
            ->whereNull('deleted_at')
            ->get();

        $departmentAllocation = [];  // [leave_type_id][department_id] => value
        $employeeAllocation   = [];  // [leave_type_id][employee_id]   => value

        // An organisation that has had the leave engine has employee-level rows written by the engine's turn-off (the balance the engine showed): those are honoured for EVERY leave type.
        // An organisation that never had it keeps the old rule exactly (an employee row only for LTY009, and for LTY001 during probation).
        $honourEmployeeRows = LeaveEngineSwitch::engineFrom($subInstituteId) !== null;

        foreach ($allocations as $allocation) {
            $typeId = (int) $allocation->leave_type_id;

            if (empty($allocation->employee_id)) {
                $departmentAllocation[$typeId][(int) $allocation->department_id] = (float) $allocation->value;
            } else {
                $employeeAllocation[$typeId][(int) $allocation->employee_id] = (float) $allocation->value;
            }
        }

        $today = Carbon::today();
        $entitlement = [];

        foreach ($employees as $employee) {
            $userId       = (int) $employee->id;
            $deptId       = (int) ($employee->department_id ?? 0);
            $onProbation  = $employee->probation_period_to
                && Carbon::parse($employee->probation_period_to)->greaterThan($today);

            $employeeEarned = $employeeAllocation[$earnedTypeId][$userId] ?? 0;
            $employeeCasual = $employeeAllocation[$casualTypeId][$userId] ?? 0;

            foreach ($leaveTypes as $leaveType) {
                $typeId       = (int) $leaveType->id;
                $typeCode     = $leaveType->leave_type_id ?? '';
                $departmental = $departmentAllocation[$typeId][$deptId] ?? 0;

                $value = $departmental;

                if ($typeCode === 'LTY009') {
                    // Earned: employee allocation replaces the department grant during
                    // probation, and tops it up afterwards.
                    $value = ($employeeEarned > 0 && $onProbation)
                        ? $employeeEarned
                        : $departmental + $employeeEarned;
                }

                if ($typeCode === 'LTY001' && $employeeCasual > 0 && $onProbation) {
                    $value = $employeeCasual;
                }

                if ($honourEmployeeRows && $typeCode !== 'LTY009' && isset($employeeAllocation[$typeId][$userId])) {
                    $value = $employeeAllocation[$typeId][$userId];
                }

                $entitlement[$leaveType->leave_type][$userId] = round(min($value, self::MAX_OPENING_LEAVE), 2);
            }
        }

        return $entitlement;
    }

    /**
     * Total / used / remaining per leave type for one employee.
     *
     * @return array{leave_types: array<int, array<string, mixed>>, overall: array<string, float>}
     */
    public function balancesForEmployee(int $subInstituteId, int $year, int $employeeId): array
    {
        $balances = $this->legacyBalancesForEmployee($subInstituteId, $year, $employeeId);

        // Engine organisation: one number. The engine's rows replace the old rows of the leave types its policy covers; every other row stays as it was.
        return LeaveEngineSwitch::isOn($subInstituteId)
            ? (new LeaveBalance())->balancesShape($subInstituteId, $year, $employeeId, $balances)
            : $balances;
    }

    /** @return array{leave_types: array<int, array<string, mixed>>, overall: array<string, float>} as this function has always computed it */
    private function legacyBalancesForEmployee(int $subInstituteId, int $year, int $employeeId): array
    {
        $employee = DB::table('tbluser')->select('department_id')->where('id', $employeeId)->first();
        $departmentId = $employee->department_id ?? null;

        $entitlement = $this->legacyEntitlementByType($subInstituteId, $year, $departmentId ? (int) $departmentId : null, $employeeId);
        $consumed    = $this->legacyConsumedByType($subInstituteId, $year, null, $employeeId);

        $names = array_unique(array_merge(array_keys($entitlement), array_keys($consumed)));
        sort($names);

        $rows = [];
        $overallTotal = $overallUsed = 0.0;

        foreach ($names as $name) {
            $total = (float) ($entitlement[$name][$employeeId] ?? 0);
            $used  = (float) ($consumed[$name][$employeeId] ?? 0);
            // LWP has no entitlement, so it can never show a remaining balance.
            $remaining = $total > 0 ? round($total - $used, 2) : 0.0;

            $rows[] = [
                'leave_type' => $name,
                'total'      => round($total, 2),
                'used'       => round($used, 2),
                'remaining'  => $remaining,
            ];

            $overallTotal += $total;
            $overallUsed  += $used;
        }

        return [
            'leave_types' => $rows,
            'overall'     => [
                'total'     => round($overallTotal, 2),
                'used'      => round($overallUsed, 2),
                'remaining' => round(max($overallTotal - $overallUsed, 0), 2),
            ],
        ];
    }

    /** Base query for every request-list and aggregate endpoint. */
    public function requestsQuery(int $subInstituteId, int $year)
    {
        [$from, $to] = $this->leaveYearBounds($year, $subInstituteId);

        return DB::table('hrms_emp_leaves as hel')
            ->join('tbluser as u', 'u.id', '=', 'hel.user_id')
            ->leftJoin('hrms_leave_types as hlt', function ($join) use ($subInstituteId) {
                $join->on('hlt.id', '=', 'hel.leave_type_id')
                     ->where('hlt.sub_institute_id', '=', $subInstituteId);
            })
            ->leftJoin('hrms_departments as hd', 'hd.id', '=', 'u.department_id')
            ->leftJoin('hrms_job_titles as hjt', 'hjt.id', '=', 'u.jobtitle_id')
            ->where('hel.sub_institute_id', $subInstituteId)
            ->whereNull('hel.deleted_at')
            ->where('hel.from_date', '>=', $from)
            ->where('hel.to_date', '<=', $to);
    }

    /**
     * Number of days a single request represents.
     *
     * F-95. This used to call countDays(..., '') and charge calendar days. The
     * corrected number is computed by LeaveDayCounter at write time and stored
     * on hrms_emp_leaves.chargeable_days; pass the row's value in and this just
     * normalises it.
     *
     * The signature keeps $fromDate/$toDate/$dayType so existing callers do not
     * change shape, but they are only used for the pre-Sprint-4 fallback - a row
     * written before the column existed and missed the backfill.
     */
    public function requestDays(?string $fromDate, ?string $toDate, $dayType, $chargeableDays = null): float
    {
        if ($chargeableDays !== null) {
            return round((float) $chargeableDays, 2);
        }

        if (!$fromDate) {
            return 0.0;
        }

        return round((float) countDays($fromDate, $toDate ?: $fromDate, $dayType ?: 1, ''), 2);
    }

    /** "3 days" / "Half Day" for display. */
    public function durationLabel(float $days): string
    {
        if ($days <= 0) {
            return '—';
        }

        if ($days == 0.5) {
            return 'Half Day';
        }

        $formatted = fmod($days, 1) == 0 ? (string) (int) $days : (string) $days;

        return $formatted . ' day' . ($days > 1 ? 's' : '');
    }
}
