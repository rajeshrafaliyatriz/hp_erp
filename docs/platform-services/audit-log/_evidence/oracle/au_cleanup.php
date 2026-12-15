<?php
/**
 * REMOVES the controlled test records au_seed.php created, and proves nothing else changed (14 Dec 2026). DEV database only.
 *
 *   php docs/platform-services/audit-log/_evidence/oracle/au_cleanup.php
 *
 * Deletes ONLY rows that belong to the two sentinel organisations 99301 and 99302: their people and the tokens of those people, their roles and the rights of those roles,
 * their events, audit rows and per-field changes, their academic year and organisation rows. Then it compares the table row counts with the ones recorded before seeding and
 * prints any difference (a difference is reported, not "fixed": other sessions write to the same dev database).
 *
 * NOTE: this script DELETES events. On a host where the append-only triggers of the Audit Log are installed it will (by design) be refused; they are never installed on the
 * shared dev database, only on a private MariaDB.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SENTINELS = [99301, 99302];

$manifestFile = __DIR__ . '/au_manifest.json';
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
    if (Schema::hasTable('g2g_event')) {
        $eventIds = DB::table('g2g_event')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();
        if ($eventIds) {
            if (Schema::hasTable('g2g_event_delivery')) {
                $step('g2g_event_delivery', DB::table('g2g_event_delivery')->whereIn('event_id', $eventIds));
            }
        }
    }
    foreach (['g2g_audit_change', 'g2g_audit_log', 'g2g_event'] as $table) {
        if (Schema::hasTable($table)) {
            $step($table, DB::table($table)->whereIn('sub_institute_id', SENTINELS));
        }
    }
    foreach (['tenant_setting', 'menu_right_shadow_log'] as $table) {
        if (Schema::hasTable($table)) {
            $step($table, DB::table($table)->whereIn('sub_institute_id', SENTINELS));
        }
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
        if (!Schema::hasTable($table)) {
            continue;
        }
        $now = DB::table($table)->count();
        if ($now !== $was) {
            $report['count_differences_vs_before_seeding'][$table] = ['before' => $was, 'now' => $now];
        }
    }
}

echo json_encode($report, JSON_PRETTY_PRINT), "\n";
