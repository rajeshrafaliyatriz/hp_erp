<?php

namespace App\Http\Controllers\HRMS;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditContext;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Attendance\RosterProvenance;
use App\Services\Attendance\RosterWriter;
use App\Services\Attendance\ScheduleSettings;
use App\Services\Attendance\ShiftSchema;
use App\Services\Attendance\ShiftWeek;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Shift Master API: /api/shifts.
 *
 * Tenant and actor come from the token, never from the request body, the same
 * as EmployeeDirectoryController. Reads need a valid token (the employee
 * profile and the directory list shifts); writes are gated on profile in
 * routes/api.php.
 *
 * A shift that people are on cannot be deleted - that would silently blank
 * their profile. The response says how many are on it so HR can move them, or
 * set the shift inactive, which hides it from new assignments and leaves
 * existing ones readable.
 *
 * ── A SHIFT IS A WEEKLY PATTERN (Shift / Attendance / Schedule merge, decision D4) ──────────────
 * `hrms_shifts.start_time / end_time` stay as the HEADLINE hours (the first working weekday), so every
 * consumer of this API keeps working; the seven weekdays - working or not, and the times of each, so
 * a Saturday 09:00-14:00 is representable - live in `hrms_shift_days` and are returned as `days`.
 * Every response only ADDS keys (`category`, `days`, `warnings`, `people_count`).
 *
 * Until the four `2027_01_23_10*` migrations have run on a host, this controller behaves exactly as it
 * did before them (ShiftSchema::ready()).
 */
class ShiftController extends Controller
{
    use ResolvesApiIdentity;

    private const COLUMNS = [
        'id', 'name', 'code', 'start_time', 'end_time', 'is_overnight',
        'break_minutes', 'grace_minutes', 'color', 'description', 'status',
        'created_at', 'updated_at',
    ];

    public const CATEGORIES = ['general', 'morning', 'evening', 'night', 'flexible', 'custom'];

    /** GET /api/shifts  (?status=1 for active only) */
    public function index(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $query = DB::table('hrms_shifts as s')
            ->where('s.sub_institute_id', $tenantId)
            ->whereNull('s.deleted_at')
            ->orderBy('s.start_time')
            ->orderBy('s.name');

        if ($request->filled('status')) {
            $query->where('s.status', (int) $request->input('status'));
        }

        $rows = $query->get(array_map(fn ($c) => 's.' . $c, $this->columns()));

        // One grouped query for the head-counts rather than one per shift.
        $counts = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereNotNull('shift_id')
            ->groupBy('shift_id')
            ->select('shift_id', DB::raw('COUNT(*) as total'))
            ->pluck('total', 'shift_id');

        $weeks = $this->weeksFor($tenantId, $rows->pluck('id')->map(fn ($i) => (int) $i)->all());
        $settings = new ScheduleSettings();
        $pack = $settings->get($tenantId)['compliance_pack'];

        $rows = $rows->map(function ($row) use ($counts, $weeks, $settings, $tenantId, $pack) {
            $row->employee_count = (int) ($counts[$row->id] ?? 0);
            $row->people_count = $row->employee_count;
            $row->start_time = substr((string) $row->start_time, 0, 5);
            $row->end_time = substr((string) $row->end_time, 0, 5);

            if (isset($weeks[(int) $row->id])) {
                $row->days = $weeks[(int) $row->id];
                $row->warnings = $this->warningsFor($settings, $tenantId, $row->days, (int) $row->break_minutes, $pack);
            }

            return $row;
        });

        return response()->json(['status' => 1, 'message' => 'Success', 'data' => $rows]);
    }

