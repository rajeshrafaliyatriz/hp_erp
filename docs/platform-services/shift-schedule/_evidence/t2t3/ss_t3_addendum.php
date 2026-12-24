<?php
/**
 * T3 addendum: (1) the leak scanner and the snapshot are not vacuous (mutation proof), (2) the colleague read of /employees-management/{id} for a colleague WHO HAS an
 * assignment, (3) self-service readers with another person's id, (4) a foreign admin cannot tell a real 99904 id from an id that does not exist.
 */
require __DIR__ . '/ss_t23_lib.php';

ss_open_log('ss_t3_addendum_output.txt');
$s = ss_state();
$O = $s['org'];
$Fo = $s['foreign'];
$p = $O['people'];
$tokE = $O['tokens']['viewer'];
$tokF = $Fo['tokens']['admin'];
$tokA = $O['tokens']['admin'];
$t3 = $O['t3'];

// ---- (1) mutation proofs of the instruments
ss_say('##### (1) the instruments detect what they are meant to detect');
$leakScan = function ($node, array $foreignIds, array $ownIds, string $key = '') use (&$leakScan): array {
    $found = [];
    if (is_array($node)) { foreach ($node as $k => $v) { $found = array_merge($found, $leakScan($v, $foreignIds, $ownIds, is_int($k) ? $key : (string) $k)); } return $found; }
    if (is_string($node) && preg_match('/ss4|SS99904|ss_99904|99904/i', $node)) { $found[] = "text[$key]"; }
    if (is_int($node) || (is_string($node) && ctype_digit($node))) {
        $n = (int) $node;
        if ($n === SS_ORG) { $found[] = "tenant[$key]"; } elseif (preg_match('/(^|_)(id|ids|manager|head)$/i', $key) && in_array($n, $foreignIds, true) && !in_array($n, $ownIds, true)) { $found[] = "id[$key]"; }
    }

    return $found;
};
$ids99904 = array_merge(array_values($p), array_values($O['hired']), array_values($O['profiles']), array_values($O['depts']), array_values($O['shifts']));
$ids99905 = array_merge(array_values($Fo['people']), array_values($Fo['profiles']), array_values($Fo['depts']), [$Fo['shift_id']]);
ss_assert('scanner flags a 99904 shift id in a "shift_id" key', $leakScan(['data' => [['shift_id' => $O['shifts']['morning'], 'name' => 'x']]], $ids99904, $ids99905) !== []);
ss_assert('scanner flags a 99904 name in a string', $leakScan(['data' => [['name' => 'ss4 Morning']]], $ids99904, $ids99905) !== []);
ss_assert('scanner flags the 99904 tenant id', $leakScan(['sub_institute_id' => 99904], $ids99904, $ids99905) !== []);
ss_assert('scanner flags a 99904 user id in user_ids list', $leakScan(['user_ids' => [$p['est1']]], $ids99904, $ids99905) !== []);
ss_assert('scanner does NOT flag 99905\'s own ids', $leakScan(['data' => [['shift_id' => $Fo['shift_id'], 'department_id' => $Fo['depts']['F1'], 'user_id' => $Fo['people']['e1']]]], $ids99904, $ids99905) === []);
$real = ss_http('GET', 'api/shifts', $tokA);
ss_assert('scanner run over the RIGHT admin\'s own GET /api/shifts (as if it were foreign) flags it', $leakScan($real['json'], $ids99904, $ids99905) !== [], count($leakScan($real['json'], $ids99904, $ids99905)) . ' hits');
$real = ss_http('GET', 'api/attendance/admin/schedule-overview', $tokA, ['query' => ['per_page' => 200]]);
ss_assert('scanner run over 99904\'s own overview (as if foreign) flags it', $leakScan($real['json'], $ids99904, $ids99905) !== [], count($leakScan($real['json'], $ids99904, $ids99905)) . ' hits');

// snapshot sensitivity: change one 99904 roster column directly, see the md5 move, put it back
$part = fn () => md5(DB::table('tbluser')->where('sub_institute_id', SS_ORG)->orderBy('id')->get(['id', 'first_name', 'shift_id', ...SS_USER_COLS])->toJson());
$before = $part();
$orig = DB::table('tbluser')->where('id', $p['est1'])->value('thursday_in_date');
DB::table('tbluser')->where('id', $p['est1'])->update(['thursday_in_date' => '09:01:00']);
$mut = $part();
DB::table('tbluser')->where('id', $p['est1'])->update(['thursday_in_date' => $orig]);
ss_assert('snapshot moves when ONE roster column of ONE 99904 person changes, and returns when it is put back', $before !== $mut && $before === $part(), "original thursday_in_date $orig");

