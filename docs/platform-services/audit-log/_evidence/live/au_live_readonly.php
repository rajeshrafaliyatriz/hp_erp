<?php
/**
 * db3 (LIVE) READ-ONLY LOOK before the three Audit Log migrations (15 Dec 2026). SELECT and SHOW only; it writes nothing and never prints a person's data.
 *
 *   php docs/platform-services/audit-log/_evidence/live/au_live_readonly.php
 *
 * Prints: the engine and its mode, whether the three migrations are recorded, whether the audit columns and tables already exist, the shape and size of g2g_event, and the
 * tables the migrations read (they only read; they create columns and tables).
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$c = DB::connection('live');
$cfg = $c->getConfig();
echo 'connection: host=' . $cfg['host'] . ' database=' . $cfg['database'] . "\n";

if (($cfg['host'] ?? '') !== '128.199.17.97') {
    fwrite(STDERR, "refusing: the 'live' connection is not db3 (128.199.17.97)\n");
    exit(3);
}

$v = $c->selectOne('SELECT VERSION() AS v, @@sql_mode AS m, @@character_set_database AS cs');
echo "version: {$v->v}\nsql_mode: {$v->m}\ndb charset: {$v->cs}\n\n";

echo "== migrations recorded for the audit work\n";
foreach ($c->select("SELECT migration, batch FROM migrations WHERE migration LIKE '2027_01_15%' OR migration LIKE '%audit%' ORDER BY id") as $r) {
    echo "  {$r->migration} (batch {$r->batch})\n";
}
$last = $c->selectOne('SELECT migration, batch FROM migrations ORDER BY id DESC LIMIT 1');
echo "  newest recorded migration: {$last->migration} (batch {$last->batch}); total " . $c->selectOne('SELECT COUNT(*) AS c FROM migrations')->c . "\n\n";

echo "== audit tables and columns already there?\n";
foreach (['g2g_event', 'g2g_audit_change', 'g2g_audit_seal', 'g2g_audit_legacy', 'g2g_audit_log', 'g2g_event_delivery'] as $t) {
    $e = $c->selectOne('SELECT COUNT(*) AS n, MAX(ENGINE) AS e, MAX(ROW_FORMAT) AS rf, MAX(TABLE_ROWS) AS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]);
    echo '  ' . str_pad($t, 20) . ($e->n ? "exists ({$e->e}, {$e->rf}, ~{$e->r} rows)" : 'MISSING') . "\n";
}
$have = array_column($c->select("SELECT COLUMN_NAME AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'g2g_event' ORDER BY ORDINAL_POSITION"), 'n');
echo '  g2g_event columns (' . count($have) . '): ' . implode(', ', $have) . "\n";
$mine = ['module', 'sub_module', 'tier', 'outcome', 'actor_kind', 'actor_label', 'acting_for_label', 'subject_label', 'subject_user_id', 'subject_department_id', 'summary', 'data_quality'];
echo '  of the 12 audit columns already present: ' . (implode(', ', array_intersect($mine, $have)) ?: 'none') . "\n";
echo '  indexes: ' . implode(', ', array_column($c->select("SELECT DISTINCT INDEX_NAME AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'g2g_event'"), 'n')) . "\n";

echo "\n== size and shape of g2g_event\n";
$n = $c->selectOne('SELECT COUNT(*) AS c, MIN(occurred_at) AS a, MAX(occurred_at) AS b FROM g2g_event');
echo "  rows {$n->c}, from {$n->a} to {$n->b}\n";
$cd = $c->selectOne('SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'g2g_event\' AND COLUMN_NAME = \'payload\'');
echo "  payload type: {$cd->t}\n";
echo "\n== SHOW CREATE TABLE g2g_event (saved as the 'before' picture)\n";
echo $c->selectOne('SHOW CREATE TABLE g2g_event')->{'Create Table'} . "\n";

echo "\n== tables the migrations and the read side touch\n";
foreach (['tbluser', 'tbluserprofilemaster', 'school_setup'] as $t) {
    echo '  ' . str_pad($t, 24) . ($c->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n ? 'exists' : 'MISSING') . "\n";
}
echo "\n== connected sessions on the table (a long ALTER would wait for them)\n";
echo '  open transactions: ' . $c->selectOne('SELECT COUNT(*) AS n FROM information_schema.INNODB_TRX')->n . "\n";
