<?php

namespace App\Domain\Automation\Engine;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What the clock strip says about the clock: ONE rule, written once, with no database, no framework and no clock of its own in it (the caller says what time it is).
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The strip used to look at one number: seconds since the newest heartbeat (running up to 120, late up to 300, otherwise stopped). Measured on 30 Dec 2026
 * (Docs/week-2026-12-28/PROGRESS-S4.md E2, E19 to E21) that is wrong twice. A clock that is meant to start every 30 minutes (the live ledger of 16 Dec is an exact 30-minute series)
 * read "stopped" for 25 minutes of every half hour. And a clock that STARTS every minute but fails at once (live since 29 Dec 06:24 UTC: a row in the run ledger every minute, every
 * one a failure after about 10 ms, the heartbeat frozen) said only "stopped", with nothing about why. Each source alone can lie, so the rule reads both:
 *
 *   the heartbeat   one row per host, written at the END of a tick that got far enough to write it (Heartbeat::record). The newest `last_tick_at` wins.
 *   the ledger      the starts of `automations:tick` in `g2g_platform_task_runs`, written by the framework when `schedule:run` starts and ends the task (ClockLedger reads them).
 *
 * The contract is Docs/week-2026-12-28/S4-CLOCK-CONTRACT.md. Everything it adds is ADDITIVE: `status` keeps its four words and its meaning for a screen that has not been updated.
 *
 * ── THE RULE ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   starts     the ledger rows of the last 24 hours, at most the newest 120, any outcome (a row that was skipped is a start the clock made; it did no work).
 *   cadence    the median of the newest 20 gaps between starts, in whole seconds; null with fewer than 3 starts (a rhythm is not claimed from one or two points) and null when the
 *              median is more than an hour (`slow_cadence_max_seconds`: starts that far apart are a clock that was off, not a rhythm).
 *   rhythm     every_minute (cadence of 90 s or less) | slow (more than 90 s, up to an hour) | unknown (no cadence).
 *   status     by the age of the newest heartbeat on the server's own clock: every_minute and unknown: running up to 120 s, late up to 300 s, otherwise stopped (the old numbers).
 *              slow: running up to one gap plus 120 s, late up to two gaps plus 120 s, otherwise stopped, so a 30-minute clock reads "running" for as long as it keeps its rhythm.
 *              never: no heartbeat and no start at all. A heartbeat with no ledger at all is simply the old rule.
 *   problem    `failing` = at least one start in the last 10 minutes, AND the heartbeat is not fresh (older than the `running` age above, or there is none), AND not one start of
 *              the last 10 minutes is ok: the clock is started, and nothing gets done. A start that failed, was skipped or has not finished is "not ok". `failing` forces `stopped`.
 *   ticks      the starts of the last 60 minutes, oldest first, at most 60, each with its outcome: the one-hour picture.
 *
 * The 10-minute window is what keeps a hiccup from being called a failure: one run that fails among ok runs never makes a clock "failing", only ten minutes without a single ok one do.
 * A slow clock has at most one start in such a window, so the picture is thinner for it; that is the contract's number and it is kept.
 *
 * ── THE WORDS ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The server writes the sentence (the front end only draws it) in plain words, each saying who can fix it. No system word appears in one (the contract bans tenant, payload,
 * webhook, cron, heartbeat, and the tests also keep out ledger and tick). One state has no sentence in the contract, a running clock whose rhythm is not known yet: it keeps the
 * sentence the screen has always shown. The "starts but none of its latest runs worked" sentence names the rhythm of a SLOW clock ("starts every 30 minutes, but ..."); for a clock that starts every
 * minute, or whose rhythm is not known yet, it is the contract's sentence word for word.
 */
final class ClockHealth
{
    /** The ledger is read this many hours back, and at most this many rows (the index is task_key, started_at). The rule applies both limits itself, so handing it more changes nothing. */
    public const LEDGER_HOURS = 24;

    public const LEDGER_ROWS = 120;

    /** The one-hour picture never holds more than this many starts (the newest ones, if there are more). */
    public const TICKS_MAX = 60;

