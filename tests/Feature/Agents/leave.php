<?php

/*
| php tests/Feature/Agents/leave.php [figures|forms|rights] : the leave answers against raw SQL and the ERP's own API.
| Read only; the model is scripted; no form is submitted. Prints counts, never a name.
*/
require __DIR__.'/boot.php';

use Illuminate\Support\Facades\DB;

const ORG = 3;
$me = someone(ORG, 'administrator');
actAs($me);
$scope = scope();
[$id, $name] = colleague(ORG, $me);
$today = now('Asia/Kolkata')->toDateString();
$year = $scope->leaveYear($today);
$rows = fn () => DB::table('hrms_emp_leaves')->where('sub_institute_id', ORG)->whereNull('deleted_at');
$inYear = $rows()->where('from_date', '<=', $year['end'])->whereRaw('COALESCE(to_date, from_date) >= ?', [$year['start']])->get();
$count = fn (array $answer, string $word) => preg_match('/\*\*(\d+) '.$word.'/', $answer['text'], $m) ? (int) $m[1] : (str_contains($answer['text'], 'No ') ? 0 : -1);
$listed = fn (array $answer, ?string $title = null) => count(block($answer, 'table', $title)['rows'] ?? []);
$column = fn (?array $table, string $name) => $table ? array_column($table['rows'], array_search($name, $table['columns'], true)) : [];

