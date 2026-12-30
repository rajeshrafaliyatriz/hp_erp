<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Domain\Audit\Audit;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Attendance\RosterProvenance;
use App\Services\Attendance\RosterWriter;
use App\Services\Attendance\ScheduleSettings;
use App\Services\Attendance\ShiftSchema;
use App\Services\Attendance\ShiftWeek;
use App\Services\Group\GroupDelegates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The Schedules tab of Manage Employee Attendance: who is on which week, the history, the mismatch
 * (drift) choice, the department default shift and the organisation's switches.
 *
 *   GET  /api/attendance/admin/schedule-overview      people with their week, filters and counts
 *   GET  /api/attendance/admin/schedule-history       one person's recorded periods
 *   POST /api/attendance/admin/schedule-drift/resolve "use the shift's hours" or "keep these hours as custom"
 *   GET  /api/attendance/admin/department-defaults    each department's default shift
 *   PUT  /api/attendance/admin/department-defaults    set or clear one
 *   GET  /api/attendance/admin/schedule-settings      compliance pack and grace switch
 *   PUT  /api/attendance/admin/schedule-settings
 *
 * All of it is `profile:admin,hr` (routes/api.php), with the tenant taken from the token. Nothing here
 * writes a person's roster except through RosterWriter, and saving a department default or a setting
 * moves nobody (decisions D1, D2 and D6 of Docs/platform-services/shift-schedule/01-CONTRACT.md).
 *
 * Before the four `2027_01_23_10*` migrations have run on a host the reads answer from the roster
 * columns alone and the writes refuse with a plain message (ShiftSchema).
 */
class ShiftScheduleController extends Controller
{
    use ResolvesApiIdentity;

    private const STATES = ['all', 'unset', 'drift', 'custom', 'pending'];

    /* ====================================================================== */
    /* Overview                                                                */
    /* ====================================================================== */

    /**
     * GET /api/attendance/admin/schedule-overview?department_id=&shift_id=&search=&state=&page=&per_page=
     *
     * Every active person of the organisation with the week that drives their attendance. `week` is
     * the person's OWN week (the roster columns); when they are labelled with a shift whose week
     * differs, `drift` is true and `drift_detail` carries both. The counts ignore `state`, so the
     * tabs can show how many people each one holds.
     */
    public function overview(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'department_id' => 'nullable',
            'shift_id'      => 'nullable|integer|min:1',
            'search'        => 'nullable|string|max:100',
            'state'         => 'nullable|in:' . implode(',', self::STATES),
            'page'          => 'nullable|integer|min:1',
            'per_page'      => 'nullable|integer|min:1|max:200',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $state   = (string) ($request->input('state') ?: 'all');
        $page    = (int) ($request->input('page') ?: 1);
        $perPage = (int) ($request->input('per_page') ?: 50);

        $people = DB::table('tbluser as u')
            ->leftJoin('hrms_departments as d', 'd.id', '=', 'u.department_id')
            ->where('u.sub_institute_id', $tenantId)
            // status is 1 / 0; `= 'active'` coerces to 0 and returns the DISABLED people. 102 soft-deleted people keep status 1, so the deleted_at test is not optional.
            ->where('u.status', 1)
            ->whereNull('u.deleted_at')
            ->when(GroupDelegates::markerColumnExists(), fn ($w) => $w->whereNull('u.group_home_user_id'));

        // somebody whose last working day has passed is no longer on the schedule (S2 / E: one rule, App\Support\CurrentEmployee)
        \App\Support\CurrentEmployee::employedOn($people, \App\Domain\MasterSetup\TenantClock::today($tenantId), 'u');

        $departmentId = $request->input('department_id');
        if ($departmentId !== null && $departmentId !== '' && $departmentId !== 'all') {
            $people->where('u.department_id', (int) $departmentId);
        }
        if ($request->filled('shift_id')) {
            $people->where('u.shift_id', (int) $request->input('shift_id'));
        }
        foreach (preg_split('/\s+/', trim((string) $request->input('search')), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
            $like = '%' . $term . '%';
            $people->where(function ($w) use ($like) {
                $w->where('u.first_name', 'like', $like)->orWhere('u.last_name', 'like', $like)
                    ->orWhere('u.employee_no', 'like', $like)->orWhere('u.employee_id', 'like', $like);
            });
        }

        $rows = $people->orderBy('u.first_name')->orderBy('u.last_name')->orderBy('u.id')
            ->get(['u.id', 'u.first_name', 'u.middle_name', 'u.last_name', 'u.employee_no', 'u.employee_id', 'u.department_id', DB::raw('d.department as department_name')]);

        $writer  = app(RosterWriter::class);
        $ids     = $rows->pluck('id')->map(fn ($i) => (int) $i)->all();
        $pending = $this->pendingRequestUserIds($tenantId);

        // States for everybody who matches the filters (without sources: only the page needs those).
        $states = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $states += $writer->currentMany($tenantId, $chunk, false);
        }

        $counts = ['all' => count($ids), 'unset' => 0, 'drift' => 0, 'custom' => 0, 'pending' => 0];
        $matching = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $c  = $states[$id] ?? null;
            if ($c === null) {
                continue;
            }
            $flags = [
                'unset'   => $c['kind'] === 'unset',
                'drift'   => $c['drift'],
                'custom'  => $c['kind'] === 'custom',
                'pending' => isset($pending[$id]),
            ];
            foreach ($flags as $name => $on) {
                if ($on) {
                    $counts[$name]++;
                }
            }
            if ($state === 'all' || $flags[$state]) {
                $matching[] = $row;
            }
        }

