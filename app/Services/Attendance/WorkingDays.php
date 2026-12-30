<?php

namespace App\Services\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE ONE PLACE that answers "for this person and this date range, which dates are working days, which are weekly offs, which are company holidays".
 *
 * Payroll, leave, final dues and the exit all have to read the SAME week of the SAME person. Until now each of them decided for itself (payroll counted Sundays and nothing
 * else; attendance read the roster; leave read `hrms_weekdays`). This is the shared answer. It is two things:
 *
 *   `classify`   PURE. A callable that says which week a person is on for a date, the holidays, the range: back comes a `WorkingCalendar`. No database, no clock, no
 *                container: everything below `classify` is unit-testable with arrays (tests/Unit/Attendance/WorkingDaysTest.php) and is checked against an independent
 *                oracle written in Python (tests/Fixtures/working_days/oracle_cases.json, made by Docs/week-2026-12-28/evidence-s2/tools/working_days_oracle.py).
 *   `forUsers`   the loader. Reads each person's week through `RosterTimeline` (the same call the attendance screens use, so payroll and the Attendance grid get the same
 *                week by construction), the holidays in ONE query, and the department defaults only when somebody has nothing of their own: a handful of queries for a whole
 *                organisation and month, never one set per employee (F-121 once made Monthly Payroll time out on exactly that).
 *
 * ── WHICH WEEK, PER DATE (a shift change in the middle of a month works) ───────────────────────────────────────────────────────────────────────────────────────────
 *   1. the person's own week for that date: a closed `hrms_shift_assignments` period answers from its snapshot (source `assignment`), otherwise the live `tbluser` roster
 *      columns (source `live_columns`);
 *   2. if that week has no working day AND no schedule was ever recorded for the person on that date: the person's department default shift (`department_default`).
 *      The default is read only here as a gap filler, never over a person's own columns: it is applied at hire today, and letting it beat existing rosters would flip
 *      people and disagree with attendance;
 *   3. if still nothing: the caller's fallback week (`org_default`). Payroll passes `sundayOffWeek()`, which is exactly what it has always done (every Sunday is the weekly
 *      off, Monday to Saturday work), so a person with no roster keeps the same pay. Without a fallback the dates are `not_set`.
 *   A week with no working day that WAS recorded (an assignment row exists) is a decision, not a gap: every date is a weekly off.
 *
 * ── LIMITS, SAID PLAINLY ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *   - A week is seven yes/no days (`ShiftWeek::normalise` keeps only weekday, is_working and the two times, and `hrms_shift_days` holds one row per weekday), so a pattern
 *     such as "2nd and 4th Saturday off" cannot be expressed anywhere in the product today. It is not invented here.
 *   - `hrms_weekdays` (leave weights), the `org.working_days` setting and `RosterWriter::usualWorkingMask` (hire hours) are other "weekly" sources; none is read here.
 *   - Holidays follow the attendance and leave readers (a range overlapping the dates, deleted rows skipped, an empty department or '0' means the whole organisation).
 *     Payroll used to read them differently; that difference is reported by the payroll change, not hidden here.
 */
final class WorkingDays
{
    public const WORKING = 'working';

    public const WEEKLY_OFF = 'weekly_off';

    public const HOLIDAY = 'holiday';

    public const NOT_SET = 'not_set';

    public const NOT_EMPLOYED = 'not_employed';

    public const SOURCE_ASSIGNMENT = 'assignment';

    public const SOURCE_LIVE_COLUMNS = 'live_columns';

    public const SOURCE_DEPARTMENT_DEFAULT = 'department_default';

    public const SOURCE_ORG_DEFAULT = 'org_default';

    public const SOURCE_NONE = 'none';

    /** The longest range one call classifies (about two years): a guard against a runaway loop, not a business rule. */
    public const MAX_DAYS = 800;

