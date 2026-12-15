<?php
/**
 * READ-ONLY: can "My approvals" list the older engines' pending items on this host?   php older_items_probe.php <mysql|live>
 *
 *   1. every table and column the list reads exists (SHOW COLUMNS; a missing one would make the inbox say "older requests could not be listed");
 *   2. what is pending per point and per organisation (counts only);
 *   3. DomainApprovals::for() run for one real administrator of each of the three busiest organisations: how many items, of which kinds, and whether any item had to
 *      fall back to "<point> #<id>" because its subject could not be read. No name or title of a person is printed.
 *
 * It opens the session READ ONLY, so a write by mistake would be refused by the database itself. It writes nothing and sends nothing.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Automation\Approval\DomainApprovals;
use App\Domain\Automation\Policy\Caller;
use App\Support\RoleKey;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

$c = $argv[1] ?? 'mysql';
DB::setDefaultConnection($c);
$db = DB::connection($c);
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo "== $c " . gmdate('Y-m-d H:i:s') . " UTC\n";
echo 'server: ' . $db->selectOne('SELECT VERSION() AS v')->v . "\n\n";

$logged = [];
Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
    if (in_array($e->level, ['warning', 'error'], true)) {
        $logged[] = $e->level . ': ' . mb_substr($e->message, 0, 90);
    }
});

// 1. the tables and columns the list reads
$needs = [
    'g2g_platform_approval_steps' => ['id', 'sub_institute_id', 'flow_key', 'subject_type', 'subject_id', 'step_order', 'step_name', 'approver_role', 'approver_user_id', 'status', 'pending_since', 'reminded_at', 'escalated_at', 'escalated_to', 'require_comment', 'created_at'],
    'hrms_leave_approval_steps' => ['id', 'leave_id', 'sub_institute_id', 'step_order', 'step_name', 'approver_role', 'approver_user_id', 'status', 'pending_since', 'reminded_at', 'escalated_at', 'escalated_to', 'created_at'],
    'hrms_emp_leaves' => ['id', 'sub_institute_id', 'user_id', 'leave_type_id', 'from_date', 'to_date', 'status', 'deleted_at'],
    'hrms_leave_role_permissions' => ['sub_institute_id', 'role_name', 'scope', 'approve_leave', 'deleted_at'],
    'hrms_attendance_regularisations' => ['id', 'sub_institute_id', 'user_id', 'day', 'status'],
    'talent_offers' => ['id', 'application_id', 'position', 'sub_institute_id'],
    'talent_job_postings' => ['id', 'sub_institute_id', 'title'],
    'talent_offboarding_cases' => ['id', 'sub_institute_id', 'employee_id'],
    's_mobility_transfers' => ['id', 'sub_institute_id', 'user_id', 'from_department', 'to_department'],
    's_competency_mapping_reviews' => ['id', 'sub_institute_id', 'jobrole', 'department'],
    'task' => ['id', 'sub_institute_id', 'task_title'],
    'tbluser' => ['id', 'sub_institute_id', 'department_id', 'reporting_manager_id'],
];
$missing = 0;
echo "1. tables and columns\n";
foreach ($needs as $table => $cols) {
    if (! Schema::connection($c)->hasTable($table)) {
        echo "   MISSING TABLE  $table\n";
        $missing++;
        continue;
    }
    $have = array_map('strtolower', Schema::connection($c)->getColumnListing($table));
    $gone = array_values(array_diff(array_map('strtolower', $cols), $have));
    echo '   ' . ($gone === [] ? 'ok            ' : 'MISSING COLUMN ') . $table . ($gone === [] ? '' : ' -> ' . implode(', ', $gone)) . "\n";
    $missing += count($gone);
}
echo "   => $missing missing\n\n";

// 2. what is pending
echo "2. pending, by point (all organisations)\n";
foreach ($db->table('g2g_platform_approval_steps')->where('status', 'pending')->where('flow_key', '!=', 'automation.approval')->selectRaw('flow_key, COUNT(*) AS n')->groupBy('flow_key')->get() as $r) {
    echo "   {$r->flow_key}: {$r->n}\n";
}
$leave = $db->table('hrms_leave_approval_steps as s')->join('hrms_emp_leaves as l', 'l.id', '=', 's.leave_id')->where('s.status', 'pending')->where('l.status', 'pending')->whereNull('l.deleted_at')
    ->selectRaw('s.sub_institute_id AS t, COUNT(*) AS n')->groupBy('s.sub_institute_id')->get();
echo '   hrms.leave.approval (step and request both pending): ' . $leave->sum('n') . ' in ' . $leave->count() . " organisations\n\n";

// 3. the list itself, for one administrator of each of the three busiest organisations
$busy = [];
foreach ($db->table('g2g_platform_approval_steps')->where('status', 'pending')->where('flow_key', '!=', 'automation.approval')->selectRaw('sub_institute_id AS t, COUNT(*) AS n')->groupBy('sub_institute_id')->get() as $r) {
    $busy[(int) $r->t] = ($busy[(int) $r->t] ?? 0) + (int) $r->n;
}
foreach ($leave as $r) {
    $busy[(int) $r->t] = ($busy[(int) $r->t] ?? 0) + (int) $r->n;
}
arsort($busy);
echo "3. the list, for one administrator of each of the busiest organisations\n";
foreach (array_slice($busy, 0, 3, true) as $tenant => $waiting) {
    $admin = $db->table('tbluser as u')->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
        ->where('u.sub_institute_id', $tenant)->where('u.status', 1)->whereNull('u.deleted_at')->where('p.role_key', 'administrator')->orderBy('u.id')->first(['u.id', 'u.user_profile_id']);
    if (! $admin) {
        echo "   organisation $tenant: $waiting pending, but no active administrator is stored with role_key 'administrator' (see g2g-role-key-null-on-app-host): not run\n";
        continue;
    }
    $logged = [];
    $t0 = microtime(true);
    $caller = new Caller((int) $admin->id, $tenant, (int) $admin->user_profile_id, RoleKey::forUserId((int) $admin->id));
    $items = (new DomainApprovals())->for($caller);
    $kinds = array_count_values(array_column($items, 'kind'));
    $fallback = count(array_filter($items, fn ($i) => (bool) preg_match('/ #\d+$/', $i['title'])));
    $noUrl = count(array_filter($items, fn ($i) => $i['open_url'] === null));
    echo sprintf("   organisation %d: %d pending in the engines -> %d listed for an administrator (%s), %d by their point's name only, %d with no screen to open, %.2fs\n",
        $tenant, $waiting, count($items), json_encode($kinds), $fallback, $noUrl, microtime(true) - $t0);
    foreach (array_unique($logged) as $line) {
        echo "      logged: $line\n";
    }
}
echo "\ndone (read only)\n";