    /** POST /api/shifts */
    public function store(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $validator = Validator::make($request->all(), $this->rules());
        $this->checkDays($validator, $request);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        if ($error = $this->checkNameFree($request, $tenantId, null)) {
            return $error;
        }

        $week = $this->weekFromRequest($request, $tenantId, null);

        $id = DB::transaction(function () use ($request, $tenantId, $identity, $week) {
            $id = DB::table('hrms_shifts')->insertGetId(array_merge(
                $this->payload($request, $week, null),
                [
                    'sub_institute_id' => $tenantId,
                    'created_by' => $identity['user_id'],
                    'updated_by' => $identity['user_id'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            ));

            $this->writeDays($tenantId, (int) $id, $week);

            return $id;
        });

        return response()->json([
            'status' => 1,
            'message' => 'Shift created.',
            'data' => $this->present($this->find($id, $tenantId), $tenantId),
        ], 201);
    }

    /** PUT /api/shifts/{id} */
    public function update(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $existing = $this->find((int) $id, $tenantId);
        if (!$existing) {
            return response()->json(['status' => 0, 'message' => 'Shift not found'], 404);
        }

        $validator = Validator::make($request->all(), $this->rules());
        $this->checkDays($validator, $request);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        if ($error = $this->checkNameFree($request, $tenantId, (int) $id)) {
            return $error;
        }

        $week = $this->weekFromRequest($request, $tenantId, $existing);

        DB::transaction(function () use ($request, $tenantId, $identity, $week, $id, $existing) {
            DB::table('hrms_shifts')
                ->where('id', (int) $id)
                ->where('sub_institute_id', $tenantId)
                ->update(array_merge($this->payload($request, $week, $existing), [
                    'updated_by' => $identity['user_id'],
                    'updated_at' => now(),
                ]));

            if ($week !== null) {
                $this->writeDays($tenantId, (int) $id, $week);
            }
        });

        return response()->json([
            'status' => 1,
            'message' => 'Shift updated.',
            'data' => $this->present($this->find((int) $id, $tenantId), $tenantId),
        ]);
    }

    /** DELETE /api/shifts/{id} */
    public function destroy(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        if (!$this->find((int) $id, $tenantId)) {
            return response()->json(['status' => 0, 'message' => 'Shift not found'], 404);
        }

        $assigned = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('shift_id', (int) $id)
            ->count();

        if ($assigned > 0) {
            return response()->json([
                'status' => 0,
                'message' => $assigned . ' employee' . ($assigned === 1 ? ' is' : 's are')
                    . ' on this shift. Move them to another shift first, or set this shift to Inactive instead.',
                'employee_count' => $assigned,
            ], 409);
        }

        DB::table('hrms_shifts')
            ->where('id', (int) $id)
            ->where('sub_institute_id', $tenantId)
            ->update(['deleted_at' => now(), 'updated_by' => $identity['user_id']]);

        return response()->json(['status' => 1, 'message' => 'Shift deleted.']);
    }

    /**
     * POST /api/shifts/check  { days: [{weekday,is_working,in_time,out_time}], break_minutes?, pack? }
     *
     * The editor's live hints: the compliance warnings for a week, with nothing written. The wording and
     * the citations are ShiftCompliance's; nothing here says which statute prevails.
     */
    public function check(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'days' => 'required|array|min:1|max:7',
            'days.*.weekday' => 'required|string|in:' . implode(',', ShiftWeek::DAYS),
            'days.*.is_working' => 'required|boolean',
            'days.*.in_time' => 'nullable|date_format:H:i',
            'days.*.out_time' => 'nullable|date_format:H:i',
            'break_minutes' => 'nullable|integer|min:0|max:600',
            'pack' => 'nullable|in:' . implode(',', ScheduleSettings::PACKS),
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $warnings = (new ScheduleSettings())->warnings(
            $tenantId,
            ShiftWeek::normalise((array) $request->input('days')),
            (int) $request->input('break_minutes', 0),
            $request->filled('pack') ? (string) $request->input('pack') : null
        );

        return response()->json(['status' => 1, 'data' => ['warnings' => $warnings]]);
    }

    /**
     * POST /api/shifts/assign  { shift_id, employee_ids: [], weekdays?: [], override_employee_hours?: bool, preview?: bool }
     *
     * Puts a selection of employees on one shift - the Employee Directory's
     * bulk bar and the Schedules tab. The shift must be an ACTIVE one in the caller's tenant, and only
     * employees in that same tenant are touched, so a forged id list cannot
     * reach another organisation's people.
     *
     * The shift's weekly hours are WRITTEN onto each person (`RosterWriter`, source `shift_assign`), with
     * `shift_id` set in the same step, history recorded, and weekdays an employee chose through an
     * approved request left alone unless `override_employee_hours`. `preview: true` returns what would
     * happen and writes nothing.
     */
    public function assign(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'shift_id' => 'required|integer|min:1',
            'employee_ids' => 'required|array|min:1|max:2000',
            'employee_ids.*' => 'integer|min:1',
            'weekdays' => 'nullable|array|min:1|max:7',
            'weekdays.*' => 'string|in:' . implode(',', ShiftWeek::DAYS),
            'override_employee_hours' => 'nullable|boolean',
            'preview' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $shift = $this->find((int) $request->input('shift_id'), $tenantId);
        if (!$shift) {
            return response()->json(['status' => 0, 'message' => 'Shift not found'], 404);
        }
        if ((int) $shift->status !== 1) {
            return response()->json([
                'status' => 0,
                'message' => 'This shift is inactive. Set it to Active before putting people on it.',
            ], 422);
        }

        $ids = array_values(array_unique(array_map('intval', $request->input('employee_ids'))));

        if (!ShiftSchema::ready()) {
            return $this->assignWithoutRoster($tenantId, $ids, $shift, $identity);
        }

        $change = [
            'shift_id' => (int) $shift->id,
            'weekdays' => $request->filled('weekdays') ? array_values((array) $request->input('weekdays')) : null,
            'override_employee_hours' => filter_var($request->input('override_employee_hours', false), FILTER_VALIDATE_BOOLEAN),
        ];

        $writer = app(RosterWriter::class);

        try {
            if (filter_var($request->input('preview', false), FILTER_VALIDATE_BOOLEAN)) {
                $preview = $writer->preview($tenantId, $ids, $change);
                unset($preview['before']);

                // A preview writes nothing, so the coverage floor must not log "made a change" for this POST.
                AuditContext::markRecorded();

                return response()->json(['status' => 1, 'data' => $preview]);
            }

            $result = null;
            $previous = null;

            // The roster write, the schedule events and the legacy `attendance.shift_assigned` events are one transaction.
            DB::transaction(function () use ($writer, $tenantId, $ids, $change, $identity, $shift, &$result, &$previous) {
                $previous = DB::table('tbluser')
                    ->where('sub_institute_id', $tenantId)
                    ->whereNull('deleted_at')
                    ->whereIn('id', $ids)
                    ->pluck('shift_id', 'id');

                $result = $writer->apply($tenantId, $ids, $change, RosterProvenance::SHIFT_ASSIGN, (int) $identity['user_id']);

                $this->auditShiftAssigned($tenantId, $ids, $previous, $shift, (int) $identity['user_id']);
            });
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => 0, 'message' => $e->getMessage()], 422);
        }

        // Nobody changed: the floor must not log a change that did not happen.
        if ($result['updated'] === 0) {
            AuditContext::markRecorded();
        }

        return response()->json([
            'status' => 1,
            'message' => $result['message'],
            'updated' => $result['updated'],
            'unchanged' => $result['unchanged'],
            'left_alone' => $result['left_alone'],
            'not_found' => $result['not_found'],
        ]);
    }

