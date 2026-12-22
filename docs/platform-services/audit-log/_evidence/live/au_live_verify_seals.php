<?php
/**
 * db3 (LIVE): READ-ONLY check of what the deployed application wrote (15 Dec 2026, after the owner merged and deployed): do the seals the server made verify with the key, do new
 * events carry their facts, is anything in the spool. It runs the SAME code the server runs, against db3, with the key given in the environment variable AUDIT_HMAC_KEY (never in a file).
 * It reads only (AuditIntegrity::verify and SELECT); nothing is written to db3.
 *
 *   AUDIT_HMAC_KEY=... php docs/platform-services/audit-log/_evidence/live/au_live_verify_seals.php
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Audit\AuditIntegrity;
use Illuminate\Support\Facades\DB;

$live = DB::connection('live');
if (($live->getConfig()['host'] ?? '') !== '128.199.17.97') {
    fwrite(STDERR, "refusing: not db3\n");
    exit(3);
}
$key = (string) getenv('AUDIT_HMAC_KEY');
if ($key === '') {
    fwrite(STDERR, "set AUDIT_HMAC_KEY in the environment for this one run\n");
    exit(2);
}

config(['database.default' => 'live', 'audit.seal.hmac_key' => $key]);
DB::purge('mysql');
DB::setDefaultConnection('live');
App\Domain\Audit\AuditSchema::flush();

$v = AuditIntegrity::verify();
echo 'verify: ' . json_encode(['ok' => $v['ok'], 'checked' => $v['checked'] ?? null, 'unsealed' => $v['unsealed'] ?? null, 'problems' => array_slice($v['problems'] ?? [], 0, 3)]) . "\n";

$s = DB::selectOne('SELECT COUNT(*) AS n, MIN(from_event_id) AS a, MAX(to_event_id) AS b, SUM(event_count) AS e FROM g2g_audit_seal');
echo "seals: {$s->n}, covering events {$s->a} to {$s->b} ({$s->e} events)\n";
$e = DB::selectOne('SELECT COUNT(*) AS total, SUM(summary IS NOT NULL) AS with_facts, MAX(recorded_at) AS newest FROM g2g_event');
echo "events: total {$e->total}, with facts {$e->with_facts}, newest {$e->newest}\n";
foreach (DB::select("SELECT type, module, tier, data_quality, COUNT(*) AS n FROM g2g_event WHERE summary IS NOT NULL GROUP BY type, module, tier, data_quality ORDER BY n DESC LIMIT 10") as $r) {
    echo "   {$r->type} ({$r->module}, {$r->tier}, {$r->data_quality}): {$r->n}\n";
}
echo 'spool depth on this machine is not the server\'s; the server\'s is shown on the screen health strip' . "\n";
exit($v['ok'] ? 0 : 1);
