<?php
// usage: php b_mutate.php apply M01 | php b_mutate.php restore M01 | php b_mutate.php tests M01
$root = realpath(__DIR__ . '/../../../../../..');
$specs = require __DIR__ . '/specs.php';
[$cmd, $id] = [$argv[1] ?? '', $argv[2] ?? ''];
$spec = $specs[$id] ?? null;
if ($spec === null) {
    fwrite(STDERR, "no such spec\n");
    exit(2);
}
$path = $root . '/' . $spec['file'];
$backup = __DIR__ . '/backup/' . $id . '.' . basename($spec['file']) . '.bak';

if ($cmd === 'tests') {
    echo implode(' ', array_unique($spec['tests'])), "\n";
    exit(0);
}
if ($cmd === 'apply') {
    $original = file_get_contents($path);
    $n = substr_count($original, $spec['search']);
    if ($n !== 1) {
        fwrite(STDERR, "search occurs $n times, expected 1\n");
        exit(3);
    }
    file_put_contents($backup, $original);
    echo "backup=" . basename($backup) . " sha256_before=" . hash('sha256', $original) . "\n";
    file_put_contents($path, str_replace($spec['search'], $spec['replace'], $original));
    echo "sha256_mutated=" . hash_file('sha256', $path) . "\n";
    exit(0);
}
if ($cmd === 'restore') {
    $original = file_get_contents($backup);
    file_put_contents($path, $original);
    $now = hash_file('sha256', $path);
    $was = hash('sha256', $original);
    echo "sha256_restored=$now " . ($now === $was ? 'MATCHES backup' : 'DOES NOT MATCH') . "\n";
    exit($now === $was ? 0 : 4);
}
