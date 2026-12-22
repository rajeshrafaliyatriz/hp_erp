<?php
/**
 * Prints one sentinel organisation's weekly-off pattern and holidays as JSON, read straight from the dev database, so an INDEPENDENT oracle (ms_task_sla_check.py, written from the rule in
 * the brief, not from TaskSla) can work out working-hours deadlines without trusting the engine's own reading of the calendar. Dev only; reads only.
 *
 *   php ms_calendar_dump.php <tenant> [department id]
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) { fwrite(STDERR, "REFUSED\n"); exit(2); }
$tenant = (int) ($argv[1] ?? 0);
$dept = isset($argv[2]) ? (int) $argv[2] : null;
if ($tenant < 99000) { fwrite(STDERR, "not a sentinel tenant\n"); exit(2); }

$weekdays = DB::table('hrms_weekdays')->where('sub_institute_id', $tenant)->pluck('day_type', 'day')->all();
$holidays = [];
foreach (DB::table('hrms_holidays')->where('sub_institute_id', $tenant)->get() as $h) {
    $depts = array_filter(array_map('trim', explode(',', (string) $h->department)));
    $holidays[] = ['from' => (string) ($h->from_date ?? $h->holiday_date ?? ''), 'to' => (string) ($h->to_date ?? $h->from_date ?? ''), 'name' => (string) $h->holiday_name, 'day_type' => (string) $h->day_type, 'departments' => array_values($depts)];
}
echo json_encode(['tenant' => $tenant, 'weekdays' => $weekdays, 'holidays' => $holidays, 'columns' => array_keys((array) DB::table('hrms_holidays')->where('sub_institute_id', $tenant)->first())], JSON_PRETTY_PRINT), "\n";
