<?php
/**
 * T3 addendum 2: the one CHANGED route that writes tbluser on an employee's say-so (office-hours request decision, now through RosterWriter, source employee_request),
 * the employee-set protection it creates, and the literal "first day of next month" grace_from.
 */
require __DIR__ . '/ss_t23_lib.php';

ss_open_log('ss_t3_addendum2_output.txt');
$s = ss_state();
$O = $s['org'];
$Fo = $s['foreign'];
$p = $O['people'];
$viewer = $p['viewer'];
$tok = ['N' => null, 'E' => $O['tokens']['viewer'], 'E2' => $O['tokens']['hire_a'], 'F' => $Fo['tokens']['admin'], 'A' => $O['tokens']['admin']];
$general = $O['shifts']['general'];
$week = fn () => ss_raw_week((object) DB::table('tbluser')->where('id', $GLOBALS['viewer'])->first(SS_USER_COLS));
$GLOBALS['viewer'] = $viewer;

ss_say('##### office-hours request -> decision (the route that writes the roster on an employee\'s request)');
$r = ss_http('GET', 'api/leave/roles', $tok['A']);
ss_say('seed of the leave roles for 99904 (GET /api/leave/roles as admin): status ' . $r['status']);

$before = $week();
ss_say('viewer\'s week before: ' . ss_week_str($before));
$r = ss_http('POST', 'api/attendance/office-hours-requests', $tok['E'], ['json' => ['reason' => 'ss probe: later start on Wednesday', 'week' => [['weekday' => 'wednesday', 'is_working' => true, 'in_time' => '10:00', 'out_time' => '19:00']]]]);
ss_assert('viewer POST office-hours-requests -> 201', $r['status'] === 201, 'status ' . $r['status'] . ' ' . ($r['json']['message'] ?? ''));
$reqId = (int) ($r['json']['data']['id'] ?? 0);
ss_assert('nothing changed in the roster until HR approves', $week() === $before);

$ghost = 999999999;
$d = fn (string $who, int $id) => ss_http('POST', "api/attendance/office-hours-requests/$id/decision", $tok[$who], ['json' => ['status' => 'approved']]);
ss_assert('decision: no token -> 401', $d('N', $reqId)['status'] === 401);
$x = $d('E2', $reqId);
ss_assert('decision: another plain Employee -> 403', $x['status'] === 403, 'status ' . $x['status'] . ' ' . ($x['json']['message'] ?? ''));
$x = $d('E', $reqId);
ss_assert('decision: the requester themself (Employee) -> 403', $x['status'] === 403, 'status ' . $x['status']);
$fReal = $d('F', $reqId);
$fGhost = $d('F', $ghost);
ss_assert('decision: administrator of 99905 on a 99904 request -> 404, identical to a non-existent request', $fReal['status'] === 404 && $fReal['json'] === $fGhost['json'] && $fReal['status'] === $fGhost['status'], json_encode($fReal['json']) . ' vs ' . json_encode($fGhost['json']));
ss_assert('decision: the foreign attempt left the request pending and the roster as it was', DB::table('hrms_employee_schedule_requests')->where('id', $reqId)->value('status') === 'pending' && $week() === $before);

