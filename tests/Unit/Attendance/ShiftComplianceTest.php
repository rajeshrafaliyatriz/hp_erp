<?php

namespace Tests\Unit\Attendance;

use App\Services\Attendance\ShiftCompliance;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ShiftCompliance: warn-only working-hours hints, with every fixture HAND-COMPUTED from the quotes in `_evidence/stage0/D-statute-limits.md`.
 *
 * The texts, in short (all "shall not exceed", so every comparison here is strictly greater):
 *   Gujarat Shops Act 2019 s.12 as amended 2026: 10 hours a day, 48 a week; no more than 6 hours' continuous work without a break of at least half an hour.
 *   s.14: spread-over 10.5 hours (12 for intermittent or urgent work).  s.16(2): weekly holiday of at least 24 consecutive hours.  s.13: women 21:00-06:00 only with consent + facilities.
 *   OSH Code 2020 s.25(1)(a): 8 hours a day.  s.26(1): not more than 6 days a week.  s.43: women before 06:00 and beyond 19:00 with consent.
 *
 * What these tests will NEVER assert: which law prevails when two disagree. The Shops Act (10 h) and the OSH Code (8 h) are two packs the owner chooses between; the same
 * week is shown to give different answers under each, and that is all. The last tests scan every message and label for any word that would claim a precedence.
 *
 * Maths used throughout (minutes): span = out - in (+1440 if out <= in); worked = span - break; "rest interval" warns only when NO arrangement of the stated break can
 * keep every continuous stretch within 6 hours (k = floor(break / 30) qualifying breaks, best stretch = ceil((span - break) / (k + 1)); k = 0 means the whole span).
 */
final class ShiftComplianceTest extends TestCase
{
    use WeekFixtures;

    private const GJ_DAILY_MSG = 'Over 10 hours on Monday. Gujarat Shops and Establishments Act 2019 s.12 (as amended 2026).';

    /** @return list<string> */
    private static function ids(array $warnings): array
    {
        return array_column($warnings, 'rule_id');
    }

    /** One working Monday and nothing else (so weekly rest and weekly hours never interfere). */
    private static function mondayOnly(string $in, string $out): array
    {
        return self::week(['monday' => [$in, $out]]);
    }

    public function test_the_contract_example_message_is_exact(): void
    {
        // Mon 08:00-18:30, no break: span 630 min, worked 630 > 600 (10 h). The exact sentence the contract gives as its example.
        $w = ShiftCompliance::evaluate(self::mondayOnly('08:00', '18:30'), 0);
        $first = $w[0];

        $this->assertSame('GJ-SEA-DAILY-10', $first['rule_id']);
        $this->assertSame('warn', $first['severity']);
        $this->assertSame('monday', $first['weekday']);
        $this->assertSame(self::GJ_DAILY_MSG, $first['message']);
        $this->assertSame('Gujarat Shops and Establishments Act 2019 s.12 (as amended 2026)', $first['citation']);
        $this->assertSame('https://prsindia.org/files/bills_acts/acts_states/gujarat/2019/2019Gujarat4.pdf', $first['source_url']);
    }

