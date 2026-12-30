<?php
/**
 * REPLAY OF THE CLOCK STRIP OVER THREE REAL SERIES (S4, 30 Dec 2026). Plain PHP: no database, no network, nothing is written.
 *
 *   php Docs/week-2026-12-28/evidence-s4/tools/clock_replay.php > Docs/week-2026-12-28/evidence-s4/clock-replay-2026-12-30.txt
 *
 * It loads Composer's autoloader (for Carbon and the rule), the numbers from config/automation.php, and the three recorded series in tests/Fixtures/automation/clock (exported
 * read-only from the live run ledger on 30 Dec 2026). For every minute of each series' window it asks two questions of the same moment:
 *
 *   OLD rule  what the strip said until 30 Dec: seconds since the newest heartbeat, running up to 120, late up to 300, otherwise stopped; never when there is no heartbeat.
 *   NEW rule  App\Domain\Automation\Engine\ClockHealth, the contract (Docs/week-2026-12-28/S4-CLOCK-CONTRACT.md), fed what the screen would have been fed at that minute: the ledger
 *             starts that had happened by then and the heartbeat.
 *
 * and prints how many minutes each rule spent in each state.
 */

use App\Domain\Automation\Engine\ClockHealth;
use Carbon\CarbonImmutable;

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';

$limits = (array) (require $root . '/config/automation.php')['health'];
$dir = $root . '/tests/Fixtures/automation/clock/';

/** What the strip used to say. */
function oldRule(?CarbonImmutable $heartbeat, CarbonImmutable $now, array $limits): string
{
    if ($heartbeat === null) {
        return 'never';
    }
    $seconds = max(0, $now->getTimestamp() - $heartbeat->getTimestamp());

    return $seconds <= $limits['running_seconds'] ? 'running' : ($seconds <= $limits['late_seconds'] ? 'late' : 'stopped');
}

/** @return array{what: string, window: array{0: CarbonImmutable, 1: CarbonImmutable}, series: list<array{at: CarbonImmutable, status: string}>} the series oldest first */
function load(string $file): array
{
    $json = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

    return [
        'what' => $json['what'],
        'window' => [CarbonImmutable::parse($json['window_utc'][0], 'UTC'), CarbonImmutable::parse($json['window_utc'][1], 'UTC')],
        'series' => array_map(static fn (array $t): array => ['at' => CarbonImmutable::parse($t['at']), 'status' => $t['status']], $json['ticks']),
    ];
}

/** The heartbeat the replay assumes at a moment: the start of the newest ok start at or before it, unless the real one is known. */
function heartbeatAt(array $series, CarbonImmutable $moment, ?CarbonImmutable $known): ?CarbonImmutable
{
    if ($known !== null) {
        return $known;
    }
    $found = null;
    foreach ($series as $start) {
        if ($start['at'] <= $moment && $start['status'] === 'ok') {
            $found = $start['at'];
        }
    }

    return $found;
}

/**
 * Every minute from the minute after $from to $to (the state at the END of each minute), what both rules say.
 *
 * @return list<array{at: CarbonImmutable, age: ?int, old: string, new: array<string, mixed>}>
 */
function replay(array $series, CarbonImmutable $from, CarbonImmutable $to, ?CarbonImmutable $known, array $limits): array
{
    $rows = [];
    for ($moment = $from->addMinute(); $moment <= $to; $moment = $moment->addMinute()) {
        $soFar = array_values(array_filter($series, static fn (array $s): bool => $s['at'] <= $moment));
        $heartbeat = heartbeatAt($series, $moment, $known);
        $rows[] = [
            'at' => $moment,
            'age' => $heartbeat === null ? null : max(0, $moment->getTimestamp() - $heartbeat->getTimestamp()),
            'old' => oldRule($heartbeat, $moment, $limits),
            'new' => ClockHealth::assess($heartbeat, $soFar, $moment, $limits),
        ];
    }

    return $rows;
}

/** @param list<array<string, mixed>> $rows */
function tally(array $rows, callable $of): array
{
    $count = [];
    foreach ($rows as $row) {
        $key = $of($row);
        $count[$key] = ($count[$key] ?? 0) + 1;
    }
    ksort($count);

    return $count;
}

