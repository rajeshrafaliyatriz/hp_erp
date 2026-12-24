<?php
/**
 * HOLD THE SENTINEL ORGANISATIONS FOR A BROWSER SESSION (21 Dec 2026).
 *
 *   php au_hold.php --session-out=<path outside the repo> --done-file=<path> [--max-minutes=45]
 *
 * Takes the SAME lock as au_cycle.php (so no oracle cycle can run meanwhile), seeds the two throwaway organisations, writes the session file (tokens: keep it outside the repository),
 * prints READY, then waits until the done file exists (or the time is up), cleans up and releases the lock. Cleanup always runs. Used to drive the real front end in a real browser
 * against organisation A's people while the back end writes real audit events for the clicks.
 */
$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    }
}

$sessionOut = $options['session-out'] ?? null;
$doneFile = $options['done-file'] ?? null;
$max = (int) ($options['max-minutes'] ?? 45) * 60;

if (!$sessionOut || !$doneFile) {
    fwrite(STDERR, "usage: php au_hold.php --session-out=<file> --done-file=<file> [--max-minutes=45]\n");
    exit(2);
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
    sleep(10);
    $waited += 10;
}
ftruncate($lock, 0);
fwrite($lock, 'pid ' . getmypid() . ' since ' . date('c') . ' HOLD for a browser session');
fflush($lock);

function run_php(string $script, array $args): int
{
    $process = proc_open(array_merge([PHP_BINARY, __DIR__ . '/' . $script], $args), [1 => STDOUT, 2 => STDERR], $pipes, __DIR__);

    return is_resource($process) ? proc_close($process) : 2;
}

if (is_file($doneFile)) {
    unlink($doneFile);
}

$exit = 0;

try {
    if (run_php('au_module_seed.php', [$sessionOut]) !== 0 || !is_file($sessionOut)) {
        fwrite(STDERR, "seed failed\n");
        $exit = 2;
    } else {
        echo "READY session=$sessionOut\n";
        $started = time();

        while (!is_file($doneFile) && time() - $started < $max) {
            sleep(3);
        }

        echo is_file($doneFile) ? "done file seen\n" : "TIME UP: cleaning up\n";
    }
} finally {
    $clean = run_php('au_module_cleanup.php', ['--out=' . dirname($doneFile) . '/cleanup-hold.json']);
    echo $clean === 0 ? "cleanup done (back to baseline)\n" : "CLEANUP EXITED $clean: look at the cleanup report before anything else runs\n";
    $exit = $clean === 0 ? $exit : 2;

    if (is_file($sessionOut)) {
        unlink($sessionOut);
    }

    flock($lock, LOCK_UN);
    fclose($lock);
}

exit($exit);
