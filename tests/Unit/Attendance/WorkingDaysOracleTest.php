<?php

namespace Tests\Unit\Attendance;

use App\Services\Attendance\WorkingCalendar;
use App\Services\Attendance\WorkingDays;
use PHPUnit\Framework\TestCase;

/**
 * WorkingDays::classify against an INDEPENDENT oracle (S2, 30 Dec 2026).
 *
 * tests/Fixtures/working_days/oracle_cases.json holds 320 seeded random cases (different weeks, shift changes in the middle of the range, holidays at both ends of it,
 * department holidays, a department default, a fallback week, employment windows, leap February 2028, a month with five Saturdays, a range over the year end) AND the answer for
 * every date. The answers were computed by Docs/week-2026-12-28/evidence-s2/tools/working_days_oracle.py from the written specification in its docstring, with Python's
 * calendar and none of this code. Agreement here is therefore not agreement by construction: both sides were written from the rule, not from each other.
 *
 * Regenerate (same seed, same file): python -I Docs/week-2026-12-28/evidence-s2/tools/working_days_oracle.py
 */
final class WorkingDaysOracleTest extends TestCase
{
    private const KIND = [WorkingDays::WORKING => 'W', WorkingDays::WEEKLY_OFF => 'O', WorkingDays::HOLIDAY => 'H', WorkingDays::NOT_SET => 'N', WorkingDays::NOT_EMPLOYED => 'E'];

    private const SOURCE = [
        WorkingDays::SOURCE_ASSIGNMENT         => 'A',
        WorkingDays::SOURCE_LIVE_COLUMNS       => 'L',
        WorkingDays::SOURCE_DEPARTMENT_DEFAULT => 'D',
        WorkingDays::SOURCE_ORG_DEFAULT        => 'F',
        WorkingDays::SOURCE_NONE               => 'X',
    ];

    public function test_every_date_of_every_oracle_case_is_answered_the_same(): void
    {
        $payload = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/working_days/oracle_cases.json'), true);

        $this->assertIsArray($payload);
        $this->assertGreaterThanOrEqual(300, count($payload['cases']), 'the fixture must keep its size, or the check has been quietly shrunk');

        $days = 0;
        foreach ($payload['cases'] as $case) {
            $calendar = WorkingDays::classify(
                self::weekOn($case['segments']),
                $case['holidays'],
                $case['department_id'],
                $case['from'],
                $case['to'],
                [
                    'department_week' => $case['department_week'] === null ? null : self::week($case['department_week']),
                    'fallback_week'   => $case['fallback_week'] === null ? null : self::week($case['fallback_week']),
                    'employed'        => $case['employed'],
                ]
            );
            $got = self::compact($calendar);

            foreach (['kinds', 'sources', 'weekly_off', 'holiday'] as $field) {
                $this->assertSame($case['expected'][$field], $got[$field], self::explain($case, $field, $case['expected'][$field], $got[$field]));
            }
            $this->assertSame($case['expected']['counts'], $got['counts'], 'counts, case ' . $case['id']);

            $days += strlen($got['kinds']);
        }

        $this->assertGreaterThan(8000, $days);
    }

    /** @param  list<array{from:?string,week:string,source:string,recorded:bool}>  $segments */
    private static function weekOn(array $segments): \Closure
    {
        return static function (string $date) use ($segments): array {
            $chosen = $segments[0];
            foreach ($segments as $segment) {
                if ($segment['from'] === null || $segment['from'] <= $date) {
                    $chosen = $segment;
                }
            }

            return ['week' => self::week($chosen['week']), 'source' => $chosen['source'], 'recorded' => $chosen['recorded']];
        };
    }

    /** '1111100' (Monday first) as a week. */
    private static function week(string $flags): array
    {
        $out = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $i => $weekday) {
            $out[] = ['weekday' => $weekday, 'is_working' => $flags[$i] === '1', 'in_time' => null, 'out_time' => null];
        }

        return $out;
    }

    /** @return array{kinds:string,sources:string,weekly_off:string,holiday:string,counts:array<string,int>} */
    private static function compact(WorkingCalendar $calendar): array
    {
        $kinds = $sources = $off = $holiday = '';
        $counts = ['W' => 0, 'O' => 0, 'H' => 0, 'N' => 0, 'E' => 0];

        foreach ($calendar->days() as $day) {
            $kind = self::KIND[$day['kind']];
            $kinds   .= $kind;
            $sources .= self::SOURCE[$day['source']];
            $off     .= $day['weekly_off'] ? '1' : '0';
            $holiday .= $day['holiday'] === null ? '-' : ($day['holiday']['day_type'] === 'half' ? 'h' : 'f');
            $counts[$kind]++;
        }

        ksort($counts);

        return ['kinds' => $kinds, 'sources' => $sources, 'weekly_off' => $off, 'holiday' => $holiday, 'counts' => $counts];
    }

    /** The first date where the two strings differ, in words. */
    private static function explain(array $case, string $field, string $expected, string $got): string
    {
        for ($i = 0, $n = min(strlen($expected), strlen($got)); $i < $n; $i++) {
            if ($expected[$i] !== $got[$i]) {
                $date = date('Y-m-d', strtotime($case['from'] . ' +' . $i . ' days'));

                return "case {$case['id']} ({$case['from']}..{$case['to']}), $field on $date: oracle '{$expected[$i]}', PHP '{$got[$i]}'";
            }
        }

        return "case {$case['id']}, $field: lengths differ (" . strlen($expected) . ' vs ' . strlen($got) . ')';
    }
}
