<?php

/*
| php tests/Feature/Agents/attendance.php [figures|forms|rights] : the attendance answers against raw SQL and the ERP's own
| pages. Read only; the model is scripted; no form is submitted. Prints counts, never a name.
*/
require __DIR__.'/boot.php';

use Illuminate\Support\Facades\DB;

const ORG = 7;
const FROM = '2026-08-01'; // a month with punches
const TO = '2026-08-31';
const DAY = '2026-08-20';
$me = someone(ORG, 'administrator');
actAs($me);
[$id, $name] = colleague(ORG, $me);
$staff = DB::table('tbluser')->where('sub_institute_id', ORG)->where('status', 1)->whereNull('deleted_at')->pluck('id')->all();
$punches = fn (string $from, string $to) => DB::table('hrms_attendances')->where('sub_institute_id', ORG)->whereNull('deleted_at')->whereIn('user_id', $staff)->whereBetween('day', [$from, $to])->whereNotNull('punchin_time');
$table = fn (array $r) => current(array_filter($r['blocks'], fn ($b) => $b['kind'] === 'table')) ?: null;
$column = fn (?array $t, string $name) => $t ? array_column($t['rows'], array_search($name, $t['columns'], true)) : [];

if (part('figures')) {
    $r = chat('attendance report of August 2026');
    $came = $punches(FROM, TO)->distinct()->count(DB::raw('CONCAT(user_id, day)'));
    check('Present days of the month = days with a punch-in', figure($r, 'Present days') === (float) $came, "{$came} days");
    $totals = array_map(fn ($k) => (int) figure($r, $k), ['Present days', 'Late', 'On leave', 'Absent', 'No punch-out']);
    $byPerson = $table($r);
    foreach (['department', 'day', 'month'] as $by) {
        $t = $table($x = chat("{$by} wise attendance in August 2026"));
        check("By {$by} the same totals", array_map(fn ($k) => array_sum($column($t, $k)), ['Present', 'Late', 'On leave', 'Absent', 'No punch-out']) === $totals, implode(' / ', $totals));
    }
    // the report and the employee's own page of the ERP
    $wrong = 0;
    $rows = array_combine($column($byPerson, 'Employee'), $byPerson['rows']);
    $at = array_flip($byPerson['columns']);
    foreach (array_slice($staff, 0, 6) as $u) {
        $own = erp('attendance/my-attendance', 'GET', ['from_date' => FROM, 'to_date' => TO, 'employee' => $u])[1];
        $who = DB::table('tbluser')->find($u);
        $mine = $rows[trim(preg_replace('/\s+/', ' ', "{$who->first_name} {$who->middle_name} {$who->last_name}"))] ?? $rows[trim(preg_replace('/\s+/', ' ', "{$who->first_name} {$who->last_name}"))] ?? null;
        $wrong += $mine && [$mine[$at['Present']], $mine[$at['Late']], $mine[$at['On leave']], $mine[$at['Absent']]] === [(int) $own['presentDays'] + (int) $own['lateDays'], (int) $own['lateDays'], (int) $own['leaveDays'], (int) $own['absentDays']] ? 0 : 1;
    }
    check('The report = each employee\'s own attendance page', $wrong === 0, '6 employees');
    $r = chat('employees below 95% attendance in August 2026');
    $under = count(array_filter($column($byPerson, 'Attendance'), fn ($p) => (float) $p < 95));
    check('Below 95%', count($table($r)['rows'] ?? []) === $under && ! array_filter($column($table($r), 'Attendance'), fn ($p) => (float) $p >= 95), "{$under} employees");
    $r = chat('attendance on '.date('d-m-Y', strtotime(DAY)));
    $came = $punches(DAY, DAY)->distinct()->count('user_id');
    check('One day = SQL', figure($r, 'Present') === (float) $came && figure($r, 'Employees') === (float) count($staff), "{$came} of ".count($staff));
    foreach (['who came first on 20 August 2026' => ['punchin_time', 'MIN', 'came first'], '20 August na sauthi chhelle kon avyu' => ['punchin_time', 'MAX', 'છેલ્લે આવ્યા'], 'who was the last to leave on 20 August 2026' => ['punchout_time', 'MAX', 'left last']] as $question => [$time, $edge, $words]) {
        $at = $punches(DAY, DAY)->whereNotNull($time)->selectRaw("{$edge}({$time}) AS t")->value('t');
        $r = chat($question);
        check("«{$question}» = SQL", $at !== null && str_contains($r['text'], substr((string) (strlen((string) $at) > 8 ? substr((string) $at, 11) : $at), 0, 5)) && str_contains($r['text'], $words) && $table($r), substr((string) $at, -8, 5));
    }
    check('Who came first in a whole month is not answered with a report', str_contains(chat('who came first in August 2026')['text'], 'for one day'));
    $r = chat('who was absent on '.date('d-m-Y', strtotime(DAY)));
    check('Absent on that day', count($table($r)['rows'] ?? []) === (int) figure($r, 'Absent') && figure($r, 'Present') + figure($r, 'Absent') + figure($r, 'On leave') === (float) count($staff), (string) figure($r, 'Absent'));
    $r = chat("attendance of {$name} in August 2026");
    $own = erp('attendance/my-attendance', 'GET', ['from_date' => FROM, 'to_date' => TO, 'employee' => $id])[1];
    check('One employee\'s month = the ERP\'s page', figure($r, 'Present') === (float) ($own['presentDays'] + $own['lateDays']) && figure($r, 'Absent') === (float) $own['absentDays'], (int) figure($r, 'Present').' days');
    check('No share above 100%', (float) str_replace('%', '', block($r, 'stats')['items'][4]['value'] ?? '0') <= 100);
    // only the end is said: from the beginning of the year it lies in
    [$start] = [scope()->leaveYear(TO)['start']];
    $r = chat('attendance report till 31 August 2026');
    $came = $punches($start, TO)->distinct()->count(DB::raw('CONCAT(user_id, day)'));
    check('Until a day: from the beginning of that year', figure($r, 'Present days') === (float) $came && str_contains($r['text'], date('d-m-Y', strtotime($start)).' to 31-08-2026'), "{$came} days");
    $r = chat("attendance of {$name} till 31 August 2026");
    $own = erp('attendance/my-attendance', 'GET', ['from_date' => $start, 'to_date' => TO, 'employee' => $id])[1];
    check('The same for one employee', figure($r, 'Present') === (float) ($own['presentDays'] + $own['lateDays']) && str_contains($r['text'], date('d-m-Y', strtotime($start)).' to 31-08-2026'), (int) figure($r, 'Present').' days');
    $r = chat('attendance report since June 2025');
    check('A report of more than twelve months says what it covers', str_contains($r['text'], 'twelve months at most') && str_contains($r['text'], now('Asia/Kolkata')->startOfMonth()->subMonths(11)->format('d-m-Y').' to '));
    $r = chat('attendance report this month');
    check('A month without punches is explained', $punches(now('Asia/Kolkata')->startOfMonth()->toDateString(), now('Asia/Kolkata')->toDateString())->exists() || str_contains($r['text'], 'No punch-in of anybody is recorded'));
    $r = chat('attendance tomorrow');
    check('A day that has not come has no attendance', ! $r['blocks'] && str_contains($r['text'], 'not come yet'));
}

