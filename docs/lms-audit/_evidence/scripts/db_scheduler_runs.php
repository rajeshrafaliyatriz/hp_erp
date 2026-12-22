<?php
// READ-ONLY: what does the scheduler's own run ledger say? (g2g_platform_task_runs, one row per scheduled run)
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (['live', 'mysql'] as $c) {
    $db = DB::connection($c);
    echo "\n== $c\n";
    $cols = array_map(fn($x) => $x->Field, $db->select("SHOW COLUMNS FROM g2g_platform_task_runs"));
    echo "columns: " . implode(', ', $cols) . "\n";
    $n = $db->selectOne("SELECT COUNT(*) n, MIN(started_at) a, MAX(started_at) b FROM g2g_platform_task_runs");
    echo "rows={$n->n} first={$n->a} last={$n->b}\n";
    $rows = $db->select("SELECT task_key, COUNT(*) runs, MAX(started_at) last_start, SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(status,'?') ORDER BY started_at DESC), ',', 1) last_status, MAX(host) host FROM g2g_platform_task_runs GROUP BY task_key ORDER BY last_start DESC LIMIT 30");
    foreach ($rows as $r) echo sprintf("  %-34s runs=%-6s last=%s status=%s host=%s\n", $r->task_key, $r->runs, $r->last_start, $r->last_status, $r->host);
}