    /**
     * The behaviour before the merge migrations: set `shift_id` only. Used while a host has not run them.
     *
     * @param int[] $ids
     */
    private function assignWithoutRoster(int $tenantId, array $ids, object $shift, array $identity)
    {
        $updated = 0;

        // Audit Log: the update and its events are one transaction. The shift each person was on is read first, so the event can say from which shift to which.
        DB::transaction(function () use ($tenantId, $ids, $shift, $identity, &$updated) {
            $previous = DB::table('tbluser')
                ->where('sub_institute_id', $tenantId)
                ->whereNull('deleted_at')
                ->whereIn('id', $ids)
                ->pluck('shift_id', 'id');

            $updated = DB::table('tbluser')
                ->where('sub_institute_id', $tenantId)
                ->whereNull('deleted_at')
                ->whereIn('id', $ids)
                ->update(['shift_id' => $shift->id]);

            $this->auditShiftAssigned($tenantId, $ids, $previous, $shift, (int) $identity['user_id']);
        });

        return response()->json([
            'status' => 1,
            'message' => "Put {$updated} employee" . ($updated === 1 ? '' : 's') . " on {$shift->name}."
                . ($updated < count($ids) ? ' ' . (count($ids) - $updated) . ' could not be found.' : ''),
            'updated' => $updated,
        ]);
    }

