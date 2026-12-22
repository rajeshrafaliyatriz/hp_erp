<?php

namespace Tests\Unit\Attendance;

/**
 * Seven-day weeks in the shape the contract fixes (ShiftWeek-normalised): [['weekday','is_working','in_time','out_time'] x 7, Monday first].
 * Built by hand here on purpose, so the pure classes are tested without depending on ShiftWeek (Track A's class).
 */
trait WeekFixtures
{
    /** @var list<string> */
    protected static array $weekdays = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * @param  array<string,array{0:?string,1:?string}|null>  $days  weekday => [in, out] (null times = a working day with no times) or absent/null = a day off
     * @return list<array{weekday:string,is_working:bool,in_time:?string,out_time:?string}>
     */
    protected static function week(array $days): array
    {
        $out = [];
        foreach (self::$weekdays as $d) {
            $t = $days[$d] ?? null;
            $out[] = ['weekday' => $d, 'is_working' => $t !== null, 'in_time' => $t[0] ?? null, 'out_time' => $t[1] ?? null];
        }

        return $out;
    }

    /** @return array<string,array{0:?string,1:?string}> */
    protected static function on(array $weekdays, ?string $in, ?string $out): array
    {
        $o = [];
        foreach ($weekdays as $d) $o[$d] = [$in, $out];

        return $o;
    }

    protected static function monFri(string $in = '09:00', string $out = '18:00'): array
    {
        return self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], $in, $out));
    }

    protected static function monSat(string $in = '09:00', string $out = '18:00'): array
    {
        return self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], $in, $out));
    }

    /** Monday to Friday 09:00-18:00 with a half Saturday 09:00-14:00 (tenants 3 and 7 in the data). */
    protected static function monSatHalf(): array
    {
        return self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], '09:00', '18:00') + ['saturday' => ['09:00', '14:00']]);
    }

    protected static function allOff(): array
    {
        return self::week([]);
    }
}
