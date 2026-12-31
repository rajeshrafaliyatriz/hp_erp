<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Attendance\Concerns\ResolvesAttendanceContext;
use App\Models\HRMS\HrmsAttendance;
use App\Services\Attendance\RosterTimeline;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Attendance self service API backing the Next.js Attendance Tracking screen.
 *
 * The legacy flow is HrmsController::hrmsAttendance (formType=MyAttendance),
 * ::hrmsAttendanceInTimeStore and ::hrmsAttendanceOutTimeStore on the stateful
 * `hrms-attendance*` web routes. Those keep working unchanged for the Blade
 * screens and the mobile app; this controller is the stateless API variant and
 * adds the calendar window, the resolved per day status (present / late /
 * leave / absent / holiday / week-off) and JSON punch responses.
 */
class AttendanceTrackingApiController extends Controller
{

    /**
     * The employee a punch is written FOR.
     *
     * G-ATT-SEC-01. punchIn() and punchOut() took the subject from
     * `$request->input('employee')` and never compared it to the caller, and the
     * route group carries NO middleware (routes/api.php:586-590) - so nothing
     * else supplied the check. An employee could clock a colleague in or out by
     * changing one parameter.
     *
     * These three routes are declared self-service in the route file itself
     * ("Self service - my attendance calendar and punches"), so the subject is
     * ALWAYS the caller. Administrative entry on someone else's behalf has its
     * own legacy endpoints (hrms-attendance-in-time/store), which are not these.
     *
     * A mismatched `employee` is REFUSED rather than silently ignored: silently
     * rewriting it would hide a client bug and make the audit trail disagree
     * with what the client believed it sent.
     */
    private function punchSubject(Request $request, array $context)
    {
        $callerId   = (int) $context['user_id'];
        $requested  = $request->input('employee');

        if ($requested !== null && $requested !== '' && (int) $requested !== $callerId) {
            return response()->json([
                'status'  => 0,
                'message' => 'You may only record your own attendance.',
            ], 403);
        }

        return $callerId;
    }

    /**
     * The employee a READ is about.
     *
     * ── CONTRAST punchSubject(), DIRECTLY ABOVE ─────────────────────────────
     *
     * punchSubject() is the employee a WRITE is FOR, and it is ALWAYS the
     * caller - a mismatched `employee` is refused outright. That refusal is the
     * only thing standing between an HR role and clocking a colleague in or out
     * (G-ATT-SEC-01), so the two helpers must never be unified. They sit side by
     * side deliberately, and a reader who wants to merge them should read this
     * paragraph first.
     *
     * **Do not call this from punchIn() or punchOut().**
     *
     * ── WHY A READ MAY NAME SOMEBODY ELSE ───────────────────────────────────
     *
     * The reported problem: HR corrected an employee's punch-in, opened that
     * employee's attendance page, and saw nothing - because every endpoint here
     * resolved its subject from the TOKEN and had no employee parameter at all.
     * The screen was answering for the HR user's own record, truthfully, about
     * the wrong person.
     *
     * ── THE PATTERN IS BORROWED, NOT INVENTED ───────────────────────────────
     *
     * AttendanceApiController::employeeMonthlyReport() has done exactly this
     * since F-159: validate, then allow the subject only for admin/hr (plus
     * executive/auditor there), 403 otherwise, bounded by the caller's own
     * tenant. This is that, narrowed to admin/hr because these endpoints are
     * reachable by every employee and the reporting roles have their own
     * screens.
     *
     * Roles come from RoleKey, never from the profile NAME - ten live tenants
     * have a profile whose name a substring test would have got wrong (D-010).
     *
     * @return int|\Illuminate\Http\JsonResponse  the subject id, or a refusal
     */
    private function readSubject(Request $request, array $context)
    {
        $callerId  = (int) $context['user_id'];
        $requested = $request->input('employee') ?? $request->input('user_id');

        // Absent, blank, or the caller themselves: the overwhelmingly common
        // case, and no role lookup is worth doing for it.
        if ($requested === null || $requested === '' || (int) $requested === $callerId) {
            return $callerId;
        }

        if (!RoleKey::satisfies(RoleKey::forUserId($callerId), ['admin', 'hr'])) {
            return response()->json([
                'status'  => 0,
                'message' => 'You may only view your own attendance.',
            ], 403);
        }

        $subjectId = (int) $requested;

        /*
         * An HR manager is HR for one organisation, not for all twelve. 404
         * rather than 403, so a refusal does not confirm that an employee id
         * exists in somebody else's organisation.
         */
        $inTenant = DB::table('tbluser')
            ->where('id', $subjectId)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->exists();

        if (!$inTenant) {
            return response()->json([
                'status'  => 0,
                'message' => 'That employee is not in your organisation.',
            ], 404);
        }

        return $subjectId;
    }

