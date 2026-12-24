<?php
/**
 * READ-ONLY pre-flight on db3 (the `live` connection) for ONE migration, `2027_01_28_100000_add_resolution_hours_to_crm_sla_policies` (Master Setup B9, "finish time per priority").
 * SELECT / SHOW only: nothing is created, changed or deleted. It refuses unless the `live` connection is 128.199.17.97. Prints counts and names, never a credential.
 *
 * It answers the questions that decide whether the migration may be run there at all:
 *   - does `crm_sla_policies` exist on db3? (the migration returns silently when the table is missing, and the migrator would still RECORD it as run: so the file must not be run then)
 *   - is `resolution_hours` already there? is `response_hours` there (the column the new one is placed after)?
 *   - is this file already recorded in db3's `migrations` table? which batch is the last?
 *   - how many rows does the table hold (the ALTER copies the table once on MariaDB 10.1)? engine, row format?
 *   - are leftover scratch tables of mine there (`zz_probe_ms_%`)?
 *
 * The real DB3_* values are given to the process by the caller (taken from the shared tree's .env, never written anywhere in a proof worktree); this file never reads a .env itself.
 *   php Docs/platform-services/master-setup/_evidence/db3_preflight_finish_time.php
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (config('database.connections.live.host') !== '128.199.17.97') {
    fwrite(STDERR, "REFUSED: the live connection is not db3\n");
    exit(2);
}
$c = DB::connection('live');
$file = '2027_01_28_100000_add_resolution_hours_to_crm_sla_policies';

echo 'host ', config('database.connections.live.host'), ', version ', $c->selectOne('select version() v')->v, ', database ', $c->getDatabaseName(), PHP_EOL;
echo 'sql_mode: ', $c->selectOne('select @@sql_mode m')->m ?: '(empty = non-strict)', PHP_EOL;

$tables = ['crm_sla_policies', 'crm_tickets', 'crm_ticket_status_history', 'migrations'];
foreach ($tables as $t) {
    $n = $c->selectOne('select count(*) n from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?', [$t])->n;
    echo str_pad($t, 28), $n ? 'EXISTS' : 'ABSENT', PHP_EOL;
}

$exists = (int) $c->selectOne("select count(*) n from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = 'crm_sla_policies'")->n === 1;
if ($exists) {
    $t = $c->selectOne("select ENGINE e, ROW_FORMAT r, TABLE_ROWS approx, TABLE_COLLATION coll from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = 'crm_sla_policies'");
    echo 'crm_sla_policies: engine ', $t->e, ', row format ', $t->r, ', collation ', $t->coll, ', rows (exact count) ', $c->table('crm_sla_policies')->count(), PHP_EOL;
    foreach ($c->select("select COLUMN_NAME n, COLUMN_TYPE ct, IS_NULLABLE nl, COLUMN_DEFAULT d, EXTRA e, ORDINAL_POSITION p from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = 'crm_sla_policies' order by ORDINAL_POSITION") as $col) {
        echo '   ', str_pad((string) $col->p, 3), str_pad($col->n, 22), str_pad($col->ct, 22), ' null=', $col->nl, ' default=', var_export($col->d, true), $col->e !== '' ? ' extra=' . $col->e : '', PHP_EOL;
    }
    echo 'has response_hours: ', json_encode(! empty($c->select("SHOW COLUMNS FROM `crm_sla_policies` LIKE 'response_hours'"))), '   has resolution_hours already: ', json_encode(! empty($c->select("SHOW COLUMNS FROM `crm_sla_policies` LIKE 'resolution_hours'"))), PHP_EOL;
    echo 'indexes: ', json_encode($c->select("select INDEX_NAME i, NON_UNIQUE nu, GROUP_CONCAT(COLUMN_NAME order by SEQ_IN_INDEX) cols from information_schema.STATISTICS where TABLE_SCHEMA = database() and TABLE_NAME = 'crm_sla_policies' group by INDEX_NAME, NON_UNIQUE")), PHP_EOL;
    echo 'organisations holding a policy: ', $c->table('crm_sla_policies')->distinct()->count('sub_institute_id'), PHP_EOL;
}

$m = $c->table('migrations');
echo 'migrations table: rows ', $m->count(), ', last batch ', $m->max('batch'), ', last 3: ', json_encode($c->table('migrations')->orderByDesc('id')->limit(3)->pluck('migration')), PHP_EOL;
echo 'this file already recorded: ', json_encode($c->table('migrations')->where('migration', $file)->count() > 0), PHP_EOL;
echo 'the CRM table-creating migration of crm_sla_policies recorded: ', json_encode($c->table('migrations')->where('migration', 'like', '%sla_polic%')->pluck('migration')), PHP_EOL;
echo 'leftover scratch tables of mine: ', json_encode($c->select("select TABLE_NAME from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME like 'zz\\_probe\\_ms\\_%'")), PHP_EOL;
echo 'processes now waiting on a lock (should be none): ', json_encode($c->select("select count(*) n from information_schema.PROCESSLIST where STATE like '%lock%'")), PHP_EOL;