if (part('figures')) {
    $r = chat('show leave requests');
    check('Requests of the leave year = SQL', $count($r, 'leave requests?') === $inYear->count() && $listed($r, 'Leave requests') === min(100, $inYear->count()), $inYear->count().' requests');
    foreach (['pending', 'approved', 'rejected', 'cancelled'] as $status) {
        $r = chat("{$status} leave requests");
        $want = $inYear->where('status', $status)->count();
        check("Status {$status} = SQL", $count($r, 'leave requests?') === $want, (string) $want);
    }
    // each grouping adds up to the same requests and days
    $all = null;
    foreach (['department', 'employee', 'type', 'month', 'status'] as $by) {
        $r = chat("{$by} wise leave report");
        $table = current(array_filter($r['blocks'], fn ($b) => $b['kind'] === 'table')) ?: null;
        $sum = [array_sum($column($table, 'Requests')), round(array_sum(array_map(floatval(...), $column($table, 'Days'))), 2), array_sum($column($table, 'Pending requests'))];
        $all ??= $sum;
        check("Report by {$by} adds up", $sum === $all && $sum[0] === $inYear->count() && $sum[2] === $inYear->where('status', 'pending')->count(), implode(' / ', $sum));
    }
    $r = chat('leave report of June 2026');
    $june = $inYear->filter(fn ($l) => $l->from_date <= '2026-06-30' && ($l->to_date ?: $l->from_date) >= '2026-06-01')->count();
    check('One month only', str_contains($r['text'], "**{$june} request"), "{$june} in June");
    // who was away on a day with approved leave
    $some = $inYear->firstWhere('status', 'approved');
    $day = $some->from_date;
    $away = $inYear->filter(fn ($l) => in_array($l->status, ['approved', 'approved_lwp'], true) && $l->from_date <= $day && ($l->to_date ?: $l->from_date) >= $day)->pluck('user_id')->unique()->count();
    $r = chat('who was on leave on '.date('d-m-Y', strtotime($day)));
    check('Who was on leave on a day = SQL', $count($r, 'employees?') === $away && $listed($r, 'On leave') === $away, "{$away} away on {$day}");
    // most leave taken: approved days only
    $r = chat('who has taken the most leave');
    $table = current(array_filter($r['blocks'], fn ($b) => $b['kind'] === 'table')) ?: null;
    check('Most leave taken counts approved leave only', array_sum($column($table, 'Requests')) === $inYear->whereIn('status', ['approved'])->count() && array_sum($column($table, 'Pending requests')) === 0);
    $r = chat('holidays of this year');
    $holidays = DB::table('hrms_holidays')->where('sub_institute_id', ORG)->whereNull('deleted_at')->whereRaw('COALESCE(to_date, from_date) >= ? AND from_date <= ?', [substr($today, 0, 4).'-01-01', substr($today, 0, 4).'-12-31'])->count();
    check('Holidays of the year = SQL', $listed($r, 'Holidays') === $holidays, "{$holidays} holidays");
    // one holiday by its name, whatever it is called in the question: the coming one, else the last
    $named = DB::table('hrms_holidays')->where('sub_institute_id', ORG)->whereNull('deleted_at')->where('holiday_name', 'like', '%iwali%')->orderBy('from_date')->pluck('from_date')->map(fn ($d) => substr($d, 0, 10));
    $want = $named->first(fn ($d) => $d >= $today) ?? $named->last();
    foreach (['when is Diwali', 'Deepavali ni raja kyare che', 'દિવાળી ક્યારે છે'] as $q) {
        $r = chat($q);
        check("One holiday = SQL: {$q}", str_contains($r['text'], $want ? date('d-m-Y', strtotime($want)) : (str_contains($q, 'when') ? 'No holiday called' : 'નામની કોઈ રજા')), (string) $want);
    }
    // one's own last leave: asked by whoever has the latest one
    $last = $rows()->whereIn('user_id', DB::table('tbluser')->where('sub_institute_id', ORG)->where('status', 1)->whereNull('deleted_at')->pluck('id'))->where('from_date', '<=', $today)->whereNotIn('status', ['rejected', 'cancelled'])->orderByDesc('from_date')->orderByDesc('id')->first(['user_id', 'from_date']);
    if ($last) {
        actAs((int) $last->user_id);
        $r = chat('when was my last leave');
        check('My last leave = SQL', str_contains($r['text'], 'The last leave: **'.date('d-m-Y', strtotime($last->from_date))), (string) $last->from_date);
        actAs($me);
    }

    // balances where the ERP has entitlements: one by one the same as everybody's list
    actAs($boss = someone(19, 'administrator'));
    $r = chat('leave balance of all employees');
    $table = block($r, 'table', 'Leave balance');
    $left = array_combine($column($table, 'Employee'), array_map(null, $column($table, 'For the year'), $column($table, 'Used'), $column($table, 'Left')));
    $wrong = [];
    $y = scope()->leaveYear($today)['syear'];
    foreach (DB::table('tbluser')->where('sub_institute_id', 19)->where('status', 1)->whereNull('deleted_at')->limit(5)->get() as $u) {
        $own = erp('leave/balances', 'GET', ['employee_id' => $u->id, 'syear' => $y])[1]['data']['overall'];
        $mine = $left[trim(preg_replace('/\s+/', ' ', "{$u->first_name} {$u->middle_name} {$u->last_name}"))] ?? null;
        $same = $mine && ($own['total'] > 0 ? [(float) $mine[0], (float) $mine[1], (float) $mine[2]] == [(float) $own['total'], (float) $own['used'], (float) $own['remaining']] : $mine[0] === 'No quota');
        $same || $wrong[] = $u->id;
    }
    check('Everybody\'s balance = the ERP\'s balance of each', ! $wrong && count($left) === DB::table('tbluser')->where('sub_institute_id', 19)->where('status', 1)->whereNull('deleted_at')->count(), count($left).' employees');
    // one leave type is answered for itself
    foreach (DB::table('tbluser')->where('sub_institute_id', 19)->where('status', 1)->whereNull('deleted_at')->limit(5)->pluck('id') as $person) {
        $types = array_filter(erp('leave/balances', 'GET', ['employee_id' => $person, 'syear' => $y])[1]['data']['leave_types'], fn ($t) => $t['total'] > 0 && preg_match('/casual|sick|earned/i', $t['leave_type']));
        if ($types) {
            $type = reset($types);
            preg_match('/casual|sick|earned/i', $type['leave_type'], $m);
            actAs((int) $person);
            $r = chat("how many {$m[0]} leaves are left for me");
            check('The balance of one leave type = the ERP\'s', str_contains($r['text'], '**'.(0 + $type['remaining'])." days** of {$type['leave_type']} left, out of ".(0 + $type['total'])), $type['remaining'].' of '.$type['total']);
            break;
        }
    }
    // a quota the ERP does not count is said, not shown as 0
    actAs(someone(7, 'administrator'));
    $r = chat('my leave balance');
    check('A quota the ERP ignores is explained', str_contains($r['text'], 'does not count a quota entered employee by employee') && block($r, 'table', 'Quota entered'));
    actAs($me);
}

