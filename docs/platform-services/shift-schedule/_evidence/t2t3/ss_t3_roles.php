<?php
/**
 * T3 over REAL HTTP on 127.0.0.1:8090: every new or changed route of contract section 3, called as
 *   N  no token
 *   E  an Employee-profile token of 99904
 *   F  an administrator of ANOTHER sentinel organisation (99905), using 99904's ids
 *   A  the right administrator (99904)
 * Phase 1: N, E, F on every route (99904 must not change by one byte). Phase 2: A on the same ids. Phase 3: A with 99905's ids (must be refused).
 */
require __DIR__ . '/ss_t23_lib.php';

ss_open_log('ss_t3_roles_output.txt');
$s = ss_state();
$O = $s['org'];
$Fo = $s['foreign'];
$tok = ['N' => null, 'E' => $O['tokens']['viewer'], 'F' => $Fo['tokens']['admin'], 'A' => $O['tokens']['admin']];
$H = $O['tokens']['hr'];
$p = $O['people'];
$d1 = $O['depts']['D1'];
$d2 = $O['depts']['D2'];
$morning = $O['shifts']['morning'];
$general = $O['shifts']['general'];
$f1 = $Fo['depts']['F1'];
$fShift = $Fo['shift_id'];
$fAdmin = $Fo['people']['admin'];
$fE1 = $Fo['people']['e1'];