    /**
     * The numbers of config('automation.health'), repeated here so the rule needs no framework (a screen reading an old cached configuration still gets an answer) and so a
     * test can check the two copies agree. A key the caller leaves out takes its value from here.
     */
    public const LIMITS = [
        'running_seconds' => 120,
        'late_seconds' => 300,
        'slow_cadence_over_seconds' => 90,
        'slow_cadence_max_seconds' => 3600,
        'grace_seconds' => 120,
        'failing_window_minutes' => 10,
        'minimum_starts' => 3,
        'max_gaps' => 20,
        'ticks_window_minutes' => 60,
    ];

    /**
     * @param  array<string, mixed>  $configured  config('automation.health'), or any part of it
     * @return array<string, int>
     */
    public static function limits(array $configured = []): array
    {
        $limits = [];
        foreach (self::LIMITS as $key => $default) {
            $value = $configured[$key] ?? $default;
            $limits[$key] = is_numeric($value) ? (int) $value : $default;
        }

        return $limits;
    }

    /**
     * @param  ?CarbonInterface  $heartbeatAt  the newest `last_tick_at` of any host, or null when there is no heartbeat row
     * @param  list<array{at: CarbonInterface|string, status: ?string}>  $starts  the ledger rows of the clock's own command, in any order; `status` is ok | failed | skipped | null (not finished)
     * @param  CarbonInterface  $now  the server's own clock
     * @param  array<string, mixed>  $configured  config('automation.health'); a key that is missing takes its default from LIMITS
     * @return array{status: string, rhythm: string, cadence_seconds: ?int, problem: ?string, ticks: list<array{at: string, outcome: string}>, ledger_last_start_at: ?string, message: string}
     */
    public static function assess(?CarbonInterface $heartbeatAt, array $starts, CarbonInterface $now, array $configured = []): array
    {
        $limit = self::limits($configured);
        $seen = self::seen($starts, $now);

        $cadence = self::cadence($seen, $limit);
        $slow = $cadence !== null && $cadence > $limit['slow_cadence_over_seconds'];
        $rhythm = $cadence === null ? 'unknown' : ($slow ? 'slow' : 'every_minute');

        // How old the newest heartbeat may be. A slow clock is allowed one gap (running) or two gaps (late) plus a grace; every other clock keeps the old numbers.
        $runningUntil = $slow ? $cadence + $limit['grace_seconds'] : $limit['running_seconds'];
        $lateUntil = $slow ? 2 * $cadence + $limit['grace_seconds'] : $limit['late_seconds'];
        $age = $heartbeatAt === null ? null : max(0, $now->getTimestamp() - $heartbeatAt->getTimestamp());

        $status = match (true) {
            $heartbeatAt === null && $seen === [] => 'never',
            // The ledger has starts but no host has ever written a heartbeat: the clock is started and has never got far enough to say so.
            $age === null => 'stopped',
            $age <= $runningUntil => 'running',
            $age <= $lateUntil => 'late',
            default => 'stopped',
        };

        // Failing: started, and not one start of the last few minutes was ok, and the heartbeat is no longer fresh.
        $windowStart = $now->getTimestamp() - $limit['failing_window_minutes'] * 60;
        $recent = array_values(array_filter($seen, static fn (array $start): bool => $start['at']->getTimestamp() >= $windowStart));
        $anyOk = array_filter($recent, static fn (array $start): bool => $start['status'] === 'ok') !== [];
        $notFresh = $age === null || $age > $runningUntil;
        $problem = $recent !== [] && $notFresh && ! $anyOk ? 'failing' : null;
        if ($problem !== null) {
            $status = 'stopped';
        }

        return [
            'status' => $status,
            'rhythm' => $rhythm,
            'cadence_seconds' => $cadence,
            'problem' => $problem,
            'ticks' => self::ticks($seen, $now, $limit),
            'ledger_last_start_at' => $seen === [] ? null : self::iso($seen[0]['at']),
            'message' => self::message($status, $rhythm, $problem, $cadence),
        ];
    }

    /**
     * The starts the rule looks at, newest first: the last 24 hours, at most 120 rows.
     *
     * @param  list<array{at: CarbonInterface|string, status: ?string}>  $starts
     * @return list<array{at: CarbonImmutable, status: ?string}>
     */
    private static function seen(array $starts, CarbonInterface $now): array
    {
        $oldest = $now->getTimestamp() - self::LEDGER_HOURS * 3600;
        $rows = [];
        foreach ($starts as $start) {
            $at = $start['at'] instanceof CarbonInterface ? CarbonImmutable::instance($start['at']) : CarbonImmutable::parse((string) $start['at'], 'UTC');
            if ($at->getTimestamp() >= $oldest) {
                $rows[] = ['at' => $at, 'status' => isset($start['status']) ? (string) $start['status'] : null];
            }
        }
        usort($rows, static fn (array $a, array $b): int => self::ms($b['at']) <=> self::ms($a['at']));

        return array_slice($rows, 0, self::LEDGER_ROWS);
    }

