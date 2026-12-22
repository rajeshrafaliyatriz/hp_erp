<?php
// READ-ONLY: events recorded since 2026-10-25 that have NO delivery row, by type. Compare with the types the reactors handle.
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (['live', 'mysql'] as $c) {
    $db = DB::connection($c);
    $rows = $db->select("SELECT e.type, COUNT(*) n, MIN(e.occurred_at) first_at, MAX(e.occurred_at) last_at, SUM(d.id IS NOT NULL) delivered FROM g2g_event e LEFT JOIN g2g_event_delivery d ON d.event_id=e.id WHERE e.occurred_at >= '2026-10-25' GROUP BY e.type ORDER BY n DESC LIMIT 40");
    echo "\n== $c events since 2026-10-25 (type, n, delivered)\n";
    foreach ($rows as $r) echo sprintf("  %-44s n=%-5s delivered=%-4s last=%s\n", $r->type, $r->n, $r->delivered, $r->last_at);
}
