<?php
/**
 * REMOVES the controlled test records com_e2e_seed.php created, and shows whether anything else changed (15 Dec 2026). DEV database only.
 *
 *   php Docs/platform-services/communication/_evidence/e2e/com_e2e_cleanup.php
 *
 * Deletes ONLY rows that belong to the two sentinel organisations 99351 and 99352: their people and those people's tokens, preferences and notices, their roles and the rights of those
 * roles, their mailbox, their settings, their Communication ledger, events and audit rows, their academic year and organisation rows. It then compares the table row counts with the
 * ones recorded before seeding and prints any difference (a difference is reported, not "fixed": another session may have written in between).
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SENTINELS = [99351, 99352];

if (config('database.default') !== 'mysql' || str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: dev database only.\n");
    exit(2);
}

$manifestFile = __DIR__ . '/com_e2e_manifest.json';
$manifest = is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : null;
$deleted = [];

DB::transaction(function () use (&$deleted) {
    $userIds = DB::table('tbluser')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();
    $profileIds = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();
    $step = function (string $label, $query) use (&$deleted) {
        $deleted[$label] = $query->delete();
    };

    if ($userIds) {
        $step('personal_access_tokens', DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluserModel')->whereIn('tokenable_id', $userIds));
        if (Schema::hasTable('user_preferences')) {
            $step('user_preferences', DB::table('user_preferences')->whereIn('user_id', $userIds));
        }
    }
    if ($profileIds) {
        $step('tblgroupwise_rights_g2g', DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profileIds));
    }
    foreach (['g2g_comm_event', 'g2g_comm_message', 'g2g_comm_account_health', 'g2g_comm_template', 'g2g_comm_account', 'g2g_notification', 'smtp_details', 'tenant_setting'] as $table) {
        if (Schema::hasTable($table)) {
            $step($table, DB::table($table)->whereIn('sub_institute_id', SENTINELS));
        }
    }
    if (Schema::hasTable('g2g_event_delivery') && Schema::hasTable('g2g_event')) {
        $eventIds = DB::table('g2g_event')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();
        if ($eventIds) {
            $step('g2g_event_delivery', DB::table('g2g_event_delivery')->whereIn('event_id', $eventIds));
        }
    }
    foreach (['g2g_audit_log', 'g2g_event'] as $table) {
        if (Schema::hasTable($table)) {
            $step($table, DB::table($table)->whereIn('sub_institute_id', SENTINELS));
        }
    }
    if (Schema::hasTable('menu_right_shadow_log')) {
        $step('menu_right_shadow_log', DB::table('menu_right_shadow_log')->whereIn('sub_institute_id', SENTINELS));
    }
    $step('tbluser', DB::table('tbluser')->whereIn('sub_institute_id', SENTINELS));
    $step('tbluserprofilemaster', DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', SENTINELS));
    $step('academic_year', DB::table('academic_year')->whereIn('sub_institute_id', SENTINELS));
    $step('school_setup', DB::table('school_setup')->whereIn('id', SENTINELS));
});

// the clock's pulse: left behind only if nothing was there before seeding
if ($manifest && ($manifest['counts_before']['g2g_comm_heartbeat'] ?? null) === 0 && Schema::hasTable('g2g_comm_heartbeat')) {
    $deleted['g2g_comm_heartbeat'] = DB::table('g2g_comm_heartbeat')->delete();
}

$report = ['deleted' => $deleted, 'left_behind' => [], 'count_differences_vs_before_seeding' => []];

foreach (['tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id', 'academic_year' => 'sub_institute_id', 'school_setup' => 'id', 'g2g_comm_message' => 'sub_institute_id', 'smtp_details' => 'sub_institute_id'] as $table => $column) {
    $n = DB::table($table)->whereIn($column, SENTINELS)->count();
    if ($n) {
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
