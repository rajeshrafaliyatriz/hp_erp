<?php

namespace App\Http\Controllers\Api\HRITDashboard;

use App\Http\Controllers\Controller;  
use Illuminate\Http\Request;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;
use App\Support\RoleKey;
use Carbon\Carbon;

class AttendanceApiController extends Controller
{
    use ResolvesApiIdentity;

    public function weeklySummary(Request $request)
    {
        $type = $request->input('type');

        // Token validation for API type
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
        $departmentId   = $request->department_id;  // <── NEW FILTER VARIABLE

        if (!$subInstituteId) {
            return response()->json(["error" => "sub_institute_id is required"], 400);
        }

        // DATE RANGE LOGIC
        if ($request->from_date && $request->to_date) {
            $start = Carbon::parse($request->from_date);
            $end   = Carbon::parse($request->to_date);
        } else {
            // Default: current week
            $start = Carbon::now()->subWeek()->startOfWeek();  // Monday
            $end   = Carbon::now()->subWeek()->endOfWeek();    // Sunday
        }

        // ============================================================
        //  FETCH ATTENDANCE RECORDS WITH OPTIONAL DEPARTMENT FILTER
        // ============================================================
        $attendanceQuery = DB::table('hrms_attendances')
            ->join('tbluser', 'hrms_attendances.user_id', '=', 'tbluser.id')
            ->where('hrms_attendances.sub_institute_id', $subInstituteId)
            ->whereBetween('hrms_attendances.day', [
                $start->format('Y-m-d'),
                $end->format('Y-m-d')
            ]);

        // APPLY DEPARTMENT FILTER ONLY IF PASSED IN REQUEST
        if ($request->filled('department_id')) {
            $attendanceQuery->where('tbluser.department_id', $departmentId);
        }

        $attendance = $attendanceQuery
            ->select('hrms_attendances.*', 'tbluser.first_name', 'tbluser.department_id')
            ->orderBy('hrms_attendances.day', 'ASC')
            ->get();

        // Each punch is scored against the week that person was on THAT day (it used to be compared with `monday_in_date`, whatever the weekday).
        $timeline = \App\Services\Attendance\RosterTimeline::load(
            (int) $subInstituteId,
            $attendance->pluck('user_id')->unique()->all(),
            $start->format('Y-m-d'),
            $start->copy()->addDays(6)->format('Y-m-d')
        );

        // Labels
        $labels = ["Mon","Tue","Wed","Thu","Fri","Sat"];

        $present = [];
        $absent  = [];
        $late    = [];
        $dailyPunchData = [];

        // ============================================================
        //  TOTAL USERS (ALSO FILTER BY DEPARTMENT WHEN SELECTED)
        // ============================================================
        $userQuery = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId)
            ->where('status', 1)
            ->whereNull('terminated_date');

        // apply filter only when department_id is provided
        if ($request->filled('department_id')) {
            $userQuery->where('department_id', $departmentId);
        }

        $totalUsers = $userQuery->count();

        // ============================================================
        //  FOR EACH DAY — CALCULATE PRESENT, ABSENT, LATE
        // ============================================================
        foreach ($labels as $index => $dayName) {

            $dayDate = $start->copy()->addDays($index)->format('Y-m-d');

            $dayRecords = $attendance->where('day', $dayDate);

            // Present is when both entries exist
            $presentCount = $dayRecords
                ->whereNotNull('punchin_time')
                ->whereNotNull('punchout_time')
                ->count();

            // Late logic
            $lateCount = $dayRecords->filter(function ($rec) use ($timeline) {
                if (!$rec->punchin_time) {
                    return false;
                }

                return $timeline->evaluate((int) $rec->user_id, substr((string) $rec->day, 0, 10), (string) $rec->punchin_time, $rec->punchout_time ? (string) $rec->punchout_time : null)['is_late'];
            })->count();

            // Absent = total - present
            $absentCount = $totalUsers - $presentCount;

            // Punch time list
            $punchTimes = [];
            foreach ($dayRecords as $rec) {

                if ($rec->punchin_time && $rec->punchout_time) {
                    // Present → punch-in
                    $punchTimes[] = [
                        "employee_id" => $rec->user_id,
                        "day"         => $rec->day,
                        "type"        => "present",
                        "time"        => $rec->punchin_time,
                    ];
                } elseif (!$rec->punchin_time) {
                    // Absent
                    $punchTimes[] = [
                        "employee_id" => $rec->user_id,
                        "day"         => $rec->day,
                        "type"        => "absent",
                        "time"        => null,
                    ];
                } else {
                    // Incomplete
                    $punchTimes[] = [
                        "employee_id" => $rec->user_id,
                        "day"         => $rec->day,
                        "type"        => "incomplete",
                        "time"        => $rec->punchin_time,
                    ];
                }
            }

            // Percent values
            $present[] = $totalUsers ? round(($presentCount / $totalUsers) * 100, 2) : 0;
            $absent[]  = $totalUsers ? round(($absentCount / $totalUsers) * 100, 2) : 0;
            $late[]    = $totalUsers ? round(($lateCount / $totalUsers) * 100, 2) : 0;

            // Save punch details
            $dailyPunchData[$dayName] = $punchTimes;
        }

