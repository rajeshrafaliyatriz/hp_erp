<?php
/**
 * REHEARSAL OF THE APPEND-ONLY TRIGGERS ON db3 (MariaDB 10.1.48), on a SCRATCH TABLE (zz_probe_*), before the real ones are installed (docs/agentic-crm/DB-RULES.md, "Rehearsal").
 * The trigger SQL is the exact text `audit:guards` prints, with the table and trigger names changed. Nothing production is touched; the scratch table and its triggers are dropped in a
 * `finally`.
 *
 *   php docs/platform-services/audit-log/_evidence/live/au_live_triggers_rehearsal.php
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$c = DB::connection('live');
if (($c->getConfig()['host'] ?? '') !== '128.199.17.97') {
    fwrite(STDERR, "refusing: not db3\n");
    exit(3);
}

$fails = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : '   <-- ' . $detail) . "\n";
    $fails += $ok ? 0 : 1;
}
function refused(callable $fn): ?string
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $e->getMessage();
    }

    return null;
}

// the text AuditGuards builds, for a scratch table
$sql = fn (string $verb) => "CREATE TRIGGER `zz_probe_trg_no_{$verb}` BEFORE " . strtoupper($verb) . " ON `zz_probe_trigger_event` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'zz_probe_trigger_event is append-only'";

try {
    $c->statement('DROP TABLE IF EXISTS `zz_probe_trigger_event`');
    $c->statement('CREATE TABLE `zz_probe_trigger_event` LIKE `g2g_event`');
    $c->statement($sql('update'));
    $c->statement($sql('delete'));
    check('both triggers (BEFORE UPDATE, BEFORE DELETE ... SIGNAL) are accepted by MariaDB 10.1.48', (int) $c->selectOne("SELECT COUNT(*) AS n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'zz\\_probe\\_trg%'")->n === 2);

    $c->statement("INSERT INTO `zz_probe_trigger_event` (event_uuid, type, sub_institute_id, entity_type, payload, occurred_at, recorded_at) VALUES (UUID(), 'probe.x', 1, 'probe', '{}', NOW(3), NOW(3))");
    check('an INSERT (appending) still works', (int) $c->selectOne('SELECT COUNT(*) AS n FROM `zz_probe_trigger_event`')->n === 1);

    $m = refused(fn () => $c->statement("UPDATE `zz_probe_trigger_event` SET type = 'rewritten'"));
    check('an UPDATE is refused by the database', $m !== null && str_contains($m, 'append-only'), (string) $m);
    $m = refused(fn () => $c->statement('DELETE FROM `zz_probe_trigger_event`'));
    check('a DELETE is refused by the database', $m !== null && str_contains($m, 'append-only'), (string) $m);
    check('the row is exactly as it was written', $c->selectOne('SELECT type FROM `zz_probe_trigger_event`')->type === 'probe.x');

} finally {
    $c->statement('DROP TRIGGER IF EXISTS `zz_probe_trg_no_update`');
    $c->statement('DROP TRIGGER IF EXISTS `zz_probe_trg_no_delete`');
    $c->statement('DROP TABLE IF EXISTS `zz_probe_trigger_event`');
    echo 'scratch tables and triggers left on db3: ' . ((int) $c->selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_probe%'")->n + (int) $c->selectOne("SELECT COUNT(*) AS n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'zz\\_probe%'")->n) . "\n";
}

printf("\n%s\n", $fails === 0 ? 'REHEARSAL PASSED on MariaDB ' . $c->selectOne('SELECT VERSION() AS v')->v : 'REHEARSAL FAILED: do NOT install the triggers');
exit($fails === 0 ? 0 : 1);
