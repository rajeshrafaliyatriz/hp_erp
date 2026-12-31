<?php
/**
 * S2 / D: THE DRAFT FINAL DUES OF EVERY EXIT CASE THAT EXISTS ON DEV, exactly as the system works them out today (READ ONLY: `FinalDuesDraft` runs SELECT statements only, and this script
 * runs inside a READ ONLY session, so a write would fail loudly). Names are never printed: ids, dates and numbers only.
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/d_real_drafts.php [--out=file.md] [--basis=calendar_days|fixed_30|shift_working_days]
 *
 * For the worked-examples file: what the draft says for the real cases (it says "Needs HR input" where the organisation has not entered what is needed), the divisor each way of valuing a day
 * gives for the month of the last working day, and the person's week (5 or 6 working days) read the way payroll and attendance read it.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Services\Attendance\WorkingDays;
use App\Services\People\DayOfPay;
use App\Services\People\LeavingPolicy;
use App\Services\Talent\FinalDuesDraft;
use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: never the live host.\n");
    exit(2);
}
DB::statement('SET SESSION TRANSACTION READ ONLY');

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}

$lines = [];
$say = function (string $t = '') use (&$lines) {
    $lines[] = $t;
    echo $t . "\n";
};

$say('# D: the draft final dues of the real exit cases on dev, as the system works them out today (' . gmdate('Y-m-d H:i') . ' UTC, SELECT only, names never printed)');
$say('');

$cases = DB::table('talent_offboarding_cases')->whereNull('deleted_at')->orderBy('id')->get();
$say('Exit cases on dev: ' . $cases->count() . '.');
$say('');

foreach ($cases as $case) {
    $tenant = (int) $case->sub_institute_id;
    $userId = (int) $case->employee_id;
    $lastDay = substr((string) $case->last_working_day, 0, 10);
    $say('## Case ' . $case->id . ' (organisation ' . $tenant . ', person ' . $userId . ', status ' . $case->status . ', exit type ' . ($case->exit_type ?: 'blank') . ')');
    $say('');

    $draft = (new FinalDuesDraft())->forCase($tenant, $case);
    $say('- notice date ' . ($draft['notice_date'] ?? 'none') . ', last working day ' . ($draft['last_working_day'] ?? 'none') . ', exit type read as `' . $draft['exit_type'] . '`');

    if ($lastDay !== '' && $lastDay >= '1000-01-01') {
        $y = (int) substr($lastDay, 0, 4);
        $m = (int) substr($lastDay, 5, 2);
        $days = DayOfPay::monthDays($y, $m);
        $calendar = WorkingDays::forUsers($tenant, [$userId], sprintf('%04d-%02d-01', $y, $m), sprintf('%04d-%02d-%02d', $y, $m, $days), ['fallback' => true])[$userId] ?? null;
        $off = $calendar?->count('weekly_off');
        $source = $calendar ? json_encode($calendar->sources()) : 'none';
        $say(sprintf('- month of the last working day: %04d-%02d, %d calendar days; the person\'s own week gives %s weekly offs (so %s working days, a %s-day week); source of the week: %s', $y, $m, $days, $off ?? '?', $off !== null ? $days - $off : '?', $off !== null ? ($off >= 8 ? '5' : '6') : '?', $source));
        $say(sprintf('- divisor of one day of pay: calendar days %d, fixed 30, the person\'s shift working days %s', $days, $off !== null ? $days - $off : '?'));
    }

    $say('- day of pay chosen by the organisation: ' . json_encode($draft['day_of_pay']));
    foreach ($draft['lines'] as $line) {
        $say('- line `' . $line['key'] . '`: **' . $line['status'] . '**' . ($line['amount_text'] !== null ? ', amount ' . $line['amount_text'] : '') . ($line['working'] ? ' - ' . $line['working'] : '') . ($line['needs'] ? ' - needs: ' . implode(' | ', $line['needs']) : ''));
    }
    foreach ($draft['info'] as $info) {
        $say('- info: ' . $info['text']);
    }
    $say('- total: ' . json_encode($draft['total']));
    $say('');
}

$say('Written by this run: ' . (DB::selectOne('SELECT @@session.tx_read_only AS ro')->ro ? 'nothing (the session is READ ONLY)' : 'UNKNOWN'));

if (isset($opt['out'])) {
    file_put_contents($opt['out'], implode("\n", $lines) . "\n");
    echo 'wrote ' . $opt['out'] . "\n";
}