if (part('forms')) {
    $r = chat('apply sick leave from 5 to 7 January because of a wedding');
    $f = block($r, 'action');
    $v = values($f);
    $label = $f ? array_column($f['fields'][0]['options'], 'label', 'value')[$v['leave_type_id']] ?? '' : '';
    [$from, $to] = Words($today, '5 january', '7 january');
    check('Application: type, dates and reason are filled in', $f && $f['action'] === 'apply_leave' && stripos($label, 'sick') !== false && $v['from_date'] === $from && $v['to_date'] === $to && $v['comment'] === 'A wedding' && $v['day_type'] === 'full', "{$from} to {$to}");
    check('Application: the leave year and the days are the ERP\'s', ($f['fixed']->syear ?? 0) === $scope->leaveYear($from)['syear'] && (float) (array_column($f['details'], 1, 0)['Days counted'] ?? 0) > 0, array_column($f['details'], 1, 0)['Days counted'] ?? '');
    $sent = payload($f);
    check('Application: exactly what the ERP asks for is sent', ! array_diff(array_keys($sent), ['leave_type_id', 'day_type', 'from_date', 'to_date', 'comment', 'syear']) && ! isset($sent['slot']), implode(', ', array_keys($sent)));
    $v = values(block(chat('half day leave tomorrow afternoon'), 'action'));
    check('Half day: the second half, one date, no invented reason', $v['day_type'] === 'half' && $v['slot'] === 'second_half' && $v['from_date'] === now('Asia/Kolkata')->addDay()->toDateString() && $v['comment'] === '');
    $v = values(block(chat('mare kal thi 3 divas ni raja joiye che'), 'action'));
    check('"Kal thi 3 divas" is three days', $v['from_date'] === now('Asia/Kolkata')->addDay()->toDateString() && $v['to_date'] === now('Asia/Kolkata')->addDays(3)->toDateString());
    $v = values(block(chat('apply leave'), 'action'));
    check('Without a date the date stays empty', $v['from_date'] === '' && $v['leave_type_id'] === '');
    // the model's own additions do not reach the form
    $v = values(block(chat('Can I stay home for a bit? My cousin is ill', [...places('leave'), ...calls('apply_leave', ['leave_type' => 'casual', 'from_date' => '2027-03-01', 'to_date' => '2027-03-05', 'search' => 'Somebody', 'period' => 'custom'])]), 'action'));
    check('A type or date only the model said is left out, and the reason is what was written', $v && $v['leave_type_id'] === '' && $v['from_date'] === '' && $v['comment'] === 'Cousin is ill', $v['comment'] ?? '');

    $r = chat('approve leave');
    $table = block($r, 'table', 'Waiting for approval');
    $ids = explode(',', current(array_filter($r['events'], fn ($e) => $e['type'] === 'context'))['args']->among ?? '');
    $open = $rows()->where('status', 'pending')->where('user_id', '<>', $me)->whereIn('user_id', DB::table('tbluser')->where('sub_institute_id', ORG)->select('id'))->count();
    check('Approve: a numbered list, never one\'s own', $table && count($ids) === min(20, $open) && str_contains($r['text'], "{$open} leave requests are waiting") && ! $rows()->whereIn('id', $ids)->where('user_id', $me)->exists(), "{$open} waiting");
    $next = chat(then($r, 'approve leave', '2'));
    $f = block($next, 'action');
    check('Approve: the number chosen opens that request', $f && $f['action'] === 'decide_leave' && $f['id'] === (int) $ids[1] && values($f)['status'] === 'approved');
    $f = block(chat(then(chat('reject leave'), 'reject leave', '1')), 'action');
    check('Reject: the decision is set to reject', $f && $f['id'] === (int) $ids[0] && values($f)['status'] === 'rejected');
    $r = chat('approve leave of Zzyqxw');
    check('A name nobody has gets no form and no list', ! $r['blocks'] && str_contains($r['text'], 'No employee here matches'));

    $mine = $rows()->where('user_id', $me)->where('status', 'pending')->orWhere(fn ($q) => $q->where('user_id', $me)->whereNull('deleted_at')->whereIn('status', ['approved', 'approved_lwp'])->where('from_date', '>', $today))->pluck('id')->map(intval(...))->all();
    $r = chat('cancel my leave');
    $ids = array_filter(explode(',', current(array_filter($r['events'], fn ($e) => $e['type'] === 'context'))['args']->among ?? ''));
    check('Cancel: only one\'s own leave is offered', count($mine) < 2 || (count($ids) === min(20, count($mine)) && ! array_diff(array_map(intval(...), $ids), $mine)), count($mine).' own');
    if (count($mine) > 1) {
        $f = block(chat(then($r, 'cancel my leave', '1')), 'action');
        check('Cancel: a waiting request is withdrawn', $f && $f['action'] === ($rows()->where('id', $f['id'])->value('status') === 'pending' ? 'withdraw_leave' : 'cancel_leave') && in_array($f['id'], $mine, true));
    }
}