function words(array $count, array $order): string
{
    $parts = [];
    foreach ($order as $key) {
        $parts[] = $key . ' ' . ($count[$key] ?? 0);
    }
    foreach (array_diff(array_keys($count), $order) as $key) {
        $parts[] = $key . ' ' . $count[$key];
    }

    return implode(', ', $parts);
}

function span(int $seconds): string
{
    return match (true) {
        $seconds < 120 => $seconds . ' s',
        $seconds < 7200 => intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' s',
        default => intdiv($seconds, 3600) . ' h ' . intdiv($seconds % 3600, 60) . ' min',
    };
}

$STATES = ['running', 'late', 'stopped'];
$OLD_WORDS = [
    'running' => 'The clock is running.',
    'late' => 'The clock is running late. Workflows may start a few minutes after their time.',
    'stopped' => 'The clock is not running. Scheduled workflows will not start until it is switched on again. Ask the person who looks after the server.',
    'never' => 'The clock has never run on this system, so no scheduled workflow has started yet. Ask the person who looks after the server.',
];

echo "CLOCK REPLAY, 30 Dec 2026 (S4, helper H1). Read-only: no database, no network, nothing written.\n";
echo "Tool: Docs/week-2026-12-28/evidence-s4/tools/clock_replay.php   Rule: app/Domain/Automation/Engine/ClockHealth.php   Contract: Docs/week-2026-12-28/S4-CLOCK-CONTRACT.md\n\n";
echo "THE TWO RULES\n";
echo "  old rule: seconds since the newest heartbeat. running up to {$limits['running_seconds']} s, late up to {$limits['late_seconds']} s, otherwise stopped (never: no heartbeat).\n";
echo "  new rule: the same numbers for a clock that starts about every minute (median gap {$limits['slow_cadence_over_seconds']} s or less, or not yet known). For a SLOW clock (median gap above {$limits['slow_cadence_over_seconds']} s):\n";
echo "            running up to one gap + {$limits['grace_seconds']} s, late up to two gaps + {$limits['grace_seconds']} s. 'failing' = a start in the last {$limits['failing_window_minutes']} minutes, none of them ok, and the heartbeat not fresh: it forces stopped.\n";
echo "            The rhythm is the median of the newest {$limits['max_gaps']} gaps between ledger starts, and is not claimed from fewer than {$limits['minimum_starts']} starts.\n\n";

// Everything below the summary is collected first, so the summary (which needs all the numbers) can be printed above it.
ob_start();

echo "ASSUMPTIONS (read these before the numbers)\n";
echo "  1. The recorded series are the starts in the run ledger (g2g_platform_task_runs, task automations:tick); the heartbeat history is not in them. At each minute the heartbeat is taken to be the\n";
echo "     START of the newest ok start at or before that minute: every ok run writes the heartbeat. (The real heartbeat is written about one second after the ledger start, so the old rule below\n";
echo "     is, if anything, one second kinder to itself than it was in life.)\n";
echo "  2. The 30 Dec series has no ok start at all in its window. Its heartbeat is the real one the live read found, frozen at 2026-12-29 06:23:04 (PROGRESS-S4 E20), for every minute.\n";
echo "  3. One sample per minute, taken at the END of the minute: from the first minute after the window opens to the minute it closes. Seconds in a start time are real (the series keep them).\n";
echo "  4. At each minute the new rule is given only the ledger starts that had happened by then (the newest 120 of the last 24 hours, as the screen reads them), never the future.\n";
echo "  5. A minute is a 'cold start' minute while the ledger holds fewer than {$limits['minimum_starts']} starts: no rhythm can be claimed, so both rules use the old numbers there. It matters only for a clock that is new,\n";
echo "     so the headline numbers are given for the minutes AFTER the cold start, and the cold start is listed on its own.\n";
echo "  6. The numbers are the ones config/automation.php ships today.\n\n";

