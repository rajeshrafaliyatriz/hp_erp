<?php
/**
 * Removes EVERYTHING the Support Projects end-to-end passes wrote for their sentinel organisations (99601-99603) on the DEV database, and nothing else.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_sentinel_cleanup.php [--dry-run]
 *
 * Order: Sanctum tokens of the sentinel people; rights of the sentinel profiles; then every row of every table that has a `sub_institute_id` column and carries a sentinel id
 * (tasks, links, audit, notifications, events, departments, ...), run in two passes so a foreign-key order problem in pass 1 is cleared in pass 2; then the projects (their members,
 * workstreams, departments and task links go with them by cascade; any that do not are removed by project id first); then the people, the profiles, `school_setup`. The sentinel ids are
 * unique to this pass (the other sessions use 99001/2, 99201/2, 99301/2, 99351/2, 99401/2, 99501-99504), so a sweep by that id cannot touch anyone else's rows.
 * Prints the number of rows removed per table and a leftover check.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 99604-99606 and 99610 belong to Track C (the group-and-branches world and the performance fixture): they have their own cleanups (sp_hier_cleanup.php, sp_perf_cleanup.php).
// This list used to include 99604, which deleted Track C's parent tenant (found 15 Dec 2026): never add a tenant here that another script owns.
const ORGS = [99601, 99602, 99603];

$dry = in_array('--dry-run', $argv, true);
if (config('database.default') === 'live') {
    fwrite(STDERR, "refusing to run on live.\n");
    exit(2);
}

$removed = [];
$delete = function (string $label, \Illuminate\Database\Query\Builder $query) use (&$removed, $dry) {
    $n = $dry ? (int) $query->count() : (int) $query->delete();
    if ($n > 0) {
        $removed[$label] = ($removed[$label] ?? 0) + $n;
    }
};

$users = DB::table('tbluser')->whereIn('sub_institute_id', ORGS)->pluck('id')->all();
$profiles = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', ORGS)->pluck('id')->all();
$projects = Schema::hasTable('task_management_projects') ? DB::table('task_management_projects')->whereIn('sub_institute_id', ORGS)->pluck('id')->all() : [];

if ($users !== [] && Schema::hasTable('personal_access_tokens')) {
    $delete('personal_access_tokens', DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $users));
}
if ($profiles !== []) {
    $delete('tblgroupwise_rights_g2g (profiles)', DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profiles));
}
// Tables that carry no tenant column of their own: tenancy comes through the project.
foreach (['task_management_project_tasks', 'task_management_project_members', 'task_management_project_departments', 'task_management_workstreams'] as $child) {
    if ($projects !== [] && Schema::hasTable($child)) {
        $delete($child, DB::table($child)->whereIn('project_id', $projects));
    }
}

$skip = ['tbluser', 'tbluserprofilemaster', 'school_setup', 'personal_access_tokens'];
$tables = DB::select("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'sub_institute_id'");
foreach ([1, 2] as $pass) {
    foreach ($tables as $row) {
        $table = $row->t;
        if (in_array($table, $skip, true) || str_starts_with($table, 'zz_')) {
            continue;
        }
        try {
            $delete($table, DB::table($table)->whereIn('sub_institute_id', ORGS));
        } catch (Throwable $e) {
            if ($pass === 2) {
                fwrite(STDERR, "skipped $table: " . substr($e->getMessage(), 0, 120) . "\n");
            }
        }
    }
}
$delete('tbluser', DB::table('tbluser')->whereIn('sub_institute_id', ORGS));
$delete('tbluserprofilemaster', DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', ORGS));
$delete('school_setup', DB::table('school_setup')->whereIn('id', ORGS));

// Deleting people, tasks and projects makes the app queue NEW rows (the graph outbox, found 15 Dec 2026) after the sweep above: one more pass clears what the deletes themselves caused.
foreach ($tables as $row) {
    if (in_array($row->t, $skip, true)) {
        continue;
    }
    try {
        $delete($row->t . ' (after)', DB::table($row->t)->whereIn('sub_institute_id', ORGS));
    } catch (Throwable $e) {
    }
}

// Leftover check: any table that still holds a sentinel id.
$left = [];
foreach ($tables as $row) {
    try {
        $n = (int) DB::table($row->t)->whereIn('sub_institute_id', ORGS)->count();
        if ($n > 0) {
            $left[$row->t] = $n;
        }
    } catch (Throwable $e) {
    }
}

echo json_encode(['dry_run' => $dry, 'removed' => $removed, 'leftover' => $left], JSON_PRETTY_PRINT) . "\n";
