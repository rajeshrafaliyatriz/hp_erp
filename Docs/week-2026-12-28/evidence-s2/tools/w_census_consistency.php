<?php
/**
 * S2 / W: CENSUS and CONSISTENCY CHECK of the one working-days service on the DEV database. READ ONLY (SELECT; the session is set READ ONLY and every statement verb is tallied).
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/w_census_consistency.php [--from=2026-11-01] [--to=2026-11-30] [--out=Docs/week-2026-12-28/evidence-s2/w-census.md]
 *
 * 1. CENSUS: for every active person (status = 1, not soft-deleted) of every organisation: which source answers their week today (closed assignment snapshot / live roster
 *    columns / department default / nothing), and which weekly pattern that is (Mon-Fri, Mon-Sat, other, none).
 * 2. CONSISTENCY: for every active person and every date in the window, the working-days service is compared with the Attendance module's OWN reading of the same day:
 *    `RosterTimeline::evaluate` (the status the Attendance grid gives a day with no punch) fed with the Attendance controller's own holiday reading
 *    (`AttendanceAdminController::holidaysOfMonth` / `isHoliday`). Expected pairing, from AttendanceDayStatus: a day the week marks off is 'weekend' (even if a holiday covers it),
 *    a holiday on a working day is 'holiday', a person with no roster and no recorded schedule is 'unset', any other past day without a punch is 'absent'.
 *    Any pair that does not match is listed (ids and dates only).
 * Never the live host. Ids and numbers only: no names, e-mails or phone numbers.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Api\Attendance\AttendanceAdminController;
use App\Services\Attendance\RosterTimeline;
use App\Services\Attendance\ShiftWeek;
use App\Services\Attendance\WorkingDays;
use Illuminate\Support\Facades\DB;

$host = (string) config('database.connections.mysql.host');
if (str_contains($host, '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: never the live host.\n");
    exit(2);
}

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}
$from = $opt['from'] ?? '2026-11-01';
$to   = $opt['to'] ?? '2026-11-30';
$out  = $opt['out'] ?? null;

$conn = DB::connection('mysql');
$conn->getPdo()->exec('SET SESSION TRANSACTION READ ONLY');
if ((int) $conn->selectOne('select @@session.tx_read_only as r')->r !== 1) {
    fwrite(STDERR, "session is not READ ONLY: abort\n");
    exit(2);
}
$verbs = [];
DB::listen(function ($q) use (&$verbs) {
    $verb = strtoupper(strtok(ltrim($q->sql), " (\n"));
    $verbs[$verb] = ($verbs[$verb] ?? 0) + 1;
});

$attendance = app(AttendanceAdminController::class);
$holidaysOfMonth = new ReflectionMethod($attendance, 'holidaysOfMonth');
$holidaysOfMonth->setAccessible(true);
$isHoliday = new ReflectionMethod($attendance, 'isHoliday');
$isHoliday->setAccessible(true);

$lines = [];
$say = function (string $text) use (&$lines) {
    $lines[] = $text;
    echo $text . "\n";
};

$tenants = $conn->table('tbluser')->where('status', 1)->whereNull('deleted_at')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($t) => (int) $t)->all();

$say("# Working days: census and consistency on dev, $from to $to");
$say('');
$say('Tags: [verified] I ran it. Host: dev (MariaDB), SELECT only in a READ ONLY session. Ids and numbers only.');
$say('');
$say('## 1. Census: which source answers a person\'s week today, and which weekly pattern');
$say('');
$say('| organisation | people | assignment snapshot | live roster columns | department default | nothing (Sunday fallback) | Mon-Fri | Mon-Sat | other pattern | no pattern |');
$say('|---|---|---|---|---|---|---|---|---|---|');

$total = ['people' => 0, 'assignment' => 0, 'live_columns' => 0, 'department_default' => 0, 'none' => 0, 'fri5' => 0, 'sat6' => 0, 'other' => 0, 'nopattern' => 0];
$mismatch = [];
$compared = 0;
$byPair = [];

foreach ($tenants as $tenant) {
    $people = $conn->table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->get(['id', 'department_id']);
    $ids = $people->pluck('id')->map(fn ($i) => (int) $i)->all();
    $department = $people->mapWithKeys(fn ($p) => [(int) $p->id => $p->department_id !== null && (int) $p->department_id > 0 ? (int) $p->department_id : null])->all();

    $strict  = WorkingDays::forUsers($tenant, $ids, $from, $to, ['fallback' => false]);
    $payroll = WorkingDays::forUsers($tenant, $ids, $from, $to);

    $row = ['people' => count($ids), 'assignment' => 0, 'live_columns' => 0, 'department_default' => 0, 'none' => 0, 'fri5' => 0, 'sat6' => 0, 'other' => 0, 'nopattern' => 0];
    foreach ($ids as $id) {
        $sources = $strict[$id]->sources();
        $row[isset($sources['assignment']) ? 'assignment' : (isset($sources['live_columns']) ? 'live_columns' : (isset($sources['department_default']) ? 'department_default' : 'none'))]++;

        // the weekly pattern = which weekdays are weekly offs in the payroll calendar (fallback on): 6,7 = Saturday and Sunday off
        $offDays = [];
        foreach ($payroll[$id]->weeklyOffDates() as $date) {
            $offDays[(int) date('N', strtotime($date . ' UTC'))] = true;
        }
        ksort($offDays);
        $key = implode('', array_keys($offDays));
        if (! isset($strict[$id]) || $strict[$id]->hasNotSet()) {
            $row['nopattern']++;
        } elseif ($key === '67') {
            $row['fri5']++;
        } elseif ($key === '7') {
            $row['sat6']++;
        } else {
            $row['other']++;
        }
    }
    foreach ($row as $k => $v) {
        $total[$k] += $v;
    }
    $say(sprintf('| %d | %d | %d | %d | %d | %d | %d | %d | %d | %d |', $tenant, $row['people'], $row['assignment'], $row['live_columns'], $row['department_default'], $row['none'], $row['fri5'], $row['sat6'], $row['other'], $row['nopattern']));

    // 2. consistency against the Attendance module's own reading
    $holidays = $holidaysOfMonth->invoke($attendance, $tenant, $from, $to);
    $timeline = RosterTimeline::load($tenant, $ids, $from, $to);
    foreach ($ids as $id) {
        foreach ($strict[$id]->days() as $date => $day) {
            $holiday = $isHoliday->invoke($attendance, $holidays, $department[$id], $date);
            $status  = $timeline->evaluate($id, $date, null, null, ['is_holiday' => $holiday, 'leave' => null])['status'];

            if ($day['kind'] === WorkingDays::NOT_SET) {
                $expected = 'unset';
            } elseif ($day['weekly_off']) {
                $expected = 'weekend';
            } elseif ($day['holiday'] !== null) {
                $expected = 'holiday';
            } else {
                $expected = 'absent';
            }

            $compared++;
            $pair = $expected . ' / ' . $status;
            $byPair[$pair] = ($byPair[$pair] ?? 0) + 1;
            if ($expected !== $status) {
                $mismatch[$tenant][$id][] = $date . ' W=' . $expected . ' attendance=' . $status;
            }
        }
    }
}

$say(sprintf('| **all** | %d | %d | %d | %d | %d | %d | %d | %d | %d |', $total['people'], $total['assignment'], $total['live_columns'], $total['department_default'], $total['none'], $total['fri5'], $total['sat6'], $total['other'], $total['nopattern']));
$say('');
$say('"nothing" = no snapshot, no roster columns and no department default: payroll keeps Sunday as the weekly off for these people (the old rule), so their pay does not move.');
$say('');
$say('## 2. Consistency with the Attendance module\'s own reading (every active person, every date)');
$say('');
$say("Pairs compared: $compared. Pairing = what the service says / what `RosterTimeline::evaluate` (the Attendance grid) says for a day with no punch.");
$say('');
ksort($byPair);
foreach ($byPair as $pair => $n) {
    $say("- $pair: $n");
}
$say('');

$disagree = 0;
foreach ($mismatch as $perPerson) {
    foreach ($perPerson as $dates) {
        $disagree += count($dates);
    }
}
$say("**Disagreements: $disagree** (" . ($disagree === 0 ? 'none' : 'listed below, ids and dates only') . ').');
foreach ($mismatch as $tenant => $perPerson) {
    foreach ($perPerson as $id => $dates) {
        $say("- organisation $tenant, person $id: " . implode('; ', array_slice($dates, 0, 5)) . (count($dates) > 5 ? ' ... (' . count($dates) . ' dates)' : ''));
    }
}

$say('');
$say('Statements the server was sent, by verb: ' . json_encode($verbs) . '. Session READ ONLY at the end: ' . ((int) $conn->selectOne('select @@session.tx_read_only as r')->r === 1 ? 'yes' : 'NO'));

if ($out) {
    file_put_contents($out, implode("\n", $lines) . "\n");
    echo "wrote $out\n";
}
exit($disagree === 0 && array_keys($verbs) === ['SELECT'] || ($disagree === 0 && count(array_diff(array_keys($verbs), ['SELECT', 'SET', 'SHOW'])) === 0) ? 0 : 1);
