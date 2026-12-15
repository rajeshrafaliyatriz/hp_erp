<?php
/**
 * READ-ONLY check of the Communication tables on one database (written 14 Dec 2026 for the end-of-day verification).
 *
 *   php Docs/platform-services/communication/_evidence/dev-measure/com_state_check.php [connection]
 *
 * SELECT and information_schema only; the session is made read-only first. Prints table names, counts and migration names: no address, number, key or message text.
 * The connection defaults to the app's own (dev). Run it against `db3` (live) only after the live rollout, per DB-RULES.md.
 * Last run: 14 Dec 2026, dev: see `_evidence/db/state-check-dev-20261214.txt` (six tables, all empty; migration batches 531 and 532; nothing in tenant_setting; no sentinel rows).
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? config('database.default');
$c = DB::connection($name);
$c->statement('SET SESSION TRANSACTION READ ONLY');

echo 'connection=', $name, ' database=', config("database.connections.$name.database"), PHP_EOL;

foreach (['g2g_comm_message', 'g2g_comm_event', 'g2g_comm_heartbeat', 'g2g_comm_template', 'g2g_comm_account', 'g2g_comm_account_health'] as $t) {
    $exists = (int) $c->selectOne('SELECT COUNT(*) c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$t])->c;
    $rows = $exists ? (int) $c->selectOne("SELECT COUNT(*) c FROM `$t`")->c : 'n/a';
    echo str_pad($t, 28), 'exists=', $exists, ' rows=', $rows, PHP_EOL;
}

foreach ($c->select("SELECT migration, batch FROM migrations WHERE migration LIKE '2027_01_14_10%' ORDER BY id") as $m) {
    echo 'migrations table: ', $m->migration, ' batch ', $m->batch, PHP_EOL;
}

echo 'tenant_setting rows with key comm.*: ', (int) $c->selectOne("SELECT COUNT(*) c FROM tenant_setting WHERE setting_key LIKE 'comm.%'")->c, PHP_EOL;
echo 'school_setup rows with id 99301 or 99302 (sentinel organisations): ', (int) $c->selectOne('SELECT COUNT(*) c FROM school_setup WHERE id IN (99301, 99302)')->c, PHP_EOL;
echo 'done', PHP_EOL;