$cases = [
    ['live_2026-12-16_every_30_minutes_healthy.json', null, 'a start every 30 minutes, every run ok'],
    ['live_2026-12-29_every_minute_healthy.json', null, 'a start every minute, every run ok'],
    ['live_2026-12-30_every_minute_failing.json', CarbonImmutable::parse('2026-12-29 06:23:04', 'UTC'), 'a start every minute, every run failed, heartbeat frozen at 2026-12-29 06:23:04'],
];
$summary = [];

foreach ($cases as $n => [$file, $known, $short]) {
    $data = load($dir . $file);
    [$from, $to] = $data['window'];
    $series = $data['series'];
    $rows = replay($series, $from, $to, $known, $limits);
    $settledFrom = $series[$limits['minimum_starts'] - 1]['at']->addMinute()->startOfMinute();
    $settled = array_values(array_filter($rows, static fn (array $r): bool => $r['at'] >= $settledFrom));
    $cold = array_values(array_filter($rows, static fn (array $r): bool => $r['at'] < $settledFrom));

    echo str_repeat('=', 150) . "\n";
    echo 'SERIES ' . ($n + 1) . ': ' . $file . "\n";
    echo '  ' . $data['what'] . "\n";
    echo '  ' . count($series) . ' ledger starts, window ' . $from->format('Y-m-d H:i:s') . ' to ' . $to->format('Y-m-d H:i:s') . ' UTC, ' . count($rows) . ' one-minute samples'
        . ($known !== null ? ', heartbeat frozen at ' . $known->format('Y-m-d H:i:s') : '') . "\n";
    echo '  outcomes of the starts: ' . words(array_count_values(array_column($series, 'status')), ['ok', 'failed']) . "\n\n";

    foreach ([['EVERY MINUTE OF THE WINDOW', $rows, false], ['AFTER THE COLD START (from ' . $settledFrom->format('Y-m-d H:i:s') . ', when the rule has ' . $limits['minimum_starts'] . ' starts to measure a rhythm)', $settled, true]] as [$title, $part, $afterColdStart]) {
        if ($part === []) {
            continue;
        }
        $total = count($part);
        $old = tally($part, static fn (array $r): string => $r['old']);
        $new = tally($part, static fn (array $r): string => $r['new']['status']);
        $rhythm = tally($part, static fn (array $r): string => $r['new']['rhythm']);
        $problem = tally($part, static fn (array $r): string => $r['new']['problem'] ?? 'none');
        echo "  {$title}: {$total} minutes\n";
        echo '    old rule: ' . words($old, $STATES) . "   (of {$total})\n";
        echo '    new rule: ' . words($new, $STATES) . "   (of {$total})   rhythm: " . words($rhythm, ['every_minute', 'slow', 'unknown']) . '   problem: ' . words($problem, ['failing', 'none']) . "\n";

        if ($afterColdStart) {
            $per = static fn (int $minutes): string => number_format($minutes / $total * 30, 1);
            $isSlow = isset($rhythm['slow']);
            if ($isSlow) {
                echo '    per 30 minutes (this clock\'s own cycle): old rule running ' . $per($old['running'] ?? 0) . ', late ' . $per($old['late'] ?? 0) . ', stopped ' . $per($old['stopped'] ?? 0)
                    . '; new rule running ' . $per($new['running'] ?? 0) . ', late ' . $per($new['late'] ?? 0) . ', stopped ' . $per($new['stopped'] ?? 0) . "\n";
            }
            $summary[] = '  series ' . ($n + 1) . ' (' . $short . '), the ' . $total . ' minutes after the cold start:' . "\n"
                . '      old rule: ' . words($old, $STATES) . ($isSlow ? '   = of every 30 minutes: running ' . $per($old['running'] ?? 0) . ', late ' . $per($old['late'] ?? 0) . ', stopped ' . $per($old['stopped'] ?? 0) : '') . "\n"
                . '      new rule: ' . words($new, $STATES) . '   rhythm ' . words($rhythm, ['every_minute', 'slow', 'unknown']) . '   problem ' . words($problem, ['failing', 'none']);
        }
        echo "\n";
    }

    if ($cold !== []) {
        $old = tally($cold, static fn (array $r): string => $r['old']);
        $new = tally($cold, static fn (array $r): string => $r['new']['status']);
        echo '  the cold start (' . count($cold) . " minutes before the third start: no rhythm can be claimed, the old numbers apply to both):\n";
        echo '    old rule: ' . words($old, $STATES) . '   new rule: ' . words($new, $STATES) . "\n\n";
    }

    // The moments worth reading: the oldest heartbeat after the cold start, and the first and last minute.
    $worst = null;
    foreach ($settled as $r) {
        if ($r['age'] !== null && ($worst === null || $r['age'] > $worst['age'])) {
            $worst = $r;
        }
    }
    echo "  moments, as the strip would have read them:\n";
    $moments = [['first minute', $rows[0]]];
    if ($worst !== null) {
        $moments[] = ['the oldest heartbeat after the cold start', $worst];
    }
    $moments[] = ['last minute', $rows[count($rows) - 1]];
    foreach ($moments as [$label, $r]) {
        echo '    ' . str_pad($label . ' ' . $r['at']->format('Y-m-d H:i'), 70) . ' heartbeat ' . ($r['age'] === null ? 'none' : span($r['age']) . ' old')
            . ': old rule ' . $r['old'] . '; new rule ' . $r['new']['status'] . ', rhythm ' . $r['new']['rhythm'] . ($r['new']['cadence_seconds'] === null ? '' : ' (' . $r['new']['cadence_seconds'] . ' s)')
            . ', problem ' . ($r['new']['problem'] ?? 'none') . "\n";
    }
    $last = $rows[count($rows) - 1];
    echo '    the sentence under the old rule (last minute): "' . $OLD_WORDS[$last['old']] . "\"\n";
    echo '    the sentence under the new rule (last minute): "' . $last['new']['message'] . "\"\n";
    echo '    the one-hour picture at the last minute: ' . count($last['new']['ticks']) . ' starts, outcomes ' . words(array_count_values(array_column($last['new']['ticks'], 'outcome')), ['ok', 'failed', 'skipped', 'open']) . "\n\n";
}