    /**
     * The median gap between the newest starts, in whole seconds; null while there are too few starts to claim a rhythm.
     *
     * @param  list<array{at: CarbonImmutable, status: ?string}>  $seen  newest first
     * @param  array<string, int>  $limit
     */
    private static function cadence(array $seen, array $limit): ?int
    {
        if (count($seen) < $limit['minimum_starts']) {
            return null;
        }

        $points = array_slice($seen, 0, $limit['max_gaps'] + 1);
        $gaps = [];
        for ($i = 0; $i + 1 < count($points); $i++) {
            $gaps[] = self::ms($points[$i]['at']) - self::ms($points[$i + 1]['at']);
        }
        if ($gaps === []) {
            return null;
        }

        sort($gaps);
        $n = count($gaps);
        $median = $n % 2 === 1 ? $gaps[intdiv($n, 2)] : ($gaps[intdiv($n, 2) - 1] + $gaps[intdiv($n, 2)]) / 2;
        $seconds = (int) round($median / 1000);

        // Starts further apart than this are not a rhythm, they are a clock that was off: three manual runs in a day would otherwise "prove" a ten-hour rhythm, and a clock that then
        // died would read "running" for hours. No rhythm is claimed, and the old rule (2 and 5 minutes) judges the heartbeat.
        return $seconds > $limit['slow_cadence_max_seconds'] ? null : $seconds;
    }

    /**
     * @param  list<array{at: CarbonImmutable, status: ?string}>  $seen  newest first
     * @param  array<string, int>  $limit
     * @return list<array{at: string, outcome: string}>
     */
    private static function ticks(array $seen, CarbonInterface $now, array $limit): array
    {
        $from = $now->getTimestamp() - $limit['ticks_window_minutes'] * 60;
        $inWindow = array_values(array_filter($seen, static fn (array $start): bool => $start['at']->getTimestamp() >= $from));

        return array_map(
            static fn (array $start): array => ['at' => self::iso($start['at']), 'outcome' => match ($start['status']) {
                'ok' => 'ok', 'failed' => 'failed', 'skipped' => 'skipped', default => 'open',
            }],
            array_reverse(array_slice($inWindow, 0, self::TICKS_MAX)),
        );
    }

    private static function message(string $status, string $rhythm, ?string $problem, ?int $cadence): string
    {
        // {N} = round(cadence_seconds / 60): the minutes between two starts of a slow clock.
        $minutes = max(1, (int) round((int) $cadence / 60));

        if ($problem === 'failing') {
            // The contract's sentence says "every minute", which is true of a clock that starts every minute and of one whose rhythm is not known yet. A slow clock that fails says its own rhythm.
            $often = $rhythm === 'slow' ? "every {$minutes} minutes" : 'every minute';

            return "The clock starts {$often}, but none of its latest runs worked, so nothing scheduled is being done. Ask the person who looks after the server to run the clock by hand and read the first message it prints.";
        }

        if ($status === 'running' && $rhythm === 'slow') {
            return "The clock is running, but only every {$minutes} minutes. Workflows and reminders can start up to {$minutes} minutes late. Ask the person who looks after the server to run it every minute.";
        }

        return match ($status) {
            'running' => $rhythm === 'every_minute' ? 'The clock is running every minute.' : 'The clock is running.',
            'late' => 'The clock is running late. Workflows may start a few minutes after their time.',
            'stopped' => 'The clock is not running. Scheduled workflows will not start until it is switched on again. Ask the person who looks after the server.',
            default => 'The clock has never run on this system, so no scheduled workflow has started yet. Ask the person who looks after the server.',
        };
    }

    /** Milliseconds since the epoch: the ledger keeps its starts to the millisecond, and a gap of 59.9 s must not become 59 or 60 before it is averaged. */
    private static function ms(CarbonInterface $at): int
    {
        return $at->getTimestamp() * 1000 + (int) $at->format('v');
    }

    private static function iso(CarbonInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