if (part('forms')) {
    $r = chat('punch in');
    $f = block($r, 'action');
    $sent = $f ? payload($f) : [];
    check('Punch in: the time is that of Confirm, for oneself', $f && $f['action'] === 'punch_in' && $sent === ['employee' => $me, 'indate' => '@date', 'intime' => '@time', 'work_mode' => 'office']);
    $f = block(chat('punch in from home'), 'action');
    check('Punch in from home', $f && values($f)['work_mode'] === 'home');
    $r = chat('punch out');
    check('Punch out without a punch-in today is explained', $r['blocks'] === [] || block($r, 'action')['action'] === 'punch_out');
    $f = block(chat('correct my attendance of yesterday, in 9:30 out 6:30, forgot my card'), 'action');
    $v = values($f);
    check('Correction: day, both times and reason', $f && $f['action'] === 'correct_attendance' && $v['day'] === now('Asia/Kolkata')->subDay()->toDateString() && in_array('09:30', $v, true) && in_array('18:30', $v, true), implode(', ', array_keys($v)));
    $f = block(chat("correct attendance of {$name} on 20 August, out 18:10"), 'action');
    $v = values($f);
    check('Correction of an employee', $f && $f['action'] === 'correct_employee_attendance' && ((array) $f['fixed'])['user_id'] === $id && $v['day'] === DAY && in_array('18:10', $v, true));
    $r = chat('correct attendance of Zzyqxw');
    check('A name nobody has gets no form', ! $r['blocks'] && str_contains($r['text'], 'No employee here matches'));
    // organisation 6 has correction requests
    actAs($boss = someone(6, 'administrator'));
    $requests = DB::table('hrms_attendance_regularisations')->where('sub_institute_id', 6);
    $r = chat('attendance correction requests');
    check('Correction requests are listed', str_contains($r['text'], 'correction request'), $requests->count().' rows in the table');
    $r = chat('approve attendance correction');
    $f = block($r, 'action');
    check('Approve a correction: never one\'s own', ! $f || (int) DB::table('hrms_attendance_regularisations')->where('id', $f['id'])->value('user_id') !== $boss);
}

if (part('rights')) {
    actAs($plain = someone(ORG, 'employee'));
    [, $name] = colleague(ORG, $plain);
    foreach (['who is absent today', 'department wise attendance report'] as $q) {
        $r = chat($q);
        check("An employee is refused: {$q}", ! $r['blocks'] && str_contains($r['text'], 'not open to your login'));
    }
    $r = chat("attendance of {$name}");
    check('Not a colleague\'s attendance', ! $r['blocks'] && str_contains($r['text'], 'only your own') && ! str_contains($r['text'], $name));
    foreach (['attendance_day', 'attendance_report'] as $tool) {
        $r = chat('tell me about the others', calls($tool));
        check("The model cannot open it either ({$tool})", ! array_filter($r['blocks'], fn ($b) => $b['kind'] === 'table'));
    }
    $r = chat("correct attendance of {$name}");
    check('No correction for a colleague', ! block($r, 'action') || ! isset(((array) block($r, 'action')['fixed'])['user_id']));
    $r = chat('my attendance in August 2026');
    $came = DB::table('hrms_attendances')->where('user_id', $plain)->whereNull('deleted_at')->whereBetween('day', [FROM, TO])->whereNotNull('punchin_time')->distinct()->count('day');
    check('One\'s own month works', figure($r, 'Present') === (float) $came, "{$came} days");
    $f = block(chat('punch in'), 'action');
    check('Punching is for oneself', $f && ((array) $f['fixed'])['employee'] === $plain);
}
finish('attendance');
