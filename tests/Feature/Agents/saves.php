<?php

/*
| AGENT_SCRATCH=<port>/<database> php tests/Feature/Agents/saves.php <organisation> [leave|attendance|tasks] : every form
| confirmed the way the browser does it, saved by the ERP's own endpoints and read back, by the database and by the agent.
| It writes, so it runs ONLY against a throw-away MariaDB on this computer that has the ERP's table structures with their
| triggers, the settings of the organisation (menu, rights, role profiles, departments, leave types and roles, shifts) and an
| empty table called agent_scratch, which says that it may be written to. The configured database is never used.
| Everybody is made up; mail, the task webhook and outgoing HTTP go nowhere.
*/
[$port, $database] = explode('/', getenv('AGENT_SCRATCH') ?: '0/') + [1 => ''];
if ((int) $port < 1 || $database === '') {
    exit("Set AGENT_SCRATCH=<port>/<database> of a throw-away database on this computer. Nothing was run.\n");
}
define('AGENT_DB', ['host' => '127.0.0.1', 'port' => (int) $port, 'database' => $database, 'username' => 'root', 'password' => '', 'url' => null, 'unix_socket' => '', 'read' => null, 'write' => null]);
require __DIR__.'/boot.php';

use App\Support\Agents\Modules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

foreach (config('database.connections') as $name => $connection) {
    if (in_array($connection['driver'], ['mysql', 'mariadb'], true)) {
        $at = DB::connection($name)->selectOne('SELECT DATABASE() AS db, @@port AS port');
        if ($at->db !== $database || (int) $at->port !== (int) $port || ! Schema::connection($name)->hasTable('agent_scratch')) {
            exit("The connection {$name} does not lead to the scratch database. Nothing was run.\n");
        }
    }
}
$org = (int) ($argv[1] ?? 6);
$parts = array_slice($argv, 2) ?: ['leave', 'attendance', 'tasks'];
$argv = [$argv[0], ...$parts];

// one person for every role, and a second employee
$roles = DB::table('tbluserprofilemaster')->where('sub_institute_id', $org)->pluck('id', 'role_key')->all();
$department = (int) DB::table('hrms_departments')->where('sub_institute_id', $org)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->value('id');
$first = 900000 + $org * 100;
DB::statement('SET FOREIGN_KEY_CHECKS=0');
foreach (['tbluser', 'hrms_emp_leaves', 'hrms_leave_approval_steps', 'hrms_leave_ledger', 'hrms_leave_allocation', 'hrms_attendances', 'hrms_attendance_regularisations', 'hrms_attendance_edits', 'task', 'task_management_idempotency_keys', 'task_status_history'] as $table) {
    if (Schema::hasTable($table) && Schema::hasColumn($table, 'sub_institute_id')) {
        DB::table($table)->where('sub_institute_id', $org)->delete();
    }
}
$people = [];
$make = function (string $as, string $role, string $name) use (&$people, $roles, $org, $department, $first) {
    if (! isset($roles[$role])) {
        return;
    }
    [$given, $family] = explode(' ', $name);
    $id = $first + count($people) + 1;
    DB::table('tbluser')->insert(['id' => $id, 'user_name' => strtolower($given).$org, 'password' => '-', 'first_name' => $given, 'last_name' => $family, 'email' => strtolower($given).$org.'@example.invalid', 'mobile' => '9000000000', 'user_profile_id' => $roles[$role],
        'sub_institute_id' => $org, 'client_id' => 1, 'status' => 1, 'department_id' => $department, 'employee_no' => 'T'.$id, 'joined_date' => '2024-04-01', 'is_admin' => $role === 'administrator' ? 1 : 0]);
    $people[$as] = [$id, $name];
};
foreach (['admin' => ['administrator', 'Aarti Testwala'], 'hr' => ['hr_manager', 'Bhavik Namunawala'], 'manager' => ['reporting_manager', 'Chirag Namunawala'], 'head' => ['department_head', 'Daksha Testwala'], 'one' => ['employee', 'Eshaan Udaharanwala'], 'two' => ['employee', 'Falguni Udaharanwala']] as $as => [$role, $name]) {
    $make($as, $role, $name);
}
[$one, $two, $admin] = [$people['one'], $people['two'], $people['admin']];
DB::table('tbluser')->whereIn('id', [$one[0], $two[0]])->update(['reporting_manager_id' => $people['manager'][0] ?? $admin[0], 'employee_id' => $people['manager'][0] ?? $admin[0]]);
if (isset($people['head'])) {
    DB::table('hrms_departments')->where('id', $department)->update(['head_user_id' => $people['head'][0]]);
}