// ---- (2) the colleague read for a colleague WITH an assignment
ss_say('');
ss_say('##### (2) /employees-management/{id} read by a plain Employee (viewer) about colleagues WITH a recorded assignment');
foreach (['hired c (shift via hire)' => $O['hired']['c'], 'est2 (shift_assign by HR)' => $p['est2'], 'est3 (drift resolved by HR)' => $p['est3']] as $label => $id) {
    $r = ss_http('GET', "api/employees-management/$id", $tokE);
    $sum = $r['json']['data']['schedule_summary'] ?? [];
    ss_say("$label (id $id): status {$r['status']}; schedule_summary " . json_encode(array_diff_key($sum, ['week' => 1])));
    ss_assert("E reads colleague $label -> 200 and schedule_summary has who/when fields", $r['status'] === 200 && array_key_exists('source', $sum) && array_key_exists('since', $sum), 'source=' . var_export($sum['source'] ?? null, true) . ' since=' . var_export($sum['since'] ?? null, true));
}
ss_say('so beyond the 21 columns + shift_id (+ legacy shift_name/shift_start/shift_end) the summary adds: color, category, kind, drift (+ both weeks when they differ), source (how the schedule was set: hire / shift_assign / hr_directory / employee_request ...) and since (the date).');

// ---- (3) the self-service readers with somebody else's id
ss_say('');
ss_say('##### (3) my-attendance / self-summary asked about another person');
$cases = [
    ['E (employee 99904) -> colleague', $tokE, ['user_id' => $p['est1']], 403],
    ['F (admin 99905) -> 99904 person', $tokF, ['user_id' => $p['est1']], 404],
    ['A (admin 99904) -> own person', $tokA, ['user_id' => $p['est1']], 200],
];
foreach (['api/attendance/my-attendance', 'api/attendance/self-summary'] as $path) {
    foreach ($cases as [$label, $tok, $q, $want]) {
        $r = ss_http('GET', $path, $tok, ['query' => $q + ['from_date' => '2026-12-01', 'to_date' => '2026-12-31']]);
        ss_assert("GET $path  $label -> $want", $r['status'] === $want, 'got ' . $r['status'] . ' ' . ($r['json']['message'] ?? ''));
    }
}

// ---- (4) no existence oracle: a real 99904 id and an id that does not exist must look identical to the foreign admin
ss_say('');
ss_say('##### (4) the foreign administrator cannot tell a real 99904 id from an id that does not exist');
$ghost = 999999999;
$norm = fn (array $r) => ['status' => $r['status'], 'json' => $r['json']];
$pairs = [
    ['PUT /api/shifts/{id}', fn ($id) => ss_http('PUT', "api/shifts/$id", $tokF, ['json' => ['name' => 'x', 'start_time' => '01:00', 'end_time' => '02:00']]), $t3['spare']],
    ['DELETE /api/shifts/{id}', fn ($id) => ss_http('DELETE', "api/shifts/$id", $tokF), $O['shifts']['morning']],
    ['POST /api/shifts/assign shift_id', fn ($id) => ss_http('POST', 'api/shifts/assign', $tokF, ['json' => ['shift_id' => $id, 'employee_ids' => [$Fo['people']['e1']]]]), $O['shifts']['general']],
    ['GET schedule-history user_id', fn ($id) => ss_http('GET', 'api/attendance/admin/schedule-history', $tokF, ['query' => ['user_id' => $id]]), $p['est1']],
    ['POST schedule-drift/resolve user_id', fn ($id) => ss_http('POST', 'api/attendance/admin/schedule-drift/resolve', $tokF, ['json' => ['user_id' => $id, 'choice' => 'use_shift']]), $p['est3']],
    ['PUT department-defaults department_id', fn ($id) => ss_http('PUT', 'api/attendance/admin/department-defaults', $tokF, ['json' => ['department_id' => $id, 'shift_id' => null]]), $O['depts']['D1']],
    ['GET employees-management/{id}', fn ($id) => ss_http('GET', "api/employees-management/$id", $tokF), $p['est1']],
    ['PUT employees-management/{id}', fn ($id) => ss_http('PUT', "api/employees-management/$id", $tokF, ['json' => ['last_name' => 'x']]), $p['est1']],
    ['GET my-attendance user_id', fn ($id) => ss_http('GET', 'api/attendance/my-attendance', $tokF, ['query' => ['user_id' => $id]]), $p['est1']],
    ['POST admin/schedules/preview department_id', fn ($id) => ss_http('POST', 'api/attendance/admin/schedules/preview', $tokF, ['json' => ['department_id' => $id, 'weekdays' => ['monday']]]), $O['depts']['D1']],
];
foreach ($pairs as [$label, $fn, $realId]) {
    $a = $norm($fn($realId));
    $b = $norm($fn($ghost));
    ss_assert("$label: real 99904 id and a non-existent id answer identically (status {$a['status']})", $a === $b, 'real=' . json_encode($a) . ' ghost=' . json_encode($b));
}
ss_say('');
ss_say("T3 addendum: pass {$GLOBALS['ss_pass']} fail {$GLOBALS['ss_fail']}");
