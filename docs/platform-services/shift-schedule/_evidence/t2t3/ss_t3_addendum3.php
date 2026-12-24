<?php
/**
 * T3 addendum 3: repeats the assertions of addendum 2 that were wrong in the PROBE (not in the product); addendum 2's output keeps its 3 FAIL lines on purpose (1: the 403-vs-404
 * expectation below, 2 and 3: the `?? 'x'` bug below):
 *  - the foreign administrator's decision on a 99904 request: 99905 had no leave roles yet, so the first answer was a 403 that came BEFORE the tenant lookup (identical for a real and a ghost id);
 *    here 99905's roles are seeded first, so the 404 path itself is exercised on a still PENDING request;
 *  - `?? 'x'` treats a stored null as missing, so "grace_from is null" read as a failure although the value was right.
 */
require __DIR__ . '/ss_t23_lib.php';

ss_open_log('ss_t3_addendum3_output.txt');
$s = ss_state();
$O = $s['org'];
$Fo = $s['foreign'];
$p = $O['people'];
$viewer = $p['viewer'];
$tokE = $O['tokens']['viewer'];
$tokF = $Fo['tokens']['admin'];
$tokA = $O['tokens']['admin'];
$week = fn () => ss_raw_week((object) DB::table('tbluser')->where('id', $viewer)->first(SS_USER_COLS));

$r = ss_http('GET', 'api/leave/roles', $tokF);
ss_say('seed of the leave roles for 99905 (GET /api/leave/roles as its admin): status ' . $r['status']);
$before = $week();
$r = ss_http('POST', 'api/attendance/office-hours-requests', $tokE, ['json' => ['reason' => 'ss probe: Thursday', 'week' => [['weekday' => 'thursday', 'is_working' => true, 'in_time' => '08:00', 'out_time' => '17:00']]]]);
$reqId = (int) ($r['json']['data']['id'] ?? 0);
ss_assert('viewer raised a new (pending) request', $r['status'] === 201 && $reqId > 0, 'id ' . $reqId);
$ghost = 999999999;
$d = fn (string $tok, int $id) => ss_http('POST', "api/attendance/office-hours-requests/$id/decision", $tok, ['json' => ['status' => 'approved']]);
$fr = $d($tokF, $reqId);
$fg = $d($tokF, $ghost);
ss_say('foreign admin, real 99904 request: ' . $fr['status'] . ' ' . json_encode($fr['json']) . ' | non-existent request: ' . $fg['status'] . ' ' . json_encode($fg['json']));
ss_assert('administrator of 99905 on a PENDING 99904 request -> 404, identical to a non-existent request', $fr['status'] === 404 && $fr['status'] === $fg['status'] && $fr['json'] === $fg['json']);
ss_assert('request still pending, roster unchanged', DB::table('hrms_employee_schedule_requests')->where('id', $reqId)->value('status') === 'pending' && $week() === $before);
$fe = ss_http('DELETE', "api/attendance/office-hours-requests/$reqId", $tokF);
ss_assert('administrator of 99905 cannot withdraw it either (404)', $fe['status'] === 404, 'status ' . $fe['status']);
$a = $d($tokA, $reqId);
ss_assert('the 99904 administrator can approve it (the positive control for the same id)', $a['status'] === 200 && DB::table('hrms_employee_schedule_requests')->where('id', $reqId)->value('status') === 'approved', 'status ' . $a['status'] . ' ' . ($a['json']['message'] ?? ''));
$w = $week();
ss_say('after approval, Thursday reads: ' . $w['thursday']);

$g = ss_http('GET', 'api/attendance/admin/schedule-settings', $tokA);
$data = $g['json']['data'] ?? [];
ss_assert('grace is off with no start month (stored null checked with array_key_exists)', ($data['grace_enabled'] ?? null) === false && array_key_exists('grace_from', $data) && $data['grace_from'] === null, json_encode($data));
ss_say('');
ss_say("T3 addendum 3: pass {$GLOBALS['ss_pass']} fail {$GLOBALS['ss_fail']}");
