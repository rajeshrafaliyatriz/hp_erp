<?php

namespace Tests\Unit\Automation;

use App\Domain\Automation\Engine\ClockHealth;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the clock strip says (Docs/week-2026-12-28/S4-CLOCK-CONTRACT.md): the pure rule, with no database and no framework, over THREE REAL series recorded from the live run ledger
 * (tests/Fixtures/automation/clock) and over small made-up ones that sit exactly on each boundary.
 *
 * Every expected value below is written from the contract's sentences (they are quoted in the comments), not copied from what the rule printed. The numbers are the contract's own: the
 * old ones (running up to 120 s, late up to 300 s), a slow clock above 90 s whose allowance is one or two gaps plus a grace of 120 s, a window of 10 minutes for "failing", a rhythm
 * claimed only from 3 starts, the newest 20 gaps, the last 60 minutes of ticks. Each boundary is tested on BOTH sides of it (the number itself, and one second beyond), because a
 * `<=` that became a `<` is exactly the mistake a test of only one side cannot see.
 *
 * A recorded series holds the ledger's starts but not the heartbeat (the live ledger is what was exported). Where a test needs one it uses the assumption the replay uses: every ok run
 * writes the heartbeat, so the newest heartbeat at a moment is the start of the newest ok run at or before it.
 */
