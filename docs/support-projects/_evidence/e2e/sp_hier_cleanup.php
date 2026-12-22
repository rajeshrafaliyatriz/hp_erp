<?php
/**
 * Removes EVERYTHING sp_hier_seed.php (and sp_hier_grant.php / sp_hier_support_world.php) wrote for the shape-D sentinel tenants 99604 / 99605 / 99606 on the DEV database, and nothing else.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_hier_cleanup.php [--dry-run]
 *
 * Order (c2_sweep in c2_common.php, modelled on the lead's sp_sentinel_cleanup.php): tokens of the sentinel people; rights of the sentinel profiles; the group tables (`group_switch_audit`,
 * `group_delegates`, `group_admins`: they have no sub_institute_id column, so the lead's sweep cannot reach them); the project children that have no tenant column; two passes over every
 * table that holds a row carrying a sentinel id; the people, the profiles, `school_setup`; a final sweep (deleting people and tasks can queue new rows); a leftover check that includes the group
 * tables. Audit events at or below the newest seal are retained and reported, never deleted (AuditIntegrity::verify() would fail). Exit 0 = nothing left, 1 = something left.
 * Only 99604 / 99605 / 99606 are accepted; the lead's 99601-99603 and every real tenant are refused by name. A real group (the demo group) is never touched: the group rows are keyed by these tenants.
 */

require __DIR__ . '/c2_common.php';
c2_boot();

$dry = in_array('--dry-run', $argv, true);
$guard = c2_guard('sp_hier_cleanup');
$t0 = microtime(true);
$result = c2_sweep(C2_HIER_TENANTS, $dry);
$result['database'] = $guard['host'] . '/' . $guard['database'];
$result['seconds'] = round(microtime(true) - $t0, 1);

if (! $dry) {
    $manifestFile = __DIR__ . '/sp_hier_manifest.json';
    $manifest = c2_manifest_read($manifestFile);
    $session = $manifest['session_file'] ?? null;
    if ($result['leftover'] === []) {
        if ($session && is_file($session)) {
            @unlink($session);
            $result['session_file_deleted'] = true;
        }
        @unlink($manifestFile);
        $result['manifest_deleted'] = true;
    }
}

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit($result['leftover'] === [] ? 0 : 1);
