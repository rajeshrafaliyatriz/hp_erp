<?php
/**
 * T2 part 2 over REAL HTTP on 127.0.0.1:8090 with real tokens: do the five screens say the same about the people hired in (a) and (c)?
 * Then punch in/out as those people and compare my-attendance, the HR grid and the monthly report; then the grace switch.
 */
require __DIR__ . '/ss_t23_lib.php';

use App\Models\auth\tbluserModel;
use App\Services\Attendance\RosterTimeline;

ss_open_log('ss_t2_screens_output.txt');
$s = ss_state();
$admin = $s['org']['tokens']['admin'];
$who = [
    'a' => ['id' => $s['org']['hired']['a'], 'tok' => $s['org']['tokens']['hire_a'], 'shift' => 'ss4 Morning', 'week' => ['monday' => '06:00-14:00', 'tuesday' => '06:00-14:00', 'wednesday' => '06:00-14:00', 'thursday' => '06:00-14:00', 'friday' => '06:00-14:00', 'saturday' => '-', 'sunday' => '-']],
    'c' => ['id' => $s['org']['hired']['c'], 'tok' => $s['org']['tokens']['hire_c'], 'shift' => 'ss4 General', 'week' => ['monday' => '09:00-18:00', 'tuesday' => '09:00-18:00', 'wednesday' => '09:00-18:00', 'thursday' => '09:00-18:00', 'friday' => '09:00-18:00', 'saturday' => '09:00-14:00', 'sunday' => '-']],
];
$month = '2026-12';
$weekdayDate = ['monday' => '2026-12-14', 'tuesday' => '2026-12-15', 'wednesday' => '2026-12-16', 'thursday' => '2026-12-17', 'friday' => '2026-12-18', 'saturday' => '2026-12-19', 'sunday' => '2026-12-20'];
$today = now()->toDateString();   // 2026-12-22, a Tuesday
ss_say("today $today (" . now()->format('l') . "), month $month; server http://127.0.0.1:8090");

$health = ss_http('GET', 'api/shifts', $admin);
ss_assert('API server answers on 8090 with the 99904 admin token', $health['status'] === 200, 'status ' . $health['status'] . ' in ' . $health['ms'] . ' ms');

