<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "What week was this person on, on that day?" for a whole screen's worth of people in a handful of queries.
 *
 * The attendance readers used to ask `tbluser` for the CURRENT roster and apply it to every day they scored, so
 * changing a person's hours today re-scored last month. This answers per person per date: a closed period of
 * `hrms_shift_assignments` answers from its snapshot, the open period (and everybody with no history at all)
 * from the live columns, which are what every other reader of `tbluser` sees. Nobody's columns, and no attendance
 * row, is ever written here (decision D2).
 *
 * It is the batch twin of RosterWriter::weekFor() (one person, one date) and exists so the readers do not run one
 * query per punch row.
 *
 *   $timeline = RosterTimeline::load($tenantId, $userIds, '2026-12-01', '2026-12-31');
 *   $timeline->week($userId, '2026-12-14');                    // 7 entries, ShiftWeek-normalised
 *   $timeline->evaluate($userId, '2026-12-14', $in, $out, ['is_holiday' => false, 'leave' => null])
 *                                                               // AttendanceDayStatus::evaluate with the week, has_assignment and grace filled in
 */
final class RosterTimeline
{
    /** @var array<int, array> user id => live week */
    private array $live = [];

    /** @var array<int, array<int, array{from:string,to:string,week:array,kind:string}>> user id => closed periods, oldest first */
    private array $closed = [];

    /** @var array<int, string> user id => valid_from of the open period */
    private array $open = [];

    /** @var array<int, ?int> user id => the grace minutes of the shift they are labelled with now */
    private array $grace = [];

    /** @var array<int, bool> user id => has any roster at all (a working day in the live columns) */
    private array $hasLiveWorkingDay = [];

    private array $settings;

    private string $today;

    private function __construct(private readonly int $tenantId)
    {
        $this->settings = (new ScheduleSettings())->get($tenantId);
        $this->today    = CarbonImmutable::today()->format('Y-m-d');
    }

    /**
     * @param int[] $userIds
     */
    public static function load(int $tenantId, array $userIds, string $from, string $to): self
    {
        $self = new self($tenantId);
        $ids  = array_values(array_unique(array_filter(array_map('intval', $userIds), fn ($i) => $i > 0)));

        if ($ids === []) {
            return $self;
        }

        $columns = array_merge(['id', 'shift_id'], ShiftWeek::columnNames());

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('tbluser')->where('sub_institute_id', $tenantId)->whereIn('id', $chunk)->get($columns) as $row) {
                $week = ShiftWeek::fromUserRow($row);
                $self->live[(int) $row->id] = $week;
                $self->hasLiveWorkingDay[(int) $row->id] = ShiftWeek::hasWorkingDay($week);
                $self->grace[(int) $row->id] = isset($row->shift_id) && $row->shift_id !== null ? (int) $row->shift_id : null;
            }
        }

        // shift id -> grace minutes (only for the shifts somebody is on)
        $shiftIds = array_values(array_unique(array_filter($self->grace, fn ($i) => $i !== null)));
        $graceOf  = [];
        if ($shiftIds !== []) {
            $graceOf = DB::table('hrms_shifts')->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->whereIn('id', $shiftIds)->pluck('grace_minutes', 'id')->all();
        }
        foreach ($self->grace as $userId => $shiftId) {
            $self->grace[$userId] = $shiftId !== null && isset($graceOf[$shiftId]) ? (int) $graceOf[$shiftId] : null;
        }

        if (ShiftSchema::hasTable('hrms_shift_assignments')) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = DB::table('hrms_shift_assignments')
                    ->where('sub_institute_id', $tenantId)
                    ->whereIn('user_id', $chunk)
                    ->where('valid_from', '<=', $to)
                    ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))
                    ->orderBy('valid_from')->orderBy('id')
                    ->get(['user_id', 'kind', 'week', 'valid_from', 'valid_to']);

                foreach ($rows as $row) {
                    $userId = (int) $row->user_id;
                    if ($row->valid_to === null) {
                        $self->open[$userId] = substr((string) $row->valid_from, 0, 10);
                        continue;
                    }

                    $decoded = json_decode((string) $row->week, true);
                    $self->closed[$userId][] = [
                        'from' => substr((string) $row->valid_from, 0, 10),
                        'to'   => substr((string) $row->valid_to, 0, 10),
                        'week' => ShiftWeek::normalise(is_array($decoded) ? $decoded : []),
                        'kind' => (string) $row->kind,
                    ];
                }
            }
        }

        return $self;
    }

    /** The week that applied to this person on that date ('Y-m-d'). A person not found in this organisation has no working day. */
    public function week(int $userId, string $date): array
    {
        $period = $this->closedPeriod($userId, $date);

        return $period !== null ? $period['week'] : ($this->live[$userId] ?? ShiftWeek::allOff());
    }

    /**
     * Was a schedule RECORDED for this person on that date (so an all-off week is a decision, not "not set")?
     * A baseline period holds what the person had before anyone recorded anything, so it does not count.
     */
    public function hasAssignment(int $userId, string $date): bool
    {
        $period = $this->closedPeriod($userId, $date);
        if ($period !== null) {
            return $period['kind'] !== 'baseline';
        }

        return isset($this->open[$userId]) && $this->open[$userId] <= $date;
    }

    /** Does a CLOSED assignment period (a stored snapshot) answer for this person on that date, rather than the live columns? Used by `WorkingDays` to say where a week came from. */
    public function usesSnapshot(int $userId, string $date): bool
    {
        return $this->closedPeriod($userId, $date) !== null;
    }

    /** Does this person have any roster now (a working day in their columns)? Used to tell "no roster" from "all days off". */
    public function hasRoster(int $userId): bool
    {
        return $this->hasLiveWorkingDay[$userId] ?? false;
    }

    /** The grace minutes that apply on that date: the shift's own, only when the organisation has switched grace on and the date is on or after its start month. */
    public function graceMinutes(int $userId, string $date): int
    {
        return (new ScheduleSettings())->graceMinutesFor($this->settings, $this->grace[$userId] ?? null, $date);
    }

    /**
     * AttendanceDayStatus::evaluate for one person-day. `$context` carries what only the caller knows
     * (`is_holiday`, `leave`); `date`, `today`, `has_assignment` and `grace_minutes` are filled in here.
     *
     * @param  array<string,mixed> $context
     * @return array{status:string,is_late:bool,late_minutes:int,expected_in:?string,expected_out:?string,worked_minutes:?int,overnight:bool}
     */
    public function evaluate(int $userId, string $date, ?string $in, ?string $out, array $context = []): array
    {
        return AttendanceDayStatus::evaluate(
            $this->week($userId, $date),
            $in,
            $out,
            $context + [
                'date'           => $date,
                'today'          => $this->today,
                'is_holiday'     => false,
                'leave'          => null,
                'grace_minutes'  => $this->graceMinutes($userId, $date),
                'has_assignment' => $this->hasAssignment($userId, $date),
            ]
        );
    }

    /** @return array{from:string,to:string,week:array,kind:string}|null */
    private function closedPeriod(int $userId, string $date): ?array
    {
        foreach ($this->closed[$userId] ?? [] as $period) {
            if ($period['from'] <= $date && $date <= $period['to']) {
                return $period;
            }
        }

        return null;
    }
}