    /**
     * `attendance.shift_assigned`: one event per person who MOVED onto the shift, up to 200; above that ONE event with
     * the count. A shift is recorded by name (no audit reference exists for it). Kept as before the merge; the schedule
     * itself is audited by `attendance.schedule_assigned` (RosterWriter).
     *
     * @param int[]                       $ids
     * @param \Illuminate\Support\Collection $previous user id => the shift they were on before
     */
    private function auditShiftAssigned(int $tenantId, array $ids, $previous, object $shift, int $actorId): void
    {
        $nowOn = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->where('shift_id', $shift->id)
            ->pluck('id')
            ->map(fn ($i) => (int) $i)
            ->all();

        $moved = $previous->filter(fn ($was, $employeeId) => in_array((int) $employeeId, $nowOn, true) && (int) $was !== (int) $shift->id);

        if ($moved->isEmpty()) {
            return;
        }

        if ($moved->count() > 200) {
            Audit::event('attendance.shift_assigned')->tenant($tenantId)->actor($actorId)->subject('employee', null, $moved->count() . ' employees')
                ->with(['shift' => (string) $shift->name, 'employees' => $moved->count(), 'individual_events' => 'not written: more than 200 people in one request'])
                ->write();

            return;
        }

        $names = DB::table('hrms_shifts')->where('sub_institute_id', $tenantId)->whereIn('id', $moved->filter()->unique()->push((int) $shift->id)->all())->pluck('name', 'id');

        foreach ($moved as $employeeId => $was) {
            Audit::event('attendance.shift_assigned')->tenant($tenantId)->actor($actorId)->subject('employee', (int) $employeeId)->subjectUser((int) $employeeId)
                ->change(['shift' => $was ? $names->get((int) $was) : null], ['shift' => (string) $shift->name])
                ->with(['shift' => (string) $shift->name])
                ->write();
        }
    }

    private function rules(): array
    {
        return [
            'name' => 'required|string|max:100',
            'code' => 'nullable|string|max:20',
            'start_time' => 'required_without:days|nullable|date_format:H:i',
            'end_time' => 'required_without:days|nullable|date_format:H:i',
            'break_minutes' => 'nullable|integer|min:0|max:600',
            'grace_minutes' => 'nullable|integer|min:0|max:240',
            'color' => 'nullable|string|max:20',
            'description' => 'nullable|string|max:1000',
            'status' => 'nullable|in:0,1',
            'category' => 'nullable|in:' . implode(',', self::CATEGORIES),
            'days' => 'nullable|array|min:1|max:7',
            'days.*.weekday' => 'required|string|in:' . implode(',', ShiftWeek::DAYS),
            'days.*.is_working' => 'required|boolean',
            'days.*.in_time' => 'nullable|date_format:H:i',
            'days.*.out_time' => 'nullable|date_format:H:i',
        ];
    }

