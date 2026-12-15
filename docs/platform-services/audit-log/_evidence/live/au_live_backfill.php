<?php
/**
 * RUNS `audit:backfill` AGAINST db3 (LIVE) from this machine (15 Dec 2026, the owner's go: "kri nakh"). By default a DRY RUN (nothing is written); pass `--apply` to copy.
 * The command reads the three old trail tables (never writes them) and, with --apply, inserts into g2g_audit_legacy only. The printed example sentences name people, so they
 * are removed from what is shown and saved: only counts remain.
 *
 *   php docs/platform-services/audit-log/_evidence/live/au_live_backfill.php            (dry run)
 *   php docs/platform-services/audit-log/_evidence/live/au_live_backfill.php --apply
 *   php docs/platform-services/audit-log/_evidence/live/au_live_backfill.php --rollback=bf-...
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

if ((DB::connection('live')->getConfig()['host'] ?? '') !== '128.199.17.97') {
    fwrite(STDERR, "refusing: not db3\n");
    exit(3);
}

config(['database.default' => 'live']);
DB::setDefaultConnection('live');
App\Domain\Audit\AuditSchema::flush();
echo 'default connection: ' . DB::connection()->getName() . ' (' . DB::connection()->getConfig('host') . ")\n";

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $options['--apply'] = true;
    } elseif (str_starts_with($arg, '--rollback=')) {
        $options['--rollback'] = substr($arg, 11);
    }
}

$code = Artisan::call('audit:backfill', $options);
$out = Artisan::output();

// Keep the counts, drop the example sentences (they name people).
$lines = preg_split('/\R/', $out);
$keep = [];
$skipping = false;
foreach ($lines as $line) {
    if (str_contains($line, 'example sentences')) {
        $keep[] = '  example sentences: (not shown or saved: they name people)';
        $skipping = true;
        continue;
    }
    if ($skipping && (str_starts_with($line, '====') || trim($line) === '' || preg_match('/^\S/', $line))) {
        $skipping = false;
    }
    if (! $skipping) {
        $keep[] = $line;
    }
}
echo implode("\n", $keep) . "\nexit code: {$code}\n";
exit($code);
