<?php
// Track C. READ-ONLY: columns of the named tables from information_schema on the chosen connection (default mysql), one line per table.
// Usage: php c_cols.php [--conn=mysql] table1 table2 ...   (a column list is name or name:type for status/state-like columns)
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$conn = 'mysql'; $tables = [];
foreach (array_slice($argv, 1) as $a) { if (str_starts_with($a, '--conn=')) $conn = substr($a, 7); else $tables[] = $a; }
foreach ($tables as $t) {
  $cols = Illuminate\Support\Facades\DB::connection($conn)->select("select COLUMN_NAME c, COLUMN_TYPE t from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? order by ORDINAL_POSITION", [$t]);
  if (!$cols) { echo "== $t : TABLE DOES NOT EXIST\n"; continue; }
  $out = [];
  foreach ($cols as $c) $out[] = in_array($c->c, ['status','state','type','kind'], true) ? "{$c->c}:{$c->t}" : $c->c;
  echo "== $t\n   " . implode(', ', $out) . "\n";
}
