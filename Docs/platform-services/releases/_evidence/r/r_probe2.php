<?php

// Cold-review probe 2: pure PHP, no database, no framework boot. Slugs, diffs, excerpts, visibility keys.
require __DIR__ . '/../../../../../vendor/autoload.php';

use App\Domain\Releases\ModuleVisibility;
use App\Domain\Releases\ReleaseInput;
use App\Domain\Releases\ReleaseProblems;
use App\Domain\Releases\ReleaseReader;
use App\Domain\Releases\ReleaseWriter;

function show(string $label, mixed $v): void
{
    echo str_pad($label, 64) . ' => ' . json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
}

function call(object $o, string $m, array $args): mixed
{
    $r = new ReflectionMethod($o, $m);
    $r->setAccessible(true);

    return $r->invokeArgs($o, $args);
}

// --- assignSlugs: an existing doc keeps its slug even when its title changes; a new doc with the same title gets -2
$existing = [
    10 => (object) ['id' => 10, 'slug' => 'how-releases-work', 'title' => 'How releases work', 'module_link' => null, 'module_label' => null, 'body' => 'b', 'sort_order' => 0],
    11 => (object) ['id' => 11, 'slug' => 'other', 'title' => 'Other', 'module_link' => null, 'module_label' => null, 'body' => 'b', 'sort_order' => 1],
];
$p = new ReleaseProblems();
$docs = [
    ['id' => null, 'slug' => null, 'title' => 'How releases work', 'body' => 'x', 'module_link' => null, 'module_label' => null],
    ['id' => 10, 'slug' => null, 'title' => 'Renamed', 'body' => 'x', 'module_link' => null, 'module_label' => null],
    ['id' => 11, 'slug' => 'how-releases-work-2', 'title' => 'Other', 'body' => 'x', 'module_link' => null, 'module_label' => null],
];
$out = ReleaseInput::assignSlugs($docs, $existing, $p);
show('assignSlugs: new doc, kept doc, moved doc', [array_column($out, 'slug'), $p->all()]);

// same id twice
$p = new ReleaseProblems();
$docs = [
    ['id' => 10, 'slug' => null, 'title' => 'A', 'body' => 'x', 'module_link' => null, 'module_label' => null],
    ['id' => 10, 'slug' => null, 'title' => 'A', 'body' => 'x', 'module_link' => null, 'module_label' => null],
];
$out = ReleaseInput::assignSlugs($docs, $existing, $p);
show('assignSlugs: same id twice', [array_column($out, 'slug'), $p->all()]);

// --- diffDocs / diffLines through reflection (writer has no db access in these methods)
$w = new ReleaseWriter();

$plan = [
    ['id' => 10, 'slug' => 'other', 'title' => 'How releases work', 'body' => 'b', 'module_link' => null, 'module_label' => null],
    ['id' => 11, 'slug' => 'how-releases-work', 'title' => 'Other', 'body' => 'b', 'module_link' => null, 'module_label' => null],
];
$d = call($w, 'diffDocs', [$existing, $plan]);
show('diffDocs: swap slugs', ['moved' => $d['moved'], 'changed' => array_keys($d['changed']), 'removed' => $d['removed'], 'added' => count($d['added'])]);

$plan = [
    ['id' => 10, 'slug' => 'how-releases-work', 'title' => 'How releases work', 'body' => 'b', 'module_link' => null, 'module_label' => null],
    ['id' => 11, 'slug' => 'other', 'title' => 'Other', 'body' => 'b', 'module_link' => null, 'module_label' => null],
];
$d = call($w, 'diffDocs', [$existing, $plan]);
show('diffDocs: nothing changes (positions equal)', ['any' => $d['any']]);

$plan = array_reverse($plan);
$d = call($w, 'diffDocs', [$existing, $plan]);
show('diffDocs: only the order changes', ['any' => $d['any'], 'changed' => array_keys($d['changed'])]);

$lineExisting = [
    5 => (object) ['id' => 5, 'kind' => 'new', 'module_link' => null, 'module_label' => null, 'title' => 'T', 'detail' => '', 'admin_action' => null, 'refs' => null, 'sort_order' => 0],
];
$linePlan = [['id' => 5, 'kind' => 'new', 'module_link' => null, 'module_label' => null, 'title' => 'T', 'detail' => null, 'admin_action' => null, 'refs' => null]];
$d = call($w, 'diffLines', [$lineExisting, $linePlan]);
show('diffLines: "" stored vs null planned is not a change', ['any' => $d['any']]);

// --- the reader's excerpt (private static)
$rm = new ReflectionMethod(ReleaseReader::class, 'excerpt');
$rm->setAccessible(true);
foreach ([
    ['# Heading ' . str_repeat('word ', 60) . 'NEEDLE and more ' . str_repeat('tail ', 60), 'needle'],
    ['short', 'sh'],
    ['', 'x'],
    ["\xC3\x28 broken", 'br'],
    [str_repeat('[', 5000) . 'needle', 'needle'],
    ['accent résumé here', 'resume'],
] as [$text, $q]) {
    $t0 = microtime(true);
    $r = $rm->invoke(null, $text, $q);
    show('excerpt(' . substr(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE), 0, 40) . ')', [mb_substr($r, 0, 60), round((microtime(true) - $t0) * 1000) . 'ms']);
}

// --- visibility keys and allows (pure)
show('key: case and spaces', [ModuleVisibility::key(' /Module/HRIT-Solutions '), ModuleVisibility::key("/module/hrit-solutions\0")]);
$resolved = ['/module/a' => false, '/module/b' => true];
show('allows: null, empty, platform, asked-false, asked-true, not asked', [
    ModuleVisibility::allows($resolved, null), ModuleVisibility::allows($resolved, ''), ModuleVisibility::allows($resolved, '/Platform-Services'),
    ModuleVisibility::allows($resolved, '/module/a'), ModuleVisibility::allows($resolved, '/MODULE/B'), ModuleVisibility::allows($resolved, '/module/c'),
]);

// --- the escape for LIKE (copied expression from ReleaseReader::search)
foreach (['50%', '_time', 'a\\b', 'bang!', '!%', '100% sure_!'] as $q) {
    show('like for ' . $q, '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%');
}
