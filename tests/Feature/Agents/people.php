<?php

// php tests/Feature/Agents/people.php : the employee answers against raw SQL, and how a name is found. Read only; the model is scripted. Prints counts, never a name.
require __DIR__.'/boot.php';

use Illuminate\Support\Facades\DB;

const ORG = 7;
$me = someone(ORG, 'administrator');
actAs($me);
[$id, $name] = colleague(ORG, $me);
$staff = fn (int $org = ORG, int $status = 1) => DB::table('tbluser')->where('sub_institute_id', $org)->where('status', $status)->whereNull('deleted_at');
$table = fn (array $r, ?string $title = null) => current(array_filter($r['blocks'], fn ($b) => $b['kind'] === 'table' && ($title === null || $b['title'] === $title))) ?: null;
$column = fn (?array $t, string $n) => $t ? array_column($t['rows'], array_search($n, $t['columns'], true)) : [];
$count = fn (array $r) => preg_match('/\*\*(\d+) (?:employees?|કર્મચારી)\*\*/u', $r['text'], $m) ? (int) $m[1] : (str_contains($r['text'], 'No employee') ? 0 : -1);

$r = chat('How many employees are there, department wise?');
$all = $staff()->count();
check('Everybody = SQL', $count($r) === $all, "{$all} employees");
$bars = block($r, 'bars');
$groups = $table($r, 'Employees by department');
check('By department adds up', array_sum($groups ? $column($groups, 'Employees') : array_column($bars['items'], 'value')) === $all);
$department = $bars['items'][0]['label'];
$r = chat("employees in {$department}");
$want = $staff()->whereIn('department_id', DB::table('hrms_departments')->where('sub_institute_id', ORG)->where('department', $department)->select('id'))->count();
check('One department = SQL', $count($r) === $want, "{$want} employees");
// a department that is left out: everybody else, also those without a department
foreach (["employees except {$department} department", "{$department} department sivay badha karmachari", "employees not in {$department} department"] as $i => $q) {
    $r = chat($q);
    check('Everybody but one department = SQL '.['(except)', '(sivay)', '(not in)'][$i], $count($r) === $all - $want && str_contains($r['text'], "Without {$department}"), ($all - $want).' employees');
}
$r = chat("tasks except {$department} department");

check('... and nobody of it in a list of tasks', ! in_array($department, $column($table($r), 'Department'), true) && str_contains($r['text'], "Without {$department}"));
$r = chat("all employees except {$name}");
check('A person cannot be left out, and the answer says so', $count($r) === $all && str_contains($r['text'], 'I can leave out a department, but not this'));
foreach (['job role' => 'jobrole', 'role' => 'role'] as $by => $_) {
    $r = chat("{$by} wise employees");
    $t = $table($r, 'Employees by '.($by === 'role' ? 'user role' : 'job role'));
    check("By {$by} adds up", array_sum($t ? $column($t, 'Employees') : array_column(block($r, 'bars')['items'] ?? [], 'value')) === $all);
}
$r = chat('inactive employees');
$want = $staff(ORG, 0)->count();
check('Inactive = SQL', $count($r) === $want, (string) $want);

foreach (['who joined last year' => now('Asia/Kolkata')->year - 1, 'who joined this year' => now('Asia/Kolkata')->year] as $q => $year) {
    $r = chat($q);
    $want = $staff()->whereBetween('joined_date', ["{$year}-01-01", "{$year}-12-31 23:59:59"])->count();
    check("{$q} = SQL", $count($r) === $want && str_contains($r['text'], "01-01-{$year} to 31-12-{$year}"), (string) $want);
}

$u = DB::table('tbluser')->find($id);
$r = chat("show {$name} details");
$about = array_combine($column($table($r), 'Detail'), $column($table($r), 'Value'));
check('One employee\'s record = SQL', ($about['E-mail'] ?? '') === (string) $u->email && ($about['Mobile'] ?? '') === (string) $u->mobile && ($about['Employee code'] ?? '') === trim((string) $u->employee_no));
$r = chat("mobile number of {$name}");
check('One detail asked for, one detail told', ! $r['blocks'] && str_contains($r['text'], (string) $u->mobile) && ! str_contains($r['text'], (string) $u->email));
$r = chat("who reports to {$name}");
$want = $staff()->where(fn ($q) => $q->where('reporting_manager_id', $id)->orWhere('employee_id', $id))->count();
check('Who reports to somebody = SQL', $count($r) === $want, (string) $want);

// how a name is found: in Gujarati letters, with an ending, with a title, by a part of it, by its code
$module = new App\Support\Agents\PeopleTools(scope(), false);
$who = fn (string $message) => $module->understood($message)[0]['person'] ?? null;
[$first] = explode(' ', $name);
check('"Rahul\'s", "Rahulbhai", "Rahul ni", RAHUL', $who("{$first}'s details") === $id && $who("{$first}bhai ni mahiti") === $id && $who("{$first} ni mahiti") === $id && $who(mb_strtoupper($first).' details') === $id);
check('By employee code', trim((string) $u->employee_no) === '' || $who('details of '.(ctype_digit(trim($u->employee_no)) ? 'employee code ' : '').$u->employee_no) === $id);
check('An everyday word is no name', array_filter(['show all details', 'who is present', 'my manager', 'high priority', 'may i come in'], fn ($q) => ! in_array($who($q), [null, $me], true)) === []);
$twice = $staff()->selectRaw('LOWER(TRIM(first_name)) f')->groupByRaw('LOWER(TRIM(first_name))')->havingRaw('COUNT(*) > 1 AND CHAR_LENGTH(f) > 3')->value('f');
if ($twice) {
    $r = chat("show {$twice} details");
    check('A name several people have: they are listed, none is chosen', count($table($r)['rows'] ?? []) > 1 && ! str_contains($r['text'], '**'.$twice));
}
actAs(someone(19, 'administrator'));
$some = DB::table('tbluser')->where('sub_institute_id', 19)->where('status', 1)->whereNull('deleted_at')->where('last_name', 'REGEXP', '[0-9]')->first();
$module = new App\Support\Agents\PeopleTools(scope(), false);
check('A name with a number in it is one person', ! $some || ($module->understood("details of {$some->first_name} {$some->last_name}")[0]['person'] ?? 0) === (int) $some->id);

// rights
actAs($plain = someone(ORG, 'employee'));
[, $other] = colleague(ORG, $plain);
$r = chat('show all employees');
check('An employee without the directory is refused', ! $r['blocks'] && str_contains($r['text'], 'not open to your login'));
$r = chat("mobile number of {$other}");
check('Not a colleague\'s number either', ! str_contains($r['text'], $other) && str_contains($r['text'], 'only your own'));
$r = chat('show my profile');
check('One\'s own profile works', count($table($r)['rows'] ?? []) > 1);
finish('people');
