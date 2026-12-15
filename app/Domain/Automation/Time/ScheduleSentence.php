<?php

declare(strict_types=1);

namespace App\Domain\Automation\Time;

/**
 * One plain English sentence for a rule, the one the screen shows above the builder and in lists: "Every week on Monday and Wednesday at 9:00 AM
 * (Asia/Kolkata)". It uses the zone name as given, the 12-hour clock, and ordinal numbers only where they are needed ("the 15th", "the last day").
 *
 * The start date appears only where it changes what the schedule means: for `once` (it is the date), for `hourly` (it is the anchor the hours count from),
 * and for any other rule that repeats every 2 or more days, weeks, months or years (it decides which ones). A rule that repeats every day, week, month or
 * year does the same whatever its start date, so its sentence does not mention it.
 *
 * Pure: it only describes the rule it is given.
 */
final class ScheduleSentence
{
    private const DAY_NAMES = ['MO' => 'Monday', 'TU' => 'Tuesday', 'WE' => 'Wednesday', 'TH' => 'Thursday', 'FR' => 'Friday', 'SA' => 'Saturday', 'SU' => 'Sunday'];

    private const MONTH_NAMES = [1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
        7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'];

    private const POSITION_NAMES = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth', -1 => 'last'];

    public static function for(ScheduleRule $rule): string
    {
        $at = self::clock($rule->time) . ' (' . $rule->tz . ')';
        $every = fn (string $unit): string => $rule->interval === 1 ? 'Every ' . $unit : 'Every ' . $rule->interval . ' ' . $unit . 's';

        switch ($rule->freq) {
            case 'once':
                return 'Once on ' . self::date($rule->start) . ' at ' . $at;

            case 'hourly':
                return $every('hour') . ', starting ' . self::date($rule->start) . ' at ' . $at . self::limits($rule);

            case 'daily':
                $text = $every('day') . ' at ' . $at;
                break;

            case 'weekly':
                $text = $every('week') . ' on ' . self::join(array_map(static fn (string $code): string => self::DAY_NAMES[$code], $rule->byweekday)) . ' at ' . $at;
                break;

            case 'monthly':
                $days = $rule->bysetpos !== null
                    ? 'the ' . self::POSITION_NAMES[$rule->bysetpos] . ' ' . self::DAY_NAMES[$rule->byweekday[0]]
                    : self::join(array_map(static fn (int $day): string => $day === -1 ? 'the last day' : 'the ' . self::ordinal($day), $rule->bymonthday));
                $text = $every('month') . ' on ' . $days . ' at ' . $at;
                break;

            default: // yearly
                $monthName = self::MONTH_NAMES[(int) $rule->month];
                $day = $rule->bymonthday[0] === -1 ? 'the last day of ' . $monthName : $rule->bymonthday[0] . ' ' . $monthName;
                $text = $every('year') . ' on ' . $day . ' at ' . $at;
        }

        if ($rule->interval > 1) {
            $text .= ', starting ' . self::date($rule->start);
        }

        return $text . self::limits($rule);
    }

    /** The end of a rule: ", until 30 June 2027", ", 10 times", or both. */
    private static function limits(ScheduleRule $rule): string
    {
        $times = $rule->count === null ? null : $rule->count . ($rule->count === 1 ? ' time' : ' times');

        return match (true) {
            $times !== null && $rule->until !== null => ', ' . $times . ' or until ' . self::date($rule->until) . ', whichever comes first',
            $times !== null => ', ' . $times,
            $rule->until !== null => ', until ' . self::date($rule->until),
            default => '',
        };
    }

    /** '09:00' as "9:00 AM", '00:15' as "12:15 AM", '12:00' as "12:00 PM", '18:30' as "6:30 PM". */
    private static function clock(string $time): string
    {
        $hour = (int) substr($time, 0, 2);
        $hour12 = $hour % 12 === 0 ? 12 : $hour % 12;

        return $hour12 . ':' . substr($time, 3, 2) . ' ' . ($hour < 12 ? 'AM' : 'PM');
    }

    /** '2026-12-21' as "21 December 2026". */
    private static function date(string $date): string
    {
        return (int) substr($date, 8, 2) . ' ' . self::MONTH_NAMES[(int) substr($date, 5, 2)] . ' ' . (int) substr($date, 0, 4);
    }

    /** 1 as "1st", 2 as "2nd", 11 as "11th", 22 as "22nd", 31 as "31st". */
    private static function ordinal(int $number): string
    {
        $suffix = ($number % 100 >= 11 && $number % 100 <= 13) ? 'th' : match ($number % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };

        return $number . $suffix;
    }

    /**
     * @param  list<string>  $items
     */
    private static function join(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);

        return implode(', ', $items) . ' and ' . $last;
    }
}