// ---- snapshots (what the foreign calls must not change)
function snap_org(int $org): array
{
    $u = ['id', 'first_name', 'last_name', 'email', 'department_id', 'user_profile_id', 'shift_id', 'status', 'deleted_at', 'joined_date', ...SS_USER_COLS];
    $parts = [
        'tbluser' => DB::table('tbluser')->where('sub_institute_id', $org)->orderBy('id')->get($u)->toJson(),
        'hrms_shifts' => DB::table('hrms_shifts')->where('sub_institute_id', $org)->orderBy('id')->get(['id', 'name', 'code', 'start_time', 'end_time', 'grace_minutes', 'break_minutes', 'status', 'category', 'color', 'deleted_at'])->toJson(),
        'hrms_shift_days' => DB::table('hrms_shift_days')->where('sub_institute_id', $org)->orderBy('id')->get(['id', 'shift_id', 'weekday', 'is_working', 'start_time', 'end_time'])->toJson(),
        'hrms_shift_assignments' => DB::table('hrms_shift_assignments')->where('sub_institute_id', $org)->orderBy('id')->get(['id', 'user_id', 'shift_id', 'kind', 'week', 'valid_from', 'valid_to', 'source', 'set_by', 'note'])->toJson(),
        'hrms_department_shift_defaults' => DB::table('hrms_department_shift_defaults')->where('sub_institute_id', $org)->orderBy('id')->get(['id', 'department_id', 'shift_id'])->toJson(),
        'tenant_setting' => DB::table('tenant_setting')->where('sub_institute_id', $org)->orderBy('id')->get(['setting_key', 'setting_value'])->toJson(),
        'roster_provenance' => DB::table('hrms_employee_roster_provenance')->where('sub_institute_id', $org)->orderBy('id')->get(['id', 'user_id', 'weekday', 'source'])->toJson(),
        'department_schedules' => DB::table('hrms_department_schedules')->where('sub_institute_id', $org)->orderBy('id')->get()->toJson(),
        'attendances' => DB::table('hrms_attendances')->where('sub_institute_id', $org)->orderBy('id')->get(['id', 'user_id', 'day', 'punchin_time', 'punchout_time'])->toJson(),
    ];

    return array_map('md5', $parts);
}
function snap_diff(array $a, array $b): array { return array_keys(array_filter($a, fn ($v, $k) => ($b[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH)); }

// ---- leak scan: does a response mention anything of 99904 (for a caller who is not 99904)?
function leak_scan($node, array $foreignIds, array $ownIds, string $key = ''): array
{
    $found = [];
    if (is_array($node)) {
        foreach ($node as $k => $v) {
            $childKey = is_int($k) ? $key : (string) $k;
            $found = array_merge($found, leak_scan($v, $foreignIds, $ownIds, $childKey));
        }

        return $found;
    }
    if (is_string($node) && preg_match('/ss4|SS99904|ss_99904|99904/i', $node)) { $found[] = "text[$key]=" . substr($node, 0, 60); }
    if (is_int($node) || (is_string($node) && ctype_digit($node))) {
        $n = (int) $node;
        if ($n === SS_ORG) { $found[] = "tenant id[$key]=$n"; }
        elseif (preg_match('/(^|_)(id|ids|manager|head)$/i', $key) && in_array($n, $foreignIds, true) && !in_array($n, $ownIds, true)) { $found[] = "id[$key]=$n"; }
    }

    return $found;
}
$ids99904 = array_merge(array_values($p), array_values($O['hired']), array_values($O['profiles']), array_values($O['depts']), array_values($O['shifts']));
$ids99905 = array_merge(array_values($Fo['people']), array_values($Fo['profiles']), array_values($Fo['depts']), [$fShift]);

$matrix = [];
$leaks = [];
function call(string $route, string $who, string $method, string $path, array $opts, int|array $expect, string $note = ''): array
{
    global $tok, $matrix, $leaks, $ids99904, $ids99905, $H;
    $token = $who === 'H' ? $H : $tok[$who];
    $r = ss_http($method, $path, $token, $opts);
    $expect = (array) $expect;
    $ok = in_array($r['status'], $expect, true);
    $matrix[$route][$who] = $r['status'];
    $msg = is_array($r['json']) ? ($r['json']['message'] ?? '') : substr($r['raw'], 0, 60);
    ss_assert(str_pad("$route", 44) . " as $who -> " . implode('/', $expect) . ($note !== '' ? "  ($note)" : ''), $ok, 'got ' . $r['status'] . ' ' . substr((string) $msg, 0, 90));
    if ($who === 'F' && is_array($r['json'])) {
        $l = leak_scan($r['json'], $ids99904, $ids99905);
        if ($l) { $leaks[] = "$route: " . implode('; ', array_slice($l, 0, 6)); }
    }

    return $r;
}
$statusOf = fn (array $r) => $r['status'];

// ===== setup by the right admin (also positive controls for POST /shifts) =====
ss_say('##### SET-UP (right admin A, real HTTP): three spare shifts for PUT / DELETE / assign');
$mkShift = function (string $name, string $in, string $out) use ($tok) {
    $r = ss_http('POST', 'api/shifts', $tok['A'], ['json' => ['name' => $name, 'start_time' => $in, 'end_time' => $out, 'grace_minutes' => 0]]);

    return (int) ($r['json']['data']['id'] ?? 0);
};
$sSpare = $mkShift('ss4 T3 Spare', '07:00', '15:00');
$sDoom = $mkShift('ss4 T3 Doomed', '08:00', '16:00');
$sAssign = $mkShift('ss4 T3 Assign', '10:00', '18:00');
ss_assert('three spare shifts created', $sSpare > 0 && $sDoom > 0 && $sAssign > 0, "ids $sSpare $sDoom $sAssign");
$s['org']['t3'] = ['spare' => $sSpare, 'doom' => $sDoom, 'assign' => $sAssign];
$ids99904 = array_merge($ids99904, [$sSpare, $sDoom, $sAssign]);
// legacy drift: est3 is LABELLED General while keeping Mon-Fri 09-18 (General has a Saturday 09-14): what a legacy writer leaves behind
DB::table('tbluser')->where('id', $p['est3'])->update(['shift_id' => $general]);
ss_say("est3 {$p['est3']} labelled General with their own Mon-Fri hours (drift) by a direct update, as a legacy writer would leave it");
$colleagueBefore = (array) DB::table('tbluser')->where('id', $p['est1'])->first(SS_USER_COLS);
ss_state_save($s);

$S0 = snap_org(SS_ORG);
$F0 = snap_org(SS_FOREIGN);
ss_say('snapshot of 99904 taken (' . count($S0) . ' parts)');

$shiftBody = ['name' => 'ss T3 Created', 'start_time' => '08:00', 'end_time' => '16:00'];
$checkBody = ['days' => [['weekday' => 'monday', 'is_working' => true, 'in_time' => '09:00', 'out_time' => '18:00']], 'break_minutes' => 30];
$newPersonF = fn () => ['first_name' => 'ss5new', 'last_name' => 'Sample', 'email' => 'ss_99905_new@example.test', 'user_profile_id' => $Fo['profiles']['employee'], 'department_id' => $f1];

// ============================================================ PHASE 1: N, E, F with 99904's ids
ss_say('');
ss_say('##### PHASE 1: no token / Employee of 99904 / administrator of 99905, all aimed at 99904\'s ids');
foreach (['N', 'E', 'F'] as $w) {
    ss_say("--- principal $w");
    $okMap = ['N' => 401, 'E' => 200, 'F' => 200];
    $adminOnly = ['N' => 401, 'E' => 403];
    $r = call('GET /api/shifts', $w, 'GET', 'api/shifts', [], $okMap[$w]);
    if ($w === 'F') { ss_assert('F  GET /api/shifts lists ONLY 99905 shifts (own shift present, none of 99904\'s ids/names)', collect($r['json']['data'] ?? [])->pluck('id')->contains($fShift) && collect($r['json']['data'] ?? [])->pluck('id')->intersect([$morning, $general, $sSpare, $sDoom, $sAssign])->isEmpty(), json_encode(collect($r['json']['data'] ?? [])->pluck('name')->all())); }
    if ($w === 'E') { ss_assert('E  GET /api/shifts shows the employee their own organisation\'s shifts (ids ' . implode(',', [$morning, $general]) . ' present)', collect($r['json']['data'] ?? [])->pluck('id')->contains($morning)); }

    $r = call('POST /api/shifts', $w, 'POST', 'api/shifts', ['json' => $shiftBody], $w === 'F' ? 201 : $adminOnly[$w]);
    if ($w === 'F') { $fNew = (int) ($r['json']['data']['id'] ?? 0); ss_assert('F  POST /api/shifts created the shift in 99905, not 99904', DB::table('hrms_shifts')->where('id', $fNew)->value('sub_institute_id') == SS_FOREIGN); }

    call('PUT /api/shifts/{id}', $w, 'PUT', "api/shifts/$sSpare", ['json' => ['name' => 'ss4 T3 Hijacked', 'start_time' => '01:00', 'end_time' => '02:00']], $w === 'F' ? 404 : $adminOnly[$w], '99904 shift id');
    call('DELETE /api/shifts/{id}', $w, 'DELETE', "api/shifts/$sDoom", [], $w === 'F' ? 404 : $adminOnly[$w], '99904 shift id');
    $r = call('POST /api/shifts/assign (99904 shift)', $w, 'POST', 'api/shifts/assign', ['json' => ['shift_id' => $sAssign, 'employee_ids' => [$p['est2']]]], $w === 'F' ? 404 : $adminOnly[$w]);
    if ($w === 'F') {
        $r = call('POST /api/shifts/assign (own shift, 99904 people)', $w, 'POST', 'api/shifts/assign', ['json' => ['shift_id' => $fShift, 'employee_ids' => [$p['est2'], $p['est3'], $fE1]]], 200, 'foreign shift, mixed ids');
        ss_say('   response: ' . json_encode(array_intersect_key($r['json'] ?? [], array_flip(['updated', 'unchanged', 'left_alone', 'not_found', 'message']))));
        ss_assert('F  assign with own shift: 99904 people are not found (updated at most 1 = their own e1), not_found >= 2', ($r['json']['updated'] ?? 99) <= 1 && ($r['json']['not_found'] ?? 0) >= 2, json_encode(['updated' => $r['json']['updated'] ?? null, 'not_found' => $r['json']['not_found'] ?? null]));
    }
    call('POST /api/shifts/check', $w, 'POST', 'api/shifts/check', ['json' => $checkBody], $w === 'F' ? 200 : $adminOnly[$w]);

    $r = call('GET .../schedule-overview', $w, 'GET', 'api/attendance/admin/schedule-overview', ['query' => ['per_page' => 200]], $w === 'F' ? 200 : $adminOnly[$w]);
    if ($w === 'F') {
        $ids = collect($r['json']['data']['employees'] ?? [])->pluck('user_id')->all();
        ss_assert('F  overview lists only 99905 people (own people present, none of 99904\'s)', in_array($fAdmin, $ids, true) && in_array($fE1, $ids, true) && array_intersect($ids, array_values($p)) === [] && array_intersect($ids, array_values($O['hired'])) === [], 'user_ids ' . json_encode($ids));
        $r2 = call('GET .../schedule-overview?department_id=<99904 D1>', 'F', 'GET', 'api/attendance/admin/schedule-overview', ['query' => ['department_id' => $d1]], 200, 'filter by a foreign department');
        ss_assert('F  overview filtered by 99904\'s department -> 0 people', (int) ($r2['json']['data']['meta']['total'] ?? -1) === 0, 'total ' . ($r2['json']['data']['meta']['total'] ?? '?'));
        $r3 = call('GET .../schedule-overview?shift_id=<99904 shift>', 'F', 'GET', 'api/attendance/admin/schedule-overview', ['query' => ['shift_id' => $morning]], 200, 'filter by a foreign shift');
        ss_assert('F  overview filtered by 99904\'s shift -> 0 people', (int) ($r3['json']['data']['meta']['total'] ?? -1) === 0, 'total ' . ($r3['json']['data']['meta']['total'] ?? '?'));
    }
    call('GET .../schedule-history?user_id=', $w, 'GET', 'api/attendance/admin/schedule-history', ['query' => ['user_id' => $p['est1']]], $w === 'F' ? 404 : $adminOnly[$w], '99904 user id');
    call('POST .../schedule-drift/resolve', $w, 'POST', 'api/attendance/admin/schedule-drift/resolve', ['json' => ['user_id' => $p['est3'], 'choice' => 'use_shift']], $w === 'F' ? 404 : $adminOnly[$w], '99904 user id (drifted)');
    $r = call('GET .../department-defaults', $w, 'GET', 'api/attendance/admin/department-defaults', [], $w === 'F' ? 200 : $adminOnly[$w]);
    if ($w === 'F') { $dids = collect($r['json']['data'] ?? [])->pluck('department_id')->all(); ss_assert('F  department-defaults lists only 99905 departments', $dids === [$f1], json_encode($dids)); }
    call('PUT .../department-defaults (99904 dept)', $w, 'PUT', 'api/attendance/admin/department-defaults', ['json' => ['department_id' => $d2, 'shift_id' => $morning]], $w === 'F' ? 404 : $adminOnly[$w], '99904 dept + shift');
    if ($w === 'F') {
        call('PUT .../department-defaults (own dept, 99904 shift)', 'F', 'PUT', 'api/attendance/admin/department-defaults', ['json' => ['department_id' => $f1, 'shift_id' => $morning]], 404, 'foreign shift into own dept');
        ss_assert('F  no department default row exists for F1 (99905)', DB::table('hrms_department_shift_defaults')->where('department_id', $f1)->count() === 0);
    }
    $r = call('GET .../schedule-settings', $w, 'GET', 'api/attendance/admin/schedule-settings', [], $w === 'F' ? 200 : $adminOnly[$w]);
    call('PUT .../schedule-settings', $w, 'PUT', 'api/attendance/admin/schedule-settings', ['json' => ['compliance_pack' => 'off']], $w === 'F' ? 200 : $adminOnly[$w], $w === 'F' ? 'writes 99905\'s own setting' : '');
    $r = call('GET .../employees-management/reference-data', $w, 'GET', 'api/employees-management/reference-data', [], $okMap[$w]);
    if ($w === 'F') {
        $d = $r['json']['data'] ?? [];
        ss_assert('F  reference-data: only 99905 departments/shifts/profiles/managers; department_default_shifts empty', collect($d['departments'] ?? [])->pluck('id')->all() === [$f1] && collect($d['shifts'] ?? [])->pluck('id')->intersect([$morning, $general, $sSpare, $sDoom, $sAssign])->isEmpty() && collect($d['user_profiles'] ?? [])->pluck('id')->intersect(array_values($O['profiles']))->isEmpty() && collect($d['managers'] ?? [])->pluck('id')->intersect(array_values($p))->isEmpty() && (array) ($d['department_default_shifts'] ?? []) === [], json_encode(['depts' => collect($d['departments'] ?? [])->pluck('id')->all(), 'dds' => $d['department_default_shifts'] ?? null]));
    }
    call('GET .../employees-management/{id}', $w, 'GET', 'api/employees-management/' . $p['est1'], [], ['N' => 401, 'E' => 200, 'F' => 404][$w], '99904 colleague id');
    $r = call('POST .../employees-management', $w, 'POST', 'api/employees-management', ['json' => $newPersonF()], $w === 'F' ? 201 : $adminOnly[$w]);
    if ($w === 'F') { ss_say('   created in 99905: id ' . ($r['json']['data']['id'] ?? '?') . ' invite=' . ($r['json']['data']['invite'] ?? '?') . ' schedule_saved=' . var_export($r['json']['data']['schedule_saved'] ?? null, true)); ss_assert('F  the new person is in 99905 and the invite was NOT emailed', DB::table('tbluser')->where('id', (int) ($r['json']['data']['id'] ?? 0))->value('sub_institute_id') == SS_FOREIGN && ($r['json']['data']['invite'] ?? '') !== 'email'); }
    if ($w === 'F') {
        foreach ([['department_id', $d1, 'a 99904 department'], ['shift_id', $morning, 'a 99904 shift'], ['user_profile_id', $O['profiles']['employee'], 'a 99904 profile'], ['reporting_manager_id', $p['est1'], 'a 99904 manager']] as [$field, $val, $what]) {
            $b = $newPersonF();
            $b['email'] = 'ss_99905_x' . $field . '@example.test';
            $b[$field] = $val;
            call("POST .../employees-management ($field of 99904)", 'F', 'POST', 'api/employees-management', ['json' => $b], 422, $what);
        }
        ss_assert('F  none of those four attempts created a person', DB::table('tbluser')->where('email', 'like', 'ss_99905_x%')->count() === 0);
    }
    call('PUT .../employees-management/{id}', $w, 'PUT', 'api/employees-management/' . $p['est1'], ['json' => ['last_name' => 'Hijacked']], $w === 'F' ? 404 : $adminOnly[$w], '99904 user id');
    if ($w === 'F') {
        call('PUT .../employees-management/{id} (foreign shift)', 'F', 'PUT', 'api/employees-management/' . $fE1, ['json' => ['shift_id' => $morning]], 422, 'own person, 99904 shift');
    }
    call('GET .../my-office-hours', $w, 'GET', 'api/attendance/my-office-hours', [], $okMap[$w]);
    // extras that carry the same ids
    $r = call('GET .../admin/grid?month=2026-12', $w, 'GET', 'api/attendance/admin/grid', ['query' => ['month' => '2026-12', 'per_page' => 200]], $w === 'F' ? 200 : $adminOnly[$w]);
    if ($w === 'F') { $gids = collect($r['json']['data']['employees'] ?? [])->pluck('user_id')->all(); ss_assert('F  HR grid lists only 99905 people', array_intersect($gids, array_merge(array_values($p), array_values($O['hired']))) === [] && in_array($fAdmin, $gids, true), json_encode($gids)); }
    call('GET employee-attendance-monthly-report', $w, 'GET', 'api/employee-attendance-monthly-report', ['query' => ['sub_institute_id' => SS_ORG, 'user_id' => $O['hired']['a'], 'month' => '2026-12']], ['N' => 401, 'E' => 403, 'F' => 404][$w], 'asks for a 99904 person');
    call('GET .../admin/schedules', $w, 'GET', 'api/attendance/admin/schedules', [], $w === 'F' ? 200 : $adminOnly[$w]);
    call('POST .../admin/schedules/preview (99904 dept)', $w, 'POST', 'api/attendance/admin/schedules/preview', ['json' => ['department_id' => $d1, 'weekdays' => ['monday']]], $w === 'F' ? 404 : $adminOnly[$w]);
    call('POST .../admin/schedules/apply (99904 dept)', $w, 'POST', 'api/attendance/admin/schedules/apply', ['json' => ['department_id' => $d1, 'weekdays' => ['monday']]], $w === 'F' ? 404 : $adminOnly[$w]);
}

$S1 = snap_org(SS_ORG);
$changed = snap_diff($S0, $S1);
ss_say('');
ss_assert('PHASE 1 END: nothing in 99904 changed by no-token / Employee / foreign-admin calls (9 table groups compared byte for byte)', $changed === [], 'changed parts: ' . json_encode($changed));
ss_assert('PHASE 1 END: the foreign admin\'s responses mention nothing of 99904 (ids, names, tenant id)', $leaks === [], $leaks ? implode(' | ', $leaks) : 'no leak');

// the employee's own organisation setting was not touched by the foreign PUT (99905 pack = off, 99904 pack default)
$settings904 = (new App\Services\Attendance\ScheduleSettings())->get(SS_ORG);
$settings905 = (new App\Services\Attendance\ScheduleSettings())->get(SS_FOREIGN);
ss_assert('F  PUT schedule-settings changed 99905 only (99905 pack off, 99904 pack gujarat_shops)', $settings905['compliance_pack'] === 'off' && $settings904['compliance_pack'] === 'gujarat_shops', json_encode(['99904' => $settings904['compliance_pack'], '99905' => $settings905['compliance_pack']]));

// ============================================================ PHASE 2: the right administrator on the same ids
ss_say('');
ss_say('##### PHASE 2: the right administrator (A) on the same ids, positive controls');
$w = 'A';
call('GET /api/shifts', $w, 'GET', 'api/shifts', [], 200);
$r = call('POST /api/shifts', $w, 'POST', 'api/shifts', ['json' => $shiftBody], 201, 'same name as the foreign admin created: names are per organisation');
ss_assert('A  POST /api/shifts created the shift in 99904', DB::table('hrms_shifts')->where('id', (int) ($r['json']['data']['id'] ?? 0))->value('sub_institute_id') == SS_ORG);
$r = call('PUT /api/shifts/{id}', $w, 'PUT', "api/shifts/$sSpare", ['json' => ['name' => 'ss4 T3 Spare Renamed', 'start_time' => '07:00', 'end_time' => '15:00']], 200);
ss_assert('A  the PUT really renamed it', DB::table('hrms_shifts')->where('id', $sSpare)->value('name') === 'ss4 T3 Spare Renamed');
call('DELETE /api/shifts/{id}', $w, 'DELETE', "api/shifts/$sDoom", [], 200);
ss_assert('A  the DELETE soft-deleted it', DB::table('hrms_shifts')->where('id', $sDoom)->value('deleted_at') !== null);
call('DELETE /api/shifts/{id} again', $w, 'DELETE', "api/shifts/$sDoom", [], 404, 'already gone');
$r = call('DELETE /api/shifts/{id} (has people)', $w, 'DELETE', "api/shifts/$general", [], 409, 'General has people');
$estBefore = (array) DB::table('tbluser')->where('id', $p['est2'])->first(array_merge(['shift_id'], SS_USER_COLS));
$r = call('POST /api/shifts/assign (preview)', $w, 'POST', 'api/shifts/assign', ['json' => ['shift_id' => $sAssign, 'employee_ids' => [$p['est2']], 'preview' => true]], 200, 'preview writes nothing');
ss_assert('A  preview wrote nothing to est2', (array) DB::table('tbluser')->where('id', $p['est2'])->first(array_merge(['shift_id'], SS_USER_COLS)) === $estBefore);
$r = call('POST /api/shifts/assign (99904 shift)', $w, 'POST', 'api/shifts/assign', ['json' => ['shift_id' => $sAssign, 'employee_ids' => [$p['est2']]]], 200);
ss_assert('A  assign put est2 on Mon-Fri 10:00-18:00 with the shift label', ss_raw_week((object) DB::table('tbluser')->where('id', $p['est2'])->first(SS_USER_COLS)) === array_merge(array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], '10:00-18:00'), ['saturday' => '-', 'sunday' => '-']) && (int) DB::table('tbluser')->where('id', $p['est2'])->value('shift_id') === $sAssign, ss_week_str(ss_raw_week((object) DB::table('tbluser')->where('id', $p['est2'])->first(SS_USER_COLS))));
call('POST /api/shifts/check', $w, 'POST', 'api/shifts/check', ['json' => $checkBody], 200);
$r = call('GET .../schedule-overview', $w, 'GET', 'api/attendance/admin/schedule-overview', ['query' => ['per_page' => 200]], 200);
ss_say('   overview counts: ' . json_encode($r['json']['data']['meta']['counts'] ?? null));
$ovDrift = collect($r['json']['data']['employees'] ?? [])->firstWhere('user_id', $p['est3']);
ss_assert('A  overview flags est3 as drift', $ovDrift && $ovDrift['drift'] === true, json_encode(['drift' => $ovDrift['drift'] ?? null]));
call('GET .../schedule-overview?department_id=D1', $w, 'GET', 'api/attendance/admin/schedule-overview', ['query' => ['department_id' => $d1]], 200);
$r = call('GET .../schedule-history?user_id=', $w, 'GET', 'api/attendance/admin/schedule-history', ['query' => ['user_id' => $p['est2']]], 200, 'est2 has history now');
ss_say('   est2 history rows: ' . count($r['json']['data'] ?? []) . ' ' . json_encode(array_map(fn ($h) => [$h['kind'], $h['valid_from'], $h['valid_to'], $h['source']], $r['json']['data'] ?? [])));
$r = call('POST .../schedule-drift/resolve', $w, 'POST', 'api/attendance/admin/schedule-drift/resolve', ['json' => ['user_id' => $p['est3'], 'choice' => 'use_shift']], 200);
ss_assert('A  est3 now on General\'s Saturday 09:00-14:00', ss_raw_week((object) DB::table('tbluser')->where('id', $p['est3'])->first(SS_USER_COLS))['saturday'] === '09:00-14:00');
call('GET .../department-defaults', $w, 'GET', 'api/attendance/admin/department-defaults', [], 200);
call('PUT .../department-defaults (99904 dept)', $w, 'PUT', 'api/attendance/admin/department-defaults', ['json' => ['department_id' => $d2, 'shift_id' => $morning]], 200);
call('GET .../schedule-settings', $w, 'GET', 'api/attendance/admin/schedule-settings', [], 200);
call('PUT .../schedule-settings', $w, 'PUT', 'api/attendance/admin/schedule-settings', ['json' => ['compliance_pack' => 'osh_code']], 200);
call('PUT .../schedule-settings (back)', $w, 'PUT', 'api/attendance/admin/schedule-settings', ['json' => ['compliance_pack' => 'gujarat_shops']], 200, 'put back');
call('GET .../employees-management/reference-data', $w, 'GET', 'api/employees-management/reference-data', [], 200);
call('GET .../employees-management/{id}', $w, 'GET', 'api/employees-management/' . $p['est1'], [], 200);
$r = call('POST .../employees-management', $w, 'POST', 'api/employees-management', ['json' => ['first_name' => 'ss4new', 'last_name' => 'Sample', 'email' => 'ss_99904_new@example.test', 'user_profile_id' => $O['profiles']['employee'], 'department_id' => $d1, 'shift_id' => $morning]], 201, 'with a shift');
$newA = (int) ($r['json']['data']['id'] ?? 0);
$nu = (object) DB::table('tbluser')->where('id', $newA)->first(array_merge(['shift_id'], SS_USER_COLS));
ss_assert('A  the new person got Morning through the writer (06:00-14:00 Mon-Fri, shift_id)', ss_raw_week($nu)['monday'] === '06:00-14:00' && (int) $nu->shift_id === $morning && ($r['json']['data']['invite'] ?? '') !== 'email' && ($r['json']['data']['schedule_saved'] ?? false) === true, ss_week_str(ss_raw_week($nu)) . ' invite=' . ($r['json']['data']['invite'] ?? '?'));
$r = call('PUT .../employees-management/{id}', $w, 'PUT', 'api/employees-management/' . $p['est1'], ['json' => ['last_name' => 'Sample2']], 200);
ss_assert('A  a PUT without schedule/shift left est1\'s 21 columns exactly as they were (contract 3.5)', (array) DB::table('tbluser')->where('id', $p['est1'])->first(SS_USER_COLS) === $colleagueBefore);
call('GET .../my-office-hours', $w, 'GET', 'api/attendance/my-office-hours', [], 200);
call('GET .../admin/grid?month=2026-12', $w, 'GET', 'api/attendance/admin/grid', ['query' => ['month' => '2026-12', 'per_page' => 200]], 200);
call('GET employee-attendance-monthly-report', $w, 'GET', 'api/employee-attendance-monthly-report', ['query' => ['sub_institute_id' => SS_ORG, 'user_id' => $O['hired']['a'], 'month' => '2026-12']], 200);
call('GET .../admin/schedules', $w, 'GET', 'api/attendance/admin/schedules', [], 200);
call('POST .../admin/schedules/preview (99904 dept)', $w, 'POST', 'api/attendance/admin/schedules/preview', ['json' => ['department_id' => $d1, 'weekdays' => ['monday']]], [200, 404, 422], 'depends on a saved template');
call('POST .../admin/schedules/apply (99904 dept)', $w, 'POST', 'api/attendance/admin/schedules/apply', ['json' => ['department_id' => $d1, 'weekdays' => ['monday']]], [200, 404, 422], 'depends on a saved template');
// HR (hr_manager) passes the same gate
call('GET .../schedule-overview', 'H', 'GET', 'api/attendance/admin/schedule-overview', ['query' => ['per_page' => 5]], 200, 'HR manager of 99904');
call('POST /api/shifts/assign (preview)', 'H', 'POST', 'api/shifts/assign', ['json' => ['shift_id' => $sAssign, 'employee_ids' => [$p['est2']], 'preview' => true]], 200, 'HR manager of 99904');

