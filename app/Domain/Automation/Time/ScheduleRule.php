<?php

declare(strict_types=1);

namespace App\Domain\Automation\Time;

/**
 * The rule document of one schedule (Docs/platform-services/workflows-schedules/CONTRACT.md section 5): the screen writes it, the calculator reads it.
 *
 * fromArray() is the only way to get one. It checks every field, collects EVERY problem (not just the first) as one plain sentence per field, and
 * returns the normalised rule, so what is stored is always the same shape: weekday codes upper case, de-duplicated, Monday first; days of the month
 * ascending with the last day (-1) at the end; the time zone spelled the way the time-zone list spells it; dates as YYYY-MM-DD.
 *
 * Fields that do not belong to a frequency must be empty (a weekly rule with a day of the month, a daily rule with weekdays): they could mean something
 * the calculator does not do, so they are refused rather than silently dropped. `once` is the one exception: it ignores interval, weekdays, until and count
 * entirely, and they come out empty.
 *
 * Pure: no clock, no database, no framework.
 */
final class ScheduleRule
{
    public const FREQUENCIES = ['once', 'hourly', 'daily', 'weekly', 'monthly', 'yearly'];

    /** Monday first, the order weeks are counted in (RFC 5545 WKST=MO). */
    public const WEEKDAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    /** The most occurrences a rule may be limited to; a counted rule is walked from its first occurrence, so the walk is bounded. */
    public const MAX_COUNT = 10000;

    /** frequency => [lowest, highest, what the number counts] */
    private const INTERVALS = [
        'hourly' => [1, 168, 'hours'],
        'daily' => [1, 365, 'days'],
        'weekly' => [1, 52, 'weeks'],
        'monthly' => [1, 120, 'months'],
        'yearly' => [1, 10, 'years'],
    ];

