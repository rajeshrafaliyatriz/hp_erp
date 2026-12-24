<?php
// Track C. READ-ONLY. For table.column pairs: rows (not soft-deleted), rows with a non-null column, rows whose value is a real tbluser id of the SAME tenant. Proves a per-user column really holds user ids.
// Usage: php c_usercol_check.php table.column[:softdeletecolumn|none] ...   (tenant column is sub_institute_id)
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
foreach (array_slice($argv, 1) as $spec) {
  [$tc, $soft] = array_pad(explode(':', $spec, 2), 2, 'deleted_at');
  [$t, $c] = explode('.', $tc);
  $q = DB::table($t); if ($soft !== 'none') $q->whereNull($soft);
  $rows = (clone $q)->count();
  $nn = (clone $q)->whereNotNull($c)->count();
  $real = (clone $q)->whereExists(fn($s) => $s->select(DB::raw(1))->from('tbluser')->whereColumn('tbluser.id', "$t.$c")->whereColumn('tbluser.sub_institute_id', "$t.sub_institute_id"))->count();
  $tenants = (clone $q)->distinct()->count('sub_institute_id');
  printf("%-52s rows=%-6d nonnull=%-6d is_user_of_same_tenant=%-6d tenants=%d\n", "$t.$c", $rows, $nn, $real, $tenants);
}