if (part('rights')) {
    actAs($plain = someone(ORG, 'employee'));
    [, $name] = colleague(ORG, $plain);
    $own = fn (array $r) => ! str_contains($r['text'], $name) && ! str_contains(json_encode($r['blocks'], JSON_UNESCAPED_UNICODE), $name);
    foreach (["leave balance of {$name}" => 'leave_balance', "leave requests of {$name}" => 'leave_list'] as $q => $tool) {
        $r = chat($q);
        check('An employee does not see a colleague\'s '.str_replace('_', ' ', $tool), ! $r['blocks'] && str_contains($r['text'], 'own') && $own($r));
        $r = chat('what about that colleague', calls($tool, ['search' => $name]));
        check("The model cannot open it either ({$tool})", ! array_filter($r['blocks'], fn ($b) => $b['kind'] === 'table' && $b['rows'] && in_array('Employee', $b['columns'], true)) && $own($r));
    }
    $r = chat('who is on leave today');
    check('Who is on leave: only a sentence about oneself', ! $r['blocks'] && str_contains($r['text'], 'only your own leave'));
    $r = chat('department wise leave report');
    check('No report of everybody', ! $r['blocks'] && str_contains($r['text'], 'own'));
    $r = chat('approve leave');
    check('No approval form', ! $r['blocks'] && str_contains($r['text'], 'may not approve leave'));
    $r = chat('show all leave requests');
    check('"All" is still one\'s own, and that is said', str_contains($r['text'], 'only your own records'));
    $f = block(chat("apply leave tomorrow for {$name}"), 'action');
    check('An application is always for oneself', $f && ! isset(((array) $f['fixed'])['employee_id']));
    // somebody of another organisation does not exist here
    actAs($me);
    [, $other] = colleague(7, 0);
    $r = chat("leave balance of {$other}");
    check('An employee of another organisation is unknown here', ! $r['blocks'] || ! str_contains(json_encode($r['blocks'], JSON_UNESCAPED_UNICODE), $other));
    // a role without leave settings sees only itself, and is told why
    actAs(someone(7, 'administrator'));
    $r = chat('department wise leave report');
    check('Without leave settings the reason is named', str_contains($r['text'], 'Roles & Access'));
    actAs(null);
    check('Signed out: refused', chat('my leave')['status'] === 401);
}

/** @return array<int,string>  dates as the application reads them, the next ones from today */
function Words(string $today, string ...$days): array
{
    return array_map(fn ($d) => App\Support\Agents\When::days($d, 1)[0], $days);
}
finish('leave');
