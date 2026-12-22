<?php

namespace App\Services\Attendance;

use App\Domain\Audit\Audit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE WRITER of a person's working week.
 *
 * ── WHY ONE ─────────────────────────────────────────────────────────────────────────────────────
 * Before this class nine code paths wrote the 21 `tbluser` roster columns (seven weekday flags and
 * fourteen times) and `tbluser.shift_id`; none wrote the two together, five stamped no provenance, and
 * nothing recorded what a person's hours WERE. Now every path goes through here (decision D1 of
 * Docs/platform-services/shift-schedule/01-CONTRACT.md): hire, Directory add/edit, shift assign,
 * department apply, request approval. The two legacy bulk writers (Blade form, CSV import) keep their
 * own write and call reconcileFromColumns() afterwards, so history and provenance exist for them too.
 *
 * ── WHAT A CHANGE IS ────────────────────────────────────────────────────────────────────────────
 *   ['shift_id' => ?int,            put people on this shift's weekly pattern
 *    'week' => ?array,              or on this custom week (a ShiftWeek list)
 *    'weekdays' => ?string[],       only these weekdays (null = all seven)
 *    'override_employee_hours' => bool,   default false: weekdays an employee chose themselves are skipped
 *    'note' => ?string]
 *
 * ── RULES THAT HOLD EVERYWHERE ──────────────────────────────────────────────────────────────────
 *  - Pay-neutral (D2): nothing here runs by itself. A person's columns change only when a caller asks,
 *    for the people and weekdays it names; there is no backfill and no migration step in this class.
 *  - A non-working day is flag 0 and NULL times. A WORKING day given no hours at all keeps the hours the
 *    person already has (writing NULL there would clear them and read downstream as midnight).
 *  - `shift_id` and the 21 columns change together (D6): a person is left on a shift only if their
 *    resulting week IS that shift's week; any other result is a custom week and clears the label.
 *    A save that changes nothing never relabels anybody.
 *  - Effective-dated history (D5): the first change writes a BASELINE row from the person's previous
 *    columns, then the new row; the old open row is closed the day before. A second change on the same
 *    day replaces the day's row instead of stacking empty intervals. Takes effect immediately.
 *  - Weekdays an employee chose through an approved request (provenance `employee_request`) are skipped
 *    unless the caller says override (the department apply's old guarantee, now for every path).
 *  - One DB transaction per person; the audit event is inside it.
 *  - Tenant isolation: every read and write is scoped on `sub_institute_id`; ids of other
 *    organisations are silently not found.
 *
 * MariaDB 10.1 safe: no JSON column (the week snapshot is a JSON string in TEXT), no window functions,
 * no foreign keys.
 */
class RosterWriter
{
    /** More changed people than this in one call: one summary audit event instead of one per person. */
    public const AUDIT_PER_PERSON_LIMIT = 200;

    private const WEEKEND = ['saturday', 'sunday'];

    private RosterProvenance $provenance;

    private ScheduleSettings $settings;

    public function __construct(?RosterProvenance $provenance = null, ?ScheduleSettings $settings = null)
    {
        $this->provenance = $provenance ?? new RosterProvenance();
        $this->settings   = $settings ?? new ScheduleSettings();
    }

    /* ====================================================================== */
    /* Preview and apply                                                       */
    /* ====================================================================== */

    /**
     * What an apply WOULD do, per weekday and per person, with nothing written.
     *
     * @param  int[]               $userIds
     * @param  array<string,mixed> $change
     * @return array<string,mixed>
     */
    public function preview(int $tenantId, array $userIds, array $change): array
    {
        $resolved = $this->resolveChange($tenantId, $change);
        $users    = $this->loadUsers($tenantId, $this->cleanIds($userIds));
        $prov     = $this->provenance->forUsers($tenantId, array_keys($users));
        $shifts   = $this->shiftsForUsers($tenantId, $users, $resolved);

        $perWeekday = [];
        foreach ($resolved['weekdays'] as $day) {
            if ($resolved['target'] === null) {
                break;
            }
            $t = $this->byDay($resolved['target'])[$day];
            $perWeekday[$day] = [
                'weekday'       => $day,
                'is_working'    => $t['is_working'],
                'in_time'       => $t['in_time'],
                'out_time'      => $t['out_time'],
                'is_weekend'    => in_array($day, self::WEEKEND, true),
                'already_match' => 0,
                'would_change'  => 0,
                'would_set'     => 0,
                'employee_set'  => 0,
            ];
        }

        $touched = 0;
        $shiftChanges = 0;
        $leftAlone = [];
        $before = [];

        foreach ($users as $userId => $user) {
            $plan = $this->planFor($user, $prov[$userId] ?? [], $resolved, $shifts);

            foreach ($plan['days'] as $day => $state) {
                if (!isset($perWeekday[$day])) {
                    continue;
                }
                if ($state['state'] === 'same') {
                    $perWeekday[$day]['already_match']++;
                } elseif ($state['state'] === 'set') {
                    $perWeekday[$day]['would_set']++;
                } elseif ($state['state'] === 'change') {
                    $perWeekday[$day]['would_change']++;
                }
                if ($state['employee_set']) {
                    $perWeekday[$day]['employee_set']++;
                }
            }

            if ($plan['changes']) {
                $touched++;
                $before[$userId] = $this->beforeImage($plan['current'], array_keys($plan['write']));
            }
            if ($plan['new_shift_id'] !== $plan['current_shift_id'] && $plan['changes']) {
                $shiftChanges++;
            }
            if ($plan['skipped'] !== []) {
                $leftAlone[] = ['user_id' => $userId, 'weekdays' => $plan['skipped']];
            }
        }

        $warnings = [];
        if ($resolved['target'] !== null) {
            $warnings = $this->settings->warnings($tenantId, $resolved['target'], $resolved['break']);
        }

        return [
            'employees'                 => count($users),
            'employees_touched'         => $touched,
            'total_would_change'        => array_sum(array_column($perWeekday, 'would_change')),
            'total_would_set'           => array_sum(array_column($perWeekday, 'would_set')),
            'total_employee_set'        => array_sum(array_column($perWeekday, 'employee_set')),
            'employees_left_alone'      => count($leftAlone),
            'employees_left_alone_list' => $leftAlone,
            'per_weekday'               => array_values($perWeekday),
            'warnings'                  => $warnings,
            'weekdays'                  => $resolved['weekdays'],
            'override_employee_hours'   => $resolved['override'],
            'shift'                     => $resolved['shift'] ? $this->shiftSummary($resolved['shift']) : null,
            'shift_changes'             => $shiftChanges,
            'not_found'                 => max(0, count($this->cleanIds($userIds)) - count($users)),
            // The before-image of every person who would change; callers that need it (the department
            // apply's audit event) read it, the HTTP responses leave it out.
            'before'                    => $before,
        ];
    }

    /**
     * Write the change. One transaction per person; idempotent (a person whose week and shift already
     * are the result is counted as `unchanged`, written nowhere, given no history row).
     *
     * @param  int[]               $userIds
     * @param  array<string,mixed> $change
     * @param  string              $source one of the RosterProvenance constants
     * @return array{updated:int, unchanged:int, left_alone:int, not_found:int, message:string}
     */
    public function apply(int $tenantId, array $userIds, array $change, string $source, ?int $actorId, ?int $refId = null): array
    {
        $resolved = $this->resolveChange($tenantId, $change);
        $ids      = $this->cleanIds($userIds);
        $users    = $this->loadUsers($tenantId, $ids);
        $shifts   = $this->shiftsForUsers($tenantId, $users, $resolved);
        $prov     = $this->provenance->forUsers($tenantId, array_keys($users));

        // How many people will change decides how the audit log is written (one event each, or one summary).
        $expected = 0;
        foreach ($users as $userId => $user) {
            if ($this->planFor($user, $prov[$userId] ?? [], $resolved, $shifts)['changes']) {
                $expected++;
            }
        }
        $perPerson = $expected <= self::AUDIT_PER_PERSON_LIMIT;

        $updated = 0;
        $unchanged = 0;
        $leftAlone = 0;

        foreach (array_keys($users) as $userId) {
            DB::transaction(function () use ($tenantId, $userId, $resolved, $shifts, $source, $actorId, $refId, $perPerson, &$updated, &$unchanged, &$leftAlone) {
                // Re-read under a row lock: the plan above was made a moment ago, from a batch read.
                $fresh = $this->loadUsers($tenantId, [$userId], lock: true)[$userId] ?? null;
                if ($fresh === null) {
                    return;
                }

                $plan = $this->planFor($fresh, $this->provenance->forUser($tenantId, $userId), $resolved, $shifts);

                if ($plan['skipped'] !== []) {
                    $leftAlone++;
                }

                if (!$plan['changes']) {
                    $unchanged++;

                    return;
                }

                $update = ShiftWeek::toUserColumns($plan['final'], array_keys($plan['write']));
                if ($plan['new_shift_id'] !== $plan['current_shift_id']) {
                    $update['shift_id'] = $plan['new_shift_id'];
                }
                $update['updated_at'] = now();

                DB::table('tbluser')
                    ->where('id', $userId)
                    ->where('sub_institute_id', $tenantId)
                    ->update($update);

                if ($plan['write'] !== []) {
                    $this->provenance->record($tenantId, $userId, array_keys($plan['write']), $source, $refId, $actorId);
                }

                $this->recordAssignment(
                    $tenantId, $userId, $plan['current'], $plan['current_shift_id'], $fresh->joined_date ?? null,
                    $plan['kind'], $plan['new_shift_id'], $plan['final'], $source, $actorId, $resolved['note']
                );

                if ($perPerson) {
                    $this->auditPerson($tenantId, $actorId, $fresh, $plan, $shifts, $source);
                }

                $updated++;
            });
        }

        if (!$perPerson && $updated > 0) {
            Audit::event('attendance.schedule_assigned')
                ->tenant($tenantId)->actor($actorId)->subject('employee', null, $updated . ' employees')
                ->with([
                    'source'            => $source,
                    'employees'         => $updated,
                    'shift'             => $resolved['shift']['name'] ?? null,
                    'week'              => $resolved['target'] !== null ? ShiftWeek::describe($resolved['target']) : null,
                    'individual_events' => 'not written: more than ' . self::AUDIT_PER_PERSON_LIMIT . ' people in one request',
                ])
                ->write();
        }

        $notFound = max(0, count($ids) - count($users));

        return [
            'updated'    => $updated,
            'unchanged'  => $unchanged,
            'left_alone' => $leftAlone,
            'not_found'  => $notFound,
            'message'    => $this->message($updated, $unchanged, $leftAlone, $notFound, $resolved),
        ];
    }

    /* ====================================================================== */
    /* Hire                                                                    */
    /* ====================================================================== */

    /**
     * A new person's first week. In order:
     *   1. the offer's hours (both times given): a tenant shift whose working weekdays ALL have exactly
     *      these times, else a custom week on the organisation's usual working days;
     *   2. the department's default shift;
     *   3. nothing: the person stays "not set". Hours are never invented.
     * A person who already has any working day is left alone.
     *
     * @return array{kind:string, shift_id:?int, week:array, resolved_by:string}|null
     */
    public function forHire(int $tenantId, int $userId, ?string $offerIn, ?string $offerOut, ?int $departmentId, ?int $actorId): ?array
    {
        $user = $this->loadUsers($tenantId, [$userId])[$userId] ?? null;
        if ($user === null || ShiftWeek::hasWorkingDay(ShiftWeek::fromUserRow($user))) {
            return null;
        }

        $in  = ShiftWeek::time($offerIn);
        $out = ShiftWeek::time($offerOut);

        if ($in !== null && $out !== null) {
            $match = $this->shiftMatchingHours($tenantId, $in, $out);

            if ($match !== null) {
                $this->apply($tenantId, [$userId], ['shift_id' => $match['id'], 'note' => 'Offer hours ' . $in . '-' . $out], RosterProvenance::HIRE, $actorId);

                return ['kind' => 'shift', 'shift_id' => (int) $match['id'], 'week' => $match['week'], 'resolved_by' => 'offer_hours'];
            }

            $week = $this->weekOnUsualDays($tenantId, $in, $out);
            $this->apply($tenantId, [$userId], ['week' => $week, 'note' => 'Offer hours ' . $in . '-' . $out], RosterProvenance::HIRE, $actorId);

            return ['kind' => 'custom', 'shift_id' => null, 'week' => $week, 'resolved_by' => 'offer_hours'];
        }

        $departmentId = $departmentId ?: ($user->department_id !== null ? (int) $user->department_id : null);
        if ($departmentId && ShiftSchema::hasTable('hrms_department_shift_defaults')) {
            $shiftId = DB::table('hrms_department_shift_defaults')
                ->where('sub_institute_id', $tenantId)
                ->where('department_id', $departmentId)
                ->value('shift_id');
            $shift = $shiftId ? $this->loadShift($tenantId, (int) $shiftId) : null;

            if ($shift !== null && (int) $shift['status'] === 1) {
                $this->apply($tenantId, [$userId], ['shift_id' => (int) $shift['id'], 'note' => 'Department default shift'], RosterProvenance::HIRE, $actorId);

                return ['kind' => 'shift', 'shift_id' => (int) $shift['id'], 'week' => $shift['week'], 'resolved_by' => 'department_default'];
            }
        }

        return null;
    }

    /* ====================================================================== */
    /* The legacy writers                                                      */
    /* ====================================================================== */

    /**
     * The week and shift a person has RIGHT NOW, to hand back to reconcileFromColumns() as `$before`
     * after a legacy writer ran. Writes nothing.
     *
     * @return array{week:array, shift_id:?int}|null
     */
    public function snapshot(int $tenantId, int $userId): ?array
    {
        $user = $this->loadUsers($tenantId, [$userId])[$userId] ?? null;

        return $user === null ? null : ['week' => ShiftWeek::fromUserRow($user), 'shift_id' => $this->shiftIdOf($user)];
    }

    /**
     * After a legacy writer (Blade form, CSV import) wrote the columns itself: record what is there
     * now, as history and as provenance. Writes NO `tbluser` column.
     *
     * `$before` (from snapshot(), taken before the legacy write) lets this tell "changed" from "saved
     * unchanged": a person whose columns did not move gets nothing, so an ordinary legacy save never
     * invents a schedule row. Without `$before` (a brand-new row) the current columns are recorded.
     *
     * @param array{week:array, shift_id:?int}|null $before
     */
    public function reconcileFromColumns(int $tenantId, int $userId, string $source, ?int $actorId, ?array $before = null): void
    {
        $user = $this->loadUsers($tenantId, [$userId])[$userId] ?? null;
        if ($user === null) {
            return;
        }

        $own     = ShiftWeek::fromUserRow($user);
        $shiftId = $this->shiftIdOf($user);

        if ($before !== null && ShiftWeek::equals($before['week'], $own) && ($before['shift_id'] ?? null) === $shiftId) {
            return;
        }

        $shift  = $shiftId ? $this->loadShift($tenantId, $shiftId) : null;
        $agrees = $shift !== null && ShiftWeek::equals($own, $shift['week']);
        $kind   = $agrees ? 'shift' : 'custom';
        $rowShift = $agrees ? $shiftId : null;

        $open = $this->openAssignment($tenantId, $userId);

        if ($open !== null) {
            $sameWeek  = ShiftWeek::equals($this->decodeWeek($open->week), $own);
            $sameShift = ($open->shift_id !== null ? (int) $open->shift_id : null) === $rowShift;
            if ($sameWeek && $sameShift) {
                return;
            }
        } elseif ($before === null && !ShiftWeek::hasWorkingDay($own) && $shiftId === null) {
            return;   // an unset person who stays unset has nothing to record
        }

        DB::transaction(function () use ($tenantId, $userId, $before, $own, $user, $kind, $rowShift, $source, $actorId) {
            $this->recordAssignment(
                $tenantId, $userId, $before['week'] ?? null, $before['shift_id'] ?? null, $user->joined_date ?? null,
                $kind, $rowShift, $own, $source, $actorId, null
            );

            $changed = [];
            foreach ($own as $day) {
                $was = $before !== null ? $this->byDay($before['week'])[$day['weekday']] : null;
                if (($was === null && $day['is_working']) || ($was !== null && $was !== $day)) {
                    $changed[] = $day['weekday'];
                }
            }
            if ($changed !== []) {
                $this->provenance->record($tenantId, $userId, $changed, $source, null, $actorId);
            }
        });
    }

    /* ====================================================================== */
    /* Reading                                                                 */
    /* ====================================================================== */

    /**
     * One person's schedule state. See currentMany().
     *
     * @return array<string,mixed>
     */
    public function current(int $tenantId, int $userId): array
    {
        return $this->currentMany($tenantId, [$userId])[$userId] ?? $this->emptyCurrent();
    }

    /**
     * Schedule state for many people in a handful of queries.
     *
     *   kind          shift   labelled with a shift that still exists (drift may be true)
     *                 custom  has hours or a recorded assignment, no shift label
     *                 unset   no working day and no assignment row: "Schedule not set" (D3)
     *   week          the person's OWN week (the columns): what actually drives behaviour
     *   drift         labelled with a shift whose week differs from the person's own week
     *   drift_detail  ['shift_week' => ..., 'own_week' => ...] when drift
     *   has_assignment  an open assignment row exists
     *
     * @param  int[] $userIds
     * @return array<int, array<string,mixed>>
     */
    public function currentMany(int $tenantId, array $userIds, bool $withSource = true): array
    {
        $users = $this->loadUsers($tenantId, $this->cleanIds($userIds));
        if ($users === []) {
            return [];
        }

        $shifts = $this->shiftsByIds($tenantId, $this->shiftIdsOf($users));
        $open   = $this->openAssignments($tenantId, array_keys($users));
        // The provenance lookup only feeds `source` for people with no assignment row; a list that only counts states skips it.
        $prov   = $withSource ? $this->provenance->forUsers($tenantId, array_keys($users)) : [];

        $out = [];
        foreach ($users as $userId => $user) {
            $own     = ShiftWeek::fromUserRow($user);
            $shiftId = $this->shiftIdOf($user);
            $shift   = $shiftId !== null ? ($shifts[$shiftId] ?? null) : null;
            $row     = $open[$userId] ?? null;

            $kind = (!ShiftWeek::hasWorkingDay($own) && $row === null) ? 'unset' : ($shift !== null ? 'shift' : 'custom');
            $drift = $shift !== null && !ShiftWeek::equals($own, $shift['week']);

            $source = $row->source ?? null;
            if ($source === null && ($prov[$userId] ?? []) !== []) {
                $latest = null;
                foreach ($prov[$userId] as $p) {
                    if ($latest === null || strcmp((string) $p['set_at'], (string) $latest['set_at']) > 0) {
                        $latest = $p;
                    }
                }
                $source = $latest['source'] ?? null;
            }

            $out[$userId] = [
                'kind'           => $kind,
                'shift_id'       => $shift !== null ? (int) $shift['id'] : null,
                'shift_name'     => $shift['name'] ?? null,
                'color'          => $shift['color'] ?? null,
                'category'       => $shift['category'] ?? null,
                'week'           => $own,
                'drift'          => $drift,
                'drift_detail'   => $drift ? ['shift_week' => $shift['week'], 'own_week' => $own] : null,
                'source'         => $source,
                'since'          => $row !== null ? substr((string) $row->valid_from, 0, 10) : null,
                'has_assignment' => $row !== null,
            ];
        }

        return $out;
    }

    /**
     * The week that applied on a date. A past, closed period answers from its snapshot; the open period
     * (and a person with no history at all) answers from the live columns, which are what every other
     * reader of `tbluser` sees. A date before anything was recorded falls back to the columns.
     */
    public function weekFor(int $tenantId, int $userId, CarbonInterface $date): array
    {
        $day = $date->format('Y-m-d');

        if (ShiftSchema::hasTable('hrms_shift_assignments')) {
            $row = DB::table('hrms_shift_assignments')
                ->where('sub_institute_id', $tenantId)
                ->where('user_id', $userId)
                ->where('valid_from', '<=', $day)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $day))
                ->orderByDesc('valid_from')
                ->orderByDesc('id')
                ->first();

            if ($row !== null && $row->valid_to !== null) {
                return $this->decodeWeek($row->week);
            }
        }

        $user = $this->loadUsers($tenantId, [$userId])[$userId] ?? null;

        return $user === null ? ShiftWeek::allOff() : ShiftWeek::fromUserRow($user);
    }

    /**
     * Every recorded period of one person, newest first.
     *
     * @return array<int, array<string,mixed>>
     */
    public function history(int $tenantId, int $userId): array
    {
        if (!ShiftSchema::hasTable('hrms_shift_assignments')) {
            return [];
        }

        $rows = DB::table('hrms_shift_assignments')
            ->where('sub_institute_id', $tenantId)
            ->where('user_id', $userId)
            ->orderByDesc('valid_from')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'kind', 'shift_id', 'week', 'valid_from', 'valid_to', 'source', 'set_by', 'note']);

        // Names are looked up in PHP, not joined with CONCAT_WS, so this reads the same on every database.
        $shiftIds   = $rows->pluck('shift_id')->filter()->unique()->values()->all();
        $shiftNames = $shiftIds === [] ? [] : DB::table('hrms_shifts')->where('sub_institute_id', $tenantId)->whereIn('id', $shiftIds)->pluck('name', 'id')->all();

        $setters   = [];
        $setterIds = $rows->pluck('set_by')->filter()->unique()->values()->all();
        if ($setterIds !== []) {
            foreach (DB::table('tbluser')->where('sub_institute_id', $tenantId)->whereIn('id', $setterIds)->get(['id', 'first_name', 'last_name']) as $u) {
                $setters[(int) $u->id] = trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name));
            }
        }

        return $rows->map(fn ($r) => [
            'id'          => (int) $r->id,
            'kind'        => (string) $r->kind,
            'shift_id'    => $r->shift_id !== null ? (int) $r->shift_id : null,
            'shift_name'  => $r->shift_id !== null ? ($shiftNames[(int) $r->shift_id] ?? null) : null,
            'week'        => $this->decodeWeek($r->week),
            'valid_from'  => substr((string) $r->valid_from, 0, 10),
            'valid_to'    => $r->valid_to !== null ? substr((string) $r->valid_to, 0, 10) : null,
            'source'      => (string) $r->source,
            'set_by_name' => $r->set_by !== null && ($setters[(int) $r->set_by] ?? '') !== '' ? $setters[(int) $r->set_by] : null,
            'note'        => $r->note,
        ])->all();
    }

    /* ====================================================================== */
    /* Shifts                                                                  */
    /* ====================================================================== */

    /**
     * One shift of the tenant (not deleted) with its weekly pattern, or null.
     *
     * @return array<string,mixed>|null
     */
    public function loadShift(int $tenantId, int $shiftId): ?array
    {
        return $this->shiftsByIds($tenantId, [$shiftId])[$shiftId] ?? null;
    }

    /**
     * Shifts with their weekly pattern, keyed by id. A shift with no day rows (created before the merge
     * migration, or by a code path that does not know about days) gets a week built from its headline
     * hours on the organisation's usual working days, so a reader never sees a shift without a week.
     *
     * @param  int[]|null $ids null = every shift of the tenant
     * @return array<int, array<string,mixed>>
     */
    public function shiftsByIds(int $tenantId, ?array $ids, bool $onlyActive = false): array
    {
        if ($ids !== null && $ids === []) {
            return [];
        }

        $hasCategory = ShiftSchema::hasColumn('hrms_shifts', 'category');
        $columns = ['id', 'sub_institute_id', 'name', 'code', 'start_time', 'end_time', 'is_overnight', 'break_minutes', 'grace_minutes', 'color', 'description', 'status'];
        if ($hasCategory) {
            $columns[] = 'category';
        }

        $shifts = DB::table('hrms_shifts')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->when($onlyActive, fn ($q) => $q->where('status', 1))
            ->orderBy('start_time')
            ->orderBy('name')
            ->get($columns);

        if ($shifts->isEmpty()) {
            return [];
        }

        $days = [];
        if (ShiftSchema::hasTable('hrms_shift_days')) {
            $days = DB::table('hrms_shift_days')
                ->where('sub_institute_id', $tenantId)
                ->whereIn('shift_id', $shifts->pluck('id')->map(fn ($i) => (int) $i)->all())
                ->get(['shift_id', 'weekday', 'is_working', 'start_time', 'end_time'])
                ->groupBy('shift_id')
                ->all();
        }

        $mask = null;
        $out  = [];
        foreach ($shifts as $s) {
            $id = (int) $s->id;
            if (isset($days[$id])) {
                $week = ShiftWeek::normalise($days[$id]->map(fn ($d) => [
                    'weekday' => $d->weekday, 'is_working' => (int) $d->is_working === 1, 'in_time' => $this->shiftTime($d->start_time), 'out_time' => $this->shiftTime($d->end_time),
                ])->all());
            } else {
                $mask ??= $this->usualWorkingMask($tenantId);
                $week = $this->weekFromMask($mask, $this->shiftTime($s->start_time), $this->shiftTime($s->end_time));
            }

            $out[$id] = [
                'id'            => $id,
                'name'          => (string) $s->name,
                'code'          => $s->code,
                'color'         => $s->color,
                'category'      => $hasCategory ? $s->category : null,
                'status'        => (int) $s->status,
                'description'   => $s->description,
                'start_time'    => substr((string) $s->start_time, 0, 5),
                'end_time'      => substr((string) $s->end_time, 0, 5),
                'is_overnight'  => (int) $s->is_overnight === 1,
                'break_minutes' => (int) $s->break_minutes,
                'grace_minutes' => (int) $s->grace_minutes,
                'week'          => $week,
            ];
        }

        return $out;
    }

    /** The organisation's usual working-day mask (Monday..Sunday as 0/1): its most common non-empty active pattern, else Monday to Friday. @return int[] */
    public function usualWorkingMask(int $tenantId): array
    {
        $rows = DB::select(
            'SELECT COALESCE(monday,0) AS d1, COALESCE(tuesday,0) AS d2, COALESCE(wednesday,0) AS d3,
                    COALESCE(thursday,0) AS d4, COALESCE(friday,0) AS d5, COALESCE(saturday,0) AS d6,
                    COALESCE(sunday,0) AS d7, COUNT(*) AS people
               FROM tbluser
              WHERE sub_institute_id = ? AND status = 1 AND deleted_at IS NULL
              GROUP BY COALESCE(monday,0), COALESCE(tuesday,0), COALESCE(wednesday,0), COALESCE(thursday,0), COALESCE(friday,0), COALESCE(saturday,0), COALESCE(sunday,0)
              ORDER BY people DESC',
            [$tenantId]
        );

        foreach ($rows as $row) {
            $mask = [(int) $row->d1, (int) $row->d2, (int) $row->d3, (int) $row->d4, (int) $row->d5, (int) $row->d6, (int) $row->d7];
            if (array_sum($mask) > 0) {
                return array_map(fn ($v) => $v === 1 ? 1 : 0, $mask);
            }
        }

        return [1, 1, 1, 1, 1, 0, 0];
    }

    /** A week with these hours on the organisation's usual working days, off elsewhere. */
    public function weekOnUsualDays(int $tenantId, ?string $in, ?string $out): array
    {
        return $this->weekFromMask($this->usualWorkingMask($tenantId), $in, $out);
    }

    /**
     * An active shift of the tenant whose every working weekday has exactly these times (and at least
     * one working weekday), lowest id first; null when none.
     *
     * @return array<string,mixed>|null
     */
    public function shiftMatchingHours(int $tenantId, string $in, string $out): ?array
    {
        $shifts = $this->shiftsByIds($tenantId, null, onlyActive: true);
        ksort($shifts);

        foreach ($shifts as $shift) {
            $working = array_values(array_filter($shift['week'], fn ($d) => $d['is_working']));
            if ($working === []) {
                continue;
            }
            $all = true;
            foreach ($working as $d) {
                if ($d['in_time'] !== $in || $d['out_time'] !== $out) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return $shift;
            }
        }

        return null;
    }

    /* ====================================================================== */
    /* Planning (pure, given the rows)                                         */
    /* ====================================================================== */

    /**
     * @param  array<string,mixed> $change
     * @return array{target:?array, weekdays:string[], shift:?array, shiftKey:bool, override:bool, note:?string, break:int}
     */
    private function resolveChange(int $tenantId, array $change): array
    {
        $shiftKey = array_key_exists('shift_id', $change);
        $shiftId  = $shiftKey && $change['shift_id'] !== null && $change['shift_id'] !== '' ? (int) $change['shift_id'] : null;
        $shift    = null;

        if ($shiftId !== null) {
            $shift = $this->loadShift($tenantId, $shiftId);
            if ($shift === null) {
                throw new \InvalidArgumentException('That shift is not in this organisation.');
            }
        }

        $weekGiven = isset($change['week']) && is_array($change['week']);
        if ($weekGiven) {
            $target = ShiftWeek::normalise($change['week']);
        } elseif ($shift !== null) {
            $target = $shift['week'];
        } elseif ($shiftKey) {
            $target = null;   // shift_id => null on its own: drop the label, keep the hours
        } else {
            throw new \InvalidArgumentException('Nothing to apply: give a shift or a week.');
        }

        $weekdays = ShiftWeek::DAYS;
        if (array_key_exists('weekdays', $change) && $change['weekdays'] !== null) {
            $weekdays = array_values(array_intersect(ShiftWeek::DAYS, array_map('strtolower', (array) $change['weekdays'])));
            if ($weekdays === []) {
                throw new \InvalidArgumentException('Choose at least one weekday.');
            }
        }

        return [
            'target'   => $target,
            'weekdays' => $weekdays,
            'shift'    => $shift,
            'shiftKey' => $shiftKey,
            'override' => filter_var($change['override_employee_hours'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'note'     => isset($change['note']) && $change['note'] !== '' ? mb_substr((string) $change['note'], 0, 191) : null,
            'break'    => $shift !== null ? (int) $shift['break_minutes'] : 0,
        ];
    }

    /**
     * What a change does to ONE person. Nothing is written here.
     *
     * @param  array<string,array{source:string}>  $prov   this person's provenance rows, by weekday
     * @param  array<int,array<string,mixed>>      $shifts shifts by id (the current one and the requested one)
     * @return array<string,mixed>
     */
    private function planFor(object $user, array $prov, array $r, array $shifts): array
    {
        $current = ShiftWeek::fromUserRow($user);
        $curBy   = $this->byDay($current);
        $final   = $curBy;
        $write   = [];
        $skipped = [];
        $days    = [];

        if ($r['target'] !== null) {
            $tgtBy = $this->byDay($r['target']);

            foreach ($r['weekdays'] as $day) {
                $t = $tgtBy[$day];
                $c = $curBy[$day];

                // A working day given no hours at all keeps the hours the person has.
                if ($t['is_working'] && $t['in_time'] === null && $t['out_time'] === null) {
                    $t['in_time']  = $c['is_working'] ? $c['in_time'] : null;
                    $t['out_time'] = $c['is_working'] ? $c['out_time'] : null;
                }

                if ($t === $c) {
                    $days[$day] = ['state' => 'same', 'employee_set' => false];
                    continue;
                }

                $employeeSet = $this->provenance->isEmployeeSet($prov, $day);

                if ($employeeSet && !$r['override']) {
                    $skipped[]  = $day;
                    $days[$day] = ['state' => 'skipped', 'employee_set' => true];
                    continue;
                }

                $hasNothing = !$c['is_working'] && $c['in_time'] === null && $c['out_time'] === null;

                $write[$day] = $t;
                $final[$day] = $t;
                $days[$day]  = ['state' => $hasNothing ? 'set' : 'change', 'employee_set' => $employeeSet];
            }
        }

        $finalWeek      = array_map(fn ($d) => $final[$d], ShiftWeek::DAYS);
        $currentShiftId = $this->shiftIdOf($user);
        $currentShift   = $currentShiftId !== null ? ($shifts[$currentShiftId] ?? null) : null;
        $explicitClear  = $r['target'] === null || ($r['shiftKey'] && $r['shift'] === null);

        if ($explicitClear) {
            $kind = 'custom';
            $newShiftId = null;
        } else {
            $candidate = $r['shiftKey'] ? $r['shift'] : $currentShift;
            $matches   = $candidate !== null && ShiftWeek::equals($finalWeek, $candidate['week']);

            if ($write === []) {
                // Nothing to write: relabel only when the person's own columns already ARE the requested shift's week.
                if ($r['shiftKey'] && $r['shift'] !== null && (int) $r['shift']['id'] !== $currentShiftId && $matches) {
                    $kind = 'shift';
                    $newShiftId = (int) $candidate['id'];
                } else {
                    $kind = $currentShift !== null ? 'shift' : 'custom';
                    $newShiftId = $currentShiftId;
                }
            } else {
                $kind = $matches ? 'shift' : 'custom';
                $newShiftId = $matches ? (int) $candidate['id'] : null;
            }
        }

        return [
            'current'          => $current,
            'final'            => $finalWeek,
            'write'            => $write,
            'skipped'          => $skipped,
            'days'             => $days,
            'kind'             => $kind,
            'current_shift_id' => $currentShiftId,
            'new_shift_id'     => $newShiftId,
            'changes'          => $write !== [] || $newShiftId !== $currentShiftId,
        ];
    }

    /* ====================================================================== */
    /* History rows                                                            */
    /* ====================================================================== */

    /**
     * Close the open period and open a new one; on the first change write the BASELINE row first.
     *
     * @param array<int,array<string,mixed>>|null $previousWeek the person's columns before this change
     */
    private function recordAssignment(
        int $tenantId, int $userId, ?array $previousWeek, ?int $previousShiftId, mixed $joinedDate,
        string $kind, ?int $shiftId, array $week, string $source, ?int $actorId, ?string $note
    ): void {
        if (!ShiftSchema::hasTable('hrms_shift_assignments')) {
            return;
        }

        $today     = CarbonImmutable::today();
        $yesterday = $today->subDay();
        $now       = now();
        $open      = $this->openAssignment($tenantId, $userId);
        $validFrom = $today->format('Y-m-d');

        if ($open === null && $source === RosterProvenance::HIRE && trim((string) $joinedDate) !== '' && !str_starts_with(trim((string) $joinedDate), '0000')) {
            // A NEW HIRE'S first week starts on the day the person joins, even when the offer is accepted after that day (a back-dated hire). Before this, the history opened
            // with an all-off "baseline" from the joining date to yesterday, so a person who punched in on their real first days read "present, never late" on every screen.
            // A hire has no schedule before this one, so there is nothing to keep as a baseline.
            $joinedOn = $this->joinedOn($joinedDate);
            if ($joinedOn < $validFrom) {
                $validFrom    = $joinedOn;
                $previousWeek = null;
            }
        }

        if ($open === null) {
            if ($previousWeek !== null) {
                $from = $this->joinedOn($joinedDate);
                if ($from <= $yesterday->format('Y-m-d')) {
                    DB::table('hrms_shift_assignments')->insert([
                        'sub_institute_id' => $tenantId,
                        'user_id'          => $userId,
                        'shift_id'         => $previousShiftId,
                        'kind'             => 'baseline',
                        'week'             => $this->encodeWeek($previousWeek),
                        'valid_from'       => $from,
                        'valid_to'         => $yesterday->format('Y-m-d'),
                        'source'           => 'baseline',
                        'set_by'           => null,
                        'note'             => null,
                        'created_at'       => $now,
                        'updated_at'       => $now,
                    ]);
                }
            }
        } elseif (substr((string) $open->valid_from, 0, 10) === $today->format('Y-m-d')) {
            // A second change on the same day replaces the day's row.
            DB::table('hrms_shift_assignments')->where('id', $open->id)->update([
                'shift_id'   => $shiftId,
                'kind'       => $kind,
                'week'       => $this->encodeWeek($week),
                'source'     => $source,
                'set_by'     => $actorId,
                'note'       => $note,
                'updated_at' => $now,
            ]);

            return;
        } else {
            DB::table('hrms_shift_assignments')->where('id', $open->id)->update([
                'valid_to'   => $yesterday->format('Y-m-d'),
                'updated_at' => $now,
            ]);
        }

        DB::table('hrms_shift_assignments')->insert([
            'sub_institute_id' => $tenantId,
            'user_id'          => $userId,
            'shift_id'         => $shiftId,
            'kind'             => $kind,
            'week'             => $this->encodeWeek($week),
            'valid_from'       => $validFrom,
            'valid_to'         => null,
            'source'           => mb_substr($source, 0, 24),
            'set_by'           => $actorId,
            'note'             => $note,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
    }

    private function openAssignment(int $tenantId, int $userId): ?object
    {
        if (!ShiftSchema::hasTable('hrms_shift_assignments')) {
            return null;
        }

        return DB::table('hrms_shift_assignments')
            ->where('sub_institute_id', $tenantId)
            ->where('user_id', $userId)
            ->whereNull('valid_to')
            ->orderByDesc('id')
            ->first();
    }

    /** @param int[] $userIds @return array<int, object> */
    private function openAssignments(int $tenantId, array $userIds): array
    {
        if (!ShiftSchema::hasTable('hrms_shift_assignments') || $userIds === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk($userIds, 500) as $chunk) {
            $rows = DB::table('hrms_shift_assignments')
                ->where('sub_institute_id', $tenantId)
                ->whereIn('user_id', $chunk)
                ->whereNull('valid_to')
                ->orderBy('id')
                ->get(['id', 'user_id', 'shift_id', 'kind', 'week', 'valid_from', 'source']);
            foreach ($rows as $row) {
                $out[(int) $row->user_id] = $row;   // the latest open row wins
            }
        }

        return $out;
    }

    /* ====================================================================== */
    /* Audit                                                                   */
    /* ====================================================================== */

    private function auditPerson(int $tenantId, ?int $actorId, object $user, array $plan, array $shifts, string $source): void
    {
        $oldShift = $plan['current_shift_id'] !== null ? ($shifts[$plan['current_shift_id']]['name'] ?? null) : null;
        $newShift = $plan['new_shift_id'] !== null ? ($shifts[$plan['new_shift_id']]['name'] ?? null) : null;

        $event = Audit::event('attendance.schedule_assigned')
            ->tenant($tenantId)->actor($actorId)
            ->subject('employee', (int) $user->id)->subjectUser((int) $user->id)
            ->change(
                ['shift' => $oldShift, 'week' => ShiftWeek::describe($plan['current'])],
                ['shift' => $newShift, 'week' => ShiftWeek::describe($plan['final'])]
            )
            ->with([
                'source'      => $source,
                'shift'       => $newShift,
                'week'        => ShiftWeek::describe($plan['final']),
                'weekdays'    => array_keys($plan['write']),
                'before_week' => $plan['current'],
                'after_week'  => $plan['final'],
            ]);

        if (!empty($user->department_id)) {
            $event->subjectDepartment((int) $user->department_id);
        }

        $event->write();
    }

    /* ====================================================================== */
    /* Small helpers                                                           */
    /* ====================================================================== */

    /**
     * People of THIS tenant, not deleted, keyed by id.
     *
     * @param  int[] $ids
     * @return array<int, object>
     */
    private function loadUsers(int $tenantId, array $ids, bool $lock = false): array
    {
        if ($ids === []) {
            return [];
        }

        $columns = array_merge(['id', 'sub_institute_id', 'shift_id'], ShiftWeek::columnNames());
        foreach (['department_id', 'joined_date'] as $optional) {
            if (ShiftSchema::hasColumn('tbluser', $optional)) {
                $columns[] = $optional;
            }
        }
        $out = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            $query = DB::table('tbluser')
                ->where('sub_institute_id', $tenantId)
                ->whereNull('deleted_at')
                ->whereIn('id', $chunk);

            if ($lock) {
                $query->lockForUpdate();
            }

            foreach ($query->get($columns) as $row) {
                $out[(int) $row->id] = $row;
            }
        }

        return $out;
    }

    /** @param int[] $ids @return int[] */
    private function cleanIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), fn ($i) => $i > 0)));
    }

    private function shiftIdOf(object $user): ?int
    {
        return isset($user->shift_id) && $user->shift_id !== null && $user->shift_id !== '' && (int) $user->shift_id > 0 ? (int) $user->shift_id : null;
    }

    /** @param array<int,object> $users @return int[] */
    private function shiftIdsOf(array $users): array
    {
        $ids = [];
        foreach ($users as $user) {
            if (($id = $this->shiftIdOf($user)) !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * The shifts a plan needs: those the people are on now plus the one being requested.
     *
     * @param array<int,object> $users
     * @return array<int, array<string,mixed>>
     */
    private function shiftsForUsers(int $tenantId, array $users, array $resolved): array
    {
        $ids = $this->shiftIdsOf($users);
        if ($resolved['shift'] !== null) {
            $ids[] = (int) $resolved['shift']['id'];
        }

        $shifts = $this->shiftsByIds($tenantId, array_values(array_unique($ids)));
        if ($resolved['shift'] !== null) {
            $shifts[(int) $resolved['shift']['id']] = $resolved['shift'];
        }

        return $shifts;
    }

    /** @return array<string, array{weekday:string,is_working:bool,in_time:?string,out_time:?string}> */
    private function byDay(array $week): array
    {
        $by = [];
        foreach (ShiftWeek::normalise($week) as $day) {
            $by[$day['weekday']] = $day;
        }

        return $by;
    }

    /**
     * A time out of a shift's own columns. In THOSE columns '00:00:00' is a real midnight (a missing time is NULL), unlike the roster columns of `tbluser`
     * where it doubles as "no time": a 00:00-08:00 shift keeps its start.
     */
    private function shiftTime(mixed $value): ?string
    {
        $text = $value === null ? '' : trim((string) $value);

        return $text === '00:00:00' ? '00:00' : ShiftWeek::time($text);
    }

    /** @param int[] $mask @return array<int,array<string,mixed>> */
    private function weekFromMask(array $mask, ?string $in, ?string $out): array
    {
        $week = [];
        foreach (ShiftWeek::DAYS as $i => $day) {
            $working = ($mask[$i] ?? 0) === 1;
            $week[] = ['weekday' => $day, 'is_working' => $working, 'in_time' => $working ? $in : null, 'out_time' => $working ? $out : null];
        }

        return ShiftWeek::normalise($week);
    }

    /** The before-image the department apply's event carries: weekday => {is_working,in_time,out_time}. */
    private function beforeImage(array $currentWeek, array $weekdays): array
    {
        $by = $this->byDay($currentWeek);
        $out = [];
        foreach ($weekdays as $day) {
            $out[$day] = ['is_working' => $by[$day]['is_working'] ? 1 : 0, 'in_time' => $by[$day]['in_time'], 'out_time' => $by[$day]['out_time']];
        }

        return $out;
    }

    private function shiftSummary(array $shift): array
    {
        return ['id' => $shift['id'], 'name' => $shift['name'], 'color' => $shift['color'], 'category' => $shift['category'], 'break_minutes' => $shift['break_minutes'], 'grace_minutes' => $shift['grace_minutes']];
    }

    private function encodeWeek(array $week): string
    {
        return (string) json_encode(array_values(ShiftWeek::normalise($week)), JSON_UNESCAPED_UNICODE);
    }

    private function decodeWeek(?string $json): array
    {
        $decoded = json_decode((string) $json, true);

        return ShiftWeek::normalise(is_array($decoded) ? $decoded : []);
    }

    /** The first day a person counts from: their joining date, else the beginning of the records. */
    private function joinedOn(mixed $joined): string
    {
        $text = trim((string) $joined);
        if ($text === '' || str_starts_with($text, '0000')) {
            return '2000-01-01';
        }

        try {
            return CarbonImmutable::parse($text)->format('Y-m-d');
        } catch (\Throwable) {
            return '2000-01-01';
        }
    }

    private function emptyCurrent(): array
    {
        return [
            'kind' => 'unset', 'shift_id' => null, 'shift_name' => null, 'color' => null, 'category' => null,
            'week' => ShiftWeek::allOff(), 'drift' => false, 'drift_detail' => null, 'source' => null, 'since' => null, 'has_assignment' => false,
        ];
    }

    private function message(int $updated, int $unchanged, int $leftAlone, int $notFound, array $resolved): string
    {
        $what = $resolved['shift'] !== null ? 'on ' . $resolved['shift']['name'] : 'on the new schedule';
        $text = $updated === 0
            ? 'Nobody needed a change.'
            : 'Put ' . $updated . ' employee' . ($updated === 1 ? '' : 's') . ' ' . $what . '.';

        if ($unchanged > 0 && $updated > 0) {
            $text .= ' ' . $unchanged . ' already had it.';
        }
        if ($leftAlone > 0) {
            $text .= ' ' . $leftAlone . ' kept hours they set themselves.';
        }
        if ($notFound > 0) {
            $text .= ' ' . $notFound . ' could not be found.';
        }

        return $text;
    }
}
