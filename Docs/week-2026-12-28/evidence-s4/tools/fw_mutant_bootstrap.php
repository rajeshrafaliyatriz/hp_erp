<?php
/*
 * A PHPUnit --bootstrap file for the first-workflow mutation runs (helper H2, 30 Dec 2026). It leaves the shared tree untouched: it defines ONE broken copy of ONE class in memory
 * (the copy is written to the scratch directory named by FW_SCRATCH) before Composer's autoloader can load the real file, so every test of the run sees the mutant and nobody
 * else's run ever does. The method is the one used for the clock-health mutants.
 *
 *   FW_ID=<mutant id> FW_SCRATCH=<dir> bash D:/g2g-wpa1-work/phpunit-lock.sh --bootstrap <this file> <tests>
 *   FW_CHECK=1 php <this file>      checks that every mutant's text occurs exactly once (or its function changes the source) and prints one line each
 */
$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';

$list = require __DIR__ . '/fw_mutants.php';

/** @return array{0: string, 1: ?string} the broken source and a problem sentence (null when it is a real change) */
$broken = static function (array $mutant) use ($root): array {
    $source = (string) file_get_contents($root . '/' . $mutant['file']);
    if ($mutant['apply'] !== null) {
        $changed = ($mutant['apply'])($source);

        return [$changed, $changed === $source ? 'the function changed nothing' : null];
    }
    $count = substr_count($source, $mutant['from']);
    if ($count !== 1) {
        return [$source, 'the text occurs ' . $count . ' times (must be exactly 1)'];
    }

    return [str_replace($mutant['from'], $mutant['to'], $source), null];
};

if (getenv('FW_CHECK') === '1') {
    $bad = 0;
    foreach ($list as $mutant) {
        [$changed, $problem] = $broken($mutant);
        $lint = '';
        if ($problem === null) {
            $tmp = sys_get_temp_dir() . '/fw_lint_' . getmypid() . '.php';
            file_put_contents($tmp, $changed);
            exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $out, $code);
            @unlink($tmp);
            $lint = $code === 0 ? 'lints' : 'DOES NOT LINT: ' . implode(' ', $out);
            $out = [];
        }
        $bad += ($problem !== null || ! str_starts_with($lint, 'lints')) ? 1 : 0;
        echo sprintf("%-4s %-34s %s%s\n", $mutant['id'], $mutant['family'], $problem ?? 'one change, ', $problem === null ? $lint : '');
    }
    echo count($list), " mutants, $bad with a problem\n";
    exit($bad === 0 ? 0 : 1);
}

$id = getenv('FW_ID');
if ($id === false || $id === '') {
    return; // no mutant asked for: a plain run
}
$mutant = null;
foreach ($list as $candidate) {
    if ($candidate['id'] === $id) {
        $mutant = $candidate;
    }
}
if ($mutant === null) {
    fwrite(STDERR, "unknown mutant $id\n");
    exit(9);
}
[$changed, $problem] = $broken($mutant);
if ($problem !== null) {
    fwrite(STDERR, "mutant $id: $problem\n");
    exit(9);
}
$scratch = getenv('FW_SCRATCH') ?: sys_get_temp_dir();
$copy = rtrim($scratch, '/\\') . '/fw-mutant-copy-' . getmypid() . '.php';
file_put_contents($copy, $changed);
require $copy;
register_shutdown_function(static fn () => @unlink($copy));
