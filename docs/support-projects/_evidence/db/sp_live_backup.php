<?php
/**
 * Read-only before-image for the Support Projects live rollout.
 * Writes outside the repository so customer rows never enter git evidence.
 *
 *   php sp_live_backup.php D:/dev/sp-live-backup-20261216
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$dir = $argv[1] ?? '';
if ($dir === '' || str_contains(strtolower($dir), 'hp_erp')) {
    fwrite(STDERR, "usage: php sp_live_backup.php <outside-repo-directory>\n");
    exit(2);
}

$db = DB::connection('live');
$table = 'task_management_projects';
$row = $db->selectOne("SHOW CREATE TABLE `{$table}`");
$create = (array) $row;
$rows = $db->table($table)->orderBy('id')->get()->map(fn ($item) => (array) $item)->all();

if (! is_dir($dir) && ! mkdir($dir, 0777, true) && ! is_dir($dir)) {
    throw new RuntimeException("could not create backup directory");
}

$files = [
    'SHOW-CREATE-task_management_projects.txt' => implode("\n", $create) . "\n",
    'task_management_projects.json' => json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
    'MANIFEST.txt' => json_encode([
        'connection' => 'live',
        'table' => $table,
        'rows' => count($rows),
        'sha256_rows' => hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        'created_at' => now()->toIso8601String(),
    ], JSON_PRETTY_PRINT) . "\n",
];

foreach ($files as $name => $contents) {
    file_put_contents(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name, $contents);
}

echo json_encode(['table' => $table, 'rows' => count($rows), 'directory' => $dir]) . "\n";
