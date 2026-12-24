<?php
/*
 * STEP 2 of "does the new SQL run on the live MariaDB 10.1?" (23 Dec 2026): replay the SELECT statements recorded by sql_capture_for_live_check.php on one database host,
 * inside a READ ONLY transaction, and say for each whether the server accepts it.
 *
 *   php Docs/talent-management/_evidence/e2e/replay_on_live_readonly.php <sql_capture.json> <mysql|live>        (NO e2e env: this must use the repository's own .env)
 *
 * READ ONLY by construction: a statement is run only if it begins with SELECT, the session is put in a READ ONLY transaction first (the server itself refuses a write), and
 * every statement has a time limit (SET max_statement_time) so a heavy one cannot hurt a shared host. It prints counts and error codes only: never a row, never a value.
 * Error 1064 is a SYNTAX error: the new code does not run on this server's SQL dialect. 1146 / 1054 mean this host lacks a table or a column (the code is fine, the host
 * has not been migrated). Anything else is shown as it came.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

[$file, $name] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!is_file($file) || !in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php replay_on_live_readonly.php <sql_capture.json> <mysql|live>\n");
    exit(2);
}
$cfg = config("database.connections.$name");
if ($name === 'mysql' && in_array($cfg['host'], ['127.0.0.1', 'localhost'], true)) {
    echo "(note: 'mysql' is the local clone in this shell: source nothing from e2e_env.sh for dev)\n";
}
echo "host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";

$db = DB::connection($name);
echo 'server ' . $db->selectOne('select version() as v')->v . "\n";

$statements = json_decode(file_get_contents($file), true);
$db->statement('SET SESSION max_statement_time = 20');
$db->unprepared('START TRANSACTION READ ONLY');

$ok = 0;
$syntax = [];
$missing = [];
$other = [];
$slowest = ['ms' => 0, 'from' => ''];

foreach ($statements as $i => $item) {
    $sql = $item['sql'];
    if (stripos(ltrim($sql), 'select') !== 0) {
        continue;
    }
    $started = microtime(true);
    try {
        $db->select($sql, $item['bindings']);
        $ok++;
        $ms = (int) round((microtime(true) - $started) * 1000);
        if ($ms > $slowest['ms']) {
            $slowest = ['ms' => $ms, 'from' => $item['from']];
        }
    } catch (Throwable $e) {
        $code = $e instanceof Illuminate\Database\QueryException ? (int) ($e->errorInfo[1] ?? 0) : 0;
        $message = preg_replace('~\s+~', ' ', substr($e->getMessage(), 0, 170));
        $row = ['i' => $i, 'from' => $item['from'], 'code' => $code, 'message' => $message, 'sql' => substr(preg_replace('~\s+~', ' ', $sql), 0, 200)];
        if ($code === 1064) {
            $syntax[] = $row;
        } elseif (in_array($code, [1146, 1054], true)) {
            $missing[] = $row;
        } else {
            $other[] = $row;
        }
    }
}
$db->unprepared('ROLLBACK');

$total = count($statements);
echo "statements: $total | accepted: $ok | SYNTAX errors (1064): " . count($syntax) . ' | missing table/column (1146/1054): ' . count($missing) . ' | other: ' . count($other) . "\n";
echo "slowest accepted statement: {$slowest['ms']} ms ({$slowest['from']})\n";
foreach (['SYNTAX' => $syntax, 'MISSING' => $missing, 'OTHER' => $other] as $label => $rows) {
    foreach (array_slice($rows, 0, 8) as $row) {
        echo "  [$label] {$row['code']} from {$row['from']}: {$row['message']}\n      sql: {$row['sql']}\n";
    }
}
