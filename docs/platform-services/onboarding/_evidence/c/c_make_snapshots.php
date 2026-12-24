<?php
// Track C. READ-ONLY on the database. Writes the two committed snapshots the catalogue integrity test checks against:
//   schema-snapshot.json : every table any step's proof reads, with ALL its columns and their types, from information_schema on the default (dev) connection
//   links-snapshot.json  : every non-deleted tblmenumaster_g2g row (id, parent_id, name, access_link, status, sub_institute_id) on the same connection
// Re-run it (php Docs/platform-services/onboarding/_evidence/c/c_make_snapshots.php) whenever a journey file changes, then re-run the test.
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use Illuminate\Support\Facades\DB;

$conn = DB::connection();
$meta = ['host' => (string) $conn->getConfig('host'), 'database' => $conn->getDatabaseName(), 'version' => $conn->selectOne('select version() v')->v, 'generated_at' => gmdate('c')];

$tables = [];
foreach (CatalogueRegistry::default()->steps() as $step) { foreach ($step->proof->describe() as $t => $cols) { $tables[$t] = true; } }
ksort($tables);
$schema = [];
foreach (array_keys($tables) as $t) {
  $rows = $conn->select('select COLUMN_NAME c, COLUMN_TYPE t from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? order by ORDINAL_POSITION', [$t]);
  $schema[$t] = []; foreach ($rows as $r) { $schema[$t][$r->c] = $r->t; }
}
file_put_contents(__DIR__ . '/schema-snapshot.json', json_encode(['_meta' => $meta, 'tables' => $schema], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

$menu = $conn->table('tblmenumaster_g2g')->whereNull('deleted_at')->orderBy('id')->get(['id', 'parent_id', 'menu_name', 'access_link', 'status', 'sub_institute_id'])
  ->map(fn ($r) => ['id' => (int) $r->id, 'parent_id' => (int) $r->parent_id, 'name' => $r->menu_name, 'link' => $r->access_link, 'status' => (int) $r->status, 'tenant' => $r->sub_institute_id])->all();
file_put_contents(__DIR__ . '/links-snapshot.json', json_encode(['_meta' => $meta, 'rows' => $menu], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
printf("schema-snapshot.json: %d tables; links-snapshot.json: %d rows\n", count($schema), count($menu));
