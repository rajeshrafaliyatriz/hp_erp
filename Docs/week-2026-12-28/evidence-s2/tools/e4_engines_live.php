<?php
/** S2 / E: SELECT-only. The storage engine of the four tables the two doors lock and write on the host the environment points at (the live host is allowed: nothing is locked, nothing is written). */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::statement('SET SESSION TRANSACTION READ ONLY');
echo 'host ' . config('database.connections.mysql.host') . ', ' . DB::selectOne('select version() as v')->v . "\n";
foreach (DB::select("SELECT TABLE_NAME AS t, ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('talent_offboarding_cases', 'tbluser', 'personal_access_tokens', 'g2g_event') ORDER BY TABLE_NAME") as $row) {
    echo '- ' . $row->t . ': ' . $row->e . "\n";
}