$as = fn (string $who) => actAs($people[$who][0]);
$form = fn (string|array $question) => block(chat($question), 'action');
/** Confirm: what app/api/action/route.ts sends for the form. @return array{0:int,1:mixed} */
$confirm = function (?array $form, array $typed = []): array {
    if (! $form) {
        return [0, ['message' => 'there was no form']];
    }
    [$method, $path] = array_merge(...array_map(fn ($m) => defined($m.'::WRITES') ? constant($m.'::WRITES') : [], Modules::ALL))[$form['action']];
    $now = now('Asia/Kolkata');
    $body = array_map(fn ($v) => match ($v) { '@date' => $now->toDateString(), '@time' => $now->format('H:i:s'), default => $v }, payload($form, $typed));

    return erp(str_replace('{id}', (string) ($form['id'] ?? 0), $path), $method, $body);
};
$saved = fn (array $answer) => $answer[0] >= 200 && $answer[0] < 300 && ! in_array(data_get($answer[1], 'status'), [false, 0, '0', 'error'], true) && data_get($answer[1], 'success') !== false;
$says = fn (array $answer) => $answer[0].' '.mb_substr((string) (data_get($answer[1], 'message') ?? data_get($answer[1], 'error') ?? ''), 0, 160);
$rows = fn (array $answer, ?string $title = null) => (current(array_filter($answer['blocks'], fn ($b) => $b['kind'] === 'table' && ($title === null || $b['title'] === $title))) ?: ['rows' => []])['rows'];
$today = now('Asia/Kolkata')->toDateString();
$long = fn (string $day) => date('j F Y', strtotime($day));

if (part('leave')) {
    $leave = fn (int $user) => DB::table('hrms_emp_leaves')->where('user_id', $user)->whereNull('deleted_at')->orderByDesc('id');
    // two working days a few weeks ahead, in the current leave year
    $free = function (int $after) use ($org, $today): string {
        for ($d = strtotime("{$today} +{$after} days"); ; $d += 86400) {
            [$a, $b] = [date('Y-m-d', $d), date('Y-m-d', $d + 86400)];
            if (date('N', $d) < 5 && ! DB::table('hrms_holidays')->where('sub_institute_id', $org)->whereNull('deleted_at')->where('from_date', '<=', $b)->whereRaw('COALESCE(to_date, from_date) >= ?', [$a])->exists()) {
                return $a;
            }
        }
    };
    $from = $free(14);
    $to = date('Y-m-d', strtotime("{$from} +1 day"));
    $as('one');
    $f = $form("apply casual leave from {$long($from)} to {$long($to)} because of a wedding");
    check('Application: the form has type, dates, reason', $f && values($f)['from_date'] === $from && values($f)['to_date'] === $to && values($f)['leave_type_id'] !== '' && values($f)['comment'] === 'A wedding', "{$from} to {$to}");
    $a = $confirm($f);
    $row = $leave($one[0])->first();
    check('Application is saved as pending, for oneself', $saved($a) && $row && $row->status === 'pending' && $row->from_date === $from && $row->to_date === $to && $row->comment === 'A wedding', $says($a));
    $b = $confirm($f);
    check('The same form again saves nothing more', $leave($one[0])->count() === 1, $says($b));
    $r = chat('show my leave requests');
    check('The agent shows it', count($rows($r)) === 1 && str_contains(json_encode($rows($r)), 'Pending'));

    // every step of the approval by the person whose turn it is
    $as('admin');
    $mayApprove = scope()->leave()['approve_leave'];
    if (! $mayApprove) {
        $r = chat('approve leave');
        check('Without leave roles nobody is offered an approval, and the place to set them is named', ! block($r, 'action') && str_contains($r['text'], 'Roles & Access'));
    } else {
        $steps = [];
        while ($leave($one[0])->value('status') === 'pending' && count($steps) < 5) {
            $step = app(App\Services\Leave\LeaveApprovalWorkflow::class)->currentStep((int) $row->id);
            $turn = ['reporting_manager' => 'manager', 'department_head' => 'head', 'hr' => 'hr', 'hr_manager' => 'hr'][$step['approver_role'] ?? ''] ?? 'admin';
            $as(isset($people[$turn]) ? $turn : 'admin');
            $f = $form('approve leave');
            $f || $as('admin');
            $f ??= $form('approve leave');
            $a = $confirm($f, ['hod_comment' => 'Fine']);
            $steps[] = ($step['approver_role'] ?? '-').($saved($a) ? '' : ' NOT SAVED '.$says($a));
            if (! $saved($a)) {
                break;
            }
        }
        check('Approved, step by step', in_array($leave($one[0])->value('status'), ['approved', 'approved_lwp'], true), implode(', then ', $steps));
        $as('admin');
        $r = chat("who is on leave on {$long($from)}");
        check('The agent says who is away on that day', count($rows($r)) === 1 && str_contains(json_encode($rows($r)), $one[1]));
        $as('one');
        $f = $form('cancel my leave');
        $a = $confirm($f, ['reason' => 'Wedding is postponed']);
        check('One\'s own approved leave is cancelled', $f && $f['action'] === 'cancel_leave' && $saved($a) && $leave($one[0])->value('status') === 'cancelled', $says($a));
        // refused by an approver
        $as('two');
        $confirm($form("apply sick leave on {$long($free(20))} because I see a doctor"));
        $as('admin');
        $f = $form('reject leave of '.$two[1]);
        $a = $confirm($f, ['hod_comment' => 'Too many are away']);
        $row = $leave($two[0])->first();
        check('Rejected with a comment', $f && values($f)['status'] === 'rejected' && $saved($a) && $row->status === 'rejected' && $row->hod_comment === 'Too many are away', $says($a));
        // nobody decides his own
        $confirm($form("apply casual leave on {$long($free(26))} because of travel"));
        $r = chat('approve my leave');
        $own = DB::table('hrms_emp_leaves')->where('user_id', $admin[0])->where('status', 'pending')->value('id');
        check('Nobody approves his own leave', $own && ! block($r, 'action') && erp("leave/requests/{$own}/decision", 'POST', ['status' => 'approved', 'syear' => scope()->leaveYear($today)['syear']])[0] >= 400 && DB::table('hrms_emp_leaves')->where('id', $own)->value('status') === 'pending');
    }
    // half a day, taken back before anybody decided
    $as('two');
    $half = $free(30);
    $f = $form("half day casual leave on {$long($half)} afternoon because of a visit");
    $a = $confirm($f);
    $row = $leave($two[0])->first();
    check('Half a day: the second half', $saved($a) && in_array($row->day_type, ['half', '0.5'], true) && $row->slot === 'second_half' && $row->from_date === $half, $says($a));
    $f = $form('cancel my leave');
    $a = $confirm($f);
    check('A waiting request is taken back', $f && $f['action'] === 'withdraw_leave' && $saved($a) && $leave($two[0])->where('status', 'pending')->doesntExist(), $says($a));
    // recorded for somebody else by HR or an administrator, never by an employee
    $as('admin');
    $day = $free(34);
    $f = $form("apply sick leave for {$one[1]} on {$long($day)}, reason fever");
    $a = $confirm($f);
    $row = $leave($one[0])->first();
    check('Recorded for an employee by an administrator', $saved($a) && $row->from_date === $day && (int) $row->user_id === $one[0], $says($a));
    $as('two');
    $f = $form("apply sick leave for {$one[1]} on {$long($free(40))}, reason fever");
    $n = $leave($one[0])->count();
    $f && $confirm($f);
    check('An employee cannot apply for another', $leave($one[0])->count() === $n);
}