// ============================================================ PHASE 3: the right administrator with 99905's ids
ss_say('');
ss_say('##### PHASE 3: the right administrator (99904) using 99905\'s ids: every one must be refused and 99905 must not change');
$F2 = snap_org(SS_FOREIGN);
$S2 = snap_org(SS_ORG);
$w = 'A';
call('POST /api/shifts/assign (99905 shift)', $w, 'POST', 'api/shifts/assign', ['json' => ['shift_id' => $fShift, 'employee_ids' => [$p['est1'], $p['est2']]]], 404, 'a foreign shift cannot assign 99904 people');
ss_assert('A  est1/est2 not put on the foreign shift', (int) DB::table('tbluser')->whereIn('id', [$p['est1'], $p['est2']])->where('shift_id', $fShift)->count() === 0);
call('POST /api/shifts/assign (99904 shift, 99905 people)', $w, 'POST', 'api/shifts/assign', ['json' => ['shift_id' => $sAssign, 'employee_ids' => [$fE1, $fAdmin]]], 200, 'own shift, foreign people');
ss_assert('A  99905 people untouched (not found, updated 0)', snap_org(SS_FOREIGN) === $F2);
call('PUT .../department-defaults (99905 dept)', $w, 'PUT', 'api/attendance/admin/department-defaults', ['json' => ['department_id' => $f1, 'shift_id' => $morning]], 404, 'a foreign department cannot be saved as a default');
call('PUT .../department-defaults (99905 shift)', $w, 'PUT', 'api/attendance/admin/department-defaults', ['json' => ['department_id' => $d1, 'shift_id' => $fShift]], 404, 'a foreign shift cannot be a default');
ss_assert('A  no default row names a 99905 department or shift', DB::table('hrms_department_shift_defaults')->where(fn ($q) => $q->where('department_id', $f1)->orWhere('shift_id', $fShift))->count() === 0);
call('PUT /api/shifts/{id} (99905 shift)', $w, 'PUT', "api/shifts/$fShift", ['json' => ['name' => 'hijack', 'start_time' => '01:00', 'end_time' => '02:00']], 404);
call('DELETE /api/shifts/{id} (99905 shift)', $w, 'DELETE', "api/shifts/$fShift", [], 404);
call('GET .../schedule-history (99905 user)', $w, 'GET', 'api/attendance/admin/schedule-history', ['query' => ['user_id' => $fE1]], 404);
call('POST .../schedule-drift/resolve (99905 user)', $w, 'POST', 'api/attendance/admin/schedule-drift/resolve', ['json' => ['user_id' => $fE1, 'choice' => 'keep_hours']], 404);
call('GET .../employees-management/{id} (99905 user)', $w, 'GET', 'api/employees-management/' . $fE1, [], 404);
call('PUT .../employees-management/{id} (99905 user)', $w, 'PUT', 'api/employees-management/' . $fE1, ['json' => ['last_name' => 'Hijacked']], 404);
foreach ([['department_id', $f1], ['shift_id', $fShift], ['user_profile_id', $Fo['profiles']['employee']], ['reporting_manager_id', $fE1]] as [$field, $val]) {
    $b = ['first_name' => 'ss4x', 'last_name' => 'Sample', 'email' => "ss_99904_x{$field}@example.test", 'user_profile_id' => $O['profiles']['employee']];
    $b[$field] = $val;
    call("POST .../employees-management ($field of 99905)", $w, 'POST', 'api/employees-management', ['json' => $b], 422, '99904 admin using a 99905 id');
}
call('POST .../admin/schedules/preview (99905 dept)', $w, 'POST', 'api/attendance/admin/schedules/preview', ['json' => ['department_id' => $f1, 'weekdays' => ['monday']]], 404);
call('GET employee-attendance-monthly-report (99905 user)', $w, 'GET', 'api/employee-attendance-monthly-report', ['query' => ['sub_institute_id' => SS_FOREIGN, 'user_id' => $fE1, 'month' => '2026-12']], 404, 'asking for a 99905 person while naming 99905');
ss_assert('PHASE 3 END: 99905 unchanged byte for byte by the 99904 admin\'s attempts', snap_diff($F2, snap_org(SS_FOREIGN)) === [], json_encode(snap_diff($F2, snap_org(SS_FOREIGN))));
ss_assert('PHASE 3 END: 99904 changed only by the permitted (refused) calls: none (no part changed)', snap_diff($S2, snap_org(SS_ORG)) === [], json_encode(snap_diff($S2, snap_org(SS_ORG))));