    /**
     * @return iterable<string,array{0:array,1:int,2:string,3:list<string>}> week, break minutes, pack, expected rule ids in pack order
     */
    public static function cases(): iterable
    {
        // ── a 10 h 30 min day ──────────────────────────────────────────────────────────────────────────
        // 08:00-18:30 = 630 min. No break: worked 630 > 600 -> daily; one stretch of 630 > 360 -> rest interval; spread 630 is NOT above 630 (10.5 h exactly).
        yield 'Mon 08:00-18:30 no break: over 10 h, no break in 6 h, spread exactly 10.5 h is fine' => [self::mondayOnly('08:00', '18:30'), 0, 'gujarat_shops', ['GJ-SEA-DAILY-10', 'GJ-SEA-REST-6H']];
        // Break 30: worked 600, not above 600; k = 1, best stretch ceil(600 / 2) = 300 <= 360. Nothing.
        yield 'Mon 08:00-18:30 with a 30 min break: exactly 10 h worked, nothing to say' => [self::mondayOnly('08:00', '18:30'), 30, 'gujarat_shops', []];
        // 08:00-18:31 = 631: worked 601 > 600 -> daily; spread 631 > 630 -> 10.5; rest ceil(601 / 2) = 301 <= 360 fine; 631 <= 720 so no 12 h warning.
        yield 'Mon 08:00-18:31 break 30: one minute over both limits' => [self::mondayOnly('08:00', '18:31'), 30, 'gujarat_shops', ['GJ-SEA-DAILY-10', 'GJ-SEA-SPREAD-10.5']];

        // ── a 9 h 45 min span with a 30 min break (the rule is stated in the class docblock) ───────────
        // 09:00-18:45 = 585 min; worked 555 (9 h 15) <= 600; spread 585 <= 630; k = 1 so best stretch = ceil(555 / 2) = 278 <= 360. No warning: a break of 30 minutes placed
        // anywhere between the 3rd and the 6th hour satisfies the 6-hour rule, and only the break TOTAL is known.
        yield '9h45 span with a 30 min break: no warning' => [self::mondayOnly('09:00', '18:45'), 30, 'gujarat_shops', []];
        // No break at all: one stretch of 585 min > 360 -> rest interval only (worked 585 <= 600, spread 585 <= 630).
        yield '9h45 span with no break: only the 6 h rule' => [self::mondayOnly('09:00', '18:45'), 0, 'gujarat_shops', ['GJ-SEA-REST-6H']];
        // A 20 minute break is shorter than the 30 required: k = 0, still one stretch of 585.
        yield '9h45 span with a 20 min break (too short): only the 6 h rule' => [self::mondayOnly('09:00', '18:45'), 20, 'gujarat_shops', ['GJ-SEA-REST-6H']];
        // Break 60: k = 2, best stretch ceil(525 / 3) = 175 <= 360.
        yield '9h45 span with a 60 min break: no warning' => [self::mondayOnly('09:00', '18:45'), 60, 'gujarat_shops', []];
        // The 6 hour boundary: 09:00-15:00 = 360, not above 360; 15:01 = 361 is.
        // A break shorter than 30 minutes does not split anything: 09:00-15:10 = 370 min, break 20 -> worked 350 (under 6 h) but the stretch is still all 370 > 360.
        yield 'a 6 h 10 min day with a 20 min break (too short to count): the 6 h rule' => [self::mondayOnly('09:00', '15:10'), 20, 'gujarat_shops', ['GJ-SEA-REST-6H']];
        // The same 370 min day with a 30 min break: k = 1, best stretch ceil(340 / 2) = 170: fine.
        yield 'a 6 h 10 min day with a 30 min break: fine' => [self::mondayOnly('09:00', '15:10'), 30, 'gujarat_shops', []];
        yield '6 h exactly without a break is fine' => [self::mondayOnly('09:00', '15:00'), 0, 'gujarat_shops', []];
        yield '6 h 01 min without a break is not' => [self::mondayOnly('09:00', '15:01'), 0, 'gujarat_shops', ['GJ-SEA-REST-6H']];

        // ── spread-over: 10.5 h, and 12 h for intermittent/urgent work (both default-on rules of the data) ─
        // 08:00-20:30 = 750; break 120: worked 630 > 600 -> daily; k = 4, best ceil(630 / 5) = 126 fine; spread 750 > 630 -> 10.5 and 750 > 720 -> 12. Ends 20:30, before 21:00: no night work.
        yield 'Mon 08:00-20:30 break 120: daily, spread 10.5 and spread 12' => [self::mondayOnly('08:00', '20:30'), 120, 'gujarat_shops', ['GJ-SEA-DAILY-10', 'GJ-SEA-SPREAD-10.5', 'GJ-SEA-SPREAD-12']];

        // ── weekly hours: 48 ───────────────────────────────────────────────────────────────────────────
        // Mon-Sat 09:00-18:30, break 60: worked 510 x 6 = 3060 min = 51 h > 48 -> weekly (week-level, weekday null). Daily 510, rest ceil(510/3)=170, spread 570 all fine.
        // Sunday off: the longest rest is Sat 18:30 -> Mon 09:00 = 2310 min >= 1440.
        yield 'Mon-Sat 09:00-18:30 break 60: 51 h a week' => [self::monSat('09:00', '18:30'), 60, 'gujarat_shops', ['GJ-SEA-WEEKLY-48']];
        // Mon-Sat 09:00-18:00 break 60: worked 480 x 6 = 2880 = exactly 48 h, not above.
        yield 'Mon-Sat 09:00-18:00 break 60: exactly 48 h' => [self::monSat('09:00', '18:00'), 60, 'gujarat_shops', []];
        // Mon-Fri 09:00-18:00 + Sat 09:00-14:00, break 60 each day: 5 x 480 + (300 - 60) = 2640 = 44 h. The tenant-3 shape.
        yield 'Mon-Fri 9-6 and a Saturday 9-2, break 60: 44 h' => [self::monSatHalf(), 60, 'gujarat_shops', []];

        // ── weekly rest: 24 consecutive hours ──────────────────────────────────────────────────────────
        // Seven days 09:00-15:00 (360 min each, fine on every other rule; weekly 2520 = 42 h): the longest rest is 15:00 -> 09:00 = 1080 < 1440.
        yield 'seven working days of 9-3: no 24 h rest' => [self::week(self::on(self::$weekdays, '09:00', '15:00')), 0, 'gujarat_shops', ['GJ-SEA-WEEKLY-REST-24H']];
        // Same, but Tuesday is 15:00-21:00: Monday ends 15:00 and Tuesday starts 15:00, a gap of exactly 1440 min. Tuesday ends 21:00, which is not after 21:00 (no night work).
        yield 'seven days, one gap of exactly 24 h: fine' => [self::week(array_merge(self::on(self::$weekdays, '09:00', '15:00'), ['tuesday' => ['15:00', '21:00']])), 0, 'gujarat_shops', []];
        // One minute less: Tuesday 14:59-20:59, the gap is 1439.
        yield 'seven days, the best gap is 23 h 59: warn' => [self::week(array_merge(self::on(self::$weekdays, '09:00', '15:00'), ['tuesday' => ['14:59', '20:59']])), 0, 'gujarat_shops', ['GJ-SEA-WEEKLY-REST-24H']];
        // A Sunday off is enough: Sat 15:00 -> Mon 09:00 is 42 h = 2520 min (the week is a cycle), far above 1440.
        yield 'six days and a Sunday off: fine' => [self::monSat('09:00', '15:00'), 0, 'gujarat_shops', []];
        // Flags with no times (tenants 2 and 7): a working day with no times is treated as busy all day. Mon-Sat leaves Sunday: exactly 1440 gap; seven days leaves none.
        yield 'flags only, Mon-Sat: Sunday is the rest' => [self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], null, null)), 0, 'gujarat_shops', []];
        yield 'flags only, seven days: no rest' => [self::week(self::on(self::$weekdays, null, null)), 0, 'gujarat_shops', ['GJ-SEA-WEEKLY-REST-24H']];
        // Nobody works: nothing to warn about.
        yield 'an empty week' => [self::allOff(), 0, 'gujarat_shops', []];

        // ── night work: the clock window of the rule (Shops Act 21:00-06:00) ──────────────────────────
        // Mon 22:00-06:00 break 30: span 480, worked 450 fine, k = 1 best 225 fine. The interval [1320, 1800) overlaps the window [1260, 1800).
        yield 'Mon 22:00-06:00: night work' => [self::mondayOnly('22:00', '06:00'), 30, 'gujarat_shops', ['GJ-SEA-NIGHT-WOMEN']];
        // 14:00-21:00 ends exactly when the window starts: no overlap. 14:00-21:01 overlaps by one minute.
        yield 'ends at 21:00 sharp: no night work' => [self::mondayOnly('14:00', '21:00'), 30, 'gujarat_shops', []];
        yield 'ends at 21:01: night work' => [self::mondayOnly('14:00', '21:01'), 30, 'gujarat_shops', ['GJ-SEA-NIGHT-WOMEN']];
        // 06:00-14:00 starts exactly when the window ends; 05:59-14:00 starts inside it.
        yield 'starts at 06:00 sharp: no night work' => [self::mondayOnly('06:00', '14:00'), 30, 'gujarat_shops', []];
        yield 'starts at 05:59: night work' => [self::mondayOnly('05:59', '14:00'), 30, 'gujarat_shops', ['GJ-SEA-NIGHT-WOMEN']];

        // ── the OSH Code pack: the same weeks give other answers, no claim about which pack is right ───
        // Mon 08:00-17:00 break 60: worked 480 = exactly 8 h, not above.
        yield 'OSH: 8 h exactly is fine' => [self::mondayOnly('08:00', '17:00'), 60, 'osh_code', []];
        // Mon 08:00-17:30 break 60: worked 510 > 480 -> OSH-DAILY-8 (listed in the pack although it is not default-enabled).
        yield 'OSH: 8 h 30 min worked' => [self::mondayOnly('08:00', '17:30'), 60, 'osh_code', ['OSH-DAILY-8']];
        // The same week under the Shops pack: worked 510 <= 600, spread 570 <= 630, rest ceil(510/3) = 170 fine: nothing.
        yield 'the same 8 h 30 week under the Gujarat Shops pack' => [self::mondayOnly('08:00', '17:30'), 60, 'gujarat_shops', []];
        // Seven working days: more than 6 (s.26(1)); 09:00-15:00 is outside 19:00-06:00 and 360 min is not above 8 h.
        yield 'OSH: seven days' => [self::week(self::on(self::$weekdays, '09:00', '15:00')), 0, 'osh_code', ['OSH-WEEKLY-DAYS-6']];
        yield 'OSH: six days are fine' => [self::monSat('09:00', '15:00'), 0, 'osh_code', []];
        // OSH night window 19:00-06:00: 14:00-19:00 does not touch it, 14:00-19:01 does (two rules in the pack share the window: the Code s.43 and the Gujarat OSH Rules r.45).
        yield 'OSH: ends at 19:00 sharp' => [self::mondayOnly('14:00', '19:00'), 30, 'osh_code', []];
        yield 'OSH: ends at 19:01' => [self::mondayOnly('14:00', '19:01'), 30, 'osh_code', ['OSH-NIGHT-WOMEN', 'GJ-OSH-NIGHT-WOMEN']];
        // 08:00-20:00 no break: OSH worked 720 > 480 -> daily 8; ends 20:00 > 19:00 -> both night rules.
        yield 'OSH: 08:00-20:00 no break' => [self::mondayOnly('08:00', '20:00'), 0, 'osh_code', ['OSH-DAILY-8', 'OSH-NIGHT-WOMEN', 'GJ-OSH-NIGHT-WOMEN']];
        // Under the Shops pack the same week: worked 720 > 600 daily; rest (no break, 720 > 360); spread 720 > 630 (10.5) but not > 720 (12); ends 20:00 < 21:00 no night.
        yield 'Shops: 08:00-20:00 no break' => [self::mondayOnly('08:00', '20:00'), 0, 'gujarat_shops', ['GJ-SEA-DAILY-10', 'GJ-SEA-REST-6H', 'GJ-SEA-SPREAD-10.5']];

        // ── the off pack and input forms ───────────────────────────────────────────────────────────────
        yield 'pack off says nothing about a 20 hour day' => [self::mondayOnly('04:00', '23:59'), 0, 'off', []];
        // 'HH:MM:SS' read as 'HH:MM': the same result as the plain week.
        yield 'times given as HH:MM:SS' => [self::mondayOnly('08:00:00', '18:30:00'), 0, 'gujarat_shops', ['GJ-SEA-DAILY-10', 'GJ-SEA-REST-6H']];
    }

    #[DataProvider('cases')]
    public function test_the_hand_computed_weeks(array $week, int $break, string $pack, array $expectedIds): void
    {
        $warnings = ShiftCompliance::evaluate($week, $break, $pack);

        $this->assertSame($expectedIds, self::ids($warnings), json_encode($warnings));
    }

    public function test_weekday_and_week_level_warnings_carry_the_right_weekday(): void
    {
        // 51 hours a week is a week-level warning (no weekday); a long Monday is a Monday warning.
        $weekly = ShiftCompliance::evaluate(self::monSat('09:00', '18:30'), 60);
        $this->assertSame([null], array_column($weekly, 'weekday'));
        $this->assertSame('Over 48 hours in the week. Gujarat Shops and Establishments Act 2019 s.12.', $weekly[0]['message']);

        $daily = ShiftCompliance::evaluate(self::mondayOnly('08:00', '18:30'), 0);
        $this->assertSame(['monday', 'monday'], array_column($daily, 'weekday'));
    }

    public function test_every_working_weekday_gets_its_own_warning_in_weekday_order(): void
    {
        // Mon-Wed 08:00-18:30 no break: each is 630 min = over 10 h and one 630 stretch. Grouped by rule (all dailies first), then by weekday.
        $w = self::week(self::on(['monday', 'tuesday', 'wednesday'], '08:00', '18:30'));
        $warnings = ShiftCompliance::evaluate($w, 0);

        $this->assertSame(
            [['GJ-SEA-DAILY-10', 'monday'], ['GJ-SEA-DAILY-10', 'tuesday'], ['GJ-SEA-DAILY-10', 'wednesday'], ['GJ-SEA-REST-6H', 'monday'], ['GJ-SEA-REST-6H', 'tuesday'], ['GJ-SEA-REST-6H', 'wednesday']],
            array_map(fn($x) => [$x['rule_id'], $x['weekday']], $warnings)
        );
    }

    public function test_the_messages_name_the_clause_and_carry_the_figures(): void
    {
        $rest = ShiftCompliance::evaluate(self::mondayOnly('09:00', '18:45'), 0)[0];
        $this->assertSame('More than 6 hours of continuous work on Monday without a break of at least 30 minutes. Gujarat Shops and Establishments Act 2019 s.12 (as amended 2026).', $rest['message']);

        $spread = ShiftCompliance::evaluate(self::mondayOnly('08:00', '20:30'), 120);
        $this->assertSame('Spread-over above 10.5 hours on Monday. Gujarat Shops and Establishments Act 2019 s.14.', $spread[1]['message']);
        $this->assertSame('Spread-over above 12 hours on Monday. Gujarat Shops and Establishments Act 2019 s.14.', $spread[2]['message']);

        $rest7 = ShiftCompliance::evaluate(self::week(self::on(self::$weekdays, '09:00', '15:00')), 0)[0];
        $this->assertSame('No weekly rest of 24 consecutive hours. Gujarat Shops and Establishments Act 2019 s.16(2) and s.18(1).', $rest7['message']);

        $night = ShiftCompliance::evaluate(self::mondayOnly('22:00', '06:00'), 30)[0];
        $this->assertSame('Work falls between 21:00 and 06:00 on Monday (consent and facilities apply to women workers). Gujarat Shops and Establishments Act 2019 s.13 (as amended 2026).', $night['message']);

        $osh = ShiftCompliance::evaluate(self::mondayOnly('08:00', '17:30'), 60, 'osh_code')[0];
        $this->assertSame('Over 8 hours on Monday. Occupational Safety, Health and Working Conditions Code 2020 s.25(1)(a).', $osh['message']);
        $this->assertSame('https://egazette.gov.in/WriteReadData/2020/222112.pdf', $osh['source_url']);

        $days7 = ShiftCompliance::evaluate(self::week(self::on(self::$weekdays, '09:00', '15:00')), 0, 'osh_code')[0];
        $this->assertSame('Working on 7 days a week; at most 6 allowed. Occupational Safety, Health and Working Conditions Code 2020 s.26(1).', $days7['message']);
    }

    public function test_overtime_and_compensatory_off_are_never_evaluated(): void
    {
        // A brutal week under both packs: none of the rules that need actual hours may appear.
        $brutal = self::week(self::on(self::$weekdays, '04:00', '23:59'));
        $notEvaluated = ['GJ-SEA-OT-DAILY-10', 'GJ-SEA-OT-RATE-2X', 'GJ-SEA-OT-QTR-144', 'GJ-SEA-COMPOFF-2M', 'OSH-OT-RATE-CONSENT'];
        foreach (['gujarat_shops', 'osh_code'] as $pack) {
            $warnings = ShiftCompliance::evaluate($brutal, 0, $pack);
            $this->assertNotEmpty($warnings, $pack);
            $this->assertSame([], array_values(array_intersect(self::ids($warnings), $notEvaluated)), $pack);
        }
    }

    public function test_a_pack_only_ever_emits_its_own_rules(): void
    {
        $brutal = self::week(self::on(self::$weekdays, '04:00', '23:59'));
        $shops = self::ids(ShiftCompliance::evaluate($brutal, 0, 'gujarat_shops'));
        $osh = self::ids(ShiftCompliance::evaluate($brutal, 0, 'osh_code'));

        $this->assertNotEmpty($shops);
        $this->assertNotEmpty($osh);
        foreach ($shops as $id) $this->assertStringStartsWith('GJ-SEA-', $id);
        foreach ($osh as $id) $this->assertTrue(str_starts_with($id, 'OSH-') || $id === 'GJ-OSH-NIGHT-WOMEN', $id);
        // The OSH pack has no spread-over and no rest-interval rule (the Code leaves both to a notification nobody found), so it cannot warn on them.
        $this->assertSame([], array_values(array_filter($osh, fn($id) => str_contains($id, 'SPREAD') || str_contains($id, 'REST-6H'))));
    }

    public function test_the_packs_are_the_three_the_contract_names_and_the_default_is_the_shops_pack(): void
    {
        $packs = ShiftCompliance::packs();

        $this->assertSame(['gujarat_shops', 'osh_code', 'off'], array_keys($packs));
        $this->assertTrue($packs['gujarat_shops']['default']);
        $this->assertFalse($packs['osh_code']['default']);
        $this->assertFalse($packs['off']['default']);
        $this->assertSame([], $packs['off']['rule_ids']);
        // Only rules that are default-enabled run in the default pack; the OSH pack lists OSH-DAILY-8 explicitly.
        $this->assertNotContains('OSH-DAILY-8', $packs['gujarat_shops']['rule_ids']);
        $this->assertContains('OSH-DAILY-8', $packs['osh_code']['rule_ids']);
    }

    public function test_evaluate_defaults_to_the_shops_pack(): void
    {
        $week = self::mondayOnly('08:00', '17:30');

        $this->assertSame(ShiftCompliance::evaluate($week, 60, 'gujarat_shops'), ShiftCompliance::evaluate($week, 60));
    }

    public function test_an_unknown_pack_is_refused_not_silently_empty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ShiftCompliance::evaluate(self::monFri(), 0, 'made_up');
    }

    public function test_a_negative_break_is_read_as_none(): void
    {
        $this->assertSame(
            self::ids(ShiftCompliance::evaluate(self::mondayOnly('08:00', '18:30'), 0)),
            self::ids(ShiftCompliance::evaluate(self::mondayOnly('08:00', '18:30'), -30))
        );
    }

    public function test_a_break_longer_than_the_day_never_goes_below_zero_hours(): void
    {
        // 09:00-12:00 with a 600 minute break: worked would be negative; it is clamped at 0, so nothing is over any limit.
        $this->assertSame([], ShiftCompliance::evaluate(self::mondayOnly('09:00', '12:00'), 600));
    }

    public function test_every_warning_has_the_full_shape_and_no_precedence_wording(): void
    {
        // A spread of weeks through every pack; each warning must have the six contract keys, severity warn, a real URL, a citation, and no claim of which law governs.
        $weeks = [
            self::week(self::on(self::$weekdays, '04:00', '23:59')),
            self::mondayOnly('08:00', '20:30'),
            self::monSat('09:00', '18:30'),
            self::mondayOnly('22:00', '06:00'),
            self::week(self::on(self::$weekdays, '09:00', '15:00')),
        ];
        $forbidden = '/\b(prevail\w*|precedence|supersed\w*|overrid\w*|governs?|governing|takes priority|stricter|applies instead|instead of the)\b/i';
        $seen = 0;
        foreach (['gujarat_shops', 'osh_code'] as $pack) {
            foreach ($weeks as $week) {
                foreach ([0, 30, 60] as $break) {
                    foreach (ShiftCompliance::evaluate($week, $break, $pack) as $w) {
                        $seen++;
                        $this->assertSame(['rule_id', 'severity', 'weekday', 'message', 'citation', 'source_url'], array_keys($w));
                        $this->assertSame('warn', $w['severity']);
                        $this->assertTrue($w['weekday'] === null || in_array($w['weekday'], self::$weekdays, true));
                        $this->assertStringStartsWith('https://', $w['source_url']);
                        $this->assertStringContainsString($w['citation'], $w['message'], 'the message names the clause');
                        $this->assertDoesNotMatchRegularExpression($forbidden, $w['message']);
                        $this->assertDoesNotMatchRegularExpression('/\b(the|a|an) (legal|statutory) (limit|maximum)\b/i', $w['message'], 'no figure is called "the" limit');
                    }
                }
            }
        }
        $this->assertGreaterThan(50, $seen, 'the sweep must actually have produced warnings');
        foreach (ShiftCompliance::packs() as $pack) {
            $this->assertDoesNotMatchRegularExpression($forbidden, $pack['label']);
        }
    }
}