if (part('attendance')) {
    $punch = fn (int $user, string $day) => DB::table('hrms_attendances')->where('user_id', $user)->where('day', $day)->whereNull('deleted_at')->orderByDesc('id')->first();
    $as('one');
    $f = $form('punch in from home');
    $a = $confirm($f);
    $row = $punch($one[0], $today);
    check('Punch in: today, now, from home', $saved($a) && $row && abs(strtotime($row->punchin_time.' Asia/Kolkata') - time()) < 120 && $row->work_mode === 'home' && ! $row->punchout_time, $says($a));
    $r = chat('punch in');
    check('A second punch-in is not offered', ! block($r, 'action') && str_contains($r['text'], 'already punched in'));
    $r = chat('my attendance today');
    check('The agent says when one came', str_contains($r['text'], 'You came at **') && str_contains($r['text'], 'No punch-out yet'));
    $f = $form('punch out');
    $a = $confirm($f);
    $row = $punch($one[0], $today);
    check('Punch out', $saved($a) && $row->punchout_time && abs(strtotime($row->punchout_time.' Asia/Kolkata') - time()) < 120, $says($a));
    $r = chat('punch out');
    check('A second punch-out is not offered', ! block($r, 'action') && str_contains($r['text'], 'already punched out'));
    $as('admin');
    $r = chat('who is present today');
    check('The administrator sees who is present', count($rows($r)) === 1 && str_contains(json_encode($rows($r)), $one[1]));

    // a forgotten day: asked for, then approved
    $day = date('Y-m-d', strtotime("{$today} -1 day"));
    $as('two');
    $f = $form('correct my attendance of yesterday, in 9:30 out 6:30, forgot my card');
    $a = $confirm($f);
    $request = fn (int $user) => DB::table('hrms_attendance_regularisations')->where('user_id', $user)->orderByDesc('id')->first();
    $row = $request($two[0]);
    check('A correction is asked for', $saved($a) && $row && $row->status === 'pending' && str_starts_with((string) $row->requested_in_time, '09:30') && str_starts_with((string) $row->requested_out_time, '18:30') && ! $punch($two[0], $day)?->punchin_time, $says($a));
    $r = chat('my correction requests');
    check('The agent shows the request', count($rows($r)) === 1);
    $as('admin');
    $r = chat('approve attendance correction');
    if (scope()->leave()['approve_leave']) {
        $a = $confirm(block($r, 'action'), ['reviewer_comment' => 'Fine']);
        $row = $punch($two[0], $day);
        check('Approved: the day has both times', $saved($a) && $request($two[0])->status === 'approved' && $row && str_ends_with((string) $row->punchin_time, '09:30:00') && str_ends_with((string) $row->punchout_time, '18:30:00'), $says($a));
    } else {
        check('Without the right to approve there is no form', ! block($r, 'action'), mb_substr($r['text'], 0, 120));
    }
    // corrected for somebody by an administrator
    $day = date('Y-m-d', strtotime("{$today} -2 days"));
    $f = $form("correct attendance of {$two[1]} on {$long($day)}, in 9:05 out 18:10, reason machine was off");
    $a = $confirm($f);
    $row = $punch($two[0], $day);
    check('Corrected for an employee by an administrator', $saved($a) && $row && str_ends_with((string) $row->punchin_time, '09:05:00') && str_ends_with((string) $row->punchout_time, '18:10:00'), $says($a));
    $as('one');
    $body = payload($f);
    check('An employee cannot do that, not even by hand', erp('attendance/admin/corrections', 'POST', $body)[0] >= 400);
}

