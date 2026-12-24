<?php
// Track C read-only query runner. Usage: php c_q.php "<SQL>"  (SELECT / SHOW / DESCRIBE only)
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$sql = $argv[1] ?? '';
if (!preg_match('/^\s*(select|show|describe|explain)\b/i', $sql)) { fwrite(STDERR, "read-only runner: refused\n"); exit(2); }
$conn = $argv[2] ?? 'mysql';
$rows = Illuminate\Support\Facades\DB::connection($conn)->select($sql);
foreach ($rows as $r) { echo json_encode((array)$r, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), "\n"; }
echo "-- ", count($rows), " rows\n";
