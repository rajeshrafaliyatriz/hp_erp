<?php
// READ-ONLY: is event reaction (scheduler-driven) alive on each host? Uses g2g_event_delivery and g2g_event freshness.
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (['live', 'mysql'] as $c) {
    $db = DB::connection($c);
    $cols = array_map(fn($x) => $x->Field . ':' . $x->Type, $db->select("SHOW COLUMNS FROM g2g_event_delivery"));
    echo "\n== $c g2g_event_delivery cols: " . implode(', ', $cols) . "\n";
    $tsCols = array_values(array_filter(array_map(fn($x) => $x->Field, $db->select("SHOW COLUMNS FROM g2g_event_delivery")), fn($f) => preg_match('/(_at|time)$/', $f)));
    $sel = implode(', ', array_map(fn($f) => "MAX(`$f`) AS `$f`", $tsCols));
    echo json_encode($db->selectOne("SELECT COUNT(*) n, $sel FROM g2g_event_delivery")) . "\n";
    $statusCol = in_array('status', array_map(fn($x) => $x->Field, $db->select("SHOW COLUMNS FROM g2g_event_delivery"))) ? 'status' : null;
    if ($statusCol) echo "by status: " . json_encode($db->select("SELECT status, COUNT(*) n FROM g2g_event_delivery GROUP BY status")) . "\n";
    echo "newest events: " . json_encode($db->select("SELECT type, occurred_at FROM g2g_event ORDER BY id DESC LIMIT 5")) . "\n";
}
