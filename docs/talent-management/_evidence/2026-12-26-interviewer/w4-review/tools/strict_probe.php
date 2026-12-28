<?php
/**
 * Lead's check (28 Dec 2026): does the APP's own connection (config/database.php `strict => false`) refuse NULL in a NOT NULL column, or coerce it? Local clone only; one insert inside a transaction that is ROLLED BACK.
 * usage: php strict_probe.php   (cwd = the scratch back-end tree, env of smoke_env.sh)
 */
$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (DB::connection()->getDatabaseName() !== 'hp_erp_e2e' || (string) config('database.connections.' . config('database.default') . '.port') !== '3307') {
    fwrite(STDERR, "NOT the local clone: stopping\n");
    exit(2);
}

echo 'connection: ' . config('database.default') . ', strict=' . var_export(config('database.connections.' . config('database.default') . '.strict'), true) . "\n";
echo 'session sql_mode of the app connection: ' . DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m . "\n";

DB::beginTransaction();

try {
    $id = DB::table('talent_job_applications')->insertGetId([
        'job_id' => 382, 'first_name' => 'Zzstrict', 'last_name' => 'Probe', 'email' => 'zz-strict@example.invalid', 'sub_institute_id' => 6, 'status' => 'Rejected', 'created_at' => now(), 'updated_at' => now(),
    ]);

    try {
        $changed = DB::table('talent_job_applications')->where('id', $id)->update(['last_name' => null, 'email' => null]);
        $row = DB::table('talent_job_applications')->where('id', $id)->first(['last_name', 'email']);
        echo "UPDATE ... SET last_name = NULL, email = NULL through the app connection: no error ($changed row); stored " . json_encode($row) . "\n";
    } catch (\Throwable $e) {
        echo 'UPDATE through the app connection FAILED: ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 140) . "\n";
    }
} finally {
    DB::rollBack();
}

echo 'rows left behind: ' . DB::table('talent_job_applications')->where('email', 'zz-strict@example.invalid')->count() . "\n";
