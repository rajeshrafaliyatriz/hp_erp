<?php
/*
 * READ ONLY. The state of g2g_notification_template on one database host, before the migration 2027_01_27_100000_add_talent_hire_and_review_notification_templates.php is applied:
 * the columns the migration writes, the index that makes (event_type, channel, locale) unique, and whether any of the three event types already has a row.
 *   php template_state.php <mysql|live>        (the connection names of config/database.php: mysql = dev 202.47.117.220, live = 128.199.17.97)
 * Only SHOW and SELECT. Prints no personal data and never a password. Run it in a shell WITHOUT the local-clone environment (read the printed host line).
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php template_state.php <mysql|live>\n");
    exit(2);
}

$cfg = config("database.connections.$name");
echo "connection $name -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";

$db = DB::connection($name);
echo 'server: ' . $db->selectOne('select version() as v')->v . "\n";

$columns = $db->select('SHOW COLUMNS FROM `g2g_notification_template`');
echo "columns of g2g_notification_template:\n";
foreach ($columns as $column) {
    echo '  ' . $column->Field . ' | ' . $column->Type . ' | null=' . $column->Null . ' | key=' . $column->Key . ' | default=' . ($column->Default ?? 'NULL') . "\n";
}

$needed = ['event_type', 'channel', 'locale', 'subject', 'body', 'action_path', 'is_active', 'created_at', 'updated_at'];
$have = array_map(fn ($c) => $c->Field, $columns);
echo 'columns the migration writes that are MISSING: ' . (array_diff($needed, $have) === [] ? 'none' : implode(', ', array_diff($needed, $have))) . "\n";

echo "indexes:\n";
foreach ($db->select('SHOW INDEX FROM `g2g_notification_template`') as $index) {
    echo '  ' . $index->Key_name . ' | column ' . $index->Column_name . ' | non_unique=' . $index->Non_unique . "\n";
}

$events = ['employee.hired', 'performance.self_review_sent', 'performance.self_review_passed_on'];
$rows = $db->table('g2g_notification_template')->whereIn('event_type', $events)->get(['event_type', 'channel', 'locale', 'is_active']);
echo 'rows for the three events already there: ' . $rows->count() . "\n";
foreach ($rows as $row) {
    echo '  ' . $row->event_type . ' | ' . $row->channel . ' | ' . $row->locale . ' | active=' . $row->is_active . "\n";
}
echo 'rows in the table: ' . $db->table('g2g_notification_template')->count() . "\n";
