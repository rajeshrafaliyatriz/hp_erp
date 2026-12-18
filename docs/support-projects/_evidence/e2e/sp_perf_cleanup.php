<?php
/**
 * Removes EVERYTHING sp_perf_seed.php (and sp_perf_finish.php) wrote for the performance tenant 99610 on the DEV database, and nothing else.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_perf_cleanup.php [--dry-run]
 *
 * Same sweep as the shape-D cleanup (c2_sweep in c2_common.php, modelled on the lead's sp_sentinel_cleanup.php): tokens, rights, the tables that have no tenant column, two passes over
 * every table that holds a row carrying the id, the people, the profiles, `school_setup`, a final sweep, a leftover check. Sealed audit events are retained, never deleted. Only 99610 is
 * accepted here; idempotent (a second run finds nothing). Exit 0 = nothing left, 1 = something left.
 */

require __DIR__ . '/c2_common.php';
c2_boot();

$dry = in_array('--dry-run', $argv, true);
$guard = c2_guard('sp_perf_cleanup');
$t0 = microtime(true);
$result = c2_sweep(C2_PERF_TENANTS, $dry);
$result['database'] = $guard['host'] . '/' . $guard['database'];
$result['seconds'] = round(microtime(true) - $t0, 1);
if (! $dry && $result['leftover'] === []) {
    $manifestFile = __DIR__ . '/sp_perf_manifest.json';
    $session = c2_manifest_read($manifestFile)['session_file'] ?? null;
    if ($session && is_file($session)) {
        @unlink($session);
        $result['session_file_deleted'] = true;
    }
    @unlink($manifestFile);
    $result['manifest_deleted'] = true;
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit($result['leftover'] === [] ? 0 : 1);
