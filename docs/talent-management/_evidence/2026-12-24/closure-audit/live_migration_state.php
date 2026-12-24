<?php
/*
 * READ ONLY. Is the notification-template migration of the 24 Dec closure run recorded on this host, and what does the host's `migrations` table look like at its end?
 *   php live_migration_state.php <mysql|live>        Only SELECT. Run it in a shell WITHOUT the local-clone environment (read the printed host line).
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php live_migration_state.php <mysql|live>\n");
    exit(2);
}
$cfg = config("database.connections.$name");
echo "connection $name -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
$db = DB::connection($name);
echo 'server: ' . $db->selectOne('select version() as v')->v . "\n";

$file = '2027_01_27_100000_add_talent_hire_and_review_notification_templates';
echo "this migration recorded: " . ($db->table('migrations')->where('migration', $file)->exists() ? 'YES' : 'no') . "\n";
echo 'rows in migrations: ' . $db->table('migrations')->count() . ', last batch: ' . $db->table('migrations')->max('batch') . "\n";
echo "last five migrations recorded:\n";
foreach ($db->table('migrations')->orderByDesc('id')->limit(5)->get(['id', 'migration', 'batch']) as $row) {
    echo "  {$row->id} | {$row->batch} | {$row->migration}\n";
}
$templates = $db->table('g2g_notification_template')->whereIn('event_type', ['employee.hired', 'performance.self_review_sent', 'performance.self_review_passed_on'])->count();
echo "template rows for the three events now: $templates; rows in the table: " . $db->table('g2g_notification_template')->count() . "\n";