$x = $d('A', $reqId);
ss_say('decision by the 99904 administrator: status ' . $x['status'] . ' ' . ($x['json']['message'] ?? ''));
if ($x['status'] === 200) {
    $after = $week();
    ss_say('viewer\'s week after: ' . ss_week_str($after));
    $expected = $before;
    $expected['wednesday'] = '10:00-19:00';
    ss_assert('approval changed Wednesday only (10:00-19:00)', $after === $expected, ss_week_str($after));
    $prov = DB::table('hrms_employee_roster_provenance')->where('sub_institute_id', SS_ORG)->where('user_id', $viewer)->get(['weekday', 'source', 'source_ref_id', 'set_by'])->map(fn ($r) => [$r->weekday, $r->source, (int) $r->source_ref_id, (int) $r->set_by])->all();
    ss_say('provenance: ' . json_encode($prov));
    ss_assert('provenance: wednesday source employee_request, ref = the request, set_by = the approver', $prov === [['wednesday', 'employee_request', $reqId, $p['admin']]], json_encode($prov));
    $hist = DB::table('hrms_shift_assignments')->where('sub_institute_id', SS_ORG)->where('user_id', $viewer)->orderBy('id')->get(['kind', 'valid_from', 'valid_to', 'source', 'note'])->map(fn ($r) => [$r->kind, substr($r->valid_from, 0, 10), $r->valid_to ? substr($r->valid_to, 0, 10) : null, $r->source, $r->note])->all();
    ss_say('assignment history: ' . json_encode($hist));
    ss_assert('history: baseline (joined 2024-02-01 .. yesterday) then a custom row from today, source employee_request', count($hist) === 2 && $hist[0][0] === 'baseline' && $hist[1][0] === 'custom' && $hist[1][3] === 'employee_request' && $hist[1][2] === null, json_encode($hist));
    $m = ss_http('GET', 'api/attendance/my-office-hours', $tok['E']);
    $mw = ss_list_week($m['json']['data']['week'] ?? []);
    ss_assert('my-office-hours (the person) now shows Wednesday 10:00-19:00 and kind custom', ($mw['wednesday'] ?? null) === '10:00-19:00' && ($m['json']['data']['kind'] ?? null) === 'custom', 'kind ' . ($m['json']['data']['kind'] ?? '?') . ' ' . ss_week_str($mw));

    // the employee-set protection: HR puts the person on General without override -> Wednesday is left alone
    $pv = ss_http('POST', 'api/shifts/assign', $tok['A'], ['json' => ['shift_id' => $general, 'employee_ids' => [$viewer], 'preview' => true]]);
    ss_say('preview of putting the viewer on General: ' . json_encode(array_intersect_key($pv['json']['data'] ?? [], array_flip(['employees', 'employees_touched', 'employees_left_alone', 'total_would_change', 'employees_left_alone_list']))));
    ss_assert('preview says the employee-set Wednesday would be left alone', ($pv['json']['data']['employees_left_alone'] ?? 0) === 1, json_encode($pv['json']['data']['employees_left_alone_list'] ?? null));
    $ap = ss_http('POST', 'api/shifts/assign', $tok['A'], ['json' => ['shift_id' => $general, 'employee_ids' => [$viewer]]]);
    $w2 = $week();
    ss_say('apply without override: ' . json_encode(array_intersect_key($ap['json'] ?? [], array_flip(['updated', 'unchanged', 'left_alone']))) . ' week ' . ss_week_str($w2));
    ss_assert('apply without override: Wednesday stays 10:00-19:00, the other days follow General, left_alone=1', $w2['wednesday'] === '10:00-19:00' && $w2['monday'] === '09:00-18:00' && $w2['saturday'] === '09:00-14:00' && ($ap['json']['left_alone'] ?? 0) === 1, ss_week_str($w2));
    $viewerShift = DB::table('tbluser')->where('id', $viewer)->value('shift_id');
    ss_say('shift_id of the viewer after (A-4: not exactly the shift week, so the label is not kept): ' . var_export($viewerShift, true));
    $ap2 = ss_http('POST', 'api/shifts/assign', $tok['A'], ['json' => ['shift_id' => $general, 'employee_ids' => [$viewer], 'override_employee_hours' => true]]);
    $w3 = $week();
    ss_assert('apply WITH override_employee_hours: Wednesday becomes 09:00-18:00 and the shift label is set', $w3['wednesday'] === '09:00-18:00' && (int) DB::table('tbluser')->where('id', $viewer)->value('shift_id') === $general, ss_week_str($w3) . ' updated=' . ($ap2['json']['updated'] ?? '?'));
} else {
    ss_say('(approval refused for this sentinel organisation: ' . ($x['json']['message'] ?? '') . '; the leave-permission matrix of the organisation decides. Recorded, not asserted.)');
}

ss_say('');
ss_say('##### grace_from written literally as the first day of next month');
$nextFirst = now()->startOfMonth()->addMonth()->toDateString();
$r = ss_http('PUT', 'api/attendance/admin/schedule-settings', $tok['A'], ['json' => ['grace_enabled' => true, 'grace_from' => $nextFirst]]);
ss_say("PUT grace_from=$nextFirst -> status {$r['status']} " . ($r['json']['message'] ?? ''));
ss_assert("grace_from='$nextFirst' (YYYY-MM-DD) is refused with 422: the contract's format is YYYY-MM", $r['status'] === 422);
$r = ss_http('GET', 'api/attendance/admin/schedule-settings', $tok['A']);
ss_assert('and the settings are still off / no start month after the refusal', ($r['json']['data']['grace_enabled'] ?? null) === false && ($r['json']['data']['grace_from'] ?? 'x') === null, json_encode($r['json']['data'] ?? null));
$r = ss_http('PUT', 'api/attendance/admin/schedule-settings', $tok['A'], ['json' => ['grace_enabled' => true]]);
ss_say('PUT grace_enabled=true with NO grace_from -> status ' . $r['status'] . ' ' . json_encode($r['json']['data'] ?? null));
ss_assert('grace on without a start month starts NEXT month (' . now()->startOfMonth()->addMonth()->format('Y-m') . ')', ($r['json']['data']['grace_from'] ?? null) === now()->startOfMonth()->addMonth()->format('Y-m'));
$r = ss_http('PUT', 'api/attendance/admin/schedule-settings', $tok['A'], ['json' => ['grace_enabled' => false, 'grace_from' => null]]);
ss_assert('put back off', ($r['json']['data']['grace_enabled'] ?? null) === false && ($r['json']['data']['grace_from'] ?? 'x') === null);
ss_say('');
ss_say("T3 addendum 2: pass {$GLOBALS['ss_pass']} fail {$GLOBALS['ss_fail']}");
