<?php
/** S2 / E: SELECT-only, counts and column names only. Does the host the environment points at hold what the access gate and the two doors read? (Run through the live wrapper for the live host.) */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::statement('SET SESSION TRANSACTION READ ONLY');
echo 'host ' . config('database.connections.mysql.host') . ', ' . DB::selectOne('select version() as v')->v . "\n";
$has = function (string $table, array $columns): array {
    $found = array_map(fn ($r) => $r->c, DB::select('SELECT COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]));

    return array_map(fn ($c) => $c . ':' . (in_array($c, $found, true) ? 'yes' : 'NO'), $columns);
};
echo 'tbluser: ' . implode(' ', $has('tbluser', ['terminated_date', 'relieving_date', 'group_home_user_id', 'joined_date', 'status', 'deleted_at', 'updated_at', 'reporting_manager_id'])) . "\n";
echo 'talent_offboarding_cases: ' . implode(' ', $has('talent_offboarding_cases', ['last_working_day', 'notice_date', 'withdrawn_at', 'access_closed_at', 'access_before'])) . "\n";
echo 'personal_access_tokens tokenable types: ' . json_encode(DB::select('SELECT tokenable_type t, COUNT(*) n FROM personal_access_tokens GROUP BY tokenable_type')) . "\n";
echo 'g2g_ms_policy_version table: ' . (DB::selectOne("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'g2g_ms_policy_version'")->c ? 'yes' : 'NO') . "\n";
echo 'migrations table has the policy-version migration: ' . (DB::table('migrations')->where('migration', '2027_01_22_100000_create_g2g_ms_policy_version_table')->exists() ? 'yes' : 'NO') . "\n";
echo 'exit cases: ' . DB::table('talent_offboarding_cases')->whereNull('deleted_at')->count() . ' live, of which last working day passed and not withdrawn: ' . DB::table('talent_offboarding_cases')->whereNull('deleted_at')->whereNotNull('last_working_day')->where('last_working_day', '<', gmdate('Y-m-d'))->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['Withdrawn', 'withdrawn', 'cancelled']))->count() . "\n";
