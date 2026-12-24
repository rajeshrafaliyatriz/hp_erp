<?php
/**
 * ONE LOCKED ORACLE CYCLE: seed -> run specs -> (optional) read-side check -> cleanup, never overlapping with another cycle (21 Dec 2026).
 *
 *   php au_cycle.php --spec=spec_a.json[,spec_b.json] [--scope=task --prefix=task.] [--out-dir=<folder>]
 *
 * WHY: the sentinel organisations 99701/99702 are shared by every oracle run, and the dev database is shared with other sessions. Two cycles at once would collide on the seed
 * (it refuses to run on top of existing sentinel rows) and on the cleanup. An exclusive file lock makes concurrent callers (several agents) queue: a caller waits up to 40 minutes,
 * saying so every minute, then gives up WITHOUT touching the database.
 *
 * It always cleans up, also when a spec fails or this script is interrupted by an error; the session file with the tokens lives in the system temp folder and is deleted at the end.
 * Exit code: 0 = every spec had the verdicts it expected (and the read-side check passed), 1 = a gap or a failed check (the run itself worked), 2 = could not run (lock, seed, usage).
 * Results of each spec go to <out-dir>/results-<spec name>.json (default: this folder). Nothing here sends anything.
 */
$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    }
}

$specs = array_values(array_filter(array_map('trim', explode(',', (string) ($options['spec'] ?? '')))));
$outDir = rtrim((string) ($options['out-dir'] ?? __DIR__), '/\\');

if ($specs === [] && empty($options['scope'])) {
    fwrite(STDERR, "usage: php au_cycle.php --spec=a.json[,b.json] [--scope=task --prefix=task.] [--out-dir=folder]\n");
    exit(2);
}

foreach ($specs as $spec) {
    if (!is_file(__DIR__ . '/' . $spec) && !is_file($spec)) {
        fwrite(STDERR, "spec not found: $spec\n");
        exit(2);
    }
}

$lockPath = __DIR__ . '/au_module.lock';
$lock = fopen($lockPath, 'c+');
$waited = 0;
while (!flock($lock, LOCK_EX | LOCK_NB)) {
    if ($waited === 0) {
        fwrite(STDOUT, "waiting for another oracle cycle to finish (lock: " . trim((string) stream_get_contents($lock)) . ")\n");
    }
    if ($waited >= 40 * 60) {
        fwrite(STDERR, "gave up after 40 minutes waiting for the lock; the database was not touched\n");
        exit(2);
    }
    sleep(10);
    $waited += 10;
    if ($waited % 60 === 0) {
        fwrite(STDOUT, "  still waiting ({$waited}s)\n");
    }
    rewind($lock);
}
ftruncate($lock, 0);
fwrite($lock, 'pid ' . getmypid() . ' since ' . date('c') . ' specs ' . implode(',', $specs));
fflush($lock);

$session = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'au_cycle_session_' . getmypid() . '.json';
$exit = 0;

function run_php(string $script, array $args): int
{
    $command = array_merge([PHP_BINARY, __DIR__ . '/' . $script], $args);
    $process = proc_open($command, [1 => STDOUT, 2 => STDERR], $pipes, __DIR__);

    return is_resource($process) ? proc_close($process) : 2;
}

try {
    echo "== seed ==\n";
    if (run_php('au_module_seed.php', [$session]) !== 0 || !is_file($session)) {
        fwrite(STDERR, "seed failed: nothing to run (cleanup will still be attempted)\n");
        $exit = 2;
    } else {
        foreach ($specs as $spec) {
            $name = preg_replace('/\.json$/', '', basename($spec));
            $path = is_file(__DIR__ . '/' . $spec) ? __DIR__ . '/' . $spec : $spec;
            echo "\n== oracle: $name ==\n";
            if (run_php('au_module_oracle.php', [$path, $session, '--out=' . $outDir . '/results-' . $name . '.json']) !== 0) {
                $exit = max($exit, 1);
            }
        }

        if (!empty($options['scope'])) {
            echo "\n== read side: scope " . $options['scope'] . " ==\n";
            if (run_php('au_scope_check.php', [$session, $options['scope'], $options['prefix'] ?? ($options['scope'] . '.')]) !== 0) {
                $exit = max($exit, 1);
            }
        }
    }
} finally {
    echo "\n== cleanup ==\n";
    $clean = run_php('au_module_cleanup.php', ['--out=' . $outDir . '/cleanup-last.json']);
    echo $clean === 0 ? "cleanup done (back to baseline)\n" : "CLEANUP EXITED $clean: look at cleanup-last.json before anything else runs\n";
    $exit = $clean === 0 ? $exit : 2;
    if (is_file($session)) {
        unlink($session);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

exit($exit);
