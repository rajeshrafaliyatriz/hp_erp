<?php
/**
 * Removes exactly what ss_b_seed.php and the Track B browser pass created for the sentinel organisation 99903 (dev only). Dry run by default.
 *   php ss_b_cleanup.php            counts only
 *   php ss_b_cleanup.php --apply    delete, then count what is left
 * Never touches 99901 / 99902 / 99904 (Track A and C's).
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97') || config('app.env') === 'production') { fwrite(STDERR, "REFUSED: not the dev database\n"); exit(2); }
$apply = in_array('--apply', $argv, true);
const ORG = 99903;

$userIds = DB::table('tbluser')->where('sub_institute_id', ORG)->pluck('id')->all();
$profileIds = DB::table('tbluserprofilemaster')->where('sub_institute_id', ORG)->pluck('id')->all();
$report = [];

if ($apply) {
    if ($userIds && Schema::hasTable('personal_access_tokens')) {
        DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $userIds)->delete();
    }
    if ($profileIds && Schema::hasTable('tblgroupwise_rights_g2g')) {
        DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profileIds)->delete();
    }
    if (Schema::hasTable('hrms_employee_schedule_request_days') && Schema::hasTable('hrms_employee_schedule_requests')) {
        $reqIds = DB::table('hrms_employee_schedule_requests')->where('sub_institute_id', ORG)->pluck('id')->all();
        if ($reqIds) { DB::table('hrms_employee_schedule_request_days')->whereIn('request_id', $reqIds)->delete(); }
        DB::table('hrms_employee_schedule_requests')->where('sub_institute_id', ORG)->delete();
    }
    foreach (['audit_log', 'g2g_audit_event', 'g2g_audit_events'] as $audit) {
        if (Schema::hasTable($audit) && Schema::hasColumn($audit, 'sub_institute_id')) { DB::table($audit)->where('sub_institute_id', ORG)->delete(); }
    }
}

foreach (['hrms_shift_assignments', 'hrms_department_shift_defaults', 'hrms_shift_days', 'hrms_employee_roster_provenance', 'hrms_department_schedules', 'hrms_attendances', 'hrms_holidays', 'tenant_setting', 'g2g_event', 'hrms_shifts', 'tbluser', 'hrms_departments', 'tbluserprofilemaster'] as $table) {
    if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'sub_institute_id')) { continue; }
    $before = DB::table($table)->where('sub_institute_id', ORG)->count();
    if ($apply && $before > 0) { DB::table($table)->where('sub_institute_id', ORG)->delete(); }
    $report[$table] = ['found' => $before, 'left' => DB::table($table)->where('sub_institute_id', ORG)->count()];
}
if (Schema::hasTable('school_setup')) {
    $name = DB::table('school_setup')->where('id', ORG)->where('SchoolName', 'like', 'SS TEST ORG%');
    $found = (clone $name)->count();
    if ($apply && $found > 0) { $name->delete(); }
    $report['school_setup'] = ['found' => $found, 'left' => DB::table('school_setup')->where('id', ORG)->where('SchoolName', 'like', 'SS TEST ORG%')->count()];
}
foreach ($report as $table => $r) { echo str_pad($table, 38) . " found {$r['found']}  left {$r['left']}\n"; }
echo $apply ? "applied\n" : "dry run (add --apply)\n";
