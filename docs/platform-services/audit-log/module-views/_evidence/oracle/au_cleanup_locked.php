<?php
/**
 * CLEAN THE SENTINEL ORGANISATIONS UP, UNDER THE SAME LOCK AS EVERY CYCLE (21 Dec 2026).
 *
 *   php au_cleanup_locked.php [--out=<report.json>]
 *
 * For the day a cycle ended without cleaning (its cleanup refused, or its process was killed): waits for the lock like any cycle, then runs au_module_cleanup.php, so it can never
 * delete rows under a cycle that is still running. Exit code of the cleanup is passed through (0 = back to baseline).
 */
$out = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    }
}

$lock = fopen(__DIR__ . '/au_module.lock', 'c+');
$waited = 0;
while (!flock($lock, LOCK_EX | LOCK_NB)) {
    if ($waited === 0) {
        echo "waiting for the oracle lock...\n";
    }
    if ($waited >= 40 * 60) {
        fwrite(STDERR, "gave up waiting for the lock\n");
        exit(2);
    }
    sleep(5);
    $waited += 5;
}
ftruncate($lock, 0);
fwrite($lock, 'pid ' . getmypid() . ' since ' . date('c') . ' cleanup only');
fflush($lock);

$args = [PHP_BINARY, __DIR__ . '/au_module_cleanup.php'];
if ($out) {
    $args[] = '--out=' . $out;
}
$process = proc_open($args, [1 => STDOUT, 2 => STDERR], $pipes, __DIR__);
$code = is_resource($process) ? proc_close($process) : 2;

flock($lock, LOCK_UN);
fclose($lock);
exit($code);
