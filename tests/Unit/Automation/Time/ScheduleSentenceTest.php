<?php

declare(strict_types=1);

namespace Tests\Unit\Automation\Time;

use App\Domain\Automation\Time\ScheduleRule;
use App\Domain\Automation\Time\ScheduleSentence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The sentence a person reads for a rule. The exact text is pinned for every frequency, because it is what the screen shows above the builder and in lists:
 * a change to a word here is a change to the product.
 */
class ScheduleSentenceTest extends TestCase
{
    private function sentence(array $changes): string
    {
        return ScheduleSentence::for(ScheduleRule::fromArray(array_replace([
            'freq' => 'daily', 'interval' => 1, 'byweekday' => [], 'bymonthday' => [], 'bysetpos' => null, 'month' => null,
            'time' => '09:00', 'tz' => 'Asia/Kolkata', 'start' => '2026-12-21', 'until' => null, 'count' => null,
        ], $changes)));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function sentences(): array
    {
        return [
            // once
            'once' => [['freq' => 'once'], 'Once on 21 December 2026 at 9:00 AM (Asia/Kolkata)'],
            'once ignores everything that does not apply' => [['freq' => 'once', 'interval' => 5, 'until' => '2030-01-01', 'count' => 3], 'Once on 21 December 2026 at 9:00 AM (Asia/Kolkata)'],
            'once on the 1st of a month, in the evening' => [['freq' => 'once', 'start' => '2027-03-01', 'time' => '18:45', 'tz' => 'Europe/London'], 'Once on 1 March 2027 at 6:45 PM (Europe/London)'],
            // hourly: the start is the anchor the hours count from, so it is always said
            'hourly' => [['freq' => 'hourly', 'time' => '09:30'], 'Every hour, starting 21 December 2026 at 9:30 AM (Asia/Kolkata)'],
            'hourly every 6 hours' => [['freq' => 'hourly', 'interval' => 6], 'Every 6 hours, starting 21 December 2026 at 9:00 AM (Asia/Kolkata)'],
            'hourly with an end' => [['freq' => 'hourly', 'interval' => 6, 'until' => '2026-12-31'], 'Every 6 hours, starting 21 December 2026 at 9:00 AM (Asia/Kolkata), until 31 December 2026'],
            // daily
            'daily' => [['freq' => 'daily'], 'Every day at 9:00 AM (Asia/Kolkata)'],
            'daily every 3 days says when it starts, because that decides which days' => [['interval' => 3], 'Every 3 days at 9:00 AM (Asia/Kolkata), starting 21 December 2026'],
            // weekly (the first is the example in the contract, word for word)
            'weekly, the example from the contract' => [['freq' => 'weekly', 'byweekday' => ['MO', 'WE']], 'Every week on Monday and Wednesday at 9:00 AM (Asia/Kolkata)'],
            'weekly, one day' => [['freq' => 'weekly', 'byweekday' => ['SU'], 'time' => '00:00', 'tz' => 'UTC'], 'Every week on Sunday at 12:00 AM (UTC)'],
            'weekly, three days' => [['freq' => 'weekly', 'byweekday' => ['FR', 'MO', 'WE'], 'time' => '18:30', 'tz' => 'Europe/London'], 'Every week on Monday, Wednesday and Friday at 6:30 PM (Europe/London)'],
            'weekly, every day of the week' => [['freq' => 'weekly', 'byweekday' => ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU']], 'Every week on Monday, Tuesday, Wednesday, Thursday, Friday, Saturday and Sunday at 9:00 AM (Asia/Kolkata)'],
            'weekly every second week' => [['freq' => 'weekly', 'interval' => 2, 'byweekday' => ['MO']], 'Every 2 weeks on Monday at 9:00 AM (Asia/Kolkata), starting 21 December 2026'],
            // monthly by day
            'monthly on days of the month' => [['freq' => 'monthly', 'bymonthday' => [-1, 15, 1]], 'Every month on the 1st, the 15th and the last day at 9:00 AM (Asia/Kolkata)'],
            'monthly on one day' => [['freq' => 'monthly', 'bymonthday' => [31]], 'Every month on the 31st at 9:00 AM (Asia/Kolkata)'],
            'monthly on the last day only' => [['freq' => 'monthly', 'bymonthday' => [-1]], 'Every month on the last day at 9:00 AM (Asia/Kolkata)'],
            'monthly, every ordinal ending' => [['freq' => 'monthly', 'bymonthday' => [2, 3, 11, 12, 13, 21, 22, 23, 31]], 'Every month on the 2nd, the 3rd, the 11th, the 12th, the 13th, the 21st, the 22nd, the 23rd and the 31st at 9:00 AM (Asia/Kolkata)'],
            'monthly every 2 months' => [['freq' => 'monthly', 'interval' => 2, 'bymonthday' => [15], 'start' => '2027-01-15'], 'Every 2 months on the 15th at 9:00 AM (Asia/Kolkata), starting 15 January 2027'],
            // monthly by position
            'monthly on the first Monday' => [['freq' => 'monthly', 'byweekday' => ['MO'], 'bysetpos' => 1, 'tz' => 'UTC'], 'Every month on the first Monday at 9:00 AM (UTC)'],
            'monthly on the last Friday' => [['freq' => 'monthly', 'byweekday' => ['FR'], 'bysetpos' => -1, 'time' => '18:00', 'tz' => 'Europe/London'], 'Every month on the last Friday at 6:00 PM (Europe/London)'],
            'monthly on the second Tuesday every 3 months' => [['freq' => 'monthly', 'interval' => 3, 'byweekday' => ['TU'], 'bysetpos' => 2, 'time' => '10:15', 'tz' => 'America/New_York', 'start' => '2026-01-01'], 'Every 3 months on the second Tuesday at 10:15 AM (America/New_York), starting 1 January 2026'],
            'monthly on the third Wednesday, at noon' => [['freq' => 'monthly', 'byweekday' => ['WE'], 'bysetpos' => 3, 'time' => '12:00'], 'Every month on the third Wednesday at 12:00 PM (Asia/Kolkata)'],
            'monthly on the fourth Thursday' => [['freq' => 'monthly', 'byweekday' => ['TH'], 'bysetpos' => 4, 'time' => '12:15'], 'Every month on the fourth Thursday at 12:15 PM (Asia/Kolkata)'],
            // yearly
            'yearly on the leap day' => [['freq' => 'yearly', 'month' => 2, 'bymonthday' => [29], 'tz' => 'UTC'], 'Every year on 29 February at 9:00 AM (UTC)'],
            'yearly on the last day of a month' => [['freq' => 'yearly', 'month' => 2, 'bymonthday' => [-1], 'tz' => 'UTC'], 'Every year on the last day of February at 9:00 AM (UTC)'],
            'yearly every 2 years' => [['freq' => 'yearly', 'interval' => 2, 'month' => 3, 'bymonthday' => [8], 'time' => '02:30', 'tz' => 'America/New_York', 'start' => '2026-01-01'], 'Every 2 years on 8 March at 2:30 AM (America/New_York), starting 1 January 2026'],
            'yearly in December' => [['freq' => 'yearly', 'month' => 12, 'bymonthday' => [25], 'time' => '23:59'], 'Every year on 25 December at 11:59 PM (Asia/Kolkata)'],
            // the clock
            'noon is 12 PM and midnight is 12 AM' => [['time' => '12:00', 'tz' => 'UTC'], 'Every day at 12:00 PM (UTC)'],
            'a minute past midnight' => [['time' => '00:01', 'tz' => 'UTC'], 'Every day at 12:01 AM (UTC)'],
            'a minute past noon' => [['time' => '12:01', 'tz' => 'UTC'], 'Every day at 12:01 PM (UTC)'],
            'one in the afternoon' => [['time' => '13:05', 'tz' => 'UTC'], 'Every day at 1:05 PM (UTC)'],
            'the half-hour zone is named as given' => [['time' => '09:00', 'tz' => 'Asia/Kathmandu'], 'Every day at 9:00 AM (Asia/Kathmandu)'],
            // the end
            'until' => [['until' => '2027-06-30'], 'Every day at 9:00 AM (Asia/Kolkata), until 30 June 2027'],
            'a number of times' => [['count' => 10], 'Every day at 9:00 AM (Asia/Kolkata), 10 times'],
            'one time' => [['count' => 1], 'Every day at 9:00 AM (Asia/Kolkata), 1 time'],
            'a number of times or until, whichever comes first' => [['count' => 10, 'until' => '2027-06-30'], 'Every day at 9:00 AM (Asia/Kolkata), 10 times or until 30 June 2027, whichever comes first'],
            'weekly with a start and an end' => [['freq' => 'weekly', 'interval' => 2, 'byweekday' => ['MO'], 'until' => '2027-06-30'], 'Every 2 weeks on Monday at 9:00 AM (Asia/Kolkata), starting 21 December 2026, until 30 June 2027'],
        ];
    }

    #[DataProvider('sentences')]
    public function test_the_sentence_reads_exactly_like_this(array $changes, string $expected): void
    {
        $this->assertSame($expected, $this->sentence($changes));
    }

    public function test_the_zone_is_named_the_way_the_rule_spells_it(): void
    {
        $this->assertSame('Every day at 9:00 AM (America/New_York)', $this->sentence(['tz' => 'america/new_york']));
    }

    public function test_a_sentence_has_no_jargon_and_no_leading_zeroes_on_the_hour(): void
    {
        foreach (self::sentences() as [$changes]) {
            $sentence = $this->sentence($changes);

            $this->assertDoesNotMatchRegularExpression('/\b(rrule|cron|rfc|interval|bysetpos|iana|utc offset)\b/i', $sentence);
            $this->assertDoesNotMatchRegularExpression('/\b0\d:\d\d (AM|PM)\b/', $sentence, $sentence);
            $this->assertMatchesRegularExpression('/\b\d{1,2}:\d\d (AM|PM) \(/', $sentence, $sentence);
        }
    }
}
