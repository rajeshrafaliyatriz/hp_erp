<?php
/**
 * BEFORE-IMAGE of the tables the Field Settings migrations touch, 15 Dec 2026 (DB-RULES.md: "a before-image").
 *
 *   php Docs/platform-services/field-settings/_evidence/db/fs_db_backup.php <connection> <output-folder-OUTSIDE-the-repo>
 *
 * READ-ONLY (the session is made read-only first). One JSON file per table, every row, every column. The answers table can hold personal
 * data, so the folder must be outside the repo (the script refuses a folder inside it) and nothing it holds is ever printed: the screen
 * shows only file names, row counts and a SHA-256 per file. To undo a migration the migration's own `down()` is used; this image is the
 * second line (and the proof of what was there).
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$dir = rtrim($argv[2] ?? '', '\\/');
$repo = realpath(__DIR__ . '/../../../../../');
if ($dir === '') {
    fwrite(STDERR, "usage: php fs_db_backup.php <connection> <output-folder outside the repo>\n");
    exit(2);
}
if (! is_dir($dir) && ! mkdir($dir, 0777, true)) {
    fwrite(STDERR, "cannot create $dir\n");
    exit(2);
}
$real = realpath($dir);
if ($real === false || str_starts_with(strtolower($real), strtolower((string) $repo))) {
    fwrite(STDERR, "refusing: the folder must be outside the repo ($repo)\n");
    exit(2);
}

$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');
$stamp = date('Ymd');
$manifest = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'taken_at' => date('c'), 'files' => []];

foreach (['tblcustom_fields', 'tblfields_data', 'g2g_custom_field_values', 'tblmenumaster_g2g', 'tblgroupwise_rights_g2g'] as $table) {
    $exists = (int) $db->selectOne('SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->n > 0;
    if (! $exists) {
        $manifest['files'][$table] = 'table does not exist';
        continue;
    }
    $file = $real . DIRECTORY_SEPARATOR . "{$conn}-{$table}-{$stamp}.jsonl";
    $h = fopen($file, 'wb');
    $n = 0;
    foreach ($db->table($table)->orderBy('id')->cursor() as $row) {
        fwrite($h, json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        $n++;
    }
    fclose($h);
    $manifest['files'][$table] = ['file' => basename($file), 'rows' => $n, 'sha256' => hash_file('sha256', $file)];
    printf("  %-26s %6d rows  %s  %s\n", $table, $n, substr($manifest['files'][$table]['sha256'], 0, 16), basename($file));
}

file_put_contents($real . DIRECTORY_SEPARATOR . "{$conn}-MANIFEST-{$stamp}.json", json_encode($manifest, JSON_PRETTY_PRINT));
echo "  folder: {$real}\n";
