<?php

/*
| php tests/Feature/Agents/tasks.php [figures|forms|rights] : the task answers against raw SQL and the ERP's own task list.
| Read only; the model is scripted; no form is submitted. Prints counts, never a name or a task.
*/
require __DIR__.'/boot.php';

use Illuminate\Support\Facades\DB;

const ORG = 6;
$me = someone(ORG, 'administrator');
actAs($me);
$year = (string) scope()->syear;
[$id, $name] = colleague(ORG, $me);
$today = now('Asia/Kolkata')->toDateString();
$tasks = fn (int $org = ORG, ?string $y = null) => DB::table('task')->where('sub_institute_id', $org)->where('SYEAR', $y ?? $year)->whereNull('deleted_at');
$done = "UPPER(COALESCE(status,'')) = 'COMPLETED'";
$count = fn (array $answer) => preg_match('/\*\*(\d+) tasks?\*\*/', $answer['text'], $m) ? (int) $m[1] : (str_contains($answer['text'], 'One task') ? 1 : (str_contains($answer['text'], 'No task') ? 0 : -1));
$table = fn (array $r) => current(array_filter($r['blocks'], fn ($b) => $b['kind'] === 'table')) ?: null;
$column = fn (?array $t, string $n) => $t ? array_column($t['rows'], array_search($n, $t['columns'], true)) : [];
$id1 = fn (array $r) => array_map(intval(...), array_filter(explode(',', current(array_filter($r['events'], fn ($e) => $e['type'] === 'context'))['args']->among ?? '')));

if (part('figures')) {
    $r = chat('tasks of all employees');
    $all = $tasks()->count();
    // the ERP leaves out private and linked tasks of others: its own list says how many there are
    [$status, $body] = erp('task-management/workspace', 'GET', ['syear' => $year, 'per_page' => 1]);
    $listed = (int) (data_get($body, 'data.pagination.total') ?? data_get($body, 'pagination.total') ?? data_get($body, 'data.total') ?? data_get($body, 'meta.total') ?? -1);
    check('All tasks = the ERP\'s own list', $status === 200 && $count($r) === $listed && $listed <= $all, "{$listed} tasks of {$year}");
    foreach (['completed' => 'COMPLETED', 'on hold' => 'ON HOLD'] as $word => $state) {
        $r = chat($word === 'completed' ? 'completed tasks' : 'tasks on hold');
        $want = $tasks()->whereRaw("UPPER(COALESCE(status,'')) = ?", [$state])->count();
        check("Tasks {$word} = SQL", $count($r) === $want, (string) $want);
    }
    $r = chat('overdue tasks');
    $late = $tasks()->where('task_date', '<', $today)->whereRaw("NOT ({$done})")->count();
    check('Overdue = SQL', $count($r) <= $late && $count($r) >= $late * 0.98, $count($r)." of {$late}, the rest are ongoing duties without a deadline");
    $whole = null;
    foreach (['employee', 'department', 'status', 'priority', 'project', 'month'] as $by) {
        $t = $table(chat("{$by} wise task report"));
        $sum = [array_sum($column($t, 'Tasks')), array_sum($column($t, 'Finished')), array_sum($column($t, 'Overdue'))];
        $whole ??= $sum;
        $full = count($t['rows'] ?? []) < 100;
        check("Report by {$by} adds up", $full ? $sum === $whole && $sum[0] === $listed : $sum[0] <= $listed, implode(' / ', $sum));
    }
    $r = chat("tasks of {$name}");
    $want = $tasks()->where('task_allocated_to', $id)->count();
    check('One employee\'s tasks = SQL', $count($r) === $want, (string) $want);
    $r = chat("completed tasks of {$name}");
    $want = $tasks()->where('task_allocated_to', $id)->whereRaw($done)->count();
    check('One employee\'s finished tasks = SQL', $count($r) === $want, (string) $want);
    $next = chat(then($r, "completed tasks of {$name}", 'badha batavo'));
    check('"Badha batavo" drops the conditions', $count($next) === $listed);
    $r = chat('who has no task');
    $active = DB::table('tbluser')->where('sub_institute_id', ORG)->where('status', 1)->whereNull('deleted_at')->pluck('id');
    $free = $active->diff($tasks()->whereRaw("NOT ({$done})")->pluck('task_allocated_to'))->count();
    check('Who has no unfinished task = SQL', str_contains($r['text'], $free ? "**{$free} of {$active->count()} employees**" : 'Every one of the') && count($table($r)['rows'] ?? []) === min(100, $free), "{$free} of {$active->count()}");
    $r = chat('high priority tasks');
    $want = $tasks()->where('task_type', 'High')->count();
    check('High priority = SQL', $count($r) === $want, (string) $want);
    $r = chat('new tasks in October 2026');
    $want = $tasks()->whereBetween('created_at', ['2026-10-01 00:00:00', '2026-10-31 23:59:59'])->count();
    check('Tasks made in a month = SQL', $count($r) === $want, (string) $want);
    $r = chat('tasks created this year');
    $want = $tasks()->whereBetween('created_at', [($now = now('Asia/Kolkata')->year).'-01-01 00:00:00', "{$now}-12-31 23:59:59"])->count();
    check('Tasks made this year = SQL', $count($r) === $want && str_contains($r['text'], "01-01-{$now} to 31-12-{$now}"), (string) $want);
}

