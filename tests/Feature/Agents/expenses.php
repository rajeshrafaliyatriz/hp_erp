<?php

// php tests/Feature/Agents/expenses.php : the expense answers against raw SQL. Read only; the model is scripted. Prints counts, never a name.
require __DIR__.'/boot.php';

use Illuminate\Support\Facades\DB;

const ORG = 6;
$me = someone(ORG, 'administrator');
actAs($me);
$claims = fn () => DB::table('hrms_expense_claims')->where('sub_institute_id', ORG)->whereNull('deleted_at');
$advances = fn () => DB::table('hrms_expense_advances')->where('sub_institute_id', ORG)->whereNull('deleted_at');
$count = fn (array $r, string $what) => preg_match('/\*\*(\d+) '.$what.'s?\*\*/', $r['text'], $m) ? (int) $m[1] : (str_contains($r['text'], "No {$what}") ? 0 : -1);
$rupees = fn (float $v) => number_format($v, 2);

$n = $claims()->where('status', '!=', 'draft')->count();
$r = chat('expense claims');
check("Everybody's claims = SQL ({$n})", $count($r, 'claim') === $n && str_contains($r['text'], $rupees((float) $claims()->where('status', '!=', 'draft')->sum('total_amount'))));
foreach (['submitted' => 'pending expense claims', 'approved' => 'which claims are approved but not paid', 'paid' => 'paid claims', 'rejected' => 'rejected expense claims'] as $status => $q) {
    $n = $claims()->where('status', $status)->count();
    check("Claims {$status} = SQL ({$n})", $count(chat($q), 'claim') === $n);
}
$n = $claims()->where('employee_id', $me)->count();
check("My own claims = SQL ({$n})", $count(chat('show my expense claims'), 'claim') === $n);
$r = chat('employee wise expenses');
$t = block($r, 'table', 'Claims by employee');
check('By employee adds up', $t && array_sum(array_column($t['rows'], 1)) === $claims()->where('status', '!=', 'draft')->count());
$n = $advances()->count();
check("Advances = SQL ({$n})", $count(chat('advances'), 'advance') === $n);
$n = $advances()->where('status', 'requested')->count();
check("Advances waiting = SQL ({$n})", $count(chat('pending advances'), 'advance') === $n);

// an employee with a claim of their own, who may not decide anybody's
$one = DB::table('hrms_expense_claims as c')->join('tbluser as u', 'u.id', '=', 'c.employee_id')->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
    ->where('c.sub_institute_id', ORG)->whereNull('c.deleted_at')->where('u.status', 1)->where('p.name', 'like', '%employee%')->value('c.employee_id');
if ($one) {
    actAs((int) $one);
    $own = $claims()->where('employee_id', $one)->count();
    $r = chat('expense claims');
    $seen = $count($r, 'claim');
    check("An employee sees only their own, or what was sent to them ({$seen})", $seen === $own || str_contains($r['text'], 'sent to you'));
}
finish('expenses');
