<?php
/**
 * Removes EVERYTHING the Process Builder end-to-end pass wrote for its two sentinel organisations (99401, 99402) on the DEV database, and nothing else.
 *
 *   php docs/platform-services/process-builder/_evidence/e2e/sentinel_cleanup.php [--dry-run]
 *
 * Order: Sanctum tokens of the sentinel people; rights of the sentinel profiles; then every row of every table that has a `sub_institute_id` column and carries one of the two
 * sentinel ids (processes, runs, tasks, links, notifications, events, groups, departments, ...); then the people, the profiles, `school_setup`. The sentinel ids are unique to this
 * pass (the other sessions use 99001/2, 99201/2, 99301/2, 99351/2), so a sweep by that id cannot touch anyone else's rows. Prints the number of rows removed per table.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const ORGS = [99401, 99402];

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

if ($users !== [] && Schema::hasTable('personal_access_tokens')) {
    $delete('personal_access_tokens', DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluser%')->whereIn('tokenable_id', $users));
}
if ($profiles !== []) {
    $delete('tblgroupwise_rights_g2g (profiles)', DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profiles));
}

$skip = ['tbluser', 'tbluserprofilemaster', 'school_setup', 'personal_access_tokens'];
$tables = DB::select("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'sub_institute_id'");
foreach ($tables as $row) {
    $table = $row->t;
    if (in_array($table, $skip, true) || str_starts_with($table, 'zz_')) {
        continue;
    }
    try {
        $delete($table, DB::table($table)->whereIn('sub_institute_id', ORGS));
    } catch (Throwable $e) {
        fwrite(STDERR, "skipped $table: " . substr($e->getMessage(), 0, 120) . "\n");
    }
}
$delete('tbluser', DB::table('tbluser')->whereIn('sub_institute_id', ORGS));
$delete('tbluserprofilemaster', DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', ORGS));
$delete('school_setup', DB::table('school_setup')->whereIn('id', ORGS));

echo json_encode(['dry_run' => $dry, 'removed' => $removed], JSON_PRETTY_PRINT) . "\n";