    private function __construct(
        public readonly string $freq,
        public readonly int $interval,
        /** @var list<string> */
        public readonly array $byweekday,
        /** @var list<int> */
        public readonly array $bymonthday,
        public readonly ?int $bysetpos,
        public readonly ?int $month,
        public readonly string $time,
        public readonly string $tz,
        public readonly string $start,
        public readonly ?string $until,
        public readonly ?int $count,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data  the rule document, as decoded from JSON
     *
     * @throws InvalidScheduleRule one plain sentence per field that is wrong
     */
    public static function fromArray(array $data): self
    {
        $errors = [];

        $freq = is_string($data['freq'] ?? null) ? strtolower(trim($data['freq'])) : '';
        $freqKnown = in_array($freq, self::FREQUENCIES, true);
        if (! $freqKnown) {
            $errors['freq'] = 'Choose how often it repeats: once, hourly, daily, weekly, monthly or yearly.';
        }

        $time = self::time($data['time'] ?? null);
        if ($time === null) {
            $errors['time'] = 'Enter the time of day as hours and minutes on a 24-hour clock, for example 09:30.';
        }

        $tz = self::zone($data['tz'] ?? null);
        if ($tz === null) {
            $errors['tz'] = 'Choose a time zone from the list, for example Asia/Kolkata.';
        }

        $start = self::date($data['start'] ?? null);
        if ($start === null) {
            $errors['start'] = 'Enter the first date as year-month-day, for example 2026-12-21, and use a real date.';
        }

        $interval = 1;
        $byweekday = [];
        $bymonthday = [];
        $bysetpos = null;
        $month = null;
        $until = null;
        $count = null;

        if ($freqKnown && $freq !== 'once') {
            [$low, $high, $unit] = self::INTERVALS[$freq];
            $given = $data['interval'] ?? 1;
            $interval = self::blank($given) ? 1 : self::integer($given);
            if ($interval === null || $interval < $low || $interval > $high) {
                $errors['interval'] = "The number of {$unit} between runs must be a whole number from {$low} to {$high}.";
                $interval = 1;
            }

            $untilGiven = $data['until'] ?? null;
            if (! self::blank($untilGiven)) {
                $until = self::date($untilGiven);
                if ($until === null) {
                    $errors['until'] = 'Enter the last date as year-month-day, for example 2027-06-30, and use a real date.';
                } elseif ($start !== null && $until < $start) {
                    $errors['until'] = 'The last date cannot be before the first date.';
                    $until = null;
                }
            }

            $countGiven = $data['count'] ?? null;
            if (! self::blank($countGiven)) {
                $count = self::integer($countGiven);
                if ($count === null || $count < 1 || $count > self::MAX_COUNT) {
                    $errors['count'] = 'The number of runs must be a whole number from 1 to 10,000.';
                    $count = null;
                }
            }

            $days = self::weekdays($data['byweekday'] ?? null);
            $monthDays = self::monthDays($data['bymonthday'] ?? null);
            $position = self::blank($data['bysetpos'] ?? null) ? null : self::integer($data['bysetpos']);
            $monthGiven = $data['month'] ?? null;
            $monthNumber = self::blank($monthGiven) ? null : self::integer($monthGiven);

            if ($days === null) {
                $errors['byweekday'] = 'Days of the week must be from Monday to Sunday.';
                $days = [];
            }
            if ($monthDays === null) {
                $errors['bymonthday'] = 'Days of the month must be from 1 to 31, or the last day of the month.';
                $monthDays = [];
            }
            if (! self::blank($data['bysetpos'] ?? null) && ($position === null || ! in_array($position, [1, 2, 3, 4, -1], true))) {
                $errors['bysetpos'] = 'Choose the first, second, third, fourth or last.';
                $position = null;
            }
            if (! self::blank($monthGiven) && ($monthNumber === null || $monthNumber < 1 || $monthNumber > 12)) {
                $errors['month'] = 'Choose a month from 1 (January) to 12 (December).';
                $monthNumber = null;
            }

            switch ($freq) {
                case 'weekly':
                    if ($days === [] && ! isset($errors['byweekday'])) {
                        $errors['byweekday'] = 'Choose at least one day of the week.';
                    }
                    $byweekday = $days;
                    self::refuse($errors, 'bymonthday', $monthDays !== [], 'Days of the month can only be chosen for a monthly or yearly schedule.');
                    self::refuse($errors, 'bysetpos', $position !== null, 'A position such as the first or the last can only be used with a monthly schedule.');
                    self::refuse($errors, 'month', $monthNumber !== null, 'A month can only be chosen for a yearly schedule.');
                    break;

                case 'monthly':
                    self::refuse($errors, 'month', $monthNumber !== null, 'A month can only be chosen for a yearly schedule.');
                    if ($monthDays !== [] && ($position !== null || $days !== [])) {
                        $errors['bymonthday'] = 'Choose either days of the month or a day such as the first Monday, not both.';
                    } elseif ($monthDays !== []) {
                        $bymonthday = $monthDays;
                    } elseif ($position === null && $days === []) {
                        if (! isset($errors['bymonthday']) && ! isset($errors['byweekday']) && ! isset($errors['bysetpos'])) {
                            $errors['bymonthday'] = 'Choose the days of the month, or a day such as the first Monday.';
                        }
                    } else {
                        if (count($days) !== 1 && ! isset($errors['byweekday'])) {
                            $errors['byweekday'] = 'Choose exactly one day of the week, for example the first Monday.';
                        }
                        if ($position === null && ! isset($errors['bysetpos'])) {
                            $errors['bysetpos'] = 'Choose which one in the month: the first, second, third, fourth or last.';
                        }
                        $byweekday = $days;
                        $bysetpos = $position;
                    }
                    break;

                case 'yearly':
                    if ($monthNumber === null && ! isset($errors['month'])) {
                        $errors['month'] = 'Choose a month from 1 (January) to 12 (December).';
                    }
                    if (count($monthDays) !== 1 && ! isset($errors['bymonthday'])) {
                        $errors['bymonthday'] = 'Choose exactly one day of the month.';
                    }
                    self::refuse($errors, 'byweekday', $days !== [], 'Days of the week can only be chosen for a weekly schedule, or a monthly one such as the first Monday.');
                    self::refuse($errors, 'bysetpos', $position !== null, 'A position such as the first or the last can only be used with a monthly schedule.');
                    $month = $monthNumber;
                    $bymonthday = $monthDays;
                    break;

                default: // hourly, daily
                    self::refuse($errors, 'byweekday', $days !== [], 'Days of the week can only be chosen for a weekly schedule, or a monthly one such as the first Monday.');
                    self::refuse($errors, 'bymonthday', $monthDays !== [], 'Days of the month can only be chosen for a monthly or yearly schedule.');
                    self::refuse($errors, 'bysetpos', $position !== null, 'A position such as the first or the last can only be used with a monthly schedule.');
                    self::refuse($errors, 'month', $monthNumber !== null, 'A month can only be chosen for a yearly schedule.');
            }
        }

        if ($errors !== []) {
            throw new InvalidScheduleRule($errors);
        }

        return new self($freq, $interval, $byweekday, $bymonthday, $bysetpos, $month, (string) $time, (string) $tz, (string) $start, $until, $count);
    }

    /**
     * The normalised rule document: JSON-ready (lists, not maps) and stable, so fromArray(toArray()) gives an equal rule.
     *
     * @return array{freq: string, interval: int, byweekday: list<string>, bymonthday: list<int>, bysetpos: ?int, month: ?int, time: string, tz: string, start: string, until: ?string, count: ?int}
     */
    public function toArray(): array
    {
        return [
            'freq' => $this->freq,
            'interval' => $this->interval,
            'byweekday' => $this->byweekday,
            'bymonthday' => $this->bymonthday,
            'bysetpos' => $this->bysetpos,
            'month' => $this->month,
            'time' => $this->time,
            'tz' => $this->tz,
            'start' => $this->start,
            'until' => $this->until,
            'count' => $this->count,
        ];
    }

    /**
     * Records a refusal when a field that does not belong to this frequency was given (unless that field already has a sentence).
     *
     * @param  array<string, string>  $errors
     */
    private static function refuse(array &$errors, string $field, bool $given, string $sentence): void
    {
        if ($given && ! isset($errors[$field])) {
            $errors[$field] = $sentence;
        }
    }

    /** "Not given": null, an empty string or an empty list (what a form sends for an untouched box). */
    private static function blank(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /** A whole number from a number, a whole-valued float or a string of digits; null for anything else (a boolean is not a number here). */
    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (is_finite($value) && floor($value) === $value && abs($value) < 1.0e15) ? (int) $value : null;
        }
        if (is_string($value) && preg_match('/^\s*([+-]?\d{1,15})\s*$/', $value, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    /** @return list<string>|null the weekday codes, Monday first and without repeats; [] when none were given; null when one is not a weekday */
    private static function weekdays(mixed $value): ?array
    {
        if (self::blank($value)) {
            return [];
        }
        if (! is_array($value)) {
            return null;
        }
        $seen = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                return null;
            }
            $code = strtoupper(trim($item));
            if (! in_array($code, self::WEEKDAYS, true)) {
                return null;
            }
            $seen[$code] = true;
        }

        return array_values(array_filter(self::WEEKDAYS, static fn (string $code): bool => isset($seen[$code])));
    }

    /** @return list<int>|null days 1..31 ascending with -1 (the last day) at the end, without repeats; [] when none were given; null when one is out of range */
    private static function monthDays(mixed $value): ?array
    {
        if (self::blank($value)) {
            return [];
        }
        if (! is_array($value)) {
            return null;
        }
        $days = [];
        foreach ($value as $item) {
            $day = self::integer($item);
            if ($day === null || ($day !== -1 && ($day < 1 || $day > 31))) {
                return null;
            }
            $days[$day] = $day;
        }
        $positive = array_values(array_filter($days, static fn (int $day): bool => $day > 0));
        sort($positive);
        if (isset($days[-1])) {
            $positive[] = -1;
        }

        return $positive;
    }

    /** 'HH:MM', 24-hour; null when it is not that. */
    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', trim($value), $m) !== 1) {
            return null;
        }

        return $m[1] . ':' . $m[2];
    }

    /** A real calendar date as 'YYYY-MM-DD' (years 1970 to 2999, which catches a typed "0026"); null otherwise. */
    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $m) !== 1) {
            return null;
        }
        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($year < 1970 || $year > 2999 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * The zone as the time-zone list spells it ('asia/kolkata' becomes 'Asia/Kolkata'). Only names from that list count: PHP's own constructor also takes
     * '+05:30', 'Z' and abbreviations, which are not places and have no daylight-saving history. Null when it is not one.
     */
    private static function zone(mixed $value): ?string
    {
        static $byLowerCase = null;
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        if ($byLowerCase === null) {
            $byLowerCase = [];
            foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC) as $name) {
                $byLowerCase[strtolower($name)] = $name;
            }
        }
        $name = $byLowerCase[strtolower(trim($value))] ?? null;
        if ($name === null) {
            return null;
        }
        try {
            new \DateTimeZone($name);
        } catch (\Throwable) {
            return null;
        }

        return $name;
    }
}
