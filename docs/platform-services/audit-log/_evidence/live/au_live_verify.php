<?php
/**
 * db3 (LIVE) READ-ONLY VERIFICATION after the Audit Log migrations (15 Dec 2026). SELECT and SHOW only.
 *
 *   php docs/platform-services/audit-log/_evidence/live/au_live_verify.php
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$c = DB::connection('live');
if (($c->getConfig()['host'] ?? '') !== '128.199.17.97') {
    fwrite(STDERR, "refusing: the 'live' connection is not db3\n");
    exit(3);
}

$fails = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : '   <-- ' . $detail) . "\n";
    $fails += $ok ? 0 : 1;
}

$recorded = array_column($c->select("SELECT migration FROM migrations WHERE migration LIKE '2027_01_15%' ORDER BY id"), 'migration');
echo 'recorded on db3: ' . json_encode($recorded) . "\n";

$cols = array_column($c->select("SELECT COLUMN_NAME AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'g2g_event'"), 'n');
$want = ['module', 'sub_module', 'tier', 'outcome', 'actor_kind', 'actor_label', 'acting_for_label', 'subject_label', 'subject_user_id', 'subject_department_id', 'summary', 'data_quality'];
$step1 = in_array('2027_01_15_090000_extend_g2g_event_for_audit', $recorded, true);

if ($step1) {
    check('g2g_event has the 12 audit columns', count(array_intersect($want, $cols)) === 12, implode(',', array_diff($want, $cols)));
    $idx = array_column($c->select("SELECT DISTINCT INDEX_NAME AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'g2g_event'"), 'n');
    check('the 4 tenant-first indexes and the FULLTEXT index exist', count(array_intersect($idx, ['idx_event_t_module_time', 'idx_event_t_actor_time', 'idx_event_t_subuser_time', 'idx_event_t_entity_time', 'ft_event_audit_text'])) === 5, implode(',', $idx));
    check('g2g_audit_change exists', (int) $c->selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'g2g_audit_change'")->n === 1);
    $n = $c->selectOne('SELECT COUNT(*) AS c, SUM(summary IS NOT NULL) AS s FROM g2g_event');
    echo "  g2g_event rows now: {$n->c} (rows with an audit sentence: " . (int) $n->s . ")\n";
    check('no existing row was lost (the backup had 2,613; later events only add)', (int) $n->c >= 2613);
}
if (in_array('2027_01_15_091000_create_g2g_audit_seal', $recorded, true)) {
    check('g2g_audit_seal exists', (int) $c->selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'g2g_audit_seal'")->n === 1);
}
if (in_array('2027_01_15_092000_create_g2g_audit_legacy', $recorded, true)) {
    check('g2g_audit_legacy exists and is empty (nothing was copied: the backfill is a separate step)', (int) $c->selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'g2g_audit_legacy'")->n === 1 && (int) $c->selectOne('SELECT COUNT(*) AS n FROM g2g_audit_legacy')->n === 0);
}
check('no scratch table left behind', (int) $c->selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_probe%'")->n === 0);

printf("\n%s\n", $fails === 0 ? 'ALL CHECKS PASSED' : 'THERE WERE FAILURES');
exit($fails === 0 ? 0 : 1);
