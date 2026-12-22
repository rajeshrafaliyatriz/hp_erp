<?php
/** Row counts for sentinel orgs 99904 / 99905 in EVERY table that has a sub_institute_id or tenant_id column (read-only). Usage: php ss_t23_scan.php <label> */
require __DIR__ . '/ss_t23_lib.php';
$label = $argv[1] ?? 'scan';
ss_open_log("ss_t23_scan_$label.txt");
$t0 = microtime(true);
$r = ss_scan([SS_ORG, SS_FOREIGN]);
ss_say("scan '$label' at " . now()->toDateTimeString() . " UTC, host " . config('database.connections.mysql.host') . ", tables scanned: {$r['tables_scanned']}, seconds: " . round(microtime(true) - $t0));
if ($r['nonzero'] === []) {
    ss_say('RESULT: 0 rows for 99904 and 99905 in every scanned table.');
} else {
    foreach ($r['nonzero'] as $t => $by) { ss_say(str_pad($t, 48) . json_encode($by)); }
}
// the rows keyed by a person rather than by a tenant column
$ids = DB::table('tbluser')->whereIn('sub_institute_id', [SS_ORG, SS_FOREIGN])->pluck('id')->all();
$tok = $ids ? DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $ids)->count() : 0;
$pw = DB::table('password_reset_tokens')->where('email', 'like', 'ss_9990%@example.test')->count();
$rd = DB::table('hrms_employee_schedule_request_days')->whereIn('request_id', DB::table('hrms_employee_schedule_requests')->whereIn('sub_institute_id', [SS_ORG, SS_FOREIGN])->pluck('id')->all() ?: [0])->count();
ss_say("personal_access_tokens for sentinel users: $tok; password_reset_tokens like ss_9990x: $pw; hrms_employee_schedule_request_days: $rd");
