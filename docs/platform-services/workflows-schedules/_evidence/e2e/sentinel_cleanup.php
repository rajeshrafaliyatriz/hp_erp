<?php
/**
 * REMOVES the controlled test records sentinel_seed.php created, and everything the end-to-end pass made inside them, and proves nothing else changed (DEV only).
 *
 *   php Docs/platform-services/workflows-schedules/_evidence/e2e/sentinel_cleanup.php
 *
 * Deletes ONLY rows that belong to the two sentinel organisations 99201 and 99202: their people and those people's tokens, their roles and the rights of those roles,
 * their workflows with every version, schedule, run and step, their events (and the delivery ledger rows pointing at them), notices, tasks, enrolments and courses,
 * their departments, settings, academic year and organisation rows. It also removes the clock's pulse row written by THIS machine during the pass (the clock's
 * heartbeat is not tenant data: it is a test artefact of running the clock here). Then it compares row counts with the ones recorded before seeding and prints any
 * difference: a difference is reported, never "fixed".
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Automation\Engine\Heartbeat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SENTINELS = [99201, 99202];

$manifestFile = __DIR__ . '/sentinel_manifest.json';
$manifest = is_file($manifestFile) ? json_decode(file_get_contents($manifestFile), true) : null;
$deleted = [];

DB::transaction(function () use (&$deleted) {
    $step = function (string $label, $query) use (&$deleted) {
        $deleted[$label] = $query->delete();
    };
    $has = fn (string $t) => Schema::hasTable($t);

    $userIds = DB::table('tbluser')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();
    $profileIds = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();

    if ($userIds) {
        $step('personal_access_tokens', DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluserModel')->whereIn('tokenable_id', $userIds));
    }
    if ($profileIds) {
        $step('tblgroupwise_rights_g2g', DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profileIds));
    }

    // the workflow engine's own rows, children first
    if ($has('g2g_automation_run_step')) {
        $step('g2g_automation_run_step', DB::table('g2g_automation_run_step')->whereIn('sub_institute_id', SENTINELS));
    }
    foreach (['g2g_platform_approval_steps', 'g2g_automation_run', 'g2g_automation_schedule', 'g2g_automation_version', 'g2g_automation'] as $table) {
        if ($has($table)) {
            $step($table, DB::table($table)->whereIn('sub_institute_id', SENTINELS));
        }
    }

    // what the workflows did: notices, tasks, enrolments, courses
    foreach (['g2g_notification', 'task_management_idempotency_keys', 'task', 'lms_course_enroll', 'sub_std_map', 'tenant_setting', 'academic_year'] as $table) {
        if ($has($table) && Schema::hasColumn($table, 'sub_institute_id')) {
            $step($table, DB::table($table)->whereIn('sub_institute_id', SENTINELS));
        }
    }

    // events, with the delivery ledger rows that point at them removed FIRST
    if ($has('g2g_event')) {
        $eventIds = DB::table('g2g_event')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();
        if ($eventIds && $has('g2g_event_delivery')) {
            foreach (array_chunk($eventIds, 500) as $chunk) {
                $deleted['g2g_event_delivery'] = ($deleted['g2g_event_delivery'] ?? 0) + DB::table('g2g_event_delivery')->whereIn('event_id', $chunk)->delete();
            }
        }
        foreach (['g2g_audit_log', 'g2g_event'] as $table) {
            if ($has($table)) {
                $step($table, DB::table($table)->whereIn('sub_institute_id', SENTINELS));
            }
        }
    }

    if ($has('hrms_departments')) {
        $step('hrms_departments', DB::table('hrms_departments')->whereIn('sub_institute_id', SENTINELS));
    }
    $step('tbluser', DB::table('tbluser')->whereIn('sub_institute_id', SENTINELS));
    $step('tbluserprofilemaster', DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', SENTINELS));
    $step('school_setup', DB::table('school_setup')->whereIn('id', SENTINELS));

    if ($has('g2g_automation_heartbeat')) {
        $step('g2g_automation_heartbeat (this machine only)', DB::table('g2g_automation_heartbeat')->where('host', Heartbeat::host()));
    }
});

$report = ['deleted' => array_filter($deleted), 'left_behind' => [], 'count_differences_vs_before_seeding' => []];
foreach (['tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id', 'g2g_automation' => 'sub_institute_id', 'g2g_automation_run' => 'sub_institute_id', 'g2g_notification' => 'sub_institute_id', 'task' => 'sub_institute_id', 'school_setup' => 'id'] as $table => $column) {
    if (Schema::hasTable($table) && ($n = DB::table($table)->whereIn($column, SENTINELS)->count())) {
        $report['left_behind'][$table] = $n;
    }
}
if ($manifest) {
    foreach ($manifest['counts_before'] as $table => $was) {
        $now = DB::table($table)->count();
        if ($now !== $was) {
            $report['count_differences_vs_before_seeding'][$table] = ['before' => $was, 'now' => $now];
        }
    }
}
echo json_encode($report, JSON_PRETTY_PRINT), "\n";
