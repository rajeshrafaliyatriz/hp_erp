<?php
/**
 * The owner's word of 15 Dec 2026 ("kadi nakh table"): the three dead Talent workflow tables are removed. A DROP cannot be undone by SQL, so before it this saves everything
 * the tables hold (structure and every row) and can put them back exactly.
 *
 *   php talent_workflow_tables.php <mysql|live> check                  READ-ONLY: the tables, their row counts, and everything that could depend on them (keys, views, triggers)
 *   php talent_workflow_tables.php <mysql|live> image                  writes the before-image (CREATE statements and all rows, with a checksum) to a JSON file; changes nothing
 *   php talent_workflow_tables.php <mysql|live> restore <image.json>   recreates a missing table from the image and puts its rows back with their ids; refuses to touch a table that exists
 *   php talent_workflow_tables.php <mysql|live> verify <image.json>    READ-ONLY: do the tables hold exactly what the image holds? (checksum per table)
 *   php talent_workflow_tables.php <mysql|live> probe <image.json>     rehearses the drop on SCRATCH copies (zz_probe_*) made from the image: create, fill, drop, prove none is left
 *
 * The tables: talent_workflows, talent_workflow_stages, talent_workflow_approvers. Nothing writes them (AdminWorkflowController's own note, F-64: "eight rows, no writer"):
 * the only thing that ever filled them was TalentWorkflowsSeeder, which nothing calls.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const TABLES = ['talent_workflows', 'talent_workflow_stages', 'talent_workflow_approvers'];   // parent first; restore in this order, drop in the reverse

$conn = $argv[1] ?? '';
$mode = $argv[2] ?? 'check';
if (! in_array($conn, ['mysql', 'live'], true) || ! in_array($mode, ['check', 'image', 'restore', 'verify', 'probe'], true)) {
    fwrite(STDERR, "usage: php talent_workflow_tables.php <mysql|live> <check|image|restore <image.json>|verify <image.json>>\n");
    exit(1);
}
$db = DB::connection($conn);
$host = config("database.connections.$conn.host");
echo "== $conn ($host) mode=$mode " . gmdate('Y-m-d H:i:s') . " UTC\n";

$exists = fn (string $t) => $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n > 0;
$rowsOf = fn (string $t) => $exists($t) ? array_map(fn ($r) => (array) $r, $db->table($t)->orderBy('id')->get()->all()) : [];
$checksum = fn (array $rows) => md5(json_encode($rows, JSON_UNESCAPED_UNICODE));

if ($mode === 'check') {
    $in = "'" . implode("','", TABLES) . "'";
    foreach (TABLES as $t) {
        echo sprintf("  %-28s exists=%s rows=%d engine=%s\n", $t, $exists($t) ? 'yes' : 'no', $exists($t) ? $db->table($t)->count() : 0,
            $exists($t) ? ($db->selectOne('SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->e ?? '?') : '-');
    }
    $fk = $db->select("SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND (REFERENCED_TABLE_NAME IN ($in) OR (TABLE_NAME IN ($in) AND REFERENCED_TABLE_NAME IS NOT NULL))");
    echo '  foreign keys from or to these tables: ' . count($fk) . ($fk ? ' ' . json_encode($fk) : '') . "\n";
    $views = $db->select('SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND (VIEW_DEFINITION LIKE ? OR VIEW_DEFINITION LIKE ? OR VIEW_DEFINITION LIKE ?)', ['%talent_workflows%', '%talent_workflow_stages%', '%talent_workflow_approvers%']);
    echo '  views that mention them: ' . count($views) . ($views ? ' ' . json_encode($views) : '') . "\n";
    $triggers = $db->select("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND (EVENT_OBJECT_TABLE IN ($in) OR ACTION_STATEMENT LIKE '%talent_workflow%')");
    echo '  triggers on or mentioning them: ' . count($triggers) . ($triggers ? ' ' . json_encode($triggers) : '') . "\n";
    $recorded = $db->table('migrations')->where('migration', 'like', '%talent_workflows%')->pluck('migration')->all();
    echo '  migrations table: ' . json_encode($recorded) . "\n";
    exit(0);
}

if ($mode === 'image') {
    $image = ['connection' => $conn, 'host' => $host, 'taken_at_utc' => gmdate('c'), 'tables' => []];
    foreach (TABLES as $t) {
        if (! $exists($t)) {
            echo "  $t does not exist here: nothing to save\n";
            continue;
        }
        $create = (array) $db->selectOne("SHOW CREATE TABLE `$t`");
        $rows = $rowsOf($t);
        $image['tables'][$t] = ['create' => $create['Create Table'] ?? null, 'rows' => $rows, 'checksum' => $checksum($rows)];
        echo sprintf("  %-28s %d rows, checksum %s\n", $t, count($rows), $image['tables'][$t]['checksum']);
    }
    $file = __DIR__ . "/talent_workflow_tables_image_{$conn}_" . gmdate('Ymd_His') . '.json';
    file_put_contents($file, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo "image written: $file\n";
    exit(0);
}

$file = $argv[3] ?? '';
if (! is_file($file)) {
    fwrite(STDERR, "this mode needs the image file\n");
    exit(1);
}
$image = json_decode(file_get_contents($file), true);
if (($image['connection'] ?? '') !== $conn) {
    echo "STOP: this image was taken on {$image['connection']}, not on $conn\n";
    exit(5);
}

if ($mode === 'probe') {
    $left = 0;
    foreach (TABLES as $t) {
        if (! isset($image['tables'][$t])) {
            continue;
        }
        $scratch = 'zz_probe_' . $t;
        $db->statement("DROP TABLE IF EXISTS `$scratch`");
        $db->statement(str_replace("CREATE TABLE `$t`", "CREATE TABLE `$scratch`", $image['tables'][$t]['create']));
        foreach (array_chunk($image['tables'][$t]['rows'], 100) as $chunk) {
            $db->table($scratch)->insert($chunk);
        }
        $count = $db->table($scratch)->count();
        $db->statement("DROP TABLE `$scratch`");
        $gone = ! $exists($scratch);
        $left += $gone ? 0 : 1;
        echo sprintf("  %-28s scratch copy: %d rows in, dropped, %s
", $t, $count, $gone ? 'gone' : 'STILL THERE');
    }
    exit($left === 0 ? 0 : 7);
}

if ($mode === 'restore') {
    foreach (TABLES as $t) {
        if (! isset($image['tables'][$t])) {
            continue;
        }
        if ($exists($t)) {
            echo "  $t exists: left alone (restore never touches a table that is there)\n";
            continue;
        }
        $db->statement($image['tables'][$t]['create']);
        foreach (array_chunk($image['tables'][$t]['rows'], 100) as $chunk) {
            $db->table($t)->insert($chunk);
        }
        echo sprintf("  %-28s recreated with %d rows\n", $t, count($image['tables'][$t]['rows']));
    }
}

// verify (and the read-back after a restore)
$bad = 0;
foreach (TABLES as $t) {
    if (! isset($image['tables'][$t])) {
        continue;
    }
    $now = $exists($t) ? $checksum($rowsOf($t)) : 'missing';
    $same = $now === $image['tables'][$t]['checksum'];
    $bad += $same ? 0 : 1;
    echo sprintf("  %-28s %s (image %s, now %s)\n", $t, $same ? 'IDENTICAL' : 'DIFFERENT', $image['tables'][$t]['checksum'], $now);
}
exit($bad === 0 ? 0 : 6);
