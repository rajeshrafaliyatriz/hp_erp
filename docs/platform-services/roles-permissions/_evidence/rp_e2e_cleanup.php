<?php
/**
 * REMOVES the controlled test records rp_e2e_seed.php created, and proves nothing else changed (14 Dec 2026). DEV database only.
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_e2e_cleanup.php
 *
 * Deletes ONLY rows that belong to the two sentinel organisations 99001 and 99002: their people and the tokens of those people, their roles and the rights of those roles
 * (including roles the browser pass created), their events and audit rows, their academic year and organisation rows. Then it compares the table row counts with the ones
 * recorded before seeding and prints any difference (there must be none for tables nobody else wrote to in between; a difference is reported, not "fixed").
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SENTINELS = [99001, 99002];

$manifestFile = __DIR__ . '/rp_e2e_manifest.json';
$manifest = is_file($manifestFile) ? json_decode(file_get_contents($manifestFile), true) : null;

$deleted = [];

DB::transaction(function () use (&$deleted) {
    $userIds = DB::table('tbluser')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();
    $profileIds = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();

    $step = function (string $label, $query) use (&$deleted) {
        $deleted[$label] = $query->delete();
    };

    if ($userIds) {
        $step('personal_access_tokens', DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluserModel')->whereIn('tokenable_id', $userIds));
    }
    if ($profileIds) {
        $step('tblgroupwise_rights_g2g', DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profileIds));
    }
    // the delivery ledger rows that rp_e2e_project.php (the audit projector) wrote for the test events: remove them BEFORE the events, which they point at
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
    if (Schema::hasTable('tenant_setting')) {
        $step('tenant_setting', DB::table('tenant_setting')->whereIn('sub_institute_id', SENTINELS));
    }
    // what the menu-rights shadow log (D1) counted for the test organisations
    if (Schema::hasTable('menu_right_shadow_log')) {
        $step('menu_right_shadow_log', DB::table('menu_right_shadow_log')->whereIn('sub_institute_id', SENTINELS));
    }
    $step('tbluser', DB::table('tbluser')->whereIn('sub_institute_id', SENTINELS));
    $step('tbluserprofilemaster', DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', SENTINELS));
    $step('academic_year', DB::table('academic_year')->whereIn('sub_institute_id', SENTINELS));
    $step('school_setup', DB::table('school_setup')->whereIn('id', SENTINELS));
});

$report = ['deleted' => $deleted, 'left_behind' => [], 'count_differences_vs_before_seeding' => []];

foreach (['tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id', 'academic_year' => 'sub_institute_id', 'school_setup' => 'id'] as $table => $column) {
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