        $total   = count($matching);
        $slice   = array_slice($matching, ($page - 1) * $perPage, $perPage);
        $detail  = $writer->currentMany($tenantId, array_map(fn ($r) => (int) $r->id, $slice));

        $employees = [];
        foreach ($slice as $row) {
            $id = (int) $row->id;
            $c  = $detail[$id] ?? $states[$id];

            $employees[] = [
                'user_id'         => $id,
                'name'            => trim(preg_replace('/\s+/', ' ', trim((string) $row->first_name) . ' ' . trim((string) $row->middle_name) . ' ' . trim((string) $row->last_name))),
                'employee_code'   => $row->employee_no ?: ($row->employee_id ?: null),
                'department_id'   => $row->department_id !== null ? (int) $row->department_id : null,
                'department_name' => $row->department_name,
                'kind'            => $c['kind'],
                'shift_id'        => $c['shift_id'],
                'shift_name'      => $c['shift_name'],
                'shift_color'     => $c['color'],
                'category'        => $c['category'],
                'week'            => $c['week'],
                'drift'           => $c['drift'],
                'drift_detail'    => $c['drift_detail'],
                'source'          => $c['source'],
                'since'           => $c['since'],
                'pending_request' => isset($pending[$id]),
            ];
        }

        return response()->json([
            'status' => 1,
            'data'   => [
                'employees' => $employees,
                'meta'      => [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total'       => $total,
                    'total_pages' => max(1, (int) ceil($total / $perPage)),
                    'counts'      => $counts,
                ],
            ],
        ]);
    }

    /** GET /api/attendance/admin/schedule-history?user_id= */
    public function history(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];

        $validator = Validator::make($request->all(), ['user_id' => 'required|integer|min:1']);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $userId = (int) $request->input('user_id');
        if (!$this->personInTenant($userId, $tenantId)) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        return response()->json(['status' => 1, 'data' => app(RosterWriter::class)->history($tenantId, $userId)]);
    }

    /* ====================================================================== */
    /* A person's shift and their hours disagree                               */
    /* ====================================================================== */

    /**
     * POST /api/attendance/admin/schedule-drift/resolve  { user_id, choice: 'use_shift' | 'keep_hours', override_employee_hours? }
     *
     * Two legacy facts can disagree: the shift a person is labelled with and the hours in their own columns
     * (6 of the 11 people who had a shift on 22 Dec). Nothing fixes that on its own; this is the explicit
     * choice. `use_shift` writes the shift's week onto the person; `keep_hours` keeps their hours as a
     * custom week and clears the label.
     */
    public function resolveDrift(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];
        $actorId  = (int) $identity['user_id'];

        $validator = Validator::make($request->all(), [
            'user_id'                 => 'required|integer|min:1',
            'choice'                  => 'required|in:use_shift,keep_hours',
            'override_employee_hours' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        if (!ShiftSchema::ready()) {
            return $this->notReady();
        }

        $userId = (int) $request->input('user_id');
        $choice = (string) $request->input('choice');
        $writer = app(RosterWriter::class);

        if (!$this->personInTenant($userId, $tenantId)) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        $before = $writer->current($tenantId, $userId);

        if ($before['shift_id'] === null) {
            return response()->json(['status' => 0, 'message' => 'This person is not on a shift, so there is nothing to resolve.'], 422);
        }

        if (!$before['drift']) {
            return response()->json([
                'status'  => 1,
                'message' => 'Their hours already match the shift. Nothing was changed.',
                'data'    => ['updated' => 0, 'unchanged' => 1, 'left_alone' => 0, 'current' => $before],
            ]);
        }

        $change = $choice === 'use_shift'
            ? ['shift_id' => (int) $before['shift_id'], 'override_employee_hours' => filter_var($request->input('override_employee_hours', false), FILTER_VALIDATE_BOOLEAN), 'note' => 'Mismatch resolved: use the shift hours']
            : ['shift_id' => null, 'note' => 'Mismatch resolved: keep these hours as custom'];

        $result = null;
        DB::transaction(function () use ($writer, $tenantId, $userId, $change, $actorId, $before, $choice, &$result) {
            $result = $writer->apply($tenantId, [$userId], $change, RosterProvenance::SHIFT_ASSIGN, $actorId);
            $after  = $writer->current($tenantId, $userId);

            Audit::event('attendance.schedule_drift_resolved')->tenant($tenantId)->actor($actorId)
                ->subject('employee', $userId)->subjectUser($userId)
                ->change(
                    ['shift' => $before['shift_name'], 'week' => ShiftWeek::describe($before['week'])],
                    ['shift' => $after['shift_name'], 'week' => ShiftWeek::describe($after['week'])]
                )
                ->with(['choice' => $choice === 'use_shift' ? 'used the shift hours' : 'kept their hours as custom'])
                ->write();
        });

        return response()->json([
            'status'  => 1,
            'message' => $choice === 'use_shift' ? 'Now on the shift\'s hours.' : 'Their hours are kept as a custom schedule.',
            'data'    => [
                'updated'    => $result['updated'],
                'unchanged'  => $result['unchanged'],
                'left_alone' => $result['left_alone'],
                'current'    => $writer->current($tenantId, $userId),
            ],
        ]);
    }

    /* ====================================================================== */
    /* Department default shift                                                */
    /* ====================================================================== */

    /** GET /api/attendance/admin/department-defaults */
    public function departmentDefaults(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];

        $departments = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->orderBy('department')
            ->get(['id', 'department']);

        $headcount = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereNotNull('department_id')
            ->groupBy('department_id')
            ->select('department_id', DB::raw('count(*) as people'))
            ->pluck('people', 'department_id');

        $defaults = ShiftSchema::hasTable('hrms_department_shift_defaults')
            ? DB::table('hrms_department_shift_defaults')->where('sub_institute_id', $tenantId)->pluck('shift_id', 'department_id')
            : collect();
        $shifts = $defaults->isEmpty() ? [] : app(RosterWriter::class)->shiftsByIds($tenantId, $defaults->values()->map(fn ($i) => (int) $i)->all());

        $out = [];
        foreach ($departments as $department) {
            $shiftId = $defaults[$department->id] ?? null;
            $shift   = $shiftId !== null ? ($shifts[(int) $shiftId] ?? null) : null;

            $out[] = [
                'department_id'   => (int) $department->id,
                'department_name' => $department->department,
                'employee_count'  => (int) ($headcount[$department->id] ?? 0),
                // A default that points at a shift since deleted reads as none.
                'shift_id'        => $shift !== null ? (int) $shift['id'] : null,
                'shift_name'      => $shift['name'] ?? null,
            ];
        }

        return response()->json(['status' => 1, 'data' => $out]);
    }

    /**
     * PUT /api/attendance/admin/department-defaults  { department_id, shift_id | null }
     *
     * Saves which shift a department's NEW people start on (a hire with no hours in the offer, and the
     * Add Employee form's preselection). It writes nobody: putting the department's existing people on a
     * shift is the assign dialog's department option, with its preview.
     */
    public function saveDepartmentDefault(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];
        $actorId  = (int) $identity['user_id'];

        $validator = Validator::make($request->all(), [
            'department_id' => 'required|integer|min:1',
            'shift_id'      => 'nullable|integer|min:1',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        if (!ShiftSchema::hasTable('hrms_department_shift_defaults')) {
            return $this->notReady();
        }

        $departmentId = (int) $request->input('department_id');
        $department   = DB::table('hrms_departments')->where('id', $departmentId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['id', 'department']);
        if (!$department) {
            // 404, not 403: a refusal should not confirm that a department id exists in somebody else's organisation.
            return response()->json(['status' => 0, 'message' => 'That department is not in your organisation.'], 404);
        }

        $shiftId = $request->filled('shift_id') ? (int) $request->input('shift_id') : null;
        $shift   = null;
        if ($shiftId !== null) {
            $shift = app(RosterWriter::class)->loadShift($tenantId, $shiftId);
            if ($shift === null) {
                return response()->json(['status' => 0, 'message' => 'Shift not found'], 404);
            }
            if ((int) $shift['status'] !== 1) {
                return response()->json(['status' => 0, 'message' => 'This shift is inactive. Set it to Active before making it a default.'], 422);
            }
        }

        $where = ['sub_institute_id' => $tenantId, 'department_id' => $departmentId];

        DB::transaction(function () use ($where, $shiftId, $shift, $actorId, $tenantId, $department, $departmentId) {
            $existing = DB::table('hrms_department_shift_defaults')->where($where)->first();
            $oldName  = null;
            if ($existing) {
                $oldName = DB::table('hrms_shifts')->where('sub_institute_id', $tenantId)->where('id', $existing->shift_id)->value('name');
            }

            if ($shiftId === null) {
                DB::table('hrms_department_shift_defaults')->where($where)->delete();
            } elseif ($existing) {
                DB::table('hrms_department_shift_defaults')->where($where)->update(['shift_id' => $shiftId, 'updated_by' => $actorId, 'updated_at' => now()]);
            } else {
                DB::table('hrms_department_shift_defaults')->insert($where + ['shift_id' => $shiftId, 'updated_by' => $actorId, 'created_at' => now(), 'updated_at' => now()]);
            }

            if (($existing->shift_id ?? null) === null && $shiftId === null) {
                return;   // nothing was set and nothing is set: no change to record
            }

            Audit::event('attendance.shift_defaults_saved')->tenant($tenantId)->actor($actorId)
                ->subject('department', $departmentId, (string) $department->department)
                ->change(['shift' => $oldName], ['shift' => $shift['name'] ?? null])
                ->with(['shift' => $shift['name'] ?? 'none'])
                ->write();
        });

        return response()->json([
            'status'  => 1,
            'message' => $shiftId === null
                ? 'No default shift for ' . $department->department . '. Nobody was changed.'
                : $shift['name'] . ' is now the default shift of ' . $department->department . '. Nobody was changed.',
            'data'    => ['department_id' => $departmentId, 'shift_id' => $shiftId, 'shift_name' => $shift['name'] ?? null],
        ]);
    }

    /* ====================================================================== */
    /* Switches                                                                */
    /* ====================================================================== */

    /** GET /api/attendance/admin/schedule-settings */
    public function settings(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        return response()->json(['status' => 1, 'data' => (new ScheduleSettings())->get((int) $identity['sub_institute_id'])]);
    }

    /**
     * PUT /api/attendance/admin/schedule-settings  { compliance_pack?, grace_enabled?, grace_from? }
     *
     * Only the keys sent change. `grace_from` ('YYYY-MM') cannot be earlier than next month, so a switch
     * never re-scores a day already worked; payroll's own Saturday-late rule does not read it at all.
     */
    public function saveSettings(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];
        $actorId  = (int) $identity['user_id'];

        $validator = Validator::make($request->all(), [
            'compliance_pack' => 'sometimes|in:' . implode(',', ScheduleSettings::PACKS),
            'grace_enabled'   => 'sometimes|boolean',
            'grace_from'      => ['sometimes', 'nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ], [
            'grace_from.regex' => 'Use a month like 2027-02.',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $settings = new ScheduleSettings();
        $saved    = null;

        DB::transaction(function () use ($settings, $request, $tenantId, $actorId, &$saved) {
            $saved = $settings->put($tenantId, $request->only(['compliance_pack', 'grace_enabled', 'grace_from']), $actorId);

            if (!$saved['ok']) {
                return;
            }

            $before = $saved['before'];
            $after  = $saved['settings'];
            if ($before === $after) {
                return;
            }

            Audit::event('attendance.schedule_settings_saved')->tenant($tenantId)->actor($actorId)
                ->subject('organisation', $tenantId)
                ->change(
                    ['compliance_pack' => $before['compliance_pack'], 'grace_enabled' => $before['grace_enabled'] ? '1' : '0', 'grace_from' => $before['grace_from']],
                    ['compliance_pack' => $after['compliance_pack'], 'grace_enabled' => $after['grace_enabled'] ? '1' : '0', 'grace_from' => $after['grace_from']]
                )
                ->write();
        });

        if (!$saved['ok']) {
            return response()->json(['status' => 0, 'message' => $saved['message'], 'errors' => $saved['errors']], 422);
        }

        return response()->json(['status' => 1, 'message' => 'Settings saved. Nobody\'s hours were changed.', 'data' => $saved['settings']]);
    }

    /* ====================================================================== */
    /* Shared                                                                  */
    /* ====================================================================== */

    /** @return array<int,true> user id => true, for everybody with a pending office-hours request */
    private function pendingRequestUserIds(int $tenantId): array
    {
        if (!ShiftSchema::hasTable('hrms_employee_schedule_requests')) {
            return [];
        }

        $out = [];
        foreach (DB::table('hrms_employee_schedule_requests')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 'pending')
            ->whereNull('deleted_at')
            ->pluck('user_id') as $userId) {
            $out[(int) $userId] = true;
        }

        return $out;
    }

    private function personInTenant(int $userId, int $tenantId): bool
    {
        return DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->exists();
    }

    private function notReady()
    {
        return response()->json([
            'status'  => 0,
            'message' => 'Schedules are not set up on this server yet. Ask your administrator to finish the update.',
        ], 409);
    }

    private function invalid($validator)
    {
        return response()->json([
            'status'  => 0,
            'message' => $validator->errors()->first(),
            'errors'  => $validator->errors(),
        ], 422);
    }
}