class ClockHealthTest extends TestCase
{
    /** @var array<string, mixed> the numbers the application ships (config/automation.php, the `health` block) */
    private array $limits;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limits = (array) (require __DIR__ . '/../../../config/automation.php')['health'];
    }

    // ─── helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC');
    }

    /**
     * @param  list<array{at: CarbonImmutable|string, status: ?string}>  $starts
     * @return array{status: string, rhythm: string, cadence_seconds: ?int, problem: ?string, ticks: list<array{at: string, outcome: string}>, ledger_last_start_at: ?string, message: string}
     */
    private function assess(?CarbonImmutable $heartbeat, array $starts, ?CarbonImmutable $now = null): array
    {
        return ClockHealth::assess($heartbeat, $starts, $now ?? $this->now(), $this->limits);
    }

    /**
     * $count starts, $gap seconds apart, the newest of them $newestAgo seconds before now.
     *
     * @return list<array{at: CarbonImmutable, status: string}> newest first
     */
    private function steady(int $count, int $gap, int $newestAgo, string $status = 'ok'): array
    {
        $starts = [];
        for ($i = 0; $i < $count; $i++) {
            $starts[] = ['at' => $this->now()->subSeconds($newestAgo + $i * $gap), 'status' => $status];
        }

        return $starts;
    }

    /** @return list<array{at: CarbonImmutable, status: string}> the starts of a recorded series, oldest first */
    private function recorded(string $file): array
    {
        $json = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/automation/clock/' . $file), true, 512, JSON_THROW_ON_ERROR);

        return array_map(static fn (array $tick): array => ['at' => CarbonImmutable::parse($tick['at']), 'status' => $tick['status']], $json['ticks']);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the first and the last minute the export covers (its `window_utc`) */
    private function windowOf(string $file): array
    {
        $json = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/automation/clock/' . $file), true, 512, JSON_THROW_ON_ERROR);

        return [CarbonImmutable::parse($json['window_utc'][0], 'UTC'), CarbonImmutable::parse($json['window_utc'][1], 'UTC')];
    }

    /**
     * What a screen would be told at one moment of a recorded series: only the starts that had happened by then, and the heartbeat of the newest ok one.
     *
     * @param  list<array{at: CarbonImmutable, status: string}>  $series  oldest first
     */
    private function atMinute(array $series, CarbonImmutable $moment, ?CarbonImmutable $heartbeat = null): array
    {
        $soFar = array_values(array_filter($series, static fn (array $start): bool => $start['at'] <= $moment));
        if ($heartbeat === null) {
            foreach (array_reverse($soFar) as $start) {
                if ($start['status'] === 'ok') {
                    $heartbeat = $start['at'];
                    break;
                }
            }
        }

        return $this->assess($heartbeat, $soFar, $moment);
    }

    // ─── the numbers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_shipped_numbers_are_the_contracts_and_the_rule_carries_the_same_defaults(): void
    {
        // The contract: old numbers 120 and 300; slow above 90 with a grace of 120; a 10-minute window; 3 starts; the newest 20 gaps; the last 60 minutes.
        $this->assertSame([
            'running_seconds' => 120, 'late_seconds' => 300, 'slow_cadence_over_seconds' => 90, 'slow_cadence_max_seconds' => 3600, 'grace_seconds' => 120,
            'failing_window_minutes' => 10, 'minimum_starts' => 3, 'max_gaps' => 20, 'ticks_window_minutes' => 60,
        ], $this->limits);
        $this->assertSame($this->limits, ClockHealth::LIMITS, 'the copy the rule keeps for a caller that passes no configuration must agree with the shipped one');
        $this->assertSame($this->limits, ClockHealth::limits([]), 'no configuration at all: the defaults');
        $this->assertSame(24, ClockHealth::LEDGER_HOURS, 'the newest 120 rows of the last 24 hours');
        $this->assertSame(120, ClockHealth::LEDGER_ROWS);
        $this->assertSame(60, ClockHealth::TICKS_MAX, 'the one-hour picture holds at most 60 starts');
    }

    // ─── (a) the live 16 Dec series: an exact 30-minute rhythm ─────────────────────────────────────────────────────────────────────────

    public function test_a_real_30_minute_clock_reads_running_and_slow_at_every_minute_once_it_has_three_starts(): void
    {
        // Contract (a): "the live 16 Dec series, an exact 30-minute rhythm, healthy, -> slow, running, at every minute of a full hour".
        // The old rule called this clock "stopped" for 25 minutes of every 30. Here: every minute from the minute after the third start to the end of the export.
        $series = $this->recorded('live_2026-12-16_every_30_minutes_healthy.json');
        [, $end] = $this->windowOf('live_2026-12-16_every_30_minutes_healthy.json');

        $samples = 0;
        for ($moment = $series[2]['at']->addMinute()->startOfMinute(); $moment <= $end; $moment = $moment->addMinute()) {
            $samples++;
            $answer = $this->atMinute($series, $moment);

            $this->assertSame('running', $answer['status'], 'at ' . $moment->format('H:i'));
            $this->assertSame('slow', $answer['rhythm'], 'at ' . $moment->format('H:i'));
            $this->assertNull($answer['problem']);
            // "Median gap ... rounded to whole seconds": every recorded gap of this series is between 1795 and 1805 s, so the median cannot be anywhere else.
            $this->assertGreaterThanOrEqual(1795, $answer['cadence_seconds']);
            $this->assertLessThanOrEqual(1805, $answer['cadence_seconds']);
            // "{N} = round(cadence_seconds / 60)": a 30-minute clock says 30.
            $this->assertSame('The clock is running, but only every 30 minutes. Workflows and reminders can start up to 30 minutes late. Ask the person who looks after the server to run it every minute.', $answer['message']);
        }

        $this->assertGreaterThanOrEqual(60, $samples, 'a full hour at least');
    }

    public function test_the_first_two_starts_of_a_slow_clock_cannot_claim_a_rhythm_and_the_old_numbers_apply(): void
    {
        // Contract: "null with fewer than 3 starts"; rhythm "unknown (cadence null)"; "cadence <= 90 or unknown: running <= 120 s, late <= 300 s, else stopped".
        // The series starts at 14:00:07; the heartbeat is taken to be the start itself.
        $series = $this->recorded('live_2026-12-16_every_30_minutes_healthy.json');
        $cases = [
            '2026-12-15 14:01:00' => 'running',   // 53 s after the only start
            '2026-12-15 14:02:00' => 'running',   // 113 s
            '2026-12-15 14:03:00' => 'late',      // 173 s
            '2026-12-15 14:05:00' => 'late',      // 293 s
            '2026-12-15 14:06:00' => 'stopped',   // 353 s
            '2026-12-15 14:31:00' => 'running',   // 56 s after the second start (14:30:04): still only two starts
            '2026-12-15 14:36:00' => 'stopped',   // 356 s after it
        ];

        foreach ($cases as $moment => $expected) {
            $answer = $this->atMinute($series, CarbonImmutable::parse($moment, 'UTC'));
            $this->assertSame($expected, $answer['status'], $moment);
            $this->assertNull($answer['cadence_seconds'], "$moment: one or two starts are no rhythm");
            $this->assertSame('unknown', $answer['rhythm'], $moment);
        }
    }

    // ─── (b) the live 29 Dec series: a start every minute, healthy ─────────────────────────────────────────────────────────────────────

    public function test_a_real_per_minute_clock_reads_running_every_minute_at_every_minute_of_the_healthy_stretch(): void
    {
        // Contract (b): "a per-minute healthy series (live 29 Dec before 06:23)". Every start in it is ok.
        $series = $this->recorded('live_2026-12-29_every_minute_healthy.json');
        [, $end] = $this->windowOf('live_2026-12-29_every_minute_healthy.json');

        $samples = 0;
        for ($moment = $series[2]['at']->addMinute()->startOfMinute(); $moment <= $end; $moment = $moment->addMinute()) {
            $samples++;
            $answer = $this->atMinute($series, $moment);

            $this->assertSame('running', $answer['status'], 'at ' . $moment->format('H:i'));
            $this->assertSame('every_minute', $answer['rhythm']);
            $this->assertNull($answer['problem']);
            // Every recorded gap is between 54 and 66 s.
            $this->assertGreaterThanOrEqual(54, $answer['cadence_seconds']);
            $this->assertLessThanOrEqual(66, $answer['cadence_seconds']);
            $this->assertSame('The clock is running every minute.', $answer['message']);
        }

        $this->assertGreaterThanOrEqual(60, $samples);
    }

    public function test_after_the_last_healthy_start_of_the_real_per_minute_series_the_old_numbers_decide_when_it_turns_late_and_stopped(): void
    {
        // The last start of the series is 2026-12-29 06:23:03, the last ok one. Contract: "running <= 120 s, late <= 300 s, else stopped" for a clock of about a minute.
        $series = $this->recorded('live_2026-12-29_every_minute_healthy.json');
        $last = $series[count($series) - 1]['at'];
        $this->assertSame('2026-12-29 06:23:03', $last->format('Y-m-d H:i:s'));

        foreach ([120 => 'running', 121 => 'late', 300 => 'late', 301 => 'stopped'] as $seconds => $expected) {
            $answer = $this->atMinute($series, $last->addSeconds($seconds));

            $this->assertSame($expected, $answer['status'], "$seconds s after the last start");
            $this->assertNull($answer['problem'], 'the last ten minutes hold ok starts, so this is not a clock that starts and fails');
            $this->assertSame('every_minute', $answer['rhythm']);
        }
    }

    // ─── (c) the live 30 Dec series: started every minute, every run failed, heartbeat frozen ──────────────────────────────────────────

    public function test_the_real_failing_series_reads_stopped_and_failing_at_every_minute_with_the_heartbeat_frozen(): void
    {
        // Contract (c): "the live 30 Dec series: a start every minute, all failed, heartbeat frozen -> stopped + failing". The heartbeat is the one the live read found: 2026-12-29 06:23:04.
        $series = $this->recorded('live_2026-12-30_every_minute_failing.json');
        [$begin, $end] = $this->windowOf('live_2026-12-30_every_minute_failing.json');
        $frozen = CarbonImmutable::parse('2026-12-29 06:23:04', 'UTC');

        $samples = 0;
        for ($moment = $begin->addMinute(); $moment <= $end; $moment = $moment->addMinute()) {
            $samples++;
            $answer = $this->atMinute($series, $moment, $frozen);

            $this->assertSame('stopped', $answer['status'], 'at ' . $moment->format('H:i'));
            $this->assertSame('failing', $answer['problem'], 'at ' . $moment->format('H:i'));
            $this->assertSame('The clock starts every minute, but none of its latest runs worked, so nothing scheduled is being done. Ask the person who looks after the server to run the clock by hand and read the first message it prints.', $answer['message']);
            foreach ($answer['ticks'] as $tick) {
                $this->assertSame('failed', $tick['outcome']);
            }
        }
        $this->assertSame(60, $samples);

        // The one-hour picture at the end of the export: all 60 starts, oldest first.
        $last = $this->atMinute($series, $end, $frozen);
        $this->assertCount(60, $last['ticks']);
        $this->assertSame('2026-12-30T04:36:02Z', $last['ticks'][0]['at']);
        $this->assertSame('2026-12-30T05:35:04Z', $last['ticks'][59]['at']);
        $this->assertSame('2026-12-30T05:35:04Z', $last['ledger_last_start_at'], 'the newest start of the ledger, whatever its outcome');
        $this->assertSame('every_minute', $last['rhythm']);
        $this->assertGreaterThanOrEqual(54, $last['cadence_seconds']);
        $this->assertLessThanOrEqual(66, $last['cadence_seconds']);
    }

    public function test_starts_that_all_fail_with_no_heartbeat_row_at_all_are_the_same_problem(): void
    {
        // The contract speaks of a heartbeat that is "older than the allowed age"; a host that never wrote one is the oldest heartbeat there can be, and a ledger that shows starts is not "never".
        $series = $this->recorded('live_2026-12-30_every_minute_failing.json');
        $answer = $this->atMinute($series, CarbonImmutable::parse('2026-12-30 05:36:00', 'UTC'), null);

        $this->assertSame('stopped', $answer['status']);
        $this->assertSame('failing', $answer['problem']);
    }

    // ─── (d) a gap of 40 minutes in an every-minute series ─────────────────────────────────────────────────────────────────────────────

    public function test_a_gap_of_forty_minutes_in_an_every_minute_series_is_stopped_with_no_failure_to_blame(): void
    {
        // Contract (d): "a gap of 40 minutes in an every-minute series -> stopped". The starts before the gap were all ok, and none is within ten minutes of "now".
        $series = $this->recorded('live_2026-12-29_every_minute_healthy.json');
        $last = $series[count($series) - 1]['at'];
        $moment = $last->addMinutes(40);

        $answer = $this->atMinute($series, $moment);

        $this->assertSame('stopped', $answer['status']);
        $this->assertNull($answer['problem'], 'no start in the last ten minutes: the clock is not starting at all, which is not "starts but fails"');
        $this->assertSame('every_minute', $answer['rhythm'], 'the rhythm it kept before it stopped');
        $this->assertSame('The clock is not running. Scheduled workflows will not start until it is switched on again. Ask the person who looks after the server.', $answer['message']);
        // The one-hour picture still shows what worked in the hour before "now": the recorded starts of the last 60 minutes, all ok.
        $inTheLastHour = array_filter($series, static fn (array $start): bool => $start['at'] >= $moment->subMinutes(60));
        $this->assertGreaterThanOrEqual(19, count($inTheLastHour), 'about 20 minutes of the hour were before the gap');
        $this->assertCount(count($inTheLastHour), $answer['ticks']);
        foreach ($answer['ticks'] as $tick) {
            $this->assertSame('ok', $tick['outcome']);
        }
    }

    // ─── (e) and (f): nothing at all, and a heartbeat with no ledger ───────────────────────────────────────────────────────────────────

    public function test_no_ledger_and_no_heartbeat_is_never_and_every_new_key_is_still_there(): void
    {
        // Contract (e): "no ledger and no heartbeat -> never"; "null / empty when unknown".
        $answer = $this->assess(null, []);

        $this->assertSame([
            'status' => 'never', 'rhythm' => 'unknown', 'cadence_seconds' => null, 'problem' => null, 'ticks' => [], 'ledger_last_start_at' => null,
            'message' => 'The clock has never run on this system, so no scheduled workflow has started yet. Ask the person who looks after the server.',
        ], $answer);
    }

    #[DataProvider('oldRuleAges')]
    public function test_a_heartbeat_with_no_ledger_is_the_old_rule_exactly(int $seconds, string $expected): void
    {
        // Contract (f): "a host with a heartbeat and no ledger table -> the old rule": running <= 120 s, late <= 300 s, else stopped; rhythm unknown.
        $answer = $this->assess($this->now()->subSeconds($seconds), []);

        $this->assertSame($expected, $answer['status']);
        $this->assertSame('unknown', $answer['rhythm']);
        $this->assertNull($answer['cadence_seconds']);
        $this->assertNull($answer['problem']);
        $this->assertSame([], $answer['ticks']);
        $this->assertNull($answer['ledger_last_start_at']);
    }

    /** @return array<string, array{int, string}> */
    public static function oldRuleAges(): array
    {
        return [
            'just now' => [0, 'running'],
            'the 120th second is still running' => [120, 'running'],
            'the 121st second is late' => [121, 'late'],
            'the 300th second is still late' => [300, 'late'],
            'the 301st second is stopped' => [301, 'stopped'],
            'three hours' => [10800, 'stopped'],
        ];
    }

    public function test_a_heartbeat_written_a_few_seconds_in_the_future_counts_as_just_now(): void
    {
        // The old rule's `max(0, ...)`, kept: another server's clock can be a little ahead.
        $this->assertSame('running', $this->assess($this->now()->addSeconds(5), [])['status']);
    }

    public function test_a_ledger_that_shows_starts_but_no_heartbeat_is_never_called_never(): void
    {
        // "never: no heartbeat row and no ledger row at all". Here the ledger has ok starts: the clock was started, and no host has ever got far enough to write its heartbeat.
        $answer = $this->assess(null, $this->steady(5, 60, 30));

        $this->assertSame('stopped', $answer['status']);
        $this->assertNull($answer['problem'], 'the starts are ok, so nothing is "failing"');
    }

    // ─── the boundaries: the every-minute numbers, 120 s and 300 s ─────────────────────────────────────────────────────────────────────

    #[DataProvider('oldRuleAges')]
    public function test_a_clock_that_starts_every_minute_keeps_the_old_numbers(int $seconds, string $expected): void
    {
        // "cadence <= 90 or unknown: running <= 120 s, late <= 300 s, else stopped (today's numbers, kept)". Six ok starts a minute apart; the newest is the heartbeat, `$seconds` old.
        $answer = $this->assess($this->now()->subSeconds($seconds), $this->steady(6, 60, $seconds));

        $this->assertSame($expected, $answer['status']);
        $this->assertSame('every_minute', $answer['rhythm']);
        $this->assertSame(60, $answer['cadence_seconds']);
        $this->assertNull($answer['problem']);
    }

    // ─── the boundary between an every-minute clock and a slow one: 90 s ───────────────────────────────────────────────────────────────

    #[DataProvider('cadenceAroundNinety')]
    public function test_a_clock_is_slow_only_above_ninety_seconds_and_a_slow_one_gets_a_longer_allowance(int $gap, string $rhythm, string $statusAt121): void
    {
        // "every_minute (cadence <= 90 s) | slow (cadence > 90 s)". The heartbeat is 121 s old: late for an every-minute clock (> 120), running for a clock that starts every 91 s (<= 91 + 120).
        $answer = $this->assess($this->now()->subSeconds(121), $this->steady(6, $gap, 121));

        $this->assertSame($gap, $answer['cadence_seconds']);
        $this->assertSame($rhythm, $answer['rhythm']);
        $this->assertSame($statusAt121, $answer['status']);
    }

    /** @return array<string, array{int, string, string}> */
    public static function cadenceAroundNinety(): array
    {
        return [
            'a start every 89 s' => [89, 'every_minute', 'late'],
            'a start every 90 s is still every minute' => [90, 'every_minute', 'late'],
            'a start every 91 s is slow' => [91, 'slow', 'running'],
            'a start every 92 s is slow' => [92, 'slow', 'running'],
        ];
    }

    // ─── a slow clock: running up to one gap plus 120 s, late up to two gaps plus 120 s ────────────────────────────────────────────────

    #[DataProvider('slowAllowances')]
    public function test_a_slow_clock_may_be_one_gap_plus_the_grace_old_to_be_running_and_two_gaps_plus_the_grace_to_be_late(int $gap, int $age, string $expected): void
    {
        // "cadence > 90 (a slow clock): running <= cadence + 120 s, late <= 2 x cadence + 120 s, else stopped." Five ok starts `$gap` apart, the newest one the heartbeat, `$age` old.
        $answer = $this->assess($this->now()->subSeconds($age), $this->steady(5, $gap, $age));

        $this->assertSame($gap, $answer['cadence_seconds']);
        $this->assertSame('slow', $answer['rhythm']);
        $this->assertSame($expected, $answer['status']);
        $this->assertNull($answer['problem']);
    }

    /** @return array<string, array{int, int, string}> */
    public static function slowAllowances(): array
    {
        return [
            'a 30-minute clock, one gap and the grace exactly (1800 + 120)' => [1800, 1920, 'running'],
            'a 30-minute clock, one second more' => [1800, 1921, 'late'],
            'a 30-minute clock, two gaps and the grace exactly (3600 + 120)' => [1800, 3720, 'late'],
            'a 30-minute clock, one second more than that' => [1800, 3721, 'stopped'],
            'a 10-minute clock, one gap and the grace exactly (600 + 120)' => [600, 720, 'running'],
            'a 10-minute clock, one second more' => [600, 721, 'late'],
            'a 10-minute clock, two gaps and the grace exactly (1200 + 120)' => [600, 1320, 'late'],
            'a 10-minute clock, one second more than that' => [600, 1321, 'stopped'],
        ];
    }

    // ─── "failing": a start in the last 10 minutes, a heartbeat that is not fresh, and not one ok start ──────────────────────────────────

    #[DataProvider('failingWindow')]
    public function test_a_clock_that_started_within_ten_minutes_and_never_succeeded_is_failing_and_one_that_did_not_start_is_only_stopped(int $newestStartAge, ?string $problem): void
    {
        // "failing = the ledger shows at least one start in the last 10 minutes AND the heartbeat is older than the allowed age AND none of the ledger starts of the last 10 minutes has status ok".
        // Five failed starts a minute apart, the heartbeat two hours old (frozen).
        $answer = $this->assess($this->now()->subHours(2), $this->steady(5, 60, $newestStartAge, 'failed'));

        $this->assertSame($problem, $answer['problem']);
        $this->assertSame('stopped', $answer['status'], 'a heartbeat two hours old is stopped either way; "failing" only changes the reason');
        $this->assertSame(
            $problem === 'failing'
                ? 'The clock starts every minute, but none of its latest runs worked, so nothing scheduled is being done. Ask the person who looks after the server to run the clock by hand and read the first message it prints.'
                : 'The clock is not running. Scheduled workflows will not start until it is switched on again. Ask the person who looks after the server.',
            $answer['message'],
        );
    }

    /** @return array<string, array{int, ?string}> */
    public static function failingWindow(): array
    {
        return [
            'the newest start is only just now' => [0, 'failing'],
            'the newest start is exactly ten minutes old' => [600, 'failing'],
            'the newest start is ten minutes and a second old' => [601, null],
            'the newest start is an hour old' => [3600, null],
        ];
    }

    #[DataProvider('okStartAtTheEdgeOfTheWindow')]
    public function test_one_ok_start_in_the_last_ten_minutes_means_the_clock_is_not_failing(int $okStartAge, ?string $problem): void
    {
        // "...AND none of the ledger starts of the last 10 minutes has status ok". Two failed starts, and one ok start `$okStartAge` seconds old; the heartbeat is two hours old.
        $starts = [
            ['at' => $this->now()->subSeconds(5), 'status' => 'failed'],
            ['at' => $this->now()->subSeconds(65), 'status' => 'failed'],
            ['at' => $this->now()->subSeconds($okStartAge), 'status' => 'ok'],
        ];

        $this->assertSame($problem, $this->assess($this->now()->subHours(2), $starts)['problem']);
    }

    /** @return array<string, array{int, ?string}> */
    public static function okStartAtTheEdgeOfTheWindow(): array
    {
        return [
            'an ok start 100 s ago' => [100, null],
            'an ok start exactly ten minutes ago still counts' => [600, null],
            'an ok start ten minutes and a second ago no longer does' => [601, 'failing'],
        ];
    }

    #[DataProvider('failedStartsAndAHeartbeatAtTheEdge')]
    public function test_failed_starts_with_a_fresh_heartbeat_are_not_failing_because_the_clock_is_alive_and_says_so_itself(int $gap, int $heartbeatAge, string $status, ?string $problem): void
    {
        // A tick that has a problem in one of its steps still writes its heartbeat (with the error), and its run ends with exit code 1: the ledger says "failed" every minute and the
        // heartbeat is fresh. That clock is alive, so it is not "failing" in the contract's sense: "the heartbeat is older than the allowed age" is the second condition.
        // The allowed age is the one for "running": 120 s for a clock of about a minute, one gap and 120 s for a slow one.
        $answer = $this->assess($this->now()->subSeconds($heartbeatAge), $this->steady(5, $gap, 30, 'failed'));

        $this->assertSame($status, $answer['status']);
        $this->assertSame($problem, $answer['problem']);
    }

    /** @return array<string, array{int, int, string, ?string}> */
    public static function failedStartsAndAHeartbeatAtTheEdge(): array
    {
        return [
            'every minute, a heartbeat 120 s old is still fresh' => [60, 120, 'running', null],
            'every minute, a heartbeat 121 s old is not' => [60, 121, 'stopped', 'failing'],
            'every 30 minutes, a heartbeat 1920 s old is still fresh' => [1800, 1920, 'running', null],
            'every 30 minutes, a heartbeat 1921 s old is not' => [1800, 1921, 'stopped', 'failing'],
        ];
    }

    public function test_a_start_that_was_skipped_or_has_not_finished_is_not_ok_either(): void
    {
        // "none of the ledger starts of the last 10 minutes has status ok": a skip (the previous run had not finished) and an open row (still running, or it never reported) are not ok.
        $starts = [
            ['at' => $this->now()->subSeconds(10), 'status' => null],
            ['at' => $this->now()->subSeconds(70), 'status' => 'skipped'],
            ['at' => $this->now()->subSeconds(130), 'status' => 'skipped'],
        ];

        $this->assertSame('failing', $this->assess($this->now()->subHours(2), $starts)['problem']);
    }

    // ─── the rhythm: three starts, the newest 20 gaps, the median ──────────────────────────────────────────────────────────────────────

    public function test_a_rhythm_is_claimed_only_from_three_starts(): void
    {
        // "null with fewer than 3 starts". The same 30-minute gap: with two starts nothing is known and the old numbers decide (200 s old: late); with three it is a slow clock (running).
        $two = $this->assess($this->now()->subSeconds(200), $this->steady(2, 1800, 200));
        $three = $this->assess($this->now()->subSeconds(200), $this->steady(3, 1800, 200));

        $this->assertNull($two['cadence_seconds']);
        $this->assertSame('unknown', $two['rhythm']);
        $this->assertSame('late', $two['status']);
        $this->assertSame(1800, $three['cadence_seconds']);
        $this->assertSame('slow', $three['rhythm']);
        $this->assertSame('running', $three['status']);
    }

    public function test_the_cadence_is_the_median_of_the_gaps_the_average_of_the_two_middle_ones_when_there_is_an_even_number(): void
    {
        // Three starts, gaps of 60 and 100 s (newest first): the median of two gaps is their average, 80.
        $this->assertSame(80, $this->assess(null, $this->startsAtAges([0, 60, 160]))['cadence_seconds']);
        // Four starts, gaps 60, 100 and 70: the median of three is the middle one, 70.
        $this->assertSame(70, $this->assess(null, $this->startsAtAges([0, 60, 160, 230]))['cadence_seconds']);
        // A gap longer than the rest does not move a median: 60, 60, 60, 3000, 60 -> 60.
        $this->assertSame(60, $this->assess(null, $this->startsAtAges([0, 60, 120, 180, 3180, 3240]))['cadence_seconds']);
    }

    public function test_the_cadence_is_rounded_to_the_nearest_whole_second_from_the_starts_to_the_millisecond(): void
    {
        // "rounded to whole seconds": two gaps of 59.6 s (11:58:00.000, 11:58:59.600, 11:59:59.200) are 60, not 59.
        $starts = [
            ['at' => CarbonImmutable::parse('2026-12-30 11:58:00.000', 'UTC'), 'status' => 'ok'],
            ['at' => CarbonImmutable::parse('2026-12-30 11:58:59.600', 'UTC'), 'status' => 'ok'],
            ['at' => CarbonImmutable::parse('2026-12-30 11:59:59.200', 'UTC'), 'status' => 'ok'],
        ];

        $this->assertSame(60, $this->assess(null, $starts)['cadence_seconds']);

        // The ledger keeps milliseconds and the gap is worked out from them: two gaps of 58.2 s (11:58:00.900, 11:58:59.100, 11:59:57.300) are 58. Cut to whole seconds first they would be
        // 59 and 58 (11:58:00 to 11:58:59 to 11:59:57), whose median rounds to 59.
        $starts = [
            ['at' => CarbonImmutable::parse('2026-12-30 11:58:00.900', 'UTC'), 'status' => 'ok'],
            ['at' => CarbonImmutable::parse('2026-12-30 11:58:59.100', 'UTC'), 'status' => 'ok'],
            ['at' => CarbonImmutable::parse('2026-12-30 11:59:57.300', 'UTC'), 'status' => 'ok'],
        ];

        $this->assertSame(58, $this->assess(null, $starts)['cadence_seconds']);
    }

    public function test_only_the_newest_twenty_gaps_count(): void
    {
        // "at most the newest 20 gaps". Newest first: ten gaps of 600 s, then twenty of 60 s. The newest twenty are ten of 600 and ten of 60: their median is the average of the two middle
        // ones, (60 + 600) / 2 = 330. With 19 gaps it would be 600, with 21 it would be 60, with all thirty it would be 60.
        $ages = [0];
        for ($i = 0; $i < 10; $i++) {
            $ages[] = end($ages) + 600;
        }
        for ($i = 0; $i < 20; $i++) {
            $ages[] = end($ages) + 60;
        }

        $answer = $this->assess(null, $this->startsAtAges($ages));

        $this->assertSame(330, $answer['cadence_seconds']);
        $this->assertSame('slow', $answer['rhythm']);
    }

    public function test_the_median_of_the_newest_twenty_ignores_a_long_ago_change_of_rhythm(): void
    {
        // Newest first: eleven gaps of 600 s, then twenty of 60 s: the newest twenty hold eleven of 600, so the median is 600 (a clock that was every minute and now is every 10).
        $ages = [0];
        for ($i = 0; $i < 11; $i++) {
            $ages[] = end($ages) + 600;
        }
        for ($i = 0; $i < 20; $i++) {
            $ages[] = end($ages) + 60;
        }

        $this->assertSame(600, $this->assess(null, $this->startsAtAges($ages))['cadence_seconds']);
    }

    /**
     * Starts that are ok, at these ages in seconds before now.
     *
     * @param  list<int>  $ages
     * @return list<array{at: CarbonImmutable, status: string}>
     */
    private function startsAtAges(array $ages): array
    {
        return array_map(fn (int $age): array => ['at' => $this->now()->subSeconds($age), 'status' => 'ok'], $ages);
    }

    // ─── the ledger window: 24 hours, 120 rows ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_start_older_than_24_hours_is_not_in_the_ledger_the_rule_reads(): void
    {
        // "Read the newest 120 rows of the last 24 hours". 24 hours exactly is in; a second more is out.
        $in = $this->assess(null, [['at' => $this->now()->subSeconds(86400), 'status' => 'ok']]);
        $out = $this->assess(null, [['at' => $this->now()->subSeconds(86401), 'status' => 'ok']]);

        $this->assertSame($this->now()->subSeconds(86400)->format('Y-m-d\TH:i:s\Z'), $in['ledger_last_start_at']);
        $this->assertSame('stopped', $in['status'], 'a start and no heartbeat: not "never"');
        $this->assertNull($out['ledger_last_start_at']);
        $this->assertSame('never', $out['status'], 'a start from two days ago is no ledger at all');
    }

    public function test_only_the_newest_120_rows_are_read(): void
    {
        // 129 failed starts one second apart (ages 1 to 129 s) and, older than all of them, one ok start (age 130 s). The newest 120 hold failed starts only, so the ok one is not read and the
        // clock (heartbeat 500 s old, not fresh) is failing. Were the ok start read, the last ten minutes would hold an ok one and there would be no problem.
        $starts = $this->steady(129, 1, 1, 'failed');
        $starts[] = ['at' => $this->now()->subSeconds(130), 'status' => 'ok'];

        $this->assertSame('failing', $this->assess($this->now()->subSeconds(500), $starts)['problem']);
    }

    // ─── the one-hour picture ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_ticks_are_the_last_hour_oldest_first_each_with_its_outcome(): void
    {
        // "ticks: the starts of the last 60 minutes, oldest first ... outcome ok | failed | skipped | open". 60 minutes exactly is in, a second more is out; a row with no status is "open".
        $starts = [
            ['at' => $this->now()->subSeconds(3601), 'status' => 'ok'],
            ['at' => $this->now()->subSeconds(3600), 'status' => 'failed'],
            ['at' => $this->now()->subSeconds(1800), 'status' => 'skipped'],
            ['at' => $this->now()->subSeconds(600), 'status' => 'ok'],
            ['at' => $this->now()->subSeconds(5), 'status' => null],
        ];

        $answer = $this->assess($this->now()->subSeconds(600), $starts);

        $this->assertSame([
            ['at' => '2026-12-30T11:00:00Z', 'outcome' => 'failed'],
            ['at' => '2026-12-30T11:30:00Z', 'outcome' => 'skipped'],
            ['at' => '2026-12-30T11:50:00Z', 'outcome' => 'ok'],
            ['at' => '2026-12-30T11:59:55Z', 'outcome' => 'open'],
        ], $answer['ticks']);
        $this->assertSame('2026-12-30T11:59:55Z', $answer['ledger_last_start_at'], 'the newest start, any outcome');
    }

    public function test_the_ticks_never_hold_more_than_sixty_the_newest_sixty(): void
    {
        // A start every 30 s for an hour and a bit: 121 starts fall in the last hour. "at most 60": the newest 60, oldest first (ages 1770 s down to 0).
        $answer = $this->assess($this->now(), $this->steady(130, 30, 0));

        $this->assertCount(60, $answer['ticks']);
        $this->assertSame($this->now()->subSeconds(1770)->format('Y-m-d\TH:i:s\Z'), $answer['ticks'][0]['at']);
        $this->assertSame($this->now()->format('Y-m-d\TH:i:s\Z'), $answer['ticks'][59]['at']);
    }

    // ─── the words ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_state_has_its_sentence_from_the_contract_and_the_slow_one_names_the_minutes(): void
    {
        $now = $this->now();
        $minute = fn (int $age): array => $this->steady(6, 60, $age);

        // "running + every_minute"
        $this->assertSame('The clock is running every minute.', $this->assess($now->subSeconds(30), $minute(30))['message']);
        // "late"
        $this->assertSame('The clock is running late. Workflows may start a few minutes after their time.', $this->assess($now->subSeconds(200), $minute(200))['message']);
        // "stopped (no ledger starts)"
        $stopped = 'The clock is not running. Scheduled workflows will not start until it is switched on again. Ask the person who looks after the server.';
        $this->assertSame($stopped, $this->assess($now->subSeconds(900), [])['message']);
        // "never"
        $this->assertSame('The clock has never run on this system, so no scheduled workflow has started yet. Ask the person who looks after the server.', $this->assess(null, [])['message']);
        // A running clock whose rhythm is not known yet has no sentence in the contract: it keeps the one the screen has always shown.
        $this->assertSame('The clock is running.', $this->assess($now->subSeconds(30), [])['message']);

        // "{N} = round(cadence_seconds / 60)": 600 s is 10 minutes, 91 s is 2 (1.52), 151 s is 3 (2.52).
        foreach ([600 => 10, 91 => 2, 151 => 3, 1800 => 30] as $gap => $minutes) {
            $this->assertSame(
                "The clock is running, but only every {$minutes} minutes. Workflows and reminders can start up to {$minutes} minutes late. Ask the person who looks after the server to run it every minute.",
                $this->assess($now->subSeconds(30), $this->steady(6, $gap, 30))['message'],
                "a start every {$gap} s",
            );
        }
    }

    public function test_the_failing_sentence_names_the_rhythm_of_a_slow_clock_and_is_the_contracts_own_for_every_other(): void
    {
        $contract = 'The clock starts every minute, but none of its latest runs worked, so nothing scheduled is being done. Ask the person who looks after the server to run the clock by hand and read the first message it prints.';
        $frozen = $this->now()->subHours(2);

        // A clock that starts every minute, and one whose rhythm is not known yet (a single failed start): the contract's sentence, word for word.
        $this->assertSame($contract, $this->assess($frozen, $this->steady(6, 60, 5, 'failed'))['message']);
        $answer = $this->assess($frozen, $this->steady(1, 60, 5, 'failed'));
        $this->assertSame('unknown', $answer['rhythm']);
        $this->assertSame($contract, $answer['message']);

        // A slow clock that starts and fails says how often it starts: "{N} = round(cadence_seconds / 60)", so 1800 s is 30, 600 s is 10, 91 s is 2 and 151 s is 3.
        foreach ([1800 => 30, 600 => 10, 91 => 2, 151 => 3] as $gap => $minutes) {
            $answer = $this->assess($frozen, $this->steady(5, $gap, 5, 'failed'));

            $this->assertSame('slow', $answer['rhythm'], "a start every {$gap} s");
            $this->assertSame('failing', $answer['problem'], "a start every {$gap} s");
            $this->assertSame(
                "The clock starts every {$minutes} minutes, but none of its latest runs worked, so nothing scheduled is being done. Ask the person who looks after the server to run the clock by hand and read the first message it prints.",
                $answer['message'],
                "a start every {$gap} s",
            );
        }
    }

    public function test_no_sentence_uses_a_word_the_screens_do_not_say(): void
    {
        // The week's contract: "No system words on a screen (tenant, payload, webhook, cron, heartbeat)". The words "ledger" and "tick" are system words too.
        $now = $this->now();
        $answers = [
            $this->assess(null, []),
            $this->assess($now->subSeconds(30), $this->steady(6, 60, 30)),
            $this->assess($now->subSeconds(30), $this->steady(6, 1800, 30)),
            $this->assess($now->subSeconds(30), []),
            $this->assess($now->subSeconds(200), $this->steady(6, 60, 200)),
            $this->assess($now->subSeconds(900), $this->steady(6, 60, 900)),
            $this->assess($now->subHours(2), $this->steady(6, 60, 5, 'failed')),
            $this->assess($now->subHours(2), $this->steady(6, 1800, 5, 'failed')),
        ];

        $this->assertCount(8, array_unique(array_column($answers, 'message')), 'six states, the running clock with no rhythm yet, and the failing one of a slow clock: eight different sentences');
        foreach ($answers as $answer) {
            $this->assertDoesNotMatchRegularExpression('/tenant|payload|webhook|cron|heartbeat|ledger|tick/i', $answer['message']);
        }
    }

    // ─── what the rule accepts ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_starts_may_come_in_any_order_and_as_text_or_as_dates(): void
    {
        // The ledger hands over dates; a replay may hand over text. The order is not the caller's business.
        $starts = [
            ['at' => '2026-12-30T11:59:00Z', 'status' => 'ok'],
            ['at' => CarbonImmutable::parse('2026-12-30 11:57:00', 'UTC'), 'status' => 'ok'],
            ['at' => '2026-12-30 11:58:00.000', 'status' => 'ok'],
        ];

        $answer = $this->assess(CarbonImmutable::parse('2026-12-30 11:59:01', 'UTC'), $starts);

        $this->assertSame(60, $answer['cadence_seconds']);
        $this->assertSame('every_minute', $answer['rhythm']);
        $this->assertSame('2026-12-30T11:59:00Z', $answer['ledger_last_start_at']);
        $this->assertSame(['2026-12-30T11:57:00Z', '2026-12-30T11:58:00Z', '2026-12-30T11:59:00Z'], array_column($answer['ticks'], 'at'));
    }

    public function test_a_ledger_of_a_few_starts_far_apart_claims_no_rhythm_so_a_clock_that_died_does_not_read_running_for_hours(): void
    {
        // Three runs only in 24 hours (10 s, 70 s and 20 hours ago: someone ran the clock by hand), then the clock dies. Without a cap the median gap is about ten hours, the rhythm is
        // "slow" and the clock reads "running" for ten hours after its last heartbeat (found by the cold review of 30 Dec).
        $starts = [
            ['at' => $this->now()->subSeconds(10), 'status' => 'ok'],
            ['at' => $this->now()->subSeconds(70), 'status' => 'ok'],
            ['at' => $this->now()->subHours(20), 'status' => 'ok'],
        ];
        $heartbeat = $this->now()->subSeconds(9);

        $fresh = ClockHealth::assess($heartbeat, $starts, $this->now());
        $this->assertNull($fresh['cadence_seconds'], 'starts about ten hours apart are not a rhythm');
        $this->assertSame('unknown', $fresh['rhythm']);
        $this->assertSame('running', $fresh['status'], 'a heartbeat nine seconds old is a clock that is running');

        $this->assertSame('stopped', ClockHealth::assess($heartbeat, $starts, $this->now()->addMinutes(90))['status'], 'and ninety minutes later, with no new start, it has stopped');
        $this->assertSame('late', ClockHealth::assess($heartbeat, $starts, $this->now()->addSeconds(200))['status'], 'the old rule\'s numbers apply: late after 2 minutes');
    }

    public function test_a_rhythm_of_exactly_an_hour_is_still_a_rhythm_and_a_second_more_is_not(): void
    {
        $hourly = $this->steady(6, 3600, 10);
        $this->assertSame(3600, ClockHealth::assess($this->now()->subSeconds(10), $hourly, $this->now())['cadence_seconds']);
        $this->assertSame('slow', ClockHealth::assess($this->now()->subSeconds(10), $hourly, $this->now())['rhythm']);
        $this->assertNull(ClockHealth::assess($this->now()->subSeconds(10), $this->steady(6, 3601, 10), $this->now())['cadence_seconds']);
    }

    public function test_every_number_comes_from_the_configuration_each_from_its_own_key(): void
    {
        // The shipped numbers are the contract's, but they are settings, and two of them are both 120 (the every-minute "running" age and the slow clock's grace). A rule that read the
        // wrong one of the two would give the same answers with the shipped numbers, so this run gives every key a different value and checks each is used for its own purpose.
        $custom = ['running_seconds' => 100, 'late_seconds' => 250, 'slow_cadence_over_seconds' => 200, 'slow_cadence_max_seconds' => 1000, 'grace_seconds' => 150, 'failing_window_minutes' => 20, 'minimum_starts' => 4, 'max_gaps' => 20, 'ticks_window_minutes' => 120];
        $assess = fn (?CarbonImmutable $heartbeat, array $starts): array => ClockHealth::assess($heartbeat, $starts, $this->now(), $custom);

        // A clock of about a minute: running up to 100 s, late up to 250 s.
        foreach ([100 => 'running', 101 => 'late', 250 => 'late', 251 => 'stopped'] as $age => $expected) {
            $this->assertSame($expected, $assess($this->now()->subSeconds($age), $this->steady(6, 60, $age))['status'], "every minute, $age s");
        }
        // 200 s apart is NOT slow with a limit of 200 (not above it); 201 s is. A slow clock: running up to the gap plus 150, late up to two gaps plus 150.
        $this->assertSame('every_minute', $assess(null, $this->steady(6, 200, 5))['rhythm']);
        $this->assertSame('slow', $assess(null, $this->steady(6, 201, 5))['rhythm']);
        foreach ([351 => 'running', 352 => 'late', 552 => 'late', 553 => 'stopped'] as $age => $expected) {
            $this->assertSame($expected, $assess($this->now()->subSeconds($age), $this->steady(6, 201, $age))['status'], "every 201 s, $age s");
        }
        // Starts 1,000 s apart are still a rhythm here (the cap), 1,001 s apart are not: no rhythm is claimed and the old rule judges the heartbeat.
        $this->assertSame(1000, $assess(null, $this->steady(6, 1000, 5))['cadence_seconds']);
        $this->assertSame('slow', $assess(null, $this->steady(6, 1000, 5))['rhythm']);
        $this->assertNull($assess(null, $this->steady(6, 1001, 5))['cadence_seconds']);
        $this->assertSame('unknown', $assess(null, $this->steady(6, 1001, 5))['rhythm']);
        // A rhythm needs 4 starts here, not 3.
        $this->assertNull($assess(null, $this->steady(3, 60, 5))['cadence_seconds']);
        $this->assertSame(60, $assess(null, $this->steady(4, 60, 5))['cadence_seconds']);
        // Failing looks 20 minutes back here: a failed start 20 minutes old counts, 20 minutes and a second old does not.
        $this->assertSame('failing', $assess($this->now()->subHours(3), [['at' => $this->now()->subSeconds(1200), 'status' => 'failed']])['problem']);
        $this->assertNull($assess($this->now()->subHours(3), [['at' => $this->now()->subSeconds(1201), 'status' => 'failed']])['problem']);
        // The "one-hour" picture reaches back two hours here: a start 7200 s old is in it, one 7201 s old is not.
        $ticks = $assess(null, [['at' => $this->now()->subSeconds(7200), 'status' => 'ok'], ['at' => $this->now()->subSeconds(7201), 'status' => 'ok']])['ticks'];
        $this->assertSame([$this->now()->subSeconds(7200)->format('Y-m-d\TH:i:s\Z')], array_column($ticks, 'at'));
    }

    public function test_a_number_missing_from_the_configuration_falls_back_to_the_default_and_text_numbers_are_numbers(): void
    {
        // An old cached configuration on a server has no new keys. 90 as text and a missing 10-minute window must still give the contract's answers.
        $limits = ClockHealth::limits(['running_seconds' => '120', 'slow_cadence_over_seconds' => 'not a number']);

        $this->assertSame(120, $limits['running_seconds']);
        $this->assertSame(90, $limits['slow_cadence_over_seconds']);
        $this->assertSame(10, $limits['failing_window_minutes']);
    }
}
