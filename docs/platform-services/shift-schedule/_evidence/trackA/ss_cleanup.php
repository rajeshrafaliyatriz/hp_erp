<?php
/**
 * Removes exactly what ss_seed.php and the Track A probes created for the sentinel organisations 99901 / 99902 (dev only). Dry run by default.
 *   php ss_cleanup.php            counts only
 *   php ss_cleanup.php --apply    delete, then count what is left
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97') || config('app.env') === 'production') { fwrite(STDERR, "REFUSED: not the dev database\n"); exit(2); }
$apply = in_array('--apply', $argv, true);
$orgs = [99901, 99902];   // only the two organisations ss_seed.php made; 99903 and 99904 belong to other tracks and are never touched

/** table => how to find its sentinel rows */
$tables = [
    'g2g_audit_change' => ['sub_institute_id'], 'g2g_graph_outbox' => ['sub_institute_id'], 'menu_right_shadow_log' => ['sub_institute_id'], 's_mobility_transfers' => ['sub_institute_id'], 'hrms_leave_role_permissions' => ['sub_institute_id'], 'hrms_emp_leaves' => ['sub_institute_id'], 'hrms_leave_types' => ['sub_institute_id'], 'hrms_shift_assignments' => ['sub_institute_id'], 'hrms_department_shift_defaults' => ['sub_institute_id'], 'hrms_shift_days' => ['sub_institute_id'],
    'hrms_employee_roster_provenance' => ['sub_institute_id'], 'hrms_department_schedules' => ['sub_institute_id'],
    'hrms_attendances' => ['sub_institute_id'], 'hrms_holidays' => ['sub_institute_id'], 'tenant_setting' => ['sub_institute_id'],
    'g2g_event' => ['sub_institute_id'], 'hrms_shifts' => ['sub_institute_id'], 'tbluser' => ['sub_institute_id'], 'hrms_departments' => ['sub_institute_id'], 'tbluserprofilemaster' => ['sub_institute_id'],
];

$userIds = DB::table('tbluser')->whereIn('sub_institute_id', $orgs)->pluck('id')->all();
$report = [];

if ($apply) {
    if ($userIds && Schema::hasTable('personal_access_tokens')) {
        DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $userIds)->delete();
    }
    if (Schema::hasTable('hrms_employee_schedule_request_days') && Schema::hasTable('hrms_employee_schedule_requests')) {
        $reqIds = DB::table('hrms_employee_schedule_requests')->whereIn('sub_institute_id', $orgs)->pluck('id')->all();
        if ($reqIds) { DB::table('hrms_employee_schedule_request_days')->whereIn('request_id', $reqIds)->delete(); }
        DB::table('hrms_employee_schedule_requests')->whereIn('sub_institute_id', $orgs)->delete();
    }
    foreach (['audit_log', 'g2g_audit_event', 'g2g_audit_events'] as $audit) {
        if (Schema::hasTable($audit) && Schema::hasColumn($audit, 'sub_institute_id')) { DB::table($audit)->whereIn('sub_institute_id', $orgs)->delete(); }
    }
}

foreach ($tables as $table => [$col]) {
    if (!Schema::hasTable($table) || !Schema::hasColumn($table, $col)) { continue; }
    $before = DB::table($table)->whereIn($col, $orgs)->count();
    if ($apply && $before > 0) { DB::table($table)->whereIn($col, $orgs)->delete(); }
    $report[$table] = ['found' => $before, 'left' => DB::table($table)->whereIn($col, $orgs)->count()];
}
if (Schema::hasTable('school_setup')) {
    $name = DB::table('school_setup')->whereIn('id', $orgs)->where('SchoolName', 'like', 'SS TEST ORG%');
    $found = (clone $name)->count();
    if ($apply && $found > 0) { $name->delete(); }
    $report['school_setup'] = ['found' => $found, 'left' => DB::table('school_setup')->whereIn('id', $orgs)->where('SchoolName', 'like', 'SS TEST ORG%')->count()];
}
foreach ($report as $table => $r) { echo str_pad($table, 38) . " found {$r['found']}  left {$r['left']}\n"; }
echo $apply ? "applied\n" : "dry run (add --apply)\n";