// ---------------------------------------------------------------------------------------------------------------------------------------------
ss_say('');
ss_say('##### PART A: what each screen says about the shift name and the week (before any punch)');
$ov = ss_http('GET', 'api/attendance/admin/schedule-overview', $admin, ['query' => ['per_page' => 200]]);
ss_assert('GET schedule-overview as admin -> 200', $ov['status'] === 200, 'status ' . $ov['status']);
$ovBy = collect($ov['json']['data']['employees'] ?? [])->keyBy('user_id');
$table = [];
foreach ($who as $k => $w) {
    $id = $w['id'];
    $row = [];
    // 1 overview
    $e = $ovBy[$id] ?? null;
    $row['schedule-overview'] = ['name' => $e['shift_name'] ?? null, 'week' => $e ? ss_list_week($e['week']) : null, 'extra' => $e ? "kind={$e['kind']} drift=" . var_export($e['drift'], true) . " source={$e['source']} since={$e['since']}" : 'NOT LISTED'];
    // 2 directory detail
    $d = ss_http('GET', "api/employees-management/$id", $admin);
    $dd = $d['json']['data'] ?? [];
    $row['employees-management/{id}'] = ['name' => ($dd['schedule_summary']['shift_name'] ?? null), 'week' => $d['status'] === 200 ? ss_raw_week($dd) : null, 'extra' => 'legacy shift_name=' . ($dd['shift_name'] ?? 'null') . '; schedule_summary.week=' . ss_week_str(ss_list_week($dd['schedule_summary']['week'] ?? [])) . ' kind=' . ($dd['schedule_summary']['kind'] ?? '?')];
    // 3 my office hours (as the person)
    $m = ss_http('GET', 'api/attendance/my-office-hours', $w['tok']);
    $md = $m['json']['data'] ?? [];
    $row['my-office-hours (person)'] = ['name' => $md['shift']['name'] ?? null, 'week' => ss_list_week($md['week'] ?? []), 'extra' => 'kind=' . ($md['kind'] ?? '?') . ' has_schedule=' . var_export($md['has_schedule'] ?? null, true) . ' current(21 col)=' . ss_week_str(ss_list_week($md['current'] ?? []))];
    // 4 self-summary (as the person): today's expected hours only
    $ssum = ss_http('GET', 'api/attendance/self-summary', $w['tok']);
    $sh = $ssum['json']['shift'] ?? [];
    $row['self-summary (person, today only)'] = ['name' => '(no name in this response)', 'week' => null, 'extra' => 'today ' . $today . ': is_working_day=' . var_export($sh['is_working_day'] ?? null, true) . ' expected ' . ($sh['expected_in'] ?? '-') . '-' . ($sh['expected_out'] ?? '-') . ' source=' . ($sh['source'] ?? '?'), 'today' => ($sh['is_working_day'] ?? false) ? ($sh['expected_in'] . '-' . $sh['expected_out']) : '-'];
    // 5 HR grid (as admin): per weekday, sampled on Dec 14..20
    $g = ss_http('GET', 'api/attendance/admin/grid', $admin, ['query' => ['month' => $month, 'per_page' => 200]]);
    $ge = collect($g['json']['data']['employees'] ?? [])->keyBy('user_id')[$id] ?? null;
    $gw = array_fill_keys(SS_DAYS, '?');
    if ($ge) {
        foreach ($weekdayDate as $day => $date) { $c = $ge['days'][$date] ?? null; $gw[$day] = $c && $c['shift_in'] ? $c['shift_in'] . '-' . $c['shift_out'] : '-'; }
    }
    $row['admin/grid (admin)'] = ['name' => '(no name in this response)', 'week' => $ge ? $gw : null, 'extra' => 'has_roster=' . var_export($ge['has_roster'] ?? null, true) . ' (shift_in/out sampled on 14-20 Dec)'];
    $table[$k] = $row;

    ss_say('');
    ss_say("--- hire ($k), user $id, expected shift '{$w['shift']}', brief week: " . ss_week_str($w['week']));
    foreach ($row as $screen => $v) {
        ss_say(str_pad($screen, 38) . ' | name: ' . str_pad((string) ($v['name'] ?? 'null'), 24) . ' | week: ' . ($v['week'] ? ss_week_str($v['week']) : '(see extra)') . '  || ' . $v['extra']);
    }
    foreach (['schedule-overview', 'employees-management/{id}', 'my-office-hours (person)'] as $screen) {
        ss_assert("($k) $screen shift name = '{$w['shift']}'", ($row[$screen]['name'] ?? null) === $w['shift'], (string) ($row[$screen]['name'] ?? 'null'));
    }
    foreach (['schedule-overview', 'employees-management/{id}', 'my-office-hours (person)', 'admin/grid (admin)'] as $screen) {
        ss_assert("($k) $screen week = the brief", ($row[$screen]['week'] ?? null) === $w['week'], $row[$screen]['week'] ? ss_week_str($row[$screen]['week']) : 'none');
    }
    $todayKey = strtolower(now()->format('l'));
    ss_assert("($k) self-summary today's hours = the brief's " . ucfirst($todayKey), ($row['self-summary (person, today only)']['today'] ?? null) === $w['week'][$todayKey], (string) ($row['self-summary (person, today only)']['today'] ?? 'null'));
}
$s['org']['screens_partA'] = array_map(fn ($r) => array_map(fn ($v) => ['name' => $v['name'], 'week' => $v['week'] ? ss_week_str($v['week']) : null], $r), $table);

// ---------------------------------------------------------------------------------------------------------------------------------------------
ss_say('');
ss_say('##### PART B: punch in/out as the person over HTTP, then read the same day on three screens (grace OFF, the default)');
$plan = [
    // key, date, in, out, expected start from the brief (HH:MM), note
    ['a', '2026-12-16', '05:58', '14:00', '06:00', 'Wed, 2 min early'],
    ['a', '2026-12-19', '07:00', '12:00', null, 'Sat is a day off for Morning: no lateness'],
    ['a', '2026-12-21', '06:25', '14:00', '06:00', 'Mon, 25 min late'],
    ['a', $today, '06:05', null, '06:00', 'today Tue, 5 min late, grace OFF'],
    ['c', '2026-12-16', '08:55', '18:00', '09:00', 'Wed, 5 min early'],
    ['c', '2026-12-19', '09:25', '14:00', '09:00', 'Sat (own start 09:00), 25 min late'],
    ['c', '2026-12-21', '09:25', '18:00', '09:00', 'Mon, 25 min late'],
    ['c', $today, '09:05', null, '09:00', 'today Tue, 5 min late, grace OFF'],
];
foreach ($plan as [$k, $date, $in, $out, $start, $note]) {
    $w = $who[$k];
    $r = ss_http('POST', 'api/attendance/punch-in', $w['tok'], ['json' => ['employee' => $w['id'], 'indate' => $date, 'intime' => $in]]);
    ss_assert("punch-in ($k) $date $in -> 200", $r['status'] === 200 && ($r['json']['status'] ?? 0) === 1, 'status ' . $r['status'] . ' ' . ($r['json']['message'] ?? $r['raw']));
    if ($out !== null) {
        $r2 = ss_http('POST', 'api/attendance/punch-out', $w['tok'], ['json' => ['employee' => $w['id'], 'outdate' => $date, 'outtime' => $out]]);
        ss_assert("punch-out ($k) $date $out -> 200", $r2['status'] === 200 && ($r2['json']['status'] ?? 0) === 1, 'status ' . $r2['status']);
    }
}
// somebody else's id is refused (G-ATT-SEC-01), a quick sanity of the punch route itself
$r = ss_http('POST', 'api/attendance/punch-in', $who['a']['tok'], ['json' => ['employee' => $who['c']['id'], 'indate' => '2026-12-17', 'intime' => '06:00']]);
ss_assert('punch-in for a colleague -> 403', $r['status'] === 403, 'status ' . $r['status']);