    /**
     * What the rules alone cannot say about a weekly pattern: one entry per weekday, a working day has both
     * times, at least one working day, and the break is shorter than the shortest working day (this check
     * used to live only in the browser).
     */
    private function checkDays($validator, Request $request): void
    {
        $validator->after(function ($validator) use ($request) {
            $days = $request->input('days');
            if (!is_array($days)) {
                return;
            }

            $seen = [];
            $working = 0;
            $shortest = null;

            foreach ($days as $i => $day) {
                $weekday = is_array($day) ? ($day['weekday'] ?? null) : null;
                if ($weekday === null) {
                    continue;
                }
                if (isset($seen[$weekday])) {
                    $validator->errors()->add("days.$i.weekday", 'Each weekday can only appear once.');
                }
                $seen[$weekday] = true;

                if (!filter_var($day['is_working'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    continue;
                }
                $working++;

                $in = $day['in_time'] ?? null;
                $out = $day['out_time'] ?? null;
                if (!$in || !$out) {
                    $validator->errors()->add("days.$i.in_time", ucfirst((string) $weekday) . ' needs a start and an end time.');
                    continue;
                }

                $span = ShiftWeek::workedSpanMinutes($in, $out);
                $shortest = $shortest === null ? $span : min($shortest, $span);
            }

            if ($working === 0 && $days !== []) {
                $validator->errors()->add('days', 'A shift needs at least one working day.');
            }

            $break = (int) $request->input('break_minutes', 0);
            if ($shortest !== null && $break >= $shortest) {
                $validator->errors()->add('break_minutes', 'The break has to be shorter than the shift.');
            }
        });
    }

    /**
     * The seven days a save results in: the posted `days` when given; otherwise, for a NEW shift, the headline
     * hours on the organisation's usual working days; for an UPDATE the existing pattern is kept untouched
     * unless the headline hours changed, in which case the same working weekdays get the new hours (so a
     * legacy client that only edits start/end does not erase a Saturday half-day). null = nothing to write
     * (the weekly-pattern table does not exist on this host yet).
     */
    private function weekFromRequest(Request $request, int $tenantId, ?object $existing): ?array
    {
        if (!ShiftSchema::hasTable('hrms_shift_days')) {
            return null;
        }

        if (is_array($request->input('days'))) {
            return ShiftWeek::normalise($request->input('days'));
        }

        $in = (string) $request->input('start_time');
        $out = (string) $request->input('end_time');
        $writer = app(RosterWriter::class);

        if ($existing === null) {
            return $writer->weekOnUsualDays($tenantId, $in, $out);
        }

        $current = $writer->loadShift($tenantId, (int) $existing->id);
        if ($current !== null && $current['start_time'] === $in && $current['end_time'] === $out) {
            return null;   // the hours did not change: the pattern stays as it is
        }

        $mask = $current !== null
            ? array_map(fn ($d) => $d['is_working'] ? 1 : 0, $current['week'])
            : $writer->usualWorkingMask($tenantId);

        $week = [];
        foreach (ShiftWeek::DAYS as $i => $day) {
            $week[] = ['weekday' => $day, 'is_working' => $mask[$i] === 1, 'in_time' => $mask[$i] === 1 ? $in : null, 'out_time' => $mask[$i] === 1 ? $out : null];
        }

        return ShiftWeek::normalise($week);
    }

    /** Only the shift's own fields, with the overnight flag worked out here. */
    private function payload(Request $request, ?array $week, ?object $existing): array
    {
        $start = (string) $request->input('start_time');
        $end = (string) $request->input('end_time');
        $overnight = $end <= $start;

        if (is_array($request->input('days'))) {
            // The headline is the first working weekday's hours, whether or not this host stores the days yet.
            $posted = ShiftWeek::normalise($request->input('days'));
            $headline = ShiftWeek::headline($posted);
            $start = (string) $headline['start_time'];
            $end = (string) $headline['end_time'];
            $overnight = false;
            foreach ($posted as $day) {
                $overnight = $overnight || ($day['is_working'] && ShiftWeek::isOvernight($day['in_time'], $day['out_time']));
            }
        }

        $payload = [
            'name' => trim((string) $request->input('name')),
            'code' => $request->filled('code') ? trim((string) $request->input('code')) : null,
            'start_time' => $start,
            'end_time' => $end,
            // H:i strings compare correctly as text; equal times read as a full 24h shift.
            'is_overnight' => $overnight,
            'break_minutes' => (int) $request->input('break_minutes', 0),
            'grace_minutes' => (int) $request->input('grace_minutes', 0),
            'color' => $request->filled('color') ? $request->input('color') : null,
            'description' => $request->filled('description') ? $request->input('description') : null,
            'status' => (int) $request->input('status', 1),
        ];

        if (ShiftSchema::hasColumn('hrms_shifts', 'category')) {
            if ($request->filled('category')) {
                $payload['category'] = (string) $request->input('category');
            } elseif ($existing === null) {
                $payload['category'] = $this->categoryFor($start, $end, $overnight);
            }
        }

        return $payload;
    }

    /** The same rule the migration used to classify the shifts that already existed. */
    private function categoryFor(string $start, string $end, bool $overnight): string
    {
        if ($overnight) {
            return 'night';
        }
        if ($start < '12:00' && $end <= '17:00') {
            return 'morning';
        }
        if ($start >= '12:00') {
            return 'evening';
        }

        return 'general';
    }

    /** Replace the seven day rows of a shift. */
    private function writeDays(int $tenantId, int $shiftId, ?array $week): void
    {
        if ($week === null || !ShiftSchema::hasTable('hrms_shift_days')) {
            return;
        }

        foreach (ShiftWeek::normalise($week) as $day) {
            $values = [
                'sub_institute_id' => $tenantId,
                'is_working' => $day['is_working'] ? 1 : 0,
                'start_time' => $day['is_working'] && $day['in_time'] !== null ? $day['in_time'] . ':00' : null,
                'end_time' => $day['is_working'] && $day['out_time'] !== null ? $day['out_time'] . ':00' : null,
                'updated_at' => now(),
            ];
            $where = ['shift_id' => $shiftId, 'weekday' => $day['weekday']];

            if (DB::table('hrms_shift_days')->where($where)->exists()) {
                DB::table('hrms_shift_days')->where($where)->update($values);
            } else {
                DB::table('hrms_shift_days')->insert($where + $values + ['created_at' => now()]);
            }
        }
    }

    /**
     * The weekly pattern of several shifts, by id. A shift with no day rows yet gets its headline hours on the
     * organisation's usual working days (RosterWriter::shiftsByIds), so a consumer never sees a shift without a week.
     *
     * @param  int[] $ids
     * @return array<int, array<int, array<string,mixed>>>
     */
    private function weeksFor(int $tenantId, array $ids): array
    {
        if ($ids === [] || !ShiftSchema::hasTable('hrms_shift_days')) {
            return [];
        }

        $out = [];
        foreach (app(RosterWriter::class)->shiftsByIds($tenantId, $ids) as $id => $shift) {
            $out[$id] = $shift['week'];
        }

        return $out;
    }

    /** @return array<int, array<string,mixed>> */
    private function warningsFor(ScheduleSettings $settings, int $tenantId, array $week, int $breakMinutes, string $pack): array
    {
        return array_map(
            fn ($w) => array_intersect_key((array) $w, array_flip(['rule_id', 'severity', 'weekday', 'message', 'citation', 'source_url'])),
            $settings->warnings($tenantId, $week, $breakMinutes, $pack)
        );
    }

    private function checkNameFree(Request $request, int $tenantId, ?int $ignoreId)
    {
        $taken = DB::table('hrms_shifts')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $request->input('name')))])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();

        if ($taken) {
            return response()->json([
                'status' => 0,
                'message' => 'A shift with this name already exists.',
            ], 422);
        }

        return null;
    }

    private function columns(): array
    {
        return ShiftSchema::hasColumn('hrms_shifts', 'category')
            ? array_merge(self::COLUMNS, ['category'])
            : self::COLUMNS;
    }

    private function find(int $id, int $tenantId)
    {
        $row = DB::table('hrms_shifts')
            ->where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first($this->columns());

        if ($row) {
            $row->start_time = substr((string) $row->start_time, 0, 5);
            $row->end_time = substr((string) $row->end_time, 0, 5);
        }

        return $row;
    }

    /** The shift row as GET returns it for one shift (days and warnings added when the week table exists). */
    private function present($row, int $tenantId)
    {
        if (!$row) {
            return $row;
        }

        $weeks = $this->weeksFor($tenantId, [(int) $row->id]);
        if (isset($weeks[(int) $row->id])) {
            $settings = new ScheduleSettings();
            $row->days = $weeks[(int) $row->id];
            $row->warnings = $this->warningsFor($settings, $tenantId, $row->days, (int) $row->break_minutes, $settings->get($tenantId)['compliance_pack']);
        }

        return $row;
    }

    private function invalid($validator)
    {
        return response()->json([
            'status' => 0,
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422);
    }
}
