<?php

declare(strict_types=1);

namespace Tests\Unit\Automation\Time;

use App\Domain\Automation\Time\InvalidScheduleRule;
use App\Domain\Automation\Time\ScheduleRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rule document: what is accepted, how it is normalised, and the exact sentence each mistake gets. The sentences are written out in full here on purpose:
 * they are what a person reads next to a box on the screen, so a change to one of them should be a decision, not an accident.
 */
class ScheduleRuleTest extends TestCase
{
    /** A complete, valid daily rule; each test changes only what it is about. */
    private function document(array $changes = []): array
    {
        return array_replace([
            'freq' => 'daily', 'interval' => 1, 'byweekday' => [], 'bymonthday' => [], 'bysetpos' => null, 'month' => null,
            'time' => '09:00', 'tz' => 'Asia/Kolkata', 'start' => '2026-12-21', 'until' => null, 'count' => null,
        ], $changes);
    }

    /** @return array<string, string> the field => sentence list a refused document produces */
    private function refusal(array $document): array
    {
        try {
            ScheduleRule::fromArray($document);
        } catch (InvalidScheduleRule $e) {
            return $e->errors();
        }
        $this->fail('The rule was accepted, but it should have been refused: ' . json_encode($document));
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // Accepting and normalising
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_valid_rule_keeps_every_field(): void
    {
        $rule = ScheduleRule::fromArray($this->document([
            'freq' => 'weekly', 'interval' => 2, 'byweekday' => ['MO', 'WE'], 'time' => '18:30', 'tz' => 'Europe/London',
            'start' => '2026-12-21', 'until' => '2027-06-30', 'count' => 10,
        ]));

        $this->assertSame('weekly', $rule->freq);
        $this->assertSame(2, $rule->interval);
        $this->assertSame(['MO', 'WE'], $rule->byweekday);
        $this->assertSame([], $rule->bymonthday);
        $this->assertNull($rule->bysetpos);
        $this->assertNull($rule->month);
        $this->assertSame('18:30', $rule->time);
        $this->assertSame('Europe/London', $rule->tz);
        $this->assertSame('2026-12-21', $rule->start);
        $this->assertSame('2027-06-30', $rule->until);
        $this->assertSame(10, $rule->count);
    }

    public function test_a_messy_document_is_normalised(): void
    {
        $rule = ScheduleRule::fromArray([
            'freq' => ' Weekly ', 'interval' => '2', 'byweekday' => ['we', 'MO', 'wE', ' mo '], 'time' => ' 09:00 ', 'tz' => 'asia/kolkata',
            'start' => ' 2026-12-21 ', 'until' => '2027-06-30', 'count' => '10',
        ]);

        $this->assertSame([
            'freq' => 'weekly', 'interval' => 2, 'byweekday' => ['MO', 'WE'], 'bymonthday' => [], 'bysetpos' => null, 'month' => null,
            'time' => '09:00', 'tz' => 'Asia/Kolkata', 'start' => '2026-12-21', 'until' => '2027-06-30', 'count' => 10,
        ], $rule->toArray());
    }

    public function test_weekdays_come_out_monday_first_without_repeats(): void
    {
        $rule = ScheduleRule::fromArray($this->document(['freq' => 'weekly', 'byweekday' => ['SU', 'FR', 'MO', 'SU', 'TH']]));

        $this->assertSame(['MO', 'TH', 'FR', 'SU'], $rule->byweekday);
    }

    public function test_days_of_the_month_come_out_ascending_with_the_last_day_at_the_end(): void
    {
        $rule = ScheduleRule::fromArray($this->document(['freq' => 'monthly', 'bymonthday' => [31, -1, 1, 15, 15, '2']]));

        $this->assertSame([1, 2, 15, 31, -1], $rule->bymonthday);
    }

    public function test_the_first_monday_of_the_month(): void
    {
        $rule = ScheduleRule::fromArray($this->document(['freq' => 'monthly', 'byweekday' => ['mo'], 'bysetpos' => 1]));

        $this->assertSame(['MO'], $rule->byweekday);
        $this->assertSame(1, $rule->bysetpos);
        $this->assertSame([], $rule->bymonthday);
    }

    #[DataProvider('everyPosition')]
    public function test_every_position_in_the_month_is_accepted(int $position): void
    {
        $rule = ScheduleRule::fromArray($this->document(['freq' => 'monthly', 'byweekday' => ['FR'], 'bysetpos' => $position]));

        $this->assertSame($position, $rule->bysetpos);
    }

    public static function everyPosition(): array
    {
        return [[1], [2], [3], [4], [-1]];
    }

    public function test_the_leap_day_is_a_valid_yearly_rule(): void
    {
        $rule = ScheduleRule::fromArray($this->document(['freq' => 'yearly', 'month' => 2, 'bymonthday' => [29]]));

        $this->assertSame(2, $rule->month);
        $this->assertSame([29], $rule->bymonthday);
    }

    public function test_the_time_zone_is_spelled_the_way_the_zone_list_spells_it(): void
    {
        foreach (['utc' => 'UTC', 'AMERICA/NEW_YORK' => 'America/New_York', ' australia/lord_howe ' => 'Australia/Lord_Howe', 'asia/kathmandu' => 'Asia/Kathmandu'] as $given => $spelled) {
            $this->assertSame($spelled, ScheduleRule::fromArray($this->document(['tz' => $given]))->tz);
        }
    }

    public function test_numbers_may_arrive_as_text_or_as_whole_decimals(): void
    {
        $rule = ScheduleRule::fromArray($this->document(['interval' => '3', 'count' => 5.0, 'until' => '2027-01-01']));

        $this->assertSame(3, $rule->interval);
        $this->assertSame(5, $rule->count);
    }

    public function test_the_interval_defaults_to_one_and_empty_boxes_count_as_not_given(): void
    {
        $rule = ScheduleRule::fromArray(['freq' => 'daily', 'time' => '09:00', 'tz' => 'UTC', 'start' => '2026-12-21', 'interval' => '', 'until' => '', 'count' => null, 'bysetpos' => '', 'month' => '', 'byweekday' => [], 'bymonthday' => null]);

        $this->assertSame(1, $rule->interval);
        $this->assertNull($rule->until);
        $this->assertNull($rule->count);
        $this->assertNull($rule->bysetpos);
        $this->assertNull($rule->month);
    }

    public function test_the_limits_themselves_are_accepted(): void
    {
        foreach (['hourly' => 168, 'daily' => 365, 'weekly' => 52, 'monthly' => 120, 'yearly' => 10] as $freq => $highest) {
            $shape = match ($freq) {
                'weekly' => ['byweekday' => ['MO']],
                'monthly' => ['bymonthday' => [1]],
                'yearly' => ['month' => 1, 'bymonthday' => [1]],
                default => [],
            };
            $this->assertSame(1, ScheduleRule::fromArray($this->document(['freq' => $freq, 'interval' => 1] + $shape))->interval);
            $this->assertSame($highest, ScheduleRule::fromArray($this->document(['freq' => $freq, 'interval' => $highest] + $shape))->interval, $freq);
        }
        $this->assertSame(10000, ScheduleRule::fromArray($this->document(['count' => 10000]))->count);
        $this->assertSame(1, ScheduleRule::fromArray($this->document(['count' => 1]))->count);
    }

    public function test_until_may_equal_the_start_date_and_may_come_with_a_count(): void
    {
        $rule = ScheduleRule::fromArray($this->document(['until' => '2026-12-21', 'count' => 3]));

        $this->assertSame('2026-12-21', $rule->until);
        $this->assertSame(3, $rule->count);
    }

    public function test_once_ignores_interval_weekdays_until_and_count(): void
    {
        $rule = ScheduleRule::fromArray($this->document([
            'freq' => 'once', 'interval' => 999, 'byweekday' => ['nonsense'], 'bymonthday' => [99], 'bysetpos' => 9, 'month' => 99,
            'until' => '1999-01-01', 'count' => 0,
        ]));

        $this->assertSame([
            'freq' => 'once', 'interval' => 1, 'byweekday' => [], 'bymonthday' => [], 'bysetpos' => null, 'month' => null,
            'time' => '09:00', 'tz' => 'Asia/Kolkata', 'start' => '2026-12-21', 'until' => null, 'count' => null,
        ], $rule->toArray());
    }

    /** @return list<array{0: array<string, mixed>}> */
    public static function oneRulePerFrequency(): array
    {
        // the contract order of the keys, so that a document that is already normalised can be compared with what toArray() writes
        $base = ['freq' => 'daily', 'interval' => 1, 'byweekday' => [], 'bymonthday' => [], 'bysetpos' => null, 'month' => null, 'time' => '09:00', 'tz' => 'Asia/Kolkata', 'start' => '2026-12-21', 'until' => null, 'count' => null];

        return [
            'once' => [array_replace($base, ['freq' => 'once'])],
            'hourly' => [array_replace($base, ['freq' => 'hourly', 'interval' => 6, 'until' => '2027-01-31', 'count' => 40])],
            'daily' => [array_replace($base, ['freq' => 'daily', 'interval' => 3])],
            'weekly' => [array_replace($base, ['freq' => 'weekly', 'interval' => 2, 'byweekday' => ['MO', 'FR']])],
            'monthly by day' => [array_replace($base, ['freq' => 'monthly', 'bymonthday' => [1, 15, -1], 'count' => 12])],
            'monthly by position' => [array_replace($base, ['freq' => 'monthly', 'byweekday' => ['FR'], 'bysetpos' => -1, 'until' => '2028-12-31'])],
            'yearly' => [array_replace($base, ['freq' => 'yearly', 'interval' => 4, 'month' => 2, 'bymonthday' => [29]])],
        ];
    }

    #[DataProvider('oneRulePerFrequency')]
    public function test_the_normalised_document_is_json_ready_and_survives_its_own_json(array $document): void
    {
        $rule = ScheduleRule::fromArray($document);
        $written = $rule->toArray();

        $this->assertSame($document, $written, 'a document that is already normalised comes back unchanged');
        $again = ScheduleRule::fromArray(json_decode(json_encode($written, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($written, $again->toArray(), 'fromArray(toArray()) is stable');
        $this->assertSame(array_keys($document), array_keys($written), 'the keys keep the contract order');
    }

    public function test_lists_are_written_as_json_lists_not_maps(): void
    {
        $rule = ScheduleRule::fromArray($this->document(['freq' => 'weekly', 'byweekday' => ['FR', 'MO']]));

        $json = json_encode($rule->toArray(), JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('"byweekday":["MO","FR"]', $json);
        $this->assertStringContainsString('"bymonthday":[]', $json);
        $this->assertStringContainsString('"bysetpos":null', $json);
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // Refusing: every message is one plain sentence
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> a bad document, the field that gets the sentence, the sentence */
    public static function mistakes(): array
    {
        $freq = 'Choose how often it repeats: once, hourly, daily, weekly, monthly or yearly.';
        $time = 'Enter the time of day as hours and minutes on a 24-hour clock, for example 09:30.';
        $zone = 'Choose a time zone from the list, for example Asia/Kolkata.';
        $start = 'Enter the first date as year-month-day, for example 2026-12-21, and use a real date.';
        $until = 'Enter the last date as year-month-day, for example 2027-06-30, and use a real date.';
        $count = 'The number of runs must be a whole number from 1 to 10,000.';
        $weekdayNames = 'Days of the week must be from Monday to Sunday.';
        $monthDayRange = 'Days of the month must be from 1 to 31, or the last day of the month.';
        $position = 'Choose the first, second, third, fourth or last.';
        $month = 'Choose a month from 1 (January) to 12 (December).';
        $weekOnly = 'Days of the week can only be chosen for a weekly schedule, or a monthly one such as the first Monday.';
        $monthDayOnly = 'Days of the month can only be chosen for a monthly or yearly schedule.';
        $positionOnly = 'A position such as the first or the last can only be used with a monthly schedule.';
        $monthOnly = 'A month can only be chosen for a yearly schedule.';

        return [
            // frequency
            'unknown frequency' => [['freq' => 'fortnightly'], 'freq', $freq],
            'no frequency' => [['freq' => null], 'freq', $freq],
            'frequency that is not text' => [['freq' => 7], 'freq', $freq],
            // interval, each frequency at both ends
            'hourly interval 0' => [['freq' => 'hourly', 'interval' => 0], 'interval', 'The number of hours between runs must be a whole number from 1 to 168.'],
            'hourly interval 169' => [['freq' => 'hourly', 'interval' => 169], 'interval', 'The number of hours between runs must be a whole number from 1 to 168.'],
            'daily interval 0' => [['freq' => 'daily', 'interval' => 0], 'interval', 'The number of days between runs must be a whole number from 1 to 365.'],
            'daily interval 366' => [['freq' => 'daily', 'interval' => 366], 'interval', 'The number of days between runs must be a whole number from 1 to 365.'],
            'weekly interval 53' => [['freq' => 'weekly', 'interval' => 53, 'byweekday' => ['MO']], 'interval', 'The number of weeks between runs must be a whole number from 1 to 52.'],
            'monthly interval 121' => [['freq' => 'monthly', 'interval' => 121, 'bymonthday' => [1]], 'interval', 'The number of months between runs must be a whole number from 1 to 120.'],
            'yearly interval 11' => [['freq' => 'yearly', 'interval' => 11, 'month' => 1, 'bymonthday' => [1]], 'interval', 'The number of years between runs must be a whole number from 1 to 10.'],
            'negative interval' => [['interval' => -2], 'interval', 'The number of days between runs must be a whole number from 1 to 365.'],
            'interval that is not a number' => [['interval' => 'often'], 'interval', 'The number of days between runs must be a whole number from 1 to 365.'],
            'interval that is not whole' => [['interval' => 2.5], 'interval', 'The number of days between runs must be a whole number from 1 to 365.'],
            'interval that is true' => [['interval' => true], 'interval', 'The number of days between runs must be a whole number from 1 to 365.'],
            // weekly needs a weekday
            'weekly with no weekday' => [['freq' => 'weekly', 'byweekday' => []], 'byweekday', 'Choose at least one day of the week.'],
            'weekday that is not one' => [['freq' => 'weekly', 'byweekday' => ['MO', 'XX']], 'byweekday', $weekdayNames],
            'weekdays that are not a list' => [['freq' => 'weekly', 'byweekday' => 'MO'], 'byweekday', $weekdayNames],
            'weekday that is a number' => [['freq' => 'weekly', 'byweekday' => [1]], 'byweekday', $weekdayNames],
            // monthly: days or a position, never both
            'monthly with nothing chosen' => [['freq' => 'monthly'], 'bymonthday', 'Choose the days of the month, or a day such as the first Monday.'],
            'monthly with days and a position' => [['freq' => 'monthly', 'bymonthday' => [1], 'bysetpos' => 1, 'byweekday' => ['MO']], 'bymonthday', 'Choose either days of the month or a day such as the first Monday, not both.'],
            'monthly with days and a weekday' => [['freq' => 'monthly', 'bymonthday' => [1], 'byweekday' => ['MO']], 'bymonthday', 'Choose either days of the month or a day such as the first Monday, not both.'],
            'monthly with days and a position but no weekday' => [['freq' => 'monthly', 'bymonthday' => [1], 'bysetpos' => 2], 'bymonthday', 'Choose either days of the month or a day such as the first Monday, not both.'],
            'monthly position with no weekday' => [['freq' => 'monthly', 'bysetpos' => 1], 'byweekday', 'Choose exactly one day of the week, for example the first Monday.'],
            'monthly position with two weekdays' => [['freq' => 'monthly', 'bysetpos' => 1, 'byweekday' => ['MO', 'TU']], 'byweekday', 'Choose exactly one day of the week, for example the first Monday.'],
            'monthly weekday with no position' => [['freq' => 'monthly', 'byweekday' => ['MO']], 'bysetpos', 'Choose which one in the month: the first, second, third, fourth or last.'],
            'position 5' => [['freq' => 'monthly', 'byweekday' => ['MO'], 'bysetpos' => 5], 'bysetpos', $position],
            'position 0' => [['freq' => 'monthly', 'byweekday' => ['MO'], 'bysetpos' => 0], 'bysetpos', $position],
            'position -2' => [['freq' => 'monthly', 'byweekday' => ['MO'], 'bysetpos' => -2], 'bysetpos', $position],
            // days of the month
            'day 0' => [['freq' => 'monthly', 'bymonthday' => [0]], 'bymonthday', $monthDayRange],
            'day 32' => [['freq' => 'monthly', 'bymonthday' => [1, 32]], 'bymonthday', $monthDayRange],
            'day -2' => [['freq' => 'monthly', 'bymonthday' => [-2]], 'bymonthday', $monthDayRange],
            'days that are not a list' => [['freq' => 'monthly', 'bymonthday' => 15], 'bymonthday', $monthDayRange],
            // yearly: a month and exactly one day
            'yearly with no month' => [['freq' => 'yearly', 'bymonthday' => [1]], 'month', $month],
            'yearly month 13' => [['freq' => 'yearly', 'month' => 13, 'bymonthday' => [1]], 'month', $month],
            'yearly month 0' => [['freq' => 'yearly', 'month' => 0, 'bymonthday' => [1]], 'month', $month],
            'yearly with no day' => [['freq' => 'yearly', 'month' => 3], 'bymonthday', 'Choose exactly one day of the month.'],
            'yearly with two days' => [['freq' => 'yearly', 'month' => 3, 'bymonthday' => [1, 2]], 'bymonthday', 'Choose exactly one day of the month.'],
            // time
            'time without the leading zero' => [['time' => '9:00'], 'time', $time],
            'time 24:00' => [['time' => '24:00'], 'time', $time],
            'time with 60 minutes' => [['time' => '09:60'], 'time', $time],
            'time with seconds' => [['time' => '09:00:00'], 'time', $time],
            'time written 12-hour' => [['time' => '9:00 AM'], 'time', $time],
            'empty time' => [['time' => ''], 'time', $time],
            'no time' => [['time' => null], 'time', $time],
            'time that is a number' => [['time' => 900], 'time', $time],
            // time zone
            'unknown time zone' => [['tz' => 'Mars/Phobos'], 'tz', $zone],
            'time zone written as an offset' => [['tz' => '+05:30'], 'tz', $zone],
            'time zone written as Z' => [['tz' => 'Z'], 'tz', $zone],
            'empty time zone' => [['tz' => ''], 'tz', $zone],
            'no time zone' => [['tz' => null], 'tz', $zone],
            // dates
            'start that is not a real date' => [['start' => '2026-02-30'], 'start', $start],
            'start written day-month-year' => [['start' => '21-12-2026'], 'start', $start],
            'start written with slashes' => [['start' => '2026/12/21'], 'start', $start],
            'start year typed as 0026' => [['start' => '0026-12-21'], 'start', $start],
            'empty start' => [['start' => ''], 'start', $start],
            'no start' => [['start' => null], 'start', $start],
            'until that is not a real date' => [['until' => '2027-13-01'], 'until', $until],
            'until before start' => [['start' => '2026-12-21', 'until' => '2026-12-20'], 'until', 'The last date cannot be before the first date.'],
            // count
            'count 0' => [['count' => 0], 'count', $count],
            'count 10001' => [['count' => 10001], 'count', $count],
            'count that is not a number' => [['count' => 'ten'], 'count', $count],
            'count that is not whole' => [['count' => 1.5], 'count', $count],
            // fields that do not belong to the frequency
            'daily with a weekday' => [['freq' => 'daily', 'byweekday' => ['MO']], 'byweekday', $weekOnly],
            'hourly with a weekday' => [['freq' => 'hourly', 'byweekday' => ['MO']], 'byweekday', $weekOnly],
            'yearly with a weekday' => [['freq' => 'yearly', 'month' => 1, 'bymonthday' => [1], 'byweekday' => ['MO']], 'byweekday', $weekOnly],
            'weekly with a day of the month' => [['freq' => 'weekly', 'byweekday' => ['MO'], 'bymonthday' => [1]], 'bymonthday', $monthDayOnly],
            'daily with a day of the month' => [['freq' => 'daily', 'bymonthday' => [1]], 'bymonthday', $monthDayOnly],
            'daily with a position' => [['freq' => 'daily', 'bysetpos' => 1], 'bysetpos', $positionOnly],
            'weekly with a position' => [['freq' => 'weekly', 'byweekday' => ['MO'], 'bysetpos' => 1], 'bysetpos', $positionOnly],
            'yearly with a position' => [['freq' => 'yearly', 'month' => 1, 'bymonthday' => [1], 'bysetpos' => 1], 'bysetpos', $positionOnly],
            'daily with a month' => [['freq' => 'daily', 'month' => 5], 'month', $monthOnly],
            'weekly with a month' => [['freq' => 'weekly', 'byweekday' => ['MO'], 'month' => 5], 'month', $monthOnly],
            'monthly with a month' => [['freq' => 'monthly', 'bymonthday' => [1], 'month' => 5], 'month', $monthOnly],
        ];
    }

    #[DataProvider('mistakes')]
    public function test_each_mistake_gets_its_own_plain_sentence_on_the_right_field(array $changes, string $field, string $sentence): void
    {
        $errors = $this->refusal($this->document($changes));

        $this->assertArrayHasKey($field, $errors, 'the sentence belongs next to the ' . $field . ' box; got ' . json_encode($errors));
        $this->assertSame($sentence, $errors[$field]);
    }

    #[DataProvider('mistakes')]
    public function test_every_sentence_is_one_sentence_without_jargon(array $changes): void
    {
        foreach ($this->refusal($this->document($changes)) as $field => $sentence) {
            $this->assertMatchesRegularExpression('/^[A-Z][^.]*\.$/', $sentence, "{$field}: one sentence that starts with a capital and ends with a full stop (the only full stop)");
            $this->assertDoesNotMatchRegularExpression('/\b(bysetpos|bymonthday|byweekday|rrule|rfc|iana|cron|json|null|freq|dst|utc offset)\b/i', $sentence, "{$field}: no jargon");
        }
    }

    public function test_every_problem_is_reported_at_once_not_only_the_first(): void
    {
        $errors = $this->refusal([
            'freq' => 'weekly', 'interval' => 99, 'byweekday' => [], 'time' => '9:00', 'tz' => 'Mars/Phobos', 'start' => '2026-02-30', 'until' => '2027-13-01', 'count' => 0,
        ]);

        $this->assertEqualsCanonicalizing(['interval', 'byweekday', 'time', 'tz', 'start', 'until', 'count'], array_keys($errors));
    }

    public function test_the_refusal_is_an_invalid_argument_exception_that_carries_the_sentences(): void
    {
        try {
            ScheduleRule::fromArray($this->document(['time' => '25:00', 'tz' => 'Nowhere/Land']));
            $this->fail('expected a refusal');
        } catch (InvalidScheduleRule $e) {
            $errors = $e->errors();
            $message = $e->getMessage();
            $this->assertTrue(is_subclass_of($e, \InvalidArgumentException::class));
            $this->assertSame(['time', 'tz'], array_keys($errors));
            $this->assertSame('Enter the time of day as hours and minutes on a 24-hour clock, for example 09:30. Choose a time zone from the list, for example Asia/Kolkata.', $message);
            foreach ($errors as $field => $sentence) {
                $this->assertIsString($field);
                $this->assertIsString($sentence);
            }
        }
    }

    public function test_a_document_with_nothing_in_it_is_refused_field_by_field(): void
    {
        $errors = $this->refusal([]);

        $this->assertEqualsCanonicalizing(['freq', 'time', 'tz', 'start'], array_keys($errors));
    }
}