// ============================================================ PHASE 4: a colleague read by a plain Employee
ss_say('');
ss_say('##### PHASE 4: GET /api/employees-management/{id} by an Employee about a COLLEAGUE (known pre-existing gap)');
$r = ss_http('GET', 'api/employees-management/' . $p['est1'], $tok['E']);
$d = $r['json']['data'] ?? [];
ss_say('status ' . $r['status'] . '; the caller is the employee "viewer" (id ' . $p['viewer'] . '), the subject is a colleague (id ' . $p['est1'] . ')');
ss_say('top-level keys (' . count($d) . '): ' . implode(', ', array_keys($d)));
$sum = $d['schedule_summary'] ?? [];
ss_say('schedule_summary keys: ' . implode(', ', array_keys($sum)));
ss_say('schedule_summary (no week): ' . json_encode(array_diff_key($sum, ['week' => 1, 'drift_detail' => 1])));
$cols21 = array_merge(SS_USER_COLS, ['shift_id']);
$present21 = array_values(array_intersect($cols21, array_keys($d)));
ss_say('the 21 roster columns + shift_id in the response: ' . count($present21) . ' of 22 (already exposed before the merge by the same route)');
ss_say('beyond the 21 columns schedule_summary adds: shift_name=' . var_export($sum['shift_name'] ?? null, true) . ' color=' . var_export($sum['color'] ?? null, true) . ' category=' . var_export($sum['category'] ?? null, true) . ' kind=' . var_export($sum['kind'] ?? null, true) . ' drift=' . var_export($sum['drift'] ?? null, true) . ' drift_detail=' . json_encode($sum['drift_detail'] ?? null) . ' source=' . var_export($sum['source'] ?? null, true) . ' since=' . var_export($sum['since'] ?? null, true) . ' has_assignment=' . var_export($sum['has_assignment'] ?? null, true));
$sensitive = array_values(array_intersect(['birthdate', 'address', 'address_2', 'pincode', 'bank_name', 'branch_name', 'email', 'mobile', 'employee_no', 'gender', 'qualification', 'last_login', 'total_experience', 'reporting_manager_id', 'joined_date'], array_keys($d)));
ss_say('personal fields the same response already returns to ANY token of the organisation (pre-existing): ' . implode(', ', $sensitive));
ss_assert('E  can read a colleague (known gap, status 200)', $r['status'] === 200);
$weekFromSummary = ss_list_week($sum['week'] ?? []);
ss_assert('schedule_summary.week carries no information beyond the 21 columns (same seven day hours)', $weekFromSummary === ss_raw_week($d));
// and the same colleague asked about by the foreign admin: 404 (already above). Employees of 99904 asking for a person of 99905:
$r5 = ss_http('GET', 'api/employees-management/' . $fE1, $tok['E']);
ss_assert('E  asking for a 99905 person -> 404', $r5['status'] === 404, 'status ' . $r5['status']);

// ============================================================ matrix
ss_say('');
ss_say('##### STATUS-CODE MATRIX (N no token, E employee, F foreign admin 99905 on 99904 ids, A right admin)');
ss_say(str_pad('route', 56) . str_pad('N', 6) . str_pad('E', 6) . str_pad('F', 6) . str_pad('A', 6) . 'H');
foreach ($matrix as $route => $by) {
    ss_say(str_pad($route, 56) . str_pad((string) ($by['N'] ?? '-'), 6) . str_pad((string) ($by['E'] ?? '-'), 6) . str_pad((string) ($by['F'] ?? '-'), 6) . str_pad((string) ($by['A'] ?? '-'), 6) . ($by['H'] ?? '-'));
}
ss_state_save($s);
ss_say('');
ss_say("T3: pass {$GLOBALS['ss_pass']} fail {$GLOBALS['ss_fail']}");
