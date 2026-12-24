<?php
/**
 * Removes EVERYTHING the T2/T3 probe created for sentinel organisations 99904 and 99905 (dev only), wherever it landed:
 *   - every row of every table that has a sub_institute_id or tenant_id column equal to 99904 / 99905 (exact match; retried until foreign keys allow it),
 *   - the personal access tokens of those people, the password-reset tokens made for their e-mail addresses, the office-hours request days,
 *   - the two school_setup rows named "SS TEST ORG ...".
 * Then counts again, table by table, and looks for rows that still point at a deleted person through user_id / employee_id.
 *
 *   php ss_t23_cleanup.php            counts only (dry run)
 *   php ss_t23_cleanup.php --apply    delete, then count what is left
 * Never touches 99801-99805, 99901-99903.
 */
require __DIR__ . '/ss_t23_lib.php';

$apply = in_array('--apply', $argv, true);
$label = $apply ? 'apply' : 'dry';
ss_open_log("ss_t23_cleanup_$label.txt");
$orgs = [SS_ORG, SS_FOREIGN];
$db = config('database.connections.mysql.database');

$userIds = DB::table('tbluser')->whereIn('sub_institute_id', $orgs)->pluck('id')->map(fn ($i) => (int) $i)->all();
$reqIds = DB::table('hrms_employee_schedule_requests')->whereIn('sub_institute_id', $orgs)->pluck('id')->all();
ss_say("cleanup ($label) on host " . config('database.connections.mysql.host') . ': sentinel people ' . count($userIds) . ' (ids ' . ($userIds ? min($userIds) . '..' . max($userIds) : '-') . '), office-hours requests ' . count($reqIds));

$tables = DB::select("select c.table_name tn, c.column_name cn, c.data_type dt from information_schema.columns c join information_schema.tables t on t.table_schema=c.table_schema and t.table_name=c.table_name and t.table_type='BASE TABLE' where c.table_schema=? and c.column_name in ('sub_institute_id','tenant_id')", [$db]);
$isNum = fn ($dt) => in_array($dt, ['bigint', 'int', 'smallint', 'mediumint', 'tinyint'], true);
$count = fn ($tn, $cn, $dt) => DB::table($tn)->whereIn($cn, $isNum($dt) ? $orgs : array_map('strval', $orgs))->count();

// inventory before
$inventory = [];
foreach ($tables as $t) { $n = $count($t->tn, $t->cn, $t->dt); if ($n > 0) { $inventory[$t->tn . '.' . $t->cn] = $n; } }
ksort($inventory);
ss_say('--- rows found (table.column => rows for 99904 + 99905):');
foreach ($inventory as $k => $n) { ss_say(str_pad($k, 52) . $n); }
$tok = $userIds ? DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $userIds)->count() : 0;
$pw = DB::table('password_reset_tokens')->where('email', 'like', 'ss\_9990%@example.test')->count();
$rd = $reqIds ? DB::table('hrms_employee_schedule_request_days')->whereIn('request_id', $reqIds)->count() : 0;
$sc = DB::table('school_setup')->whereIn('id', $orgs)->where('SchoolName', 'like', 'SS TEST ORG%')->count();
ss_say("personal_access_tokens $tok; password_reset_tokens $pw; hrms_employee_schedule_request_days $rd; school_setup $sc");
ss_say('total rows before: ' . (array_sum($inventory) + $tok + $pw + $rd + $sc));

if (!$apply) { ss_say('dry run (add --apply)'); exit(0); }

// delete
if ($userIds) { DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $userIds)->delete(); }
DB::table('password_reset_tokens')->where('email', 'like', 'ss\_9990%@example.test')->delete();
if ($reqIds) { DB::table('hrms_employee_schedule_request_days')->whereIn('request_id', $reqIds)->delete(); }

$pending = array_keys($inventory);
for ($pass = 1; $pass <= 6 && $pending; $pass++) {
    $next = [];
    foreach ($pending as $key) {
        [$tn, $cn] = explode('.', $key);
        $dt = collect($tables)->first(fn ($t) => $t->tn === $tn && $t->cn === $cn)->dt;
        try {
            DB::table($tn)->whereIn($cn, $isNum($dt) ? $orgs : array_map('strval', $orgs))->delete();
        } catch (\Throwable $e) {
            $next[] = $key;
        }
    }
    ss_say("delete pass $pass: " . count($pending) . ' tables tried, ' . count($next) . ' deferred (foreign keys)' . ($next ? ' ' . implode(',', $next) : ''));
    $pending = $next;
}
DB::table('school_setup')->whereIn('id', $orgs)->where('SchoolName', 'like', 'SS TEST ORG%')->delete();

// count again
$left = ss_scan($orgs);
ss_say('');
ss_say('--- AFTER: tables scanned ' . $left['tables_scanned'] . ', non-zero: ' . ($left['nonzero'] === [] ? 'NONE' : json_encode($left['nonzero'])));
$tokAfter = $userIds ? DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $userIds)->count() : 0;
ss_say('personal_access_tokens left ' . $tokAfter . '; password_reset_tokens left ' . DB::table('password_reset_tokens')->where('email', 'like', 'ss\_9990%@example.test')->count()
    . '; hrms_employee_schedule_request_days left ' . ($reqIds ? DB::table('hrms_employee_schedule_request_days')->whereIn('request_id', $reqIds)->count() : 0)
    . '; school_setup left ' . DB::table('school_setup')->whereIn('id', $orgs)->count() . '; tbluser left ' . DB::table('tbluser')->whereIn('sub_institute_id', $orgs)->count());

// rows that still point at a deleted person (no tenant column): user_id / employee_id / tokenable_id
if ($userIds) {
    $cols = DB::select("select c.table_name tn, c.column_name cn from information_schema.columns c join information_schema.tables t on t.table_schema=c.table_schema and t.table_name=c.table_name and t.table_type='BASE TABLE' where c.table_schema=? and c.column_name in ('user_id','employee_id') and c.data_type in ('bigint','int')", [$db]);
    $dangling = [];
    foreach ($cols as $c) {
        try { $n = DB::table($c->tn)->whereIn($c->cn, $userIds)->count(); } catch (\Throwable $e) { $n = -1; }
        if ($n !== 0) { $dangling[$c->tn . '.' . $c->cn] = $n; }
    }
    ss_say('rows pointing at the deleted people through user_id / employee_id (' . count($cols) . ' columns scanned): ' . ($dangling === [] ? 'NONE' : json_encode($dangling)));
}
$ok = $left['nonzero'] === [] && $tokAfter === 0;
ss_say($ok ? 'RESULT: 0 rows left for 99904 and 99905.' : 'RESULT: ROWS LEFT, see above.');