    use ResolvesAttendanceContext;

    private const WEEKDAY_NAMES = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    /**
     * Where an employee worked. hrms_attendances.work_mode, added in Sprint 2.
     *
     * The dashboard's Location column rendered the constant 'Office' for every
     * row (F-115) beside a "Mark WFH" button that did nothing (F-112), because
     * the product had nowhere to record this.
     */
    private const WORK_MODES = ['office', 'home', 'field'];

    /**
     * GET /api/attendance/my-attendance
     *
     * Punch rows for the requested window plus a day by day calendar and the
     * period totals. Defaults to the running month when no range is given.
     */
    public function myAttendance(Request $request)
    {
        $context = $this->attendanceContext($request);

        if (!is_array($context)) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];

        // The subject - the caller, unless admin/hr named somebody in their own
        // organisation. See readSubject().
        $userId = $this->readSubject($request, $context);

        if (!is_int($userId)) {
            return $userId;
        }

        if (!$userId) {
            return response()->json(['status' => 0, 'message' => 'user_id is required'], 400);
        }

        $today = Carbon::now()->startOfDay();

        // Calendar window. Falls back to the current month so callers that omit
        // the range keep getting the running month.
        $fromDate = $request->filled('from_date')
            ? Carbon::parse($request->input('from_date'))->startOfDay()
            : $today->copy()->startOfMonth();
        $toDate = $request->filled('to_date')
            ? Carbon::parse($request->input('to_date'))->startOfDay()
            : $today->copy()->endOfMonth();

        if ($toDate->lt($fromDate)) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $rangeStart = $fromDate->format('Y-m-d');
        $rangeEnd = $toDate->format('Y-m-d');

        /*
         * Tenant-scoped, and the null guard is new.
         *
         * Both were safe only while $userId could not be anything but the
         * caller. Now that an admin/hr caller can name a subject, this is the
         * second line of defence behind readSubject()'s own tenant check - and
         * $employee is dereferenced unguarded further down (->{$weekdayName}),
         * which would have thrown on a miss.
         */
        $employee = DB::table('tbluser')
            ->where('id', $userId)
            ->where('sub_institute_id', $subInstituteId)
            ->first();

        if (!$employee) {
            return response()->json([
                'status'  => 0,
                'message' => 'That employee is not in your organisation.',
            ], 404);
        }

        $leaveDates = $this->leaveDates($userId, $subInstituteId, $rangeStart, $rangeEnd);
        $holidayDates = $this->holidayDates($subInstituteId, $employee->department_id ?? null, $rangeStart, $rangeEnd);

        // Shift / Attendance / Schedule merge: every day is scored by AttendanceDayStatus against the week this person was on THAT day.
        $timeline = RosterTimeline::load((int) $subInstituteId, [(int) $userId], $rangeStart, $rangeEnd);

        $attendanceData = HrmsAttendance::with([
            'getUser' => function ($query) {
                $query->select(
                    'tbluser.id',
                    DB::raw('CONCAT_WS(" ", COALESCE(first_name,"-"), COALESCE(middle_name,"-"), COALESCE(last_name,"-")) as employee_name')
                );
            },
            'getDepartment' => function ($query) {
                $query->select(
                    'hrms_departments.id',
                    'department'
                );
            },
        ])
            ->where([['user_id', $userId], ['sub_institute_id', $subInstituteId], ['status', 1]])
            ->whereNull('deleted_at')
            ->whereBetween('day', [$rangeStart, $rangeEnd])
            ->orderBy('day')
            ->get()
            ->map(function ($item) use ($timeline, $userId) {
                $item->employee_name = $item->getUser ? $item->getUser->employee_name : '';
                $item->department = $item->getDepartment ? $item->getDepartment->department : '';
                unset($item->getUser);
                unset($item->getDepartment);
                $item->attendance_status = $this->punchStatus($item, $timeline, (int) $userId);

                return $item;
            });