    /** Monday to Saturday work, Sunday is the weekly off: the rule payroll has always applied to everybody. */
    public static function sundayOffWeek(): array
    {
        $week = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'] as $day) {
            $week[] = ['weekday' => $day, 'is_working' => true, 'in_time' => null, 'out_time' => null];
        }

        return ShiftWeek::normalise($week);
    }

    // ── the pure part ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  callable(string):array{week:array,source:string,recorded:bool}  $weekOn  the person's own week on a date ('Y-m-d'), the source that gave it, and whether
     *                                                                                  a schedule was recorded for them on that date (an all-off week then means "no working days")
     * @param  list<array{from:string,to:string,departments:?array<int,int>,name?:?string,day_type?:string}>  $holidays  see `holidayFromRow`
     * @param  array{department_week?:?array,fallback_week?:?array,employed?:?array{from?:?string,to?:?string}}  $options
     *         `department_week`  the person's department default week (step 2), `fallback_week` the caller's fallback (step 3), `employed` the first and last day the person is
     *         employed: a date outside it is `not_employed`
     */
    public static function classify(callable $weekOn, array $holidays, ?int $departmentId, string $from, string $to, array $options = []): WorkingCalendar
    {
        $start = self::day($from);
        $end   = self::day($to);
        if ($end < $start) {
            throw new InvalidArgumentException('The end of the range is before its start.');
        }
        if ((int) $start->diff($end)->days + 1 > self::MAX_DAYS) {
            throw new InvalidArgumentException('A range of more than ' . self::MAX_DAYS . ' days is not classified in one call.');
        }

        $departmentWeek = self::usableWeek($options['department_week'] ?? null);
        $fallbackWeek   = self::usableWeek($options['fallback_week'] ?? null);
        $employedFrom   = self::realDate($options['employed']['from'] ?? null);
        $employedTo     = self::realDate($options['employed']['to'] ?? null);

        $days = [];
        for ($cursor = $start; $cursor <= $end; $cursor = $cursor->modify('+1 day')) {
            $date = $cursor->format('Y-m-d');

            if (($employedFrom !== null && $date < $employedFrom) || ($employedTo !== null && $date > $employedTo)) {
                $days[$date] = ['kind' => self::NOT_EMPLOYED, 'source' => self::SOURCE_NONE, 'weekly_off' => false, 'holiday' => null];

                continue;
            }

            $answer = $weekOn($date);
            $week   = ShiftWeek::normalise($answer['week'] ?? []);
            $source = (string) ($answer['source'] ?? self::SOURCE_NONE);
            $gap    = false;

            if (! ShiftWeek::hasWorkingDay($week) && empty($answer['recorded'])) {
                if ($departmentWeek !== null) {
                    $week   = $departmentWeek;
                    $source = self::SOURCE_DEPARTMENT_DEFAULT;
                } elseif ($fallbackWeek !== null) {
                    $week   = $fallbackWeek;
                    $source = self::SOURCE_ORG_DEFAULT;
                } else {
                    $gap    = true;
                    $source = self::SOURCE_NONE;
                }
            }

            $off     = ! $gap && ! $week[((int) $cursor->format('N')) - 1]['is_working'];
            $holiday = self::holidayOn($holidays, $departmentId, $date);

            $days[$date] = [
                'kind'       => $holiday !== null ? self::HOLIDAY : ($gap ? self::NOT_SET : ($off ? self::WEEKLY_OFF : self::WORKING)),
                'source'     => $source,
                'weekly_off' => $off,
                'holiday'    => $holiday,
            ];
        }

        return new WorkingCalendar($days);
    }

    /**
     * A `hrms_holidays` row (array or object) as `classify` wants it, or null when it names no real day.
     *
     * `department` is a comma list of department ids; empty or '0' means the whole organisation (the reading the attendance and leave code use). A list that holds no
     * usable id reads as "nobody", as `FIND_IN_SET` would. A `to_date` that is missing, a zero date or before the start means a one-day holiday on `from_date`.
     *
     * @return array{from:string,to:string,departments:?array<int,int>,name:?string,day_type:string}|null
     */
    public static function holidayFromRow(object|array $row): ?array
    {
        $row  = (array) $row;
        $from = self::realDate($row['from_date'] ?? null);
        if ($from === null) {
            return null;
        }

        $to = self::realDate($row['to_date'] ?? null);
        if ($to === null || $to < $from) {
            $to = $from;
        }

        $department = trim((string) ($row['department'] ?? ''));

        return [
            'from'        => $from,
            'to'          => $to,
            'departments' => $department === '' || $department === '0'
                ? null
                : array_values(array_filter(array_map('intval', explode(',', $department)))),
            'name'        => isset($row['holiday_name']) && $row['holiday_name'] !== '' ? (string) $row['holiday_name'] : null,
            'day_type'    => strtolower(trim((string) ($row['day_type'] ?? 'full'))) === 'half' ? 'half' : 'full',
        ];
    }

    // ── the loader ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One calendar per person, for a whole organisation's worth of people in a handful of queries. A person who is not in this organisation is simply absent from the answer
     * (another organisation's id gives nothing).
     *
     * @param  int[]  $userIds
     * @param  array{fallback?:bool,employment?:bool}  $options  `fallback` (default true): a person with no roster gets `sundayOffWeek()` so payroll's rule survives; false leaves
     *                                                           such dates `not_set`. `employment` (default false): dates before `joined_date` and after `terminated_date`
     *                                                           are `not_employed` (payroll does not ask for this today).
     * @return array<int, WorkingCalendar> user id => calendar
     */
    public static function forUsers(int $tenantId, array $userIds, string $from, string $to, array $options = []): array
    {
        self::day($from);
        self::day($to);

        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn ($i) => $i > 0)));
        if ($ids === [] || $tenantId <= 0) {
            return [];
        }

        $withEmployment = (bool) ($options['employment'] ?? false);
        $fallback       = ($options['fallback'] ?? true) ? self::sundayOffWeek() : null;

        $columns = ['id', 'department_id'];
        if ($withEmployment) {
            $columns[] = 'joined_date';
            if (ShiftSchema::hasColumn('tbluser', 'terminated_date')) {
                $columns[] = 'terminated_date';
            }
        }

        $people = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('tbluser')->where('sub_institute_id', $tenantId)->whereIn('id', $chunk)->get($columns) as $row) {
                $people[(int) $row->id] = $row;
            }
        }
        if ($people === []) {
            return [];
        }

        // A host that has not run the shift migrations (no roster columns, no assignment table) behaves as it did before them: nobody has a roster, so the caller's fallback
        // week decides, which for payroll is the Sunday it has always used.
        $ready           = ShiftSchema::ready();
        $timeline        = $ready ? RosterTimeline::load($tenantId, array_keys($people), $from, $to) : null;
        $holidays        = self::holidaysBetween($tenantId, $from, $to);
        $departmentWeeks = $ready ? self::departmentWeeks($tenantId, $people) : [];

        $out = [];
        foreach ($people as $id => $row) {
            $departmentId = $row->department_id !== null && (int) $row->department_id > 0 ? (int) $row->department_id : null;

            $weekOn = static fn (string $date): array => $timeline === null
                ? ['week' => ShiftWeek::allOff(), 'source' => self::SOURCE_NONE, 'recorded' => false]
                : [
                    'week'     => $timeline->week($id, $date),
                    'source'   => $timeline->usesSnapshot($id, $date) ? self::SOURCE_ASSIGNMENT : self::SOURCE_LIVE_COLUMNS,
                    'recorded' => $timeline->hasAssignment($id, $date),
                ];

            $employed = null;
            if ($withEmployment) {
                $employed = ['from' => $row->joined_date ?? null, 'to' => $row->terminated_date ?? null];
            }

            $out[$id] = self::classify($weekOn, $holidays, $departmentId, $from, $to, [
                'department_week' => $departmentId !== null ? ($departmentWeeks[$departmentId] ?? null) : null,
                'fallback_week'   => $fallback,
                'employed'        => $employed,
            ]);
        }

        return $out;
    }

    /**
     * The holidays that touch the range, one query, the way the attendance calendar reads them.
     *
     * @return list<array{from:string,to:string,departments:?array<int,int>,name:?string,day_type:string}>
     */
    private static function holidaysBetween(int $tenantId, string $from, string $to): array
    {
        if (! ShiftSchema::hasTable('hrms_holidays')) {
            return [];
        }

        $rows = DB::table('hrms_holidays')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('from_date', '<=', $to)
            ->where(fn ($q) => $q->where('to_date', '>=', $from)->orWhere(fn ($w) => $w->whereNull('to_date')->where('from_date', '>=', $from)))
            ->get(['holiday_name', 'from_date', 'to_date', 'department', 'day_type']);

        $out = [];
        foreach ($rows as $row) {
            $holiday = self::holidayFromRow($row);
            if ($holiday !== null) {
                $out[] = $holiday;
            }
        }

        return $out;
    }

    /**
     * Department id => the week of that department's default shift, for the departments these people belong to. Nothing is queried beyond the defaults table when no
     * department has a default (dev and live have none today).
     *
     * @param  array<int, object>  $people
     * @return array<int, array>
     */
    private static function departmentWeeks(int $tenantId, array $people): array
    {
        if (! ShiftSchema::hasTable('hrms_department_shift_defaults')) {
            return [];
        }

        $departments = [];
        foreach ($people as $row) {
            if ($row->department_id !== null && (int) $row->department_id > 0) {
                $departments[(int) $row->department_id] = true;
            }
        }
        if ($departments === []) {
            return [];
        }

        $shiftOf = DB::table('hrms_department_shift_defaults')
            ->where('sub_institute_id', $tenantId)
            ->whereIn('department_id', array_keys($departments))
            ->pluck('shift_id', 'department_id')
            ->all();
        if ($shiftOf === []) {
            return [];
        }

        $shifts = app(RosterWriter::class)->shiftsByIds($tenantId, array_values(array_unique(array_map('intval', $shiftOf))), true);

        $out = [];
        foreach ($shiftOf as $departmentId => $shiftId) {
            if (isset($shifts[(int) $shiftId])) {
                $out[(int) $departmentId] = $shifts[(int) $shiftId]['week'];
            }
        }

        return $out;
    }

    // ── small helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The first holiday that covers the date for this department; a full day beats a half day. @return array{name:?string,day_type:string}|null */
    private static function holidayOn(array $holidays, ?int $departmentId, string $date): ?array
    {
        $half = null;

        foreach ($holidays as $holiday) {
            if ($holiday['from'] > $date || $date > $holiday['to']) {
                continue;
            }
            if ($holiday['departments'] !== null && ($departmentId === null || ! in_array($departmentId, $holiday['departments'], true))) {
                continue;
            }

            $found = ['name' => $holiday['name'] ?? null, 'day_type' => ($holiday['day_type'] ?? 'full') === 'half' ? 'half' : 'full'];
            if ($found['day_type'] === 'full') {
                return $found;
            }
            $half ??= $found;
        }

        return $half;
    }

    /** A week that exists and has at least one working day, normalised; otherwise null. */
    private static function usableWeek(mixed $week): ?array
    {
        if (! is_array($week) || $week === [] || ! ShiftWeek::hasWorkingDay($week)) {
            return null;
        }

        return ShiftWeek::normalise($week);
    }

    /** 'Y-m-d' of a real calendar day; null for null, '', '0000-00-00' and anything that is not a date (a datetime keeps its day). */
    private static function realDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = substr(trim((string) $value), 0, 10);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return $text;
    }

    /** A real calendar day written `Y-m-d`, or an exception: a caller that hands over anything else has a bug. */
    private static function day(string $date): DateTimeImmutable
    {
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC')) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('"' . $date . '" is not a date written as year-month-day.');
        }

        return $parsed;
    }
}