$readThree = function (string $label) use ($who, $plan, $admin, $month, $today) {
    $out = [];
    foreach (['a', 'c'] as $k) {
        $w = $who[$k];
        $my = ss_http('GET', 'api/attendance/my-attendance', $w['tok'], ['query' => ['from_date' => '2026-12-01', 'to_date' => '2026-12-31']]);
        $grid = ss_http('GET', 'api/attendance/admin/grid', $admin, ['query' => ['month' => $month, 'per_page' => 200]]);
        $mon = ss_http('GET', 'api/employee-attendance-monthly-report', $admin, ['query' => ['sub_institute_id' => SS_ORG, 'user_id' => $w['id'], 'month' => $month]]);
        $cal = collect($my['json']['calendar'] ?? [])->keyBy('date');
        $gridRow = collect($grid['json']['data']['employees'] ?? [])->keyBy('user_id')[$w['id']] ?? null;
        $monDays = collect($mon['json']['data']['daily_report'] ?? [])->keyBy('date');
        $ssum = ss_http('GET', 'api/attendance/self-summary', $w['tok']);
        $out[$k] = ['my' => $my, 'grid' => $grid, 'mon' => $mon, 'cal' => $cal, 'gridRow' => $gridRow, 'monDays' => $monDays, 'ssum' => $ssum];
    }

    return $out;
};

$minutes = fn (string $hm) => ((int) substr($hm, 0, 2)) * 60 + (int) substr($hm, 3, 2);
$check = function (string $label, array $read) use ($plan, $who, $minutes) {
    ss_say('');
    ss_say("--- $label");
    ss_say(str_pad('who date punch', 22) . str_pad('expected', 9) . str_pad('oracle', 14) . str_pad('my-attendance', 16) . str_pad('HR grid (late,min)', 24) . 'monthly report (late, shift_time, in)');
    foreach ($plan as [$k, $date, $in, $out, $start, $note]) {
        $r = $read[$k];
        $oracleLate = $start !== null ? max(0, $minutes($in) - $minutes($start)) : 0;
        $myStatus = $r['cal'][$date]['status'] ?? null;
        $gc = $r['gridRow']['days'][$date] ?? null;
        $md = $r['monDays'][$date] ?? null;
        ss_say(str_pad("($k) $date $in", 22) . str_pad($start ?? 'off', 9) . str_pad($oracleLate > 0 ? "late $oracleLate" : 'not late', 14)
            . str_pad((string) $myStatus, 16)
            . str_pad($gc ? ('late=' . var_export($gc['is_late'], true) . ' min=' . $gc['late_minutes'] . ' st=' . $gc['status']) : 'no cell', 24)
            . ($md ? ('late=' . var_export($md['is_late'], true) . ' shift_time=' . var_export($md['shift_time'], true) . ' in=' . $md['punchin_time'] . ' st=' . $md['status']) : 'no row') . "   // $note");
        $oracleIsLate = $oracleLate > 0;
        ss_assert("[$label] ($k) $date my-attendance says " . ($oracleIsLate ? 'late' : 'not late') . " (status late/present)", ($myStatus === 'late') === $oracleIsLate && in_array($myStatus, ['late', 'present'], true), (string) $myStatus);
        ss_assert("[$label] ($k) $date HR grid is_late=" . var_export($oracleIsLate, true) . " late_minutes=$oracleLate", $gc && $gc['is_late'] === $oracleIsLate && (int) $gc['late_minutes'] === $oracleLate, $gc ? json_encode(['is_late' => $gc['is_late'], 'late_minutes' => $gc['late_minutes']]) : 'no cell');
        ss_assert("[$label] ($k) $date monthly report is_late=" . var_export($oracleIsLate, true), $md && $md['is_late'] === $oracleIsLate, $md ? json_encode(['is_late' => $md['is_late'], 'shift_time' => $md['shift_time']]) : 'no row');
        if ($md && $start !== null && $md['punchin_time']) {
            // the monthly report has no late_minutes: derive from its own two fields
            $derived = max(0, $minutes($md['punchin_time']) - $minutes($md['shift_time']));
            ss_assert("[$label] ($k) $date monthly report punchin_time - shift_time = $oracleLate min (derived: the report has no late_minutes field)", $derived === $oracleLate, "derived $derived");
        }
    }
    foreach (['a' => 2, 'c' => 3] as $k => $expected) {
        $alerts = $read[$k]['ssum']['json']['alerts'] ?? [];
        $late = collect($alerts)->firstWhere('id', 'late-arrivals');
        $n = $late ? (int) preg_replace('/\D.*/', '', $late['text']) : 0;
        ss_assert("[$label] ($k) self-summary alert 'late arrivals this month' = $expected", $n === $expected, $late['text'] ?? 'no late alert');
    }
};