if (part('tasks')) {
    $task = fn (int $user) => DB::table('task')->where('task_allocated_to', $user)->whereNull('deleted_at')->orderByDesc('id');
    $as('one');
    $f = $form('add a task for me: buy printer ink by Friday, high priority');
    $a = $confirm($f, ['description' => 'Two black ones']);
    $row = $task($one[0])->first();
    check('Own task: title, date, priority, notes', $saved($a) && $row && $row->task_title === 'Buy printer ink' && $row->task_type === 'High' && date('N', strtotime($row->task_date)) === '5' && $row->task_description === 'Two black ones' && (int) $row->SYEAR === scope()->syear, $says($a));
    $r = chat('my tasks');
    check('The agent shows it', str_contains($r['text'], 'One task: **Buy printer ink**, pending') && str_contains(json_encode($rows($r)), 'High'));
    $as('admin');
    $f = $form("assign a task to {$two[1]} to prepare the salary report by 15 January");
    $a = $confirm($f);
    $row = $task($two[0])->first();
    check('Task for an employee', $saved($a) && $row && $row->task_title === 'Prepare the salary report' && (int) $row->task_allocated === $admin[0] && substr((string) $row->task_date, 5) === '01-15', $says($a));
    $confirm($f);
    check('The same form twice makes one task', $task($two[0])->count() === 1);
    // done, checked, sent back, done again, approved
    $as('two');
    $f = $form('mark my task as completed');
    $a = $confirm($f, ['remarks' => 'Report is ready']);
    check('Completed with a remark', $f && $f['id'] === (int) $row->id && $saved($a) && strtoupper((string) $task($two[0])->value('status')) === 'COMPLETED', $says($a));
    $as('admin');
    $f = $form('send back the task');
    $f ??= $form('reject the task');
    $a = $confirm($f, ['remarks' => 'March is missing']);
    check('Sent back by the one who gave it', $f && $saved($a) && strtoupper((string) $task($two[0])->value('status')) === 'ON HOLD' && strtolower((string) $task($two[0])->value('approve_status')) === 'rejected', $says($a).' '.json_encode(values($f)));
    $as('two');
    $a = $confirm($form('mark my task as completed'), ['remarks' => 'March is in now']);
    check('Completed once more', $saved($a) && strtoupper((string) $task($two[0])->value('status')) === 'COMPLETED', $says($a));
    $as('admin');
    $f = $form('approve the task');
    $a = $confirm($f, ['remarks' => 'Good']);
    check('Approved', $f && $saved($a) && strtolower((string) $task($two[0])->value('approve_status')) === 'approved', $says($a));
    $r = chat('employee wise task report');
    check('The report counts them', array_sum(array_column($rows($r), array_search('Tasks', block($r, 'table')['columns'] ?? [], true) ?: 1)) === 2);
}
finish("saves {$org}");
