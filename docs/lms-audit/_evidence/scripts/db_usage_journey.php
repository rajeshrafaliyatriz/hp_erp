<?php
// READ-ONLY: what does tbl_user_journey_logs hold, and does it record LMS menu visits?
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (['live', 'mysql'] as $c) {
    $t = 'tbl_user_journey_logs';
    try {
        $cols = array_map(fn($x) => $x->Field . ':' . $x->Type, DB::connection($c)->select("SHOW COLUMNS FROM `$t`"));
        $n = DB::connection($c)->selectOne("SELECT COUNT(*) n FROM `$t`");
        echo "== $c $t rows=$n->n\n   cols: " . implode(', ', $cols) . "\n";
    } catch (Throwable $e) { echo "== $c ERR " . substr($e->getMessage(), 0, 150) . "\n"; }
}