        // ============================================================
        //     FINAL API RESPONSE
        // ============================================================
        return response()->json([
            "date_range" => [
                "start" => $start->format('Y-m-d'),
                "end"   => $end->format('Y-m-d')
            ],
            "department_filter" => $departmentId ?? "All",  // just for info
            "labels"      => $labels,
            "present"     => $present,
            "absent"      => $absent,
            "late"        => $late,
            "punch_times" => $dailyPunchData
        ]);

    }

    public function KPI(Request $request)
    {
        $type = $request->input('type');

        // ============================================================
        // TOKEN VALIDATION (ONLY FOR API TYPE)
        // ============================================================
        if ($type === "API") {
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
        $departmentId   = $request->department_id;

        if (!$subInstituteId) {
            return response()->json(['error' => 'sub_institute_id is required'], 400);
        }

        $today = Carbon::today()->format('Y-m-d');

        // ============================================================
        // TOTAL USERS (OPTIONAL DEPARTMENT FILTER)
        // ============================================================
        $userQuery = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId);

        if ($request->filled('department_id')) {
            $userQuery->where('department_id', $departmentId);
        }

        $totalUsers = $userQuery->count();

        // ============================================================
        // PRESENT EMPLOYEES TODAY
        // ============================================================
        $attendanceQuery = DB::table('hrms_attendances')
            ->join('tbluser', 'hrms_attendances.user_id', '=', 'tbluser.id')
            ->where('hrms_attendances.sub_institute_id', $subInstituteId)
            ->where('hrms_attendances.day', $today)
            ->where('hrms_attendances.status', 1);

        if ($request->filled('department_id')) {
            $attendanceQuery->where('tbluser.department_id', $departmentId);
        }

        $presentCount = $attendanceQuery
            ->distinct()
            ->count('hrms_attendances.user_id');

        $presentPercentage = $totalUsers
            ? round(($presentCount / $totalUsers) * 100, 1)
            : 0;

        // ============================================================
        // LEAVE UTILIZATION
        // ============================================================
        // The organisation's own leave year, the one that contains today (April to March unless its leave engine says another month; Master Setup B15a).
        $leaveYear = \App\Services\Leave\Policy\LeaveCycle::currentYearFor((int) $subInstituteId);
        $startDate = $leaveYear['start'];
        $endDate   = $leaveYear['end'];

        // Master Setup, Track 1c: an organisation whose leave engine is on also counts its unpaid leave (`approved_lwp`) as leave taken.
        $leaveQuery = DB::table('hrms_emp_leaves')
            ->join('tbluser', 'hrms_emp_leaves.user_id', '=', 'tbluser.id')
            ->where('hrms_emp_leaves.sub_institute_id', $subInstituteId)
            ->when(\App\Services\Leave\Policy\LeaveEngineSwitch::isOn((int) $subInstituteId), fn ($q) => $q->whereIn('hrms_emp_leaves.status', ['approved', 'approved_lwp']), fn ($q) => $q->where('hrms_emp_leaves.status', 'approved'))
            ->where('hrms_emp_leaves.from_date', '>=', $startDate)
            ->where('hrms_emp_leaves.to_date', '<=', $endDate);

        if ($request->filled('department_id')) {
            $leaveQuery->where('tbluser.department_id', $departmentId);
        }

        $totalLeaveDaysTaken = $leaveQuery
            ->selectRaw('SUM((DATEDIFF(to_date, from_date) + 1) * day_type) as total_days')
            ->value('total_days') ?? 0;

        // ASSUMING 30 LEAVE DAYS PER EMPLOYEE PER YEAR
        $totalAllocatedDays = $totalUsers * 30;

        $leaveUtilization = $totalAllocatedDays
            ? round(($totalLeaveDaysTaken / $totalAllocatedDays) * 100, 1)
            : 0;

        // ============================================================
        // FINAL RESPONSE
        // ============================================================
        return response()->json([
            "present_today"     => $presentPercentage . "%",
            "leave_utilization" => $leaveUtilization . "%",
            "active_employees"  => $totalUsers
        ]);
    }

    /**
     * Employee Attendance Report - User ID + Month Wise
     * Perfect for Flutter integration
     */
    public function employeeMonthlyReport(Request $request)
    {
        // F-159. The `if ($type === "API")` block that used to stand here was not
        // a gate. It only ran when the CALLER said it should - omit `type` and the
        // whole check was skipped - and even when it did run it validated the
        // token without ever asking who owned it. The route now carries
        // 'api.token', which is not optional, so that block is gone.
        $subInstituteId = $this->apiTenantId($request);
        $userId         = $request->user_id;
        $month          = $request->month; // Expected format: YYYY-MM

        $validator = Validator::make($request->all(), [
            'sub_institute_id' => 'required|integer',
            'user_id'          => 'required|integer',
            'month'            => 'required|date_format:Y-m',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first()
            ], 422);
        }

        // F-159. HR-or-self.
        //
        // apiTenantId() already bounds this to the caller's own organisation, so
        // the old code could not read ACROSS tenants. What it could do is read
        // any COLLEAGUE: user_id is a request parameter, and the response carries
        // punch times, lateness, and the free-text reason on every leave day.
        // Leave reasons are frequently medical. "Same company" is not a licence
        // to read them.
        //
        // Roles come from RoleKey rather than tbluserprofilemaster.name, because
        // the name is a label a tenant can edit (D-010). The list matches the one
        // the HR attendance screens are gated on; anybody else gets their own row
        // and only their own.
        $callerId = $this->apiUserId($request);
        $roleKey  = RoleKey::forUserId($callerId);

        if (!RoleKey::satisfies($roleKey, ['admin', 'hr', 'executive', 'auditor'])
            && (int) $userId !== (int) $callerId) {
            return response()->json([
                'status'  => 0,
                'message' => 'You may only view your own attendance.',
            ], 403);
        }

        // Month range
        $startOfMonth = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $endOfMonth   = Carbon::createFromFormat('Y-m', $month)->endOfMonth();

        // Employee info
        $employee = DB::table('tbluser')
            ->select('id', 'first_name', 'middle_name', 'last_name', 'employee_id', 'department_id', 'jobtitle_id',
                     'monday_in_date', 'tuesday_in_date', 'wednesday_in_date', 'thursday_in_date',
                     'friday_in_date', 'saturday_in_date', 'sunday_in_date',
                     'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday')
            ->where('id', $userId)
            ->where('sub_institute_id', $subInstituteId)
            ->where('status', 1)
            ->first();

        if (!$employee) {
            return response()->json(['message' => 'Employee not found'], 404);
        }

        // Fetch attendance for the month
        $attendanceRecords = DB::table('hrms_attendances')
            ->where('user_id', $userId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereBetween('day', [$startOfMonth->format('Y-m-d'), $endOfMonth->format('Y-m-d')])
            ->get()
            ->keyBy('day');

        // Fetch approved leaves. Master Setup, Track 1c: an organisation whose leave engine is on also gets its unpaid leave (`approved_lwp`) as a leave day, labelled as unpaid (it looked like
        // an absence). Every other organisation: approved leave only, as ever.
        $engineOn = \App\Services\Leave\Policy\LeaveEngineSwitch::isOn((int) $subInstituteId);

        $leaves = DB::table('hrms_emp_leaves as hel')
            ->leftJoin('hrms_leave_types as hlt', 'hlt.id', '=', 'hel.leave_type_id')
            ->where('hel.user_id', $userId)
            ->where('hel.sub_institute_id', $subInstituteId)
            ->when($engineOn, fn ($q) => $q->whereIn('hel.status', ['approved', 'approved_lwp']), fn ($q) => $q->where('hel.status', 'approved'))
            ->where(function ($q) use ($startOfMonth, $endOfMonth) {
                $q->whereBetween('hel.from_date', [$startOfMonth, $endOfMonth])
                  ->orWhereBetween('hel.to_date', [$startOfMonth, $endOfMonth]);
            })
            ->select('hel.*', 'hlt.leave_type as leave_type_name')
            ->get();

        // Build leave map (date => leave info)
        $leaveMap = [];
        foreach ($leaves as $leave) {
            $from = Carbon::parse($leave->from_date);
            $to   = Carbon::parse($leave->to_date);
            for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
                if ($date->between($startOfMonth, $endOfMonth)) {
                    $leaveMap[$date->format('Y-m-d')] = [
                        'leave_id'        => $leave->id,
                        'leave_type'      => $leave->status === 'approved_lwp' ? trim(($leave->leave_type_name ?? 'Leave') . ' (unpaid)') : $leave->leave_type_name,
                        'day_type'        => $leave->day_type, // 1 = full, 0.5 = half
                        /*
                         * `comment`, not `reason`. hrms_emp_leaves has no
                         * `reason` column - the employee's own words are stored
                         * in `comment` (hod_comment and hr_remarks are the
                         * approvers'). Reading $leave->reason raised
                         *
                         *   ErrorException: Undefined property: stdClass::$reason
                         *
                         * which Laravel renders as a 500, so this whole endpoint
                         * died for ANY employee who had approved leave in the
                         * month being viewed. Monthly Attendance Report is the
                         * screen that calls it: it worked for people with no
                         * leave and broke for exactly the people whose row the
                         * report existed to explain.
                         *
                         * The response key stays `reason` because that is what
                         * it means to a reader; only the column is corrected.
                         */
                        'reason'          => $leave->comment,
                    ];
                }
            }
        }

        // Fetch holidays
        $holidays = DB::table('hrms_holidays')
            ->where('sub_institute_id', $subInstituteId)
            ->where(function ($q) use ($startOfMonth, $endOfMonth) {
                $q->whereBetween('from_date', [$startOfMonth, $endOfMonth])
                  ->orWhereBetween('to_date', [$startOfMonth, $endOfMonth]);
            })
            ->get();

        $holidayMap = [];
        foreach ($holidays as $holiday) {
            $from = Carbon::parse($holiday->from_date);
            $to   = Carbon::parse($holiday->to_date);
            for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
                if ($date->between($startOfMonth, $endOfMonth)) {
                    $holidayMap[$date->format('Y-m-d')] = $holiday->holiday_name ?? 'Holiday';
                }
            }
        }

        /*
         * Build daily report.
         *
         * Every day is scored by AttendanceDayStatus (the one rule of the Shift / Attendance / Schedule merge) against the week this person was on THAT day
         * (RosterTimeline: effective-dated, so a change made today does not re-score last month). What that fixes, against the nine rules this report used to
         * share with other screens:
         *   - a person with NO roster reads `unset` ("schedule not set") on every day, not a month of `weekend` - and `employee.has_roster` says so;
         *   - lateness is compared to the MINUTE, with that weekday's own start time, and with the shift's grace only when the organisation has switched grace on;
         *   - a future working day is `upcoming`, no longer an absence that has not happened;
         *   - a working day with a punch-in and no punch-out, once the day is over, is `incomplete`.
         * Holidays and approved leave are read exactly as before (this report's own queries above).
         */
        $timeline = \App\Services\Attendance\RosterTimeline::load((int) $subInstituteId, [(int) $employee->id], $startOfMonth->format('Y-m-d'), $endOfMonth->format('Y-m-d'));

        $dailyReport = [];
        $presentCount = 0;
        $absentCount  = 0;
        $lateCount    = 0;
        $leaveCount   = 0;
        $holidayCount = 0;
        $weekendCount = 0;
        $unsetCount   = 0;

        $current = $startOfMonth->copy();
        while ($current->lte($endOfMonth)) {
            $dateStr   = $current->format('Y-m-d');
            $dayName   = $current->format('l'); // Monday, Tuesday...

            $record       = $attendanceRecords->get($dateStr);
            $leaveInfo    = $leaveMap[$dateStr] ?? null;
            $holidayName  = $holidayMap[$dateStr] ?? null;

            $result = $timeline->evaluate(
                (int) $employee->id,
                $dateStr,
                $record && $record->punchin_time ? (string) $record->punchin_time : null,
                $record && $record->punchout_time ? (string) $record->punchout_time : null,
                ['is_holiday' => $holidayName !== null, 'leave' => $leaveInfo ? 'leave' : null]
            );

            // `late` is a present day that started late: the report keeps `present` + `is_late`.
            $status       = $result['status'] === 'late' ? 'present' : $result['status'];

            // "Schedule not set" says nothing about what HAPPENED that day: a holiday, an approved leave and a punch are facts of their own and are still reported
            // (an unrostered person's approved leave stays a leave day). Only a day with nothing on it reads `unset`.
            if ($status === 'unset') {
                if ($holidayName !== null) {
                    $status = 'holiday';
                } elseif ($leaveInfo) {
                    $status = 'leave';
                } elseif ($record && $record->punchin_time) {
                    $status = $record->punchout_time ? 'present' : 'incomplete';
                }
            }
            $punchIn      = $record && $record->punchin_time  ? Carbon::parse($record->punchin_time)->format('H:i:s')  : null;
            $punchOut     = $record && $record->punchout_time ? Carbon::parse($record->punchout_time)->format('H:i:s') : null;
            $workingHours = null;
            $isLate       = $result['is_late'] && in_array($status, ['present', 'incomplete'], true);
            // The start of THIS weekday's shift ("09:00:00"), as the roster column used to be returned.
            $shiftTime    = $result['expected_in'] !== null ? $result['expected_in'] . ':00' : null;

            if ($status === 'holiday') {
                $holidayCount++;
            } elseif ($status === 'leave') {
                $leaveCount += $leaveInfo['day_type'] ?? 1;
            } elseif ($status === 'weekend') {
                $weekendCount++;
            } elseif ($status === 'unset') {
                $unsetCount++;
            } elseif ($status === 'absent') {
                $absentCount++;
            } elseif ($status === 'present') {
                $presentCount++;
            }

            if ($isLate) {
                $lateCount++;
            }

            if ($punchIn && $punchOut) {
                /*
                 * F-170. This read
                 *
                 *     Carbon::parse($punchout)->diffInMinutes(Carbon::parse($punchin))
                 *
                 * with no second argument. Under Carbon 3 (composer.json
                 * allows ^2.71 || ^3.0) diffInMinutes is SIGNED, and the
                 * operands are the wrong way round, so a normal day came
                 * back negative: for 09:59:16 -> 18:20:15 the difference is
                 * -501, floor(-501/60) is -9, -501 % 60 is -21 in PHP, and
                 * the sprintf produced "-9:-21" as the working hours.
                 *
                 * The rest of this codebase already knows: every other call
                 * site passes `true` for the absolute value, and three of
                 * them (HrmsController 523/529, 886/888, 912/916) still
                 * carry the un-absolute line commented out directly above
                 * the fixed one. This is the site that was missed.
                 */
                $diffMinutes = (int) Carbon::parse($record->punchin_time)
                    ->diffInMinutes(Carbon::parse($record->punchout_time), true);
                $workingHours = sprintf('%02d:%02d', intdiv($diffMinutes, 60), $diffMinutes % 60);
            }

            $dailyReport[] = [
                'date'           => $dateStr,
                'day_name'       => $dayName,
                'status'         => $status,
                'punchin_time'   => $punchIn,
                'punchout_time'  => $punchOut,
                'working_hours'  => $workingHours,
                'is_late'        => $isLate,
                'shift_time'     => $shiftTime,
                'leave'          => $leaveInfo,
                'holiday_name'   => $holidayName,
            ];

            $current->addDay();
        }
        $totalDays     = $startOfMonth->daysInMonth;
        $scheduledWorkingDays = $totalDays - $weekendCount - $holidayCount - $unsetCount;

        return response()->json([
            'status'  => 1,
            'message' => 'Success',
            'data'    => [
                'employee' => [
                    'id'           => $employee->id,
                    'name'         => trim(($employee->first_name ?? '') . ' ' . ($employee->middle_name ?? '') . ' ' . ($employee->last_name ?? '')),
                    'employee_id'  => $employee->employee_id,
                    // false = nobody has set which days this person works: their days read `unset`, not weekend or absent.
                    'has_roster'   => $timeline->hasRoster((int) $employee->id) || $timeline->hasAssignment((int) $employee->id, Carbon::today()->format('Y-m-d')),
                ],
                'month'    => $month,
                'summary'  => [
                    'total_days'      => $totalDays,
                    'present_days'    => $presentCount,
                    'absent_days'     => $absentCount,
                    'leave_days'      => $leaveCount,
                    'holiday_days'    => $holidayCount,
                    'late_days'       => $lateCount,
                    'weekend_days'    => $weekendCount,
                    'unset_days'      => $unsetCount,
                    'working_days'    => max(0, $scheduledWorkingDays),
                ],
                'daily_report' => $dailyReport
            ]
        ]);
    }
}
