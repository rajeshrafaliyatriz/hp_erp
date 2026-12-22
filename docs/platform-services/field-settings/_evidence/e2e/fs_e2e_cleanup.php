<?php
/**
 * REMOVES the controlled test records fs_e2e_seed.php created (and whatever the passes created under the four sentinel organisations), and proves nothing else changed (15 Dec 2026).
 * DEV database only.
 *
 *   php Docs/platform-services/field-settings/_evidence/e2e/fs_e2e_cleanup.php
 *
 * Deletes ONLY rows that belong to the four sentinel organisations 99501-99504 or to the people / roles / fields of those organisations: tokens, rights, answers, options, field
 * definitions, platform-owner and group-admin rows of the sentinel people, delegate accounts made inside the branch, then a sweep of every other table that has a
 * `sub_institute_id` column (rows of the sentinel ids only), then the people, roles, academic years and organisation rows. Then it compares the table row counts with the ones
 * recorded before seeding and prints any difference (a difference is reported, not "fixed").
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SENTINELS = [99501, 99502, 99503, 99504];

if (config('database.default') !== 'mysql') {
    fwrite(STDERR, "refusing to run: the default connection is " . config('database.default') . ", this script is for the dev connection only.\n");
    exit(2);
}

$manifestFile = __DIR__ . '/fs_e2e_manifest.json';
$manifest = is_file($manifestFile) ? json_decode(file_get_contents($manifestFile), true) : null;
$deleted = [];

DB::transaction(function () use (&$deleted) {
    $step = function (string $label, $query) use (&$deleted) {
        $deleted[$label] = ($deleted[$label] ?? 0) + $query->delete();
    };
    $has = fn (string $t, string $c) => Schema::hasTable($t) && Schema::hasColumn($t, $c);

    $userIds = DB::table('tbluser')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();
    $profileIds = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', SENTINELS)->pluck('id')->all();
    // A sentinel organisation's fields, AND any field a sentinel person made or that came from a sentinel organisation: a field OFFERED to the platform has no owner organisation (NULL), so
    // keying on the organisation alone would leave it behind, and its `created_by` foreign key would then block removing the person.
    $fieldIds = [];
    if (Schema::hasTable('tblcustom_fields')) {
        $fieldIds = DB::table('tblcustom_fields')->whereIn('sub_institute_id', SENTINELS)->orWhereIn('created_by', $userIds)->pluck('id')->all();

        if (Schema::hasTable('g2g_field_meta') && Schema::hasColumn('g2g_field_meta', 'origin_sub_institute_id')) {
            $fieldIds = array_values(array_unique(array_merge($fieldIds, DB::table('g2g_field_meta')->whereIn('origin_sub_institute_id', SENTINELS)->pluck('field_id')->all())));
        }
    }

    // custom-field data first (the options point at the definitions by a foreign key)
    if (Schema::hasTable('g2g_custom_field_values')) {
        $step('g2g_custom_field_values', DB::table('g2g_custom_field_values')->whereIn('sub_institute_id', SENTINELS));
        if ($fieldIds) {
            $step('g2g_custom_field_values(by field)', DB::table('g2g_custom_field_values')->whereIn('field_id', $fieldIds));
        }
    }
    foreach (['g2g_field_org_state', 'g2g_field_meta'] as $t) {
        if (Schema::hasTable($t)) {
            if ($has($t, 'sub_institute_id')) {
                $step($t, DB::table($t)->whereIn('sub_institute_id', SENTINELS));
            }
            if ($fieldIds && $has($t, 'field_id')) {
                $step($t . '(by field)', DB::table($t)->whereIn('field_id', $fieldIds));
            }
        }
    }
    if ($fieldIds && Schema::hasTable('tblfields_data')) {
        $step('tblfields_data', DB::table('tblfields_data')->whereIn('field_id', $fieldIds));
    }
    if ($fieldIds) {
        $step('tblcustom_fields', DB::table('tblcustom_fields')->whereIn('id', $fieldIds));
    }

    // platform owner, group admin and delegate rows of the sentinel people
    if ($userIds) {
        foreach (['platform_owners' => 'user_id', 'group_admins' => 'user_id'] as $t => $c) {
            if ($has($t, $c)) {
                $step($t, DB::table($t)->whereIn($c, $userIds));
            }
        }
    }
    if (Schema::hasTable('group_delegates')) {
        $step('group_delegates', DB::table('group_delegates')->where(fn ($q) => $q->whereIn('child_sub_institute_id', SENTINELS)->orWhereIn('parent_sub_institute_id', SENTINELS)));
    }
    if ($userIds) {
        $step('personal_access_tokens', DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluserModel')->whereIn('tokenable_id', $userIds));
    }
    if ($profileIds) {
        $step('tblgroupwise_rights_g2g', DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profileIds));
    }

    // every other table that carries an organisation column: only the sentinel ids (skipping the tables handled explicitly below)
    $skip = ['tbluser', 'tbluserprofilemaster', 'academic_year', 'school_setup', 'tblgroupwise_rights_g2g', 'personal_access_tokens'];
    $tables = DB::select("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'sub_institute_id'");
    foreach ($tables as $row) {
        $t = $row->t;
        if (in_array($t, $skip, true) || str_starts_with($t, 'view_') || ! Schema::hasTable($t)) {
            continue;
        }
        $isView = DB::selectOne("SELECT TABLE_TYPE AS k FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?", [$t]);
        if (! $isView || $isView->k !== 'BASE TABLE') {
            continue;
        }
        $n = DB::table($t)->whereIn('sub_institute_id', SENTINELS)->count();
        if ($n > 0) {
            $step($t, DB::table($t)->whereIn('sub_institute_id', SENTINELS));
        }
    }

    $step('tbluser', DB::table('tbluser')->whereIn('sub_institute_id', SENTINELS));
    $step('tbluserprofilemaster', DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', SENTINELS));
    $step('academic_year', DB::table('academic_year')->whereIn('sub_institute_id', SENTINELS));
    $step('school_setup', DB::table('school_setup')->whereIn('id', SENTINELS));
});

$report = ['deleted' => array_filter($deleted), 'left_behind' => [], 'count_differences_vs_before_seeding' => []];

foreach (['tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id', 'academic_year' => 'sub_institute_id', 'school_setup' => 'id', 'tblcustom_fields' => 'sub_institute_id'] as $table => $column) {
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
