<?php
/** T2 set-up over REAL HTTP: the Morning and General shifts through POST /api/shifts, D1's default shift through PUT /api/attendance/admin/department-defaults, one shift for the foreign organisation. */
require __DIR__ . '/ss_t23_lib.php';
ss_open_log('ss_t2_setup_output.txt');
$s = ss_state();
$admin = $s['org']['tokens']['admin'];
$d1 = $s['org']['depts']['D1'];

$day = fn (string $d, ?string $in, ?string $out) => ['weekday' => $d, 'is_working' => $in !== null, 'in_time' => $in, 'out_time' => $out];
$morning = ['name' => 'ss4 Morning', 'code' => 'MRN', 'category' => 'morning', 'grace_minutes' => 10, 'break_minutes' => 30, 'color' => '#2f6f4f', 'days' => [
    $day('monday', '06:00', '14:00'), $day('tuesday', '06:00', '14:00'), $day('wednesday', '06:00', '14:00'), $day('thursday', '06:00', '14:00'), $day('friday', '06:00', '14:00'), $day('saturday', null, null), $day('sunday', null, null)]];
$general = ['name' => 'ss4 General', 'code' => 'GEN', 'category' => 'general', 'grace_minutes' => 10, 'break_minutes' => 60, 'color' => '#2b5f8a', 'days' => [
    $day('monday', '09:00', '18:00'), $day('tuesday', '09:00', '18:00'), $day('wednesday', '09:00', '18:00'), $day('thursday', '09:00', '18:00'), $day('friday', '09:00', '18:00'), $day('saturday', '09:00', '14:00'), $day('sunday', null, null)]];

$ids = [];
foreach (['morning' => $morning, 'general' => $general] as $k => $body) {
    $r = ss_http('POST', 'api/shifts', $admin, ['json' => $body]);
    ss_assert("POST /api/shifts {$body['name']} as the 99904 admin -> 201", $r['status'] === 201, 'status ' . $r['status'] . ' ' . ($r['json']['message'] ?? $r['raw']));
    $ids[$k] = (int) ($r['json']['data']['id'] ?? 0);
    ss_say("  response data.days: " . json_encode(array_map(fn ($d) => ($d['is_working'] ? $d['in_time'] . '-' . $d['out_time'] : '-'), $r['json']['data']['days'] ?? [])) . ' headline ' . ($r['json']['data']['start_time'] ?? '?') . '-' . ($r['json']['data']['end_time'] ?? '?') . ' warnings ' . count($r['json']['data']['warnings'] ?? []));
}
$s['org']['shifts'] = $ids;

$r = ss_http('PUT', 'api/attendance/admin/department-defaults', $admin, ['json' => ['department_id' => $d1, 'shift_id' => $ids['general']]]);
ss_assert('PUT department-defaults D1 -> General as the 99904 admin -> 200', $r['status'] === 200 && ($r['json']['data']['shift_id'] ?? null) === $ids['general'], 'status ' . $r['status'] . ' ' . ($r['json']['message'] ?? $r['raw']));

$fr = ss_http('POST', 'api/shifts', $s['foreign']['tokens']['admin'], ['json' => ['name' => 'ss5 Foreign Shift', 'code' => 'F5', 'grace_minutes' => 0, 'days' => [
    $day('monday', '08:00', '16:00'), $day('tuesday', '08:00', '16:00'), $day('wednesday', '08:00', '16:00'), $day('thursday', '08:00', '16:00'), $day('friday', '08:00', '16:00'), $day('saturday', null, null), $day('sunday', null, null)]]]);
ss_assert('POST /api/shifts ss5 Foreign Shift as the 99905 admin -> 201', $fr['status'] === 201, 'status ' . $fr['status']);
$s['foreign']['shift_id'] = (int) ($fr['json']['data']['id'] ?? 0);
$s['org']['dept_default'] = [$d1 => $ids['general']];
ss_state_save($s);

// What the database holds (independent of the response).
foreach (['morning', 'general'] as $k) {
    $row = DB::table('hrms_shifts')->where('id', $ids[$k])->first();
    $days = DB::table('hrms_shift_days')->where('shift_id', $ids[$k])->get()->keyBy('weekday');
    $line = [];
    foreach (SS_DAYS as $d) { $x = $days[$d] ?? null; $line[] = ucfirst(substr($d, 0, 3)) . ' ' . ($x && $x->is_working ? substr($x->start_time, 0, 5) . '-' . substr($x->end_time, 0, 5) : '-'); }
    ss_say("DB hrms_shifts id {$ids[$k]} tenant {$row->sub_institute_id} name '{$row->name}' category {$row->category} headline {$row->start_time}-{$row->end_time} grace {$row->grace_minutes} status {$row->status}; hrms_shift_days rows " . $days->count() . ': ' . implode(' | ', $line));
}
ss_say('DB department default D1: ' . json_encode(DB::table('hrms_department_shift_defaults')->where('sub_institute_id', SS_ORG)->get(['department_id', 'shift_id'])->all()));
ss_say("pass {$GLOBALS['ss_pass']} fail {$GLOBALS['ss_fail']}");
