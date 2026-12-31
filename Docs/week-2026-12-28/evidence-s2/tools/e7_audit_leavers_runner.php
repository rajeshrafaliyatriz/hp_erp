<?php
/**
 * S2 / E: runs the READ-ONLY `access:audit-leavers` check against the host the environment points at (through the live wrapper for the live host). The command only reads; this
 * runner prints its answer. No row is written and nothing is locked.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

DB::statement('SET SESSION TRANSACTION READ ONLY');
echo 'host ' . config('database.connections.mysql.host') . "\n";
$out = new Symfony\Component\Console\Output\BufferedOutput();
$code = Artisan::call('access:audit-leavers', ['--ids' => true], $out);
echo trim($out->fetch()) . "\nexit code " . $code . "\n";