$read = $readThree('grace off');
$check('grace OFF (default)', $read);

// ---------------------------------------------------------------------------------------------------------------------------------------------
ss_say('');
ss_say('##### PART C: the grace switch is effective from NEXT month only');
$g0 = ss_http('GET', 'api/attendance/admin/schedule-settings', $admin);
ss_say('GET schedule-settings (default): ' . json_encode($g0['json']['data'] ?? null));
ss_assert('default settings: gujarat_shops, grace off, no start month', ($g0['json']['data'] ?? null) === ['compliance_pack' => 'gujarat_shops', 'grace_enabled' => false, 'grace_from' => null], json_encode($g0['json']['data'] ?? null));
$p1 = ss_http('PUT', 'api/attendance/admin/schedule-settings', $admin, ['json' => ['grace_enabled' => true, 'grace_from' => $month]]);
ss_assert('PUT grace_enabled=true grace_from=2026-12 (this month) is REFUSED (422)', $p1['status'] === 422, 'status ' . $p1['status'] . ' ' . ($p1['json']['message'] ?? ''));
$g1 = ss_http('GET', 'api/attendance/admin/schedule-settings', $admin);
ss_assert('a refused PUT changed nothing', ($g1['json']['data'] ?? null) === ['compliance_pack' => 'gujarat_shops', 'grace_enabled' => false, 'grace_from' => null], json_encode($g1['json']['data'] ?? null));
$nextMonth = now()->startOfMonth()->addMonth()->format('Y-m');
$p2 = ss_http('PUT', 'api/attendance/admin/schedule-settings', $admin, ['json' => ['grace_enabled' => true, 'grace_from' => $nextMonth]]);
ss_assert("PUT grace_enabled=true grace_from=$nextMonth -> 200", $p2['status'] === 200 && ($p2['json']['data']['grace_enabled'] ?? null) === true && ($p2['json']['data']['grace_from'] ?? null) === $nextMonth, 'status ' . $p2['status'] . ' ' . json_encode($p2['json']['data'] ?? null));
ss_say('the shifts both carry grace_minutes=10, so if grace applied to December a 5-minute-late punch would read NOT late.');
$read2 = $readThree('grace on');
$check('grace switch ON (from ' . $nextMonth . '): December must read exactly as before', $read2);

// unit level: the minutes the timeline would grant on a given date (a future date cannot be punched, it reads "upcoming")
foreach ($who as $k => $w) {
    $tl = RosterTimeline::load(SS_ORG, [$w['id']], '2026-12-01', '2027-01-31');
    $dec = [$tl->graceMinutes($w['id'], '2026-12-22'), $tl->graceMinutes($w['id'], '2026-12-31')];
    $jan = [$tl->graceMinutes($w['id'], '2027-01-01'), $tl->graceMinutes($w['id'], '2027-01-12')];
    ss_assert("($k) RosterTimeline grace minutes: 0 on 22 and 31 Dec, 10 on 1 and 12 Jan (unit-level, same class the readers use)", $dec === [0, 0] && $jan === [10, 10], 'dec ' . json_encode($dec) . ' jan ' . json_encode($jan));
    $ev = $tl->evaluate($w['id'], '2026-12-22', '2026-12-22 ' . ($k === 'a' ? '06:05' : '09:05') . ':00', null);
    ss_assert("($k) evaluate(today, 5 min after start) with the switch ON: still late, 5 minutes", $ev['is_late'] === true && $ev['late_minutes'] === 5, json_encode($ev));
}
// put the switch back
$p3 = ss_http('PUT', 'api/attendance/admin/schedule-settings', $admin, ['json' => ['grace_enabled' => false, 'grace_from' => null]]);
ss_assert('PUT grace_enabled=false grace_from=null -> 200 (put back)', $p3['status'] === 200 && ($p3['json']['data']['grace_enabled'] ?? null) === false, 'status ' . $p3['status']);
$audit = DB::table('g2g_event')->where('sub_institute_id', SS_ORG)->where('type', 'attendance.schedule_settings_saved')->count();
ss_say("audit events attendance.schedule_settings_saved for 99904: $audit");

