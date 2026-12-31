<?php
// A PHPUnit --bootstrap file for mutation runs. It leaves the shared tree untouched: it defines ONE mutated copy of ONE class in memory (the copy lives in the scratchpad) before
// Composer's autoloader can load the real file, so every test in the run sees the mutant and nobody else's run ever does.
// Usage: H1_ID=<mutant id> bash D:/g2g-wpa1-work/phpunit-lock.sh --bootstrap <this file> <tests>
$root = 'C:/Users/MILAN/Downloads/hp_erp';
require $root . '/vendor/autoload.php';

$id = getenv('H1_ID');
if ($id === false || $id === '') {
    return; // no mutant asked for: a plain run
}

$list = json_decode((string) file_get_contents(__DIR__ . '/mutants.json'), true, 512, JSON_THROW_ON_ERROR);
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

$source = (string) file_get_contents($root . '/' . $mutant['file']);
$count = substr_count($source, $mutant['from']);
if ($count !== 1) {
    fwrite(STDERR, "mutant $id: the anchor matched $count times (must be exactly 1)\n");
    exit(9);
}

$copy = __DIR__ . '/h1clock-mutant-copy-' . getmypid() . '.php';
file_put_contents($copy, str_replace($mutant['from'], $mutant['to'], $source));
require $copy;
register_shutdown_function(static fn () => @unlink($copy));
