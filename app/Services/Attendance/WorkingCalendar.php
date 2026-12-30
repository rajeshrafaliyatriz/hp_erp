<?php

namespace App\Services\Attendance;

/**
 * One person's days over a date range, as `WorkingDays` answers them. Read only: nothing here asks the database or the clock.
 *
 * Every date of the range is present, in order, and carries:
 *   `kind`        working | weekly_off | holiday | not_set | not_employed (the constants on `WorkingDays`);
 *   `source`      where the person's week for that date came from: assignment (a closed shift-assignment snapshot), live_columns (the `tbluser` roster columns),
 *                 department_default, org_default (the caller's fallback week), none;
 *   `weekly_off`  true when the person's own week marks that weekday as off, even on a date a holiday also covers (a holiday wins the `kind`, as payroll has always
 *                 counted a Sunday that is a holiday once, as a holiday);
 *   `holiday`     null, or `['name' => ?string, 'day_type' => 'full'|'half']` for the holiday that covers the date.
 *
 * The kinds partition the range: `count(working) + count(weekly_off) + count(holiday) + count(not_set) + count(not_employed)` is the number of days.
 */
final class WorkingCalendar
{
    /**
     * @param array<string, array{kind:string,source:string,weekly_off:bool,holiday:?array{name:?string,day_type:string}}> $days date (Y-m-d) => day, in date order
     */
    public function __construct(private readonly array $days)
    {
    }

    /** @return array<string, array{kind:string,source:string,weekly_off:bool,holiday:?array{name:?string,day_type:string}}> */
    public function days(): array
    {
        return $this->days;
    }

    /** @return list<string> */
    public function dates(): array
    {
        return array_keys($this->days);
    }

    /** @return array{kind:string,source:string,weekly_off:bool,holiday:?array{name:?string,day_type:string}}|null */
    public function on(string $date): ?array
    {
        return $this->days[$date] ?? null;
    }

    public function kindOn(string $date): ?string
    {
        return $this->days[$date]['kind'] ?? null;
    }

    /** @return list<string> the dates of one kind, in date order */
    public function datesOf(string $kind): array
    {
        $out = [];
        foreach ($this->days as $date => $day) {
            if ($day['kind'] === $kind) {
                $out[] = $date;
            }
        }

        return $out;
    }

    public function count(string $kind): int
    {
        return count($this->datesOf($kind));
    }

    /** @return list<string> weekly offs that are not also a holiday */
    public function weeklyOffDates(): array
    {
        return $this->datesOf(WorkingDays::WEEKLY_OFF);
    }

    /** @return list<string> every date the person's own week marks as off, including one a holiday also covers (payroll's Saturday-late rule needs exactly this) */
    public function weekOffFlagDates(): array
    {
        $out = [];
        foreach ($this->days as $date => $day) {
            if ($day['weekly_off']) {
                $out[] = $date;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function workingDates(): array
    {
        return $this->datesOf(WorkingDays::WORKING);
    }

    /** @return list<string> every date a holiday covers, including one that falls on a weekly off */
    public function holidayDates(): array
    {
        $out = [];
        foreach ($this->days as $date => $day) {
            if ($day['holiday'] !== null) {
                $out[] = $date;
            }
        }

        return $out;
    }

    /** True when at least one date had no roster to answer it (and the caller gave no fallback week). */
    public function hasNotSet(): bool
    {
        return $this->count(WorkingDays::NOT_SET) > 0;
    }

    /** @return array<string,int> how many dates each source answered */
    public function sources(): array
    {
        $out = [];
        foreach ($this->days as $day) {
            $out[$day['source']] = ($out[$day['source']] ?? 0) + 1;
        }
        ksort($out);

        return $out;
    }

    /** @return array{days:int,working:int,weekly_off:int,holiday:int,not_set:int,not_employed:int,holiday_dates:int} */
    public function summary(): array
    {
        return [
            'days'          => count($this->days),
            'working'       => $this->count(WorkingDays::WORKING),
            'weekly_off'    => $this->count(WorkingDays::WEEKLY_OFF),
            'holiday'       => $this->count(WorkingDays::HOLIDAY),
            'not_set'       => $this->count(WorkingDays::NOT_SET),
            'not_employed'  => $this->count(WorkingDays::NOT_EMPLOYED),
            'holiday_dates' => count($this->holidayDates()),
        ];
    }
}