        $punchedDays = [];
        foreach ($attendanceData as $entry) {
            $punchedDays[Carbon::parse($entry->day)->format('Y-m-d')] = $entry;
        }

        // A day is scheduled from the week the employee was on that day. A person nobody has set a week for (no working day and no recorded schedule) is NOT assumed
        // to work Monday to Saturday any more (the old fallback made every elapsed day of theirs an absence, while the Monthly report called the same days weekend):
        // their days stay unmarked and `has_roster` says why.
        $hasRoster = $timeline->hasRoster((int) $userId) || $timeline->hasAssignment((int) $userId, $today->format('Y-m-d'));

        $calendar = [];
        $totalDays = $presentDays = $lateDays = $leaveDays = $absentDays = $holidayCount = $workingDays = 0;

        for ($date = $fromDate->copy(); $date->lte($toDate); $date->addDay()) {
            $totalDays++;
            $key = $date->format('Y-m-d');
            $dayName = strtolower($date->format('l'));
            $isWorkingDay = (bool) ($this->weekDay($timeline->week((int) $userId, $key), $dayName)['is_working'] ?? false);
            $isHoliday = isset($holidayDates[$key]);
            $status = null;

            if (isset($punchedDays[$key])) {
                $status = $punchedDays[$key]->attendance_status;
            } elseif (isset($leaveDates[$key])) {
                $status = 'leave';
            } elseif ($timeline->evaluate((int) $userId, $key, null, null, ['is_holiday' => $isHoliday])['status'] === 'absent') {
                // Only elapsed scheduled days can be marked absent. Today is
                // still open, and future days, holidays, week-offs and a
                // person with no schedule set stay unmarked.
                $status = 'absent';
            }

            if ($isWorkingDay && !$isHoliday) {
                $workingDays++;
            }
            if ($isHoliday) {
                $holidayCount++;
            }

            switch ($status) {
                case 'present':
                    $presentDays++;
                    break;
                case 'late':
                    $lateDays++;
                    break;
                case 'leave':
                    $leaveDays++;
                    break;
                case 'absent':
                    $absentDays++;
                    break;
            }

            $calendar[] = [
                'date' => $key,
                'day_name' => $date->format('l'),
                'status' => $status,
                'is_working_day' => $isWorkingDay,
                'is_holiday' => $isHoliday,
                'holiday_name' => $isHoliday ? $holidayDates[$key] : null,
                'leave_type' => $leaveDates[$key]['leave_type'] ?? null,
                'day_type' => $leaveDates[$key]['day_type'] ?? null,
                'punchin_time' => isset($punchedDays[$key]) ? $punchedDays[$key]->punchin_time : null,
                'punchout_time' => isset($punchedDays[$key]) ? $punchedDays[$key]->punchout_time : null,
                'timestamp_diff' => isset($punchedDays[$key]) ? $punchedDays[$key]->timestamp_diff : null,
                'work_mode' => isset($punchedDays[$key]) ? ($punchedDays[$key]->work_mode ?? 'office') : null,
            ];
        }