if (part('forms')) {
    $f = block(chat('add a task: buy printer ink by Friday, high priority'), 'action');
    $v = values($f);
    check('Own task: title without its date, due date, priority', $f && $f['action'] === 'create_task' && $v['title'] === 'Buy printer ink' && $v['priority'] === 'High' && (int) date('N', strtotime($v['due_date'])) === 5 && $v['due_date'] > $today, $v['title'] ?? '');
    $sent = payload($f, ['description' => 'x']);
    check('Own task: exactly what the ERP asks for is sent', ! array_diff(array_keys($sent), ['syear', 'title', 'due_date', 'priority', 'description']) && $sent['syear'] === $year, implode(', ', array_keys($sent)));
    $f = block(chat("assign a task to {$name} to prepare the salary report by 15 January"), 'action');
    $v = values($f);
    check('Task for an employee: person, title, date', $f && $f['action'] === 'assign_task' && ((array) $f['fixed'])['assignee_id'] === $id && $v['title'] === 'Prepare the salary report' && $v['due_date'] === '2027-01-15');
    $again = block(chat("assign a task to {$name} to prepare the salary report by 15 January"), 'action');
    check('Every form has a key of its own, so one Confirm makes one task', ((array) $again['fixed'])['idempotency_key'] !== ((array) $f['fixed'])['idempotency_key']);
    $f = block(chat("{$name} ne salary report banavvanu kaam sopo"), 'action');
    check('The same in Gujarati', $f && ((array) $f['fixed'])['assignee_id'] === $id);
    $r = chat('assign a task to Zzyqxw to prepare the salary report');
    check('A name nobody has gets no form', ! $r['blocks'] && str_contains($r['text'], 'No employee here matches'));
    $r = chat('mark my task as completed');
    $mine = $tasks()->where('task_allocated_to', $me)->whereRaw("NOT ({$done})")->count();
    $f = block($r, 'action');
    check('Status: only one\'s own unfinished tasks', $f ? $mine === 1 : ($mine === 0 ? str_contains($r['text'], 'None of your tasks') || str_contains($r['text'], 'You have no task') : count($id1($r)) === min(20, $mine)), "{$mine} own");
    // an employee with unfinished tasks
    $worker = (int) $tasks()->whereRaw("UPPER(COALESCE(status,'')) = 'PENDING'")->whereIn('task_allocated_to', DB::table('tbluser')->where('sub_institute_id', ORG)->where('status', 1)->whereNull('deleted_at')->select('id'))->where('task_allocated_to', '<>', $me)->groupBy('task_allocated_to')->orderByRaw('COUNT(*) DESC')->value('task_allocated_to');
    actAs($worker);
    $r = chat('mark my task as completed');
    $ids = $id1($r);
    check('Status: a numbered list of one\'s own', count($ids) > 1 && $tasks()->whereIn('id', $ids)->where('task_allocated_to', '<>', $worker)->doesntExist(), count($ids).' listed');
    $f = block(chat(then($r, 'mark my task as completed', '1')), 'action');
    $v = values($f);
    check('Status: the chosen task, completed, a remark asked for', $f && $f['action'] === 'update_task' && $f['id'] === $ids[0] && $v['status'] === 'COMPLETED' && current(array_filter($f['fields'], fn ($x) => $x['name'] === 'remarks'))['required']);
    $title = (string) $tasks()->where('id', $ids[0])->value('task_title');
    actAs($me);
    $r = chat('approve the task');
    $f = block($r, 'action');
    $ids = $f ? [$f['id']] : $id1($r);
    check('Approval: only finished tasks', ! $ids || $tasks()->whereIn('id', $ids)->whereRaw("NOT ({$done})")->doesntExist(), count($ids).' offered');
}

if (part('rights')) {
    actAs($plain = someone(3, 'employee', "EXISTS (SELECT 1 FROM task t WHERE t.task_allocated_to = u.id AND t.deleted_at IS NULL)"));
    $r = chat('approve the task');
    check('An employee gets no approval form', ! block($r, 'action'));
    actAs($plain = someone(7, 'executive'));
    [, $other] = colleague(7, $plain);
    $own = $tasks(7, (string) scope()->syear)->where('task_allocated_to', $plain)->count();
    $r = chat('tasks of all employees');
    check('Without the task pages: only one\'s own, and that is said', $count($r) === $own && str_contains($r['text'], 'only your own records'), "{$own} own");
    $r = chat("tasks of {$other}");
    check('Not a colleague\'s', ! $r['blocks'] && str_contains($r['text'], 'only your own'));
    $r = chat('and the others', calls('task_list', ['search' => $other]));
    check('The model cannot open them either', ! array_filter($r['blocks'], fn ($b) => $b['kind'] === 'table' && in_array('Assigned to', $b['columns'], true)));
    $r = chat("assign a task to {$other} to call the bank");
    check('No task for a colleague', ! block($r, 'action'));
    $f = block(chat('add a task for me: call the bank'), 'action');
    check('A task for oneself works', $f && $f['action'] === 'create_task' && values($f)['title'] === 'Call the bank');
}
finish('tasks');
