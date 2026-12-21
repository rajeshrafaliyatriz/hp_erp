<?php
$root = realpath(__DIR__ . '/../../../../../..');
$specs = require __DIR__ . '/specs.php';
foreach ($specs as $id => $s) {
    $n = substr_count(file_get_contents($root . '/' . $s['file']), $s['search']);
    echo $id, ' ', $n === 1 ? 'ok' : "PROBLEM count=$n", ' ', $s['file'], "\n";
}