        return response()->json([
            'status' => 1,
            'message' => 'Success to Find Data',
            'fromDate' => $rangeStart,
            'toDate' => $rangeEnd,
            'daysInMonth' => $totalDays,
            'workingDays' => $workingDays,
            'holidays' => $holidayCount,
            'presentDays' => $presentDays,
            'lateDays' => $lateDays,
            'leaveDays' => $leaveDays,
            'absentDays' => $absentDays,
            'percentege' => $workingDays > 0
                ? round((($presentDays + $lateDays) / $workingDays) * 100, 2)
                : 0,
            // false = nobody has set which days this person works: nothing is marked absent, and the screen can say "schedule not set".
            'has_roster' => $hasRoster,
            'calendar' => $calendar,
            'attendanceData' => $attendanceData,
        ]);
    }

    /**
     * GET /api/attendance/self-summary
     *
     * Everything the Attendance Tracking dashboard needs about the CALLER that
     * is not already served by an existing endpoint: today's roster, the alerts
     * that matter, and how many of their own requests are outstanding.
     *
     * It exists because those three widgets were rendering literals. The alerts
     * panel showed every employee in every tenant the same four lines - "Missing
     * Punch-Out (Jun 18)", "Regularization Pending (1)" - and the requests tile
     * the same four counts, forever (F-98). The shift ring was drawn against
     * SHIFT_TOTAL_MINUTES = 510, a constant (F-113).
     *
     * Deliberately NOT served here: leave balance and upcoming holidays. Those
     * already have correct, tenant-scoped endpoints - /api/leave/balances and
     * /api/leave/holidays/upcoming - and the dashboard now calls them. Copying
     * them into an attendance response would be a second implementation of a
     * number the product must agree with itself about.
     */
    public function selfSummary(Request $request)
    {
        $context = $this->attendanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $subInstituteId  = (int) $context['sub_institute_id'];
        $today           = Carbon::today();

        $subject = $this->readSubject($request, $context);

        if (!is_int($subject)) {
            return $subject;
        }

        $userId = $subject;

        $employee = DB::table('tbluser')
            ->where('id', $userId)
            ->where('sub_institute_id', $subInstituteId)
            ->first();

        if (!$employee) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        return response()->json([
            'status'   => 1,
            'message'  => 'Success to Find Data',
            'date'     => $today->toDateString(),
            'shift'    => $this->rosterForDay($employee, $today),
            'work_mode' => DB::table('hrms_attendances')
                ->where('user_id', $userId)
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->whereDate('day', $today->toDateString())
                ->value('work_mode'),
            'alerts'   => $this->attendanceAlerts($employee, $subInstituteId, $today),
            'requests' => $this->myRequestSummary($userId, $subInstituteId),
        ]);
    }

    /**
     * The employee's expected in / out for one date, from their own roster.
     *
     * The roster lives on tbluser as fourteen `time` columns - monday_in_date /
     * monday_out_date through sunday_* - written by the bulk shift update from
     * a tbluser_shift_master template. It is populated for 102 of 122 active
     * users in tenant 3, so this is real data, not a placeholder.
     *
     * `source` is returned so the UI can be honest: an employee with no roster
     * is told so rather than shown an invented 8h30m shift.
     */
    private function rosterForDay(object $employee, Carbon $date): array
    {
        $weekday  = strtolower($date->format('l'));
        $inTime   = $employee->{$weekday . '_in_date'}  ?? null;
        $outTime  = $employee->{$weekday . '_out_date'} ?? null;

        // tbluser.<weekday> is the working-day flag the calendar already uses.
        $flagged  = property_exists($employee, $weekday) ? !empty($employee->{$weekday}) : false;

        if (!$inTime || !$outTime) {
            return [
                'is_working_day'   => $flagged,
                'expected_in'      => null,
                'expected_out'     => null,
                'expected_minutes' => null,
                'source'           => 'none',
            ];
        }

        $start = Carbon::parse($date->toDateString() . ' ' . $inTime);
        $end   = Carbon::parse($date->toDateString() . ' ' . $outTime);

        // An end before the start is an overnight shift, not bad data - the
        // third row of tbluser_shift_master on the deployment that has it reads
        // 09:30 to 07:00. Roll it forward a day rather than returning a
        // negative length.
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return [
            'is_working_day'   => true,
            'expected_in'      => $start->format('H:i'),
            'expected_out'     => $end->format('H:i'),
            'expected_minutes' => $start->diffInMinutes($end),
            'source'           => 'roster',
        ];
    }

    /**
     * Real alerts, derived from the caller's own punches.
     *
     * Ordered most-actionable first. An empty array is a valid, meaningful
     * answer and the UI says so - which the hardcoded version could never do.
     */
    private function attendanceAlerts(object $employee, int $subInstituteId, Carbon $today): array
    {
        $userId      = (int) $employee->id;
        $windowStart = $today->copy()->subDays(30)->toDateString();
        $alerts      = [];

        $rows = DB::table('hrms_attendances')
            ->where('user_id', $userId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->whereBetween('day', [$windowStart, $today->toDateString()])
            ->orderByDesc('day')
            ->get(['id', 'day', 'punchin_time', 'punchout_time']);

        // 1. Still clocked in today.
        $todayRow = $rows->first(fn ($row) => Carbon::parse($row->day)->isSameDay($today));
        if ($todayRow && $todayRow->punchin_time && !$todayRow->punchout_time) {
            $alerts[] = [
                'id'       => 'open-shift',
                'text'     => 'You are still clocked in from ' . Carbon::parse($todayRow->punchin_time)->format('h:i A'),
                'severity' => 'info',
                'date'     => $today->toDateString(),
            ];
        }

        // 2. Past days with a punch in and no punch out. These are what
        //    regularisation exists for, so each one names its date.
        $missing = $rows->filter(fn ($row) => $row->punchin_time
            && !$row->punchout_time
            && !Carbon::parse($row->day)->isSameDay($today));

        foreach ($missing->take(3) as $row) {
            $alerts[] = [
                'id'       => 'missing-punch-out-' . $row->id,
                'text'     => 'Missing punch-out on ' . Carbon::parse($row->day)->format('d M'),
                'severity' => 'critical',
                'date'     => Carbon::parse($row->day)->toDateString(),
            ];
        }

        if ($missing->count() > 3) {
            $alerts[] = [
                'id'       => 'missing-punch-out-more',
                'text'     => ($missing->count() - 3) . ' more days are missing a punch-out',
                'severity' => 'critical',
                'date'     => null,
            ];
        }

        // 3. Late arrivals against the week the employee was on each day, this month (the same one rule as the calendar: to the minute, that weekday's own start).
        $timeline = RosterTimeline::load($subInstituteId, [$userId], $windowStart, $today->toDateString());
        $lateCount = 0;
        foreach ($rows as $row) {
            $day = Carbon::parse($row->day);
            if (!$day->isSameMonth($today) || !$row->punchin_time) {
                continue;
            }
            if ($timeline->evaluate($userId, $day->format('Y-m-d'), (string) $row->punchin_time, $row->punchout_time ? (string) $row->punchout_time : null)['is_late']) {
                $lateCount++;
            }
        }

        if ($lateCount > 0) {
            $alerts[] = [
                'id'       => 'late-arrivals',
                'text'     => $lateCount . ' late ' . ($lateCount === 1 ? 'arrival' : 'arrivals') . ' this month',
                'severity' => 'warning',
                'date'     => null,
            ];
        }

        return $alerts;
    }

    /** The caller's own outstanding requests, by type. */
    private function myRequestSummary(int $userId, int $subInstituteId): array
    {
        $leave = DB::table('hrms_emp_leaves')
            ->where('user_id', $userId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->selectRaw("
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END)  AS pending,
                SUM(CASE WHEN status IN ('approved','approved_lwp') THEN 1 ELSE 0 END) AS approved,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected
            ")
            ->first();

        $regularisation = DB::table('hrms_attendance_regularisations')
            ->where('user_id', $userId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->selectRaw("
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END)  AS pending,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS approved,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected
            ")
            ->first();

        return [
            [
                'id'       => 'leave',
                'type'     => 'Leave Requests',
                'pending'  => (int) ($leave->pending ?? 0),
                'approved' => (int) ($leave->approved ?? 0),
                'rejected' => (int) ($leave->rejected ?? 0),
            ],
            [
                'id'       => 'regularisation',
                'type'     => 'Regularisation',
                'pending'  => (int) ($regularisation->pending ?? 0),
                'approved' => (int) ($regularisation->approved ?? 0),
                'rejected' => (int) ($regularisation->rejected ?? 0),
            ],
        ];
    }

    /**
     * Refuse to re-punch a day that is already closed.
     *
     * ── WHAT THIS STOPS ────────────────────────────────────────────────────
     *
     * When HR corrects a full day through the attendance desk - a punch-in AND
     * a punch-out - the employee's own screen shows a green "Punch In" again,
     * because its `activeShift` test is "punched in and NOT punched out". One
     * click used to run straight into the update branch below, which sets
     * punchin_time to the current clock and NULLS punchout_time and
     * timestamp_diff.
     *
     * So a single click destroyed the correction, discarded the punch-out, and
     * erased the worked duration - a number PayrollController reads - while
     * hrms_attendance_edits went on recording that the correction had been
     * applied. The screen said the day was open; the database said it was
     * closed; the employee's pay followed the screen.
     *
     * ── WHY A REFUSAL, AND NOT THE ALTERNATIVES ───────────────────────────
     *
     * An "I really mean it" flag from the client was the obvious fix and is the
     * worst one: it is a control the server cannot audit, and the frontend
     * would set it to make the button work, which is how the flag becomes
     * permanently 1 and the bug comes back wearing a parameter.
     *
     * Auto-filing a regularisation is the right destination and the wrong
     * mechanism: that path requires a `reason`, a punch form has no reason
     * field, and the employee who pressed "Punch In" would be told their
     * request was submitted.
     *
     * So: refuse, and name the two times so the message is actionable.
     *
     * 409 rather than 422 - the request is well formed; the refusal is about
     * the state of the resource. `next_action` is there so a client branches on
     * a field instead of matching this English.
     *
     * ── DELIBERATELY NARROW ───────────────────────────────────────────────
     *
     * Only a day with BOTH times is refused. A day with a punch-in and no
     * punch-out still re-punches exactly as before - that is the legitimate
     * "punched in on the wrong device" case punchIn()'s docblock describes, and
     * nothing is lost by letting it through.
     *
     * @return \Illuminate\Http\JsonResponse|null  the refusal, or null to proceed
     */
    private function closedDayRefusal(?object $row, string $day)
    {
        if (!$row || !$row->punchin_time || !$row->punchout_time) {
            return null;
        }

        return response()->json([
            'status'  => 0,
            'message' => 'This day is already recorded as worked - in at '
                . Carbon::parse($row->punchin_time)->format('h:i A') . ', out at '
                . Carbon::parse($row->punchout_time)->format('h:i A')
                . '. If those times are wrong, raise a correction request rather than'
                . ' punching again.',
            'data'    => [
                'day'           => $day,
                'punchin_time'  => $row->punchin_time,
                'punchout_time' => $row->punchout_time,
                'next_action'   => 'regularisation',
            ],
        ], 409);
    }

    /**
     * POST /api/attendance/punch-in
     *
     * Re-punching an OPEN day resets the out side of the row so the day does
     * not keep a stale punch out / duration from the previous punch.
     *
     * Re-punching a CLOSED day - one that already has both times - is refused.
     * See closedDayRefusal() for what that used to destroy.
     */
    public function punchIn(Request $request)
    {
        $context = $this->attendanceContext($request);

        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'employee'  => 'required',
            'indate'    => 'required',
            'intime'    => 'required',
            // Where they are working from. Optional so existing callers (the
            // mobile app, the Blade screens) keep working unchanged and get the
            // column default. F-112 / F-115.
            'work_mode' => 'nullable|in:' . implode(',', self::WORK_MODES),
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $employeeId = $this->punchSubject($request, $context);
        if (!is_int($employeeId)) {
            return $employeeId;
        }

        $subInstituteId = $context['sub_institute_id'];
        $formattedDate = Carbon::parse($request->input('indate'))->format('Y-m-d');

        // nobody punches in for a day after their last working day, whoever presses the button (S2 / E, 30 Dec 2026)
        if ($leftSentence = \App\Support\CurrentEmployee::punchRefusal((int) $employeeId, $formattedDate)) {
            return response()->json(['status' => 0, 'message' => $leftSentence], 422);
        }

        $record = HrmsAttendance::where('user_id', $employeeId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereDate('day', $formattedDate)
            ->first();

        if ($record) {
            // The row this is about to overwrite - checked before anything is
            // assigned, because what follows nulls punchout_time and
            // timestamp_diff unconditionally.
            if ($refusal = $this->closedDayRefusal($record, $formattedDate)) {
                return $refusal;
            }

            $record->punchin_time = Carbon::parse($formattedDate . ' ' . $request->input('intime'))->format('Y-m-d H:i:s');
            $record->punchout_time = null;
            $record->timestamp_diff = null;
            $record->ipaddress_in = $request->ip();
            $record->ipaddress_out = null;
            $record->in_note = 1;
            $record->out_note = 0;
            $record->work_mode = $request->input('work_mode', 'office');
            $record->save();
        } else {
            $record = new HrmsAttendance();
            $record->user_id = $employeeId;
            $record->punchin_time = Carbon::parse($formattedDate . ' ' . $request->input('intime'))->format('Y-m-d H:i:s');
            $record->day = $formattedDate;
            $record->in_note = 1;
            $record->ipaddress_in = $request->ip();
            $record->work_mode = $request->input('work_mode', 'office');
            $record->sub_institute_id = $subInstituteId;
            $record->save();
        }

        return response()->json([
            'status' => 1,
            'message' => 'Attendance punch in saved successfully',
            'attendanceData' => $record,
        ]);
    }

    /**
     * POST /api/attendance/punch-out
     */
    public function punchOut(Request $request)
    {
        $context = $this->attendanceContext($request);

        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'employee' => 'required',
            'outdate'  => 'required',
            'outtime'  => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $employeeId = $this->punchSubject($request, $context);
        if (!is_int($employeeId)) {
            return $employeeId;
        }

        $subInstituteId = $context['sub_institute_id'];
        $dateOnly = Carbon::parse($request->input('outdate'))->format('Y-m-d');
        $punchoutTime = $request->input('outtime')
            ? Carbon::parse($request->input('outdate') . ' ' . $request->input('outtime'))
            : null;

        // Either the open row for the day, or the latest one when a time was sent.
        $attendance = HrmsAttendance::where('user_id', $employeeId)
            ->where('sub_institute_id', $subInstituteId)
            ->where('day', $dateOnly)
            ->when(!$punchoutTime, function ($query) {
                return $query->whereNull('punchout_time');
            }, function ($query) {
                return $query->orderBy('id', 'desc');
            })
            ->first();

        if ($attendance) {
            // Reachable with a closed row only when an outtime was supplied -
            // the no-outtime lookup above requires punchout_time to be NULL.
            if ($refusal = $this->closedDayRefusal($attendance, $dateOnly)) {
                return $refusal;
            }

            $attendance->punchout_time = $punchoutTime?->format('Y-m-d H:i:s');
            $attendance->ipaddress_out = $request->ip();
            $attendance->out_note = 1;

            if ($punchoutTime && $attendance->punchin_time) {
                $attendance->timestamp_diff = $this->durationBetween(
                    Carbon::parse($attendance->punchin_time),
                    $punchoutTime
                );
            }

            $attendance->save();
        } else {
            // No open row for the day. Historically this overwrote the latest
            // row with the current time; see the guard below.
            $existingRecord = HrmsAttendance::where([
                ['user_id', $employeeId],
                ['sub_institute_id', $subInstituteId],
                ['day', $dateOnly],
            ])->orderBy('id', 'desc')->first();

            // THE WORSE OF THE TWO PATHS. Reached when the day has no OPEN row,
            // which on a corrected day means it is closed - and this branch then
            // replaced the punch-out with the current clock and recomputed the
            // duration from it. The comment above it said "overwrite with the
            // current time" as though that were the intent; for a day HR had
            // just corrected it was data loss.
            if ($refusal = $this->closedDayRefusal($existingRecord, $dateOnly)) {
                return $refusal;
            }

            if ($existingRecord && $existingRecord->punchin_time) {
                $now = Carbon::now();

                $existingRecord->punchout_time = ($request->input('outtime') == '') ? null : $now->format('Y-m-d H:i:s');
                $existingRecord->ipaddress_out = $request->ip();
                $existingRecord->out_note = 1;
                $existingRecord->timestamp_diff = $this->durationBetween(
                    Carbon::parse($existingRecord->punchin_time),
                    $now
                );
                $existingRecord->save();

                $attendance = $existingRecord;
            }
        }

        if (!$attendance) {
            return response()->json([
                'status' => 0,
                'message' => 'No punch in record found for this employee and date',
            ], 404);
        }

        return response()->json([
            'status' => 1,
            'message' => 'Attendance punch out saved successfully',
            'attendanceData' => $attendance,
        ]);
    }

    /** Absolute difference between two punches as HH:MM. */
    private function durationBetween(Carbon $punchIn, Carbon $punchOut): string
    {
        $min = (int) $punchOut->diffInMinutes($punchIn, true);

        return sprintf('%02d:%02d', floor($min / 60), $min % 60);
    }

    /**
     * Approved leave days for an employee, keyed by Y-m-d.
     */
    private function leaveDates($userId, $subInstituteId, $rangeStart, $rangeEnd): array
    {
        // Master Setup, Track 1c. An organisation whose leave engine is on also shows its unpaid leave (`approved_lwp`, the unpaid part of a request) as a leave day, labelled as unpaid:
        // without this the day looked like an absence. Every other organisation: approved leave only, as ever.
        $engineOn = \App\Services\Leave\Policy\LeaveEngineSwitch::isOn((int) $subInstituteId);

        $leaves = DB::table('hrms_emp_leaves as hel')
            ->leftJoin('hrms_leave_types as hlt', 'hlt.id', '=', 'hel.leave_type_id')
            ->select('hel.from_date', 'hel.to_date', 'hel.day_type', 'hlt.leave_type', 'hel.status')
            ->where('hel.user_id', $userId)
            ->where('hel.sub_institute_id', $subInstituteId)
            ->when($engineOn, fn ($q) => $q->whereIn('hel.status', ['approved', 'approved_lwp']), fn ($q) => $q->where('hel.status', 'approved'))
            ->whereNull('hel.deleted_at')
            ->where('hel.from_date', '<=', $rangeEnd)
            ->where('hel.to_date', '>=', $rangeStart)
            ->get();

        $leaveDates = [];

        foreach ($leaves as $leave) {
            if (empty($leave->from_date)) {
                continue;
            }

            $start = Carbon::parse($leave->from_date)->startOfDay();
            $end = Carbon::parse($leave->to_date ?: $leave->from_date)->startOfDay();

            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                $leaveDates[$date->format('Y-m-d')] = [
                    'leave_type' => $leave->status === 'approved_lwp' ? trim(($leave->leave_type ?? 'Leave') . ' (unpaid)') : ($leave->leave_type ?? null),
                    'day_type' => $leave->day_type ?? null,
                ];
            }
        }

        return $leaveDates;
    }

    /**
     * Holiday days that apply to a department, keyed by Y-m-d => holiday name.
     */
    private function holidayDates($subInstituteId, $departmentId, $rangeStart, $rangeEnd): array
    {
        $holidays = DB::table('hrms_holidays')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->where('from_date', '<=', $rangeEnd)
            ->where('to_date', '>=', $rangeStart)
            ->when($departmentId, function ($q) use ($departmentId) {
                // A holiday with no department applies institute-wide.
                $q->where(function ($q) use ($departmentId) {
                    $q->whereNull('department')
                        ->orWhere('department', '')
                        ->orWhere('department', '0')
                        ->orWhereRaw('FIND_IN_SET(?, department)', [$departmentId]);
                });
            })
            ->get();

        $holidayDates = [];

        foreach ($holidays as $holiday) {
            if (empty($holiday->from_date)) {
                continue;
            }

            $start = Carbon::parse($holiday->from_date)->startOfDay();
            $end = Carbon::parse($holiday->to_date ?: $holiday->from_date)->startOfDay();

            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                $holidayDates[$date->format('Y-m-d')] = $holiday->holiday_name ?: 'Holiday';
            }
        }

        return $holidayDates;
    }

    /**
     * Resolve a punched day as "late" or "present" against the week the employee was on THAT day (AttendanceDayStatus: to the minute, that weekday's own
     * start time, the shift's grace only when the organisation switched it on). null when there is no punch-in. A person with no start time is never late.
     */
    private function punchStatus($attendance, RosterTimeline $timeline, int $userId): ?string
    {
        if (empty($attendance->punchin_time)) {
            return null;
        }

        try {
            $day = Carbon::parse($attendance->day)->format('Y-m-d');

            return $timeline->evaluate(
                $userId,
                $day,
                (string) $attendance->punchin_time,
                !empty($attendance->punchout_time) ? (string) $attendance->punchout_time : null
            )['is_late'] ? 'late' : 'present';
        } catch (\Exception $e) {
            return 'present';
        }
    }

    /** One weekday's entry of a ShiftWeek-normalised week. */
    private function weekDay(array $week, string $weekday): array
    {
        foreach ($week as $entry) {
            if (($entry['weekday'] ?? null) === $weekday) {
                return $entry;
            }
        }

        return [];
    }
}
