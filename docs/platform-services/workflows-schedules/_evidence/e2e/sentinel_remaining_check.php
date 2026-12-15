<?php
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\{DB,Schema};
$ids = [99201, 99202];
$found = []; $checked = 0;
foreach (DB::select('SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = "sub_institute_id"') as $t) {
    $name = $t->TABLE_NAME; $checked++;
    try { $n = DB::table($name)->whereIn('sub_institute_id', $ids)->count(); } catch (Throwable $e) { continue; }
    if ($n > 0) { $found[$name] = $n; }
}
echo 'db=', DB::connection()->getDatabaseName(), ' host=', config('database.connections.' . config('database.default') . '.host'), "\n";
echo "tables with a sub_institute_id column checked: $checked\n";
echo 'rows still belonging to 99201/99202: ', json_encode($found), "\n";
echo 'tokens of users 777..786: ', DB::table('personal_access_tokens')->where('tokenable_type', 'like', '%tbluserModel')->whereBetween('tokenable_id', [777, 786])->count(), "\n";
echo 'automations (all orgs) now: ', DB::table('g2g_automation')->count(), ", runs: ", DB::table('g2g_automation_run')->count(), ", heartbeat rows: ", DB::table('g2g_automation_heartbeat')->count(), "\n";