// A real stop is still a stop: the healthy per-minute series, then nothing for 40 minutes.
$data = load($dir . 'live_2026-12-29_every_minute_healthy.json');
$series = $data['series'];
$lastStart = $series[count($series) - 1]['at'];
$gap = replay($series, $lastStart->startOfMinute(), $lastStart->addMinutes(40)->startOfMinute(), null, $limits);
$old = tally($gap, static fn (array $r): string => $r['old']);
$new = tally($gap, static fn (array $r): string => $r['new']['status']);
$problem = tally($gap, static fn (array $r): string => $r['new']['problem'] ?? 'none');
$agree = count(array_filter($gap, static fn (array $r): bool => $r['old'] === $r['new']['status']));
echo str_repeat('=', 150) . "\n";
echo "SERIES 4: the 29 Dec per-minute series followed by 40 minutes of nothing (the contract's case d: a gap of 40 minutes in an every-minute series)\n";
echo '  the last start is ' . $lastStart->format('Y-m-d H:i:s') . ' UTC, the ok heartbeat with it; the replay runs ' . count($gap) . " minutes after that.\n";
echo '    old rule: ' . words($old, $STATES) . '   (of ' . count($gap) . ")\n";
echo '    new rule: ' . words($new, $STATES) . '   (of ' . count($gap) . ')   problem: ' . words($problem, ['failing', 'none']) . "\n";
echo "  The new rule hides nothing here: the same minutes are running, late and stopped, and none is called failing (the clock stopped starting; it did not start and fail).\n";
echo "  minutes where the two rules agree: {$agree} of " . count($gap) . "\n";
$summary[] = '  series 4 (the 29 Dec series, then nothing for 40 minutes: a real stop), the ' . count($gap) . ' minutes after the last start:' . "\n"
    . '      old rule: ' . words($old, $STATES) . "\n"
    . '      new rule: ' . words($new, $STATES) . '   problem ' . words($problem, ['failing', 'none']);

$details = (string) ob_get_clean();

echo "SUMMARY: MINUTES PER STATE (the numbers are computed below; the assumptions come first under it)\n";
echo implode("\n", $summary) . "\n\n";
echo $details;
