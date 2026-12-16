<?php
/**
 * BEFORE-IMAGE of what `process:migrate-legacy` will write on LIVE for one organisation (DB-RULES "Before live: dump any table a data update will write to").
 *
 *   php live_before_image.php --tenant=6 [--out=path.json]    (default: D:/dev/pb-live-images/, outside the repository)
 *
 * READ ONLY: the live session is opened with `SET SESSION TRANSACTION READ ONLY` and only SELECTs run. It dumps, for the one organisation, every row of the tables the
 * migration reads or writes (the old Add process tables, the Department process tables, the links) and the tasks they point at, as JSON, plus the row counts. After the
 * migration the same script is run again and the two images are compared: the old tables and the tasks must be IDENTICAL; the Department process tables must hold the
 * before-image's rows unchanged PLUS the new ones. The id of nothing is guessed: it only counts and copies.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    }
}
$tenant = (int) ($opts['tenant'] ?? 0);
if ($tenant < 1) {
    fwrite(STDERR, "usage: php live_before_image.php --tenant=<organisation id> [--out=file.json]\n");
    exit(2);
}
if (config('database.default') === 'live') {
    fwrite(STDERR, "refusing: run this with the normal default connection; it addresses live by name\n");
    exit(2);
}

$live = DB::connection('live');
$live->statement('SET SESSION TRANSACTION READ ONLY');
$host = (string) config('database.connections.live.host');

$has = fn (string $table): bool => (bool) $live->selectOne('SELECT 1 AS x FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
$columns = fn (string $table): array => array_map(fn ($c) => $c->Field, $live->select("SHOW COLUMNS FROM `$table`"));
$rows = fn (string $table, string $where, array $bind = []): array => array_map(fn ($r) => (array) $r, $live->select("SELECT * FROM `$table` WHERE $where ORDER BY id", $bind));

$image = ['host' => $host, 'tenant' => $tenant, 'taken_at' => date('c'), 'tables' => [], 'counts' => []];

// tables keyed by the organisation column
foreach (['g2g_process', 'g2g_process_task', 'department_processes', 'department_process_steps', 'department_process_edges', 'department_process_versions', 'department_process_runs',
          'department_process_run_steps', 'department_process_run_events', 'task_links', 'task_management_idempotency_keys', 'process_groups'] as $table) {
    if (! $has($table)) {
        $image['tables'][$table] = null;   // not there yet (a table the migrations make) is itself a fact
        $image['counts'][$table] = null;
        continue;
    }
    if (! in_array('sub_institute_id', $columns($table), true)) {
        $image['tables'][$table] = 'no organisation column: not copied';
        continue;
    }
    $image['tables'][$table] = $rows($table, 'sub_institute_id = ?', [$tenant]);
    $image['counts'][$table] = count($image['tables'][$table]);
}

// the tasks those tables point at
$taskIds = [];
foreach (['g2g_process_task' => 'task_id', 'department_process_run_steps' => 'task_id', 'task_links' => 'task_id'] as $table => $column) {
    foreach ((array) ($image['tables'][$table] ?? []) as $row) {
        if (! empty($row[$column])) {
            $taskIds[(int) $row[$column]] = true;
        }
    }
}
$idem = (array) ($image['tables']['task_management_idempotency_keys'] ?? []);
foreach ($idem as $row) {
    if (! empty($row['task_id']) && str_starts_with((string) $row['idempotency_key'], 'process-')) {
        $taskIds[(int) $row['task_id']] = true;
    }
}
$image['tables']['task (the tasks the process tables point at)'] = $taskIds === [] ? [] : array_map(fn ($r) => (array) $r, $live->select('SELECT * FROM `task` WHERE id IN (' . implode(',', array_keys($taskIds)) . ') ORDER BY id'));
$image['counts']['task (the tasks the process tables point at)'] = count($image['tables']['task (the tasks the process tables point at)']);

// OUTSIDE the repository by default: the image holds the organisation's real rows (process texts, task titles, who made what), which are not evidence to commit. Only the counts below go in the evidence.
$out = $opts['out'] ?? ('D:/dev/pb-live-images/live-before-image-tenant' . $tenant . '-' . date('Ymd-His') . '.json');
if (! is_dir(dirname($out))) {
    mkdir(dirname($out), 0775, true);
}
file_put_contents($out, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo json_encode(['host' => $host, 'tenant' => $tenant, 'counts' => $image['counts'], 'written' => $out], JSON_PRETTY_PRINT), "\n";