// ---------------------------------------------------------------------------------------------------------------------------------------------
ss_say('');
ss_say('##### PART D: payroll-read column saturday_in_date of the people hired, as stored AFTER all of the above');
foreach (['a' => $who['a']['id'], 'b' => $s['org']['hired']['b'], 'c' => $who['c']['id'], 'd' => $s['org']['hired']['d']] as $k => $id) {
    $u = DB::table('tbluser')->where('id', $id)->first(['saturday', 'saturday_in_date', 'saturday_out_date']);
    ss_say("hire $k (user $id): saturday={$u->saturday} saturday_in_date=" . var_export($u->saturday_in_date, true) . ' saturday_out_date=' . var_export($u->saturday_out_date, true));
}
$attRows = DB::table('hrms_attendances')->where('sub_institute_id', SS_ORG)->count();
ss_say("hrms_attendances rows for 99904 now: $attRows");

// ---------------------------------------------------------------------------------------------------------------------------------------------
ss_say('');
ss_say('##### PART E (observation): hire (b) started on 2026-12-01, so the writer left a baseline "all off" period 1-21 Dec. What do the screens say about a punch on 15 Dec?');
$bId = $s['org']['hired']['b'];
$bTok = tbluserModel::find($bId)->createToken('ss_t23_hire_b', ['*'], now()->addHours(6))->plainTextToken;
$r = ss_http('POST', 'api/attendance/punch-in', $bTok, ['json' => ['employee' => $bId, 'indate' => '2026-12-15', 'intime' => '10:25']]);
$r2 = ss_http('POST', 'api/attendance/punch-out', $bTok, ['json' => ['employee' => $bId, 'outdate' => '2026-12-15', 'outtime' => '19:00']]);
$my = ss_http('GET', 'api/attendance/my-attendance', $bTok, ['query' => ['from_date' => '2026-12-01', 'to_date' => '2026-12-31']]);
$grid = ss_http('GET', 'api/attendance/admin/grid', $admin, ['query' => ['month' => $month, 'per_page' => 200]]);
$mon = ss_http('GET', 'api/employee-attendance-monthly-report', $admin, ['query' => ['sub_institute_id' => SS_ORG, 'user_id' => $bId, 'month' => $month]]);
$c15 = collect($my['json']['calendar'] ?? [])->keyBy('date')['2026-12-15'] ?? null;
$g15 = collect($grid['json']['data']['employees'] ?? [])->keyBy('user_id')[$bId]['days']['2026-12-15'] ?? null;
$m15 = collect($mon['json']['data']['daily_report'] ?? [])->keyBy('date')['2026-12-15'] ?? null;
$c22 = collect($my['json']['calendar'] ?? [])->keyBy('date')['2026-12-22'] ?? null;
ss_say('punch-in status ' . $r['status'] . ', punch-out status ' . $r2['status']);
ss_say('15 Dec (inside the baseline period): my-attendance status=' . var_export($c15['status'] ?? null, true) . ' is_working_day=' . var_export($c15['is_working_day'] ?? null, true) . ' | grid status=' . ($g15['status'] ?? '?') . ' shift_in=' . var_export($g15['shift_in'] ?? null, true) . ' is_late=' . var_export($g15['is_late'] ?? null, true) . ' | monthly status=' . ($m15['status'] ?? '?') . ' is_late=' . var_export($m15['is_late'] ?? null, true) . ' shift_time=' . var_export($m15['shift_time'] ?? null, true));
ss_say('22 Dec (today, open period): my-attendance is_working_day=' . var_export($c22['is_working_day'] ?? null, true));
ss_say('   (for the lead: a hire back-dated into the past gets an all-off baseline for the days before today, so those days read as "Schedule not set"/no lateness. By design of the baseline row; recorded, not asserted.)');

ss_state_save($s);
ss_say('');
ss_say("T2 screens: pass {$GLOBALS['ss_pass']} fail {$GLOBALS['ss_fail']}");
