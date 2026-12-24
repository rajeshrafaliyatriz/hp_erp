<?php

// Track B scratch: loads every new class and test class so a declaration error (an access level or a final method clash, which php -l does not see) shows up before PHPUnit does.
require __DIR__ . '/../../../../../vendor/autoload.php';

$root = __DIR__ . '/../../../../../';
$files = [];

foreach (['app/Domain/Releases', 'app/Domain/Releases/Errors', 'tests/Feature/Releases', 'tests/Unit/Releases'] as $dir) {
    foreach (glob($root . $dir . '/*.php') as $file) {
        $files[] = $file;
    }
}

$files[] = $root . 'tests/Support/BuildsReleasesWorld.php';
$files[] = $root . 'app/Http/Controllers/Platform/ReleaseController.php';
$files[] = $root . 'app/Console/Commands/ReleasesImport.php';

$bad = 0;

foreach ($files as $file) {
    $source = file_get_contents($file);

    if (! preg_match('/^namespace\s+([^;]+);/m', $source, $ns) || ! preg_match('/^(?:final\s+|abstract\s+)?(?:readonly\s+)?(class|trait)\s+(\w+)/m', $source, $kind)) {
        continue;
    }

    $name = $ns[1] . chr(92) . $kind[2];

    try {
        $ok = $kind[1] === 'trait' ? trait_exists($name) : class_exists($name);
        echo $ok ? 'ok      ' : 'MISSING ', $name, "\n";
        $bad += $ok ? 0 : 1;
    } catch (Throwable $e) {
        echo 'ERROR   ', $name, ': ', $e->getMessage(), "\n";
        $bad++;
    }
}

exit($bad ? 1 : 0);
