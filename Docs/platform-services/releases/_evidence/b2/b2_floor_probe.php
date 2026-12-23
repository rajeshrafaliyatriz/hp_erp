<?php

// B2 scratch (fix 7): NO DATABASE, no providers booted. It runs the REAL App\Domain\Audit\Floor\ChangeFloor::skippedPath() against the REAL config/audit.php, for the route URIs the floor is
// really given. ChangeFloor::afterResponse() reads `ltrim($route->uri(), '/')`, that is the route as it was DECLARED (`api/platform/releases/{id}`), not the address that was called.
// Run: php Docs/platform-services/releases/_evidence/b2/b2_floor_probe.php

$root = realpath(__DIR__ . '/../../../../..');
require $root . '/vendor/autoload.php';

$app = new Illuminate\Foundation\Application($root);       // a container only: nothing is bootstrapped, nothing connects to any database
Illuminate\Container\Container::setInstance($app);
$audit = require $root . '/config/audit.php';
$app->instance('config', new Illuminate\Config\Repository(['audit' => $audit]));

use App\Domain\Audit\Floor\ChangeFloor;

echo "patterns in skip_paths that mention releases: ", json_encode(array_values(array_filter($audit['floor']['skip_paths'], fn ($p) => str_contains($p, 'releases')))), "\n\n";

$declared = [
    'POST   create            ' => 'api/platform/releases',
    'PUT    save              ' => 'api/platform/releases/{id}',
    'POST   change the status ' => 'api/platform/releases/{id}/status',
    'DELETE delete a draft    ' => 'api/platform/releases/{id}',
];
$called = [
    'PUT    called as (save)  ' => 'api/platform/releases/12',
    'POST   called as (status)' => 'api/platform/releases/12/status',
    'POST   called as (create)' => 'api/platform/releases',
    'DELETE called as         ' => 'api/platform/releases/12',
];
$neighbours = [
    'neighbour (must NOT skip)' => 'api/platform/onboarding/steps/{key}',
    'neighbour (must NOT skip) ' => 'api/platform/automations/{id}',
    'neighbour (must NOT skip)  ' => 'api/platform/events/replay',
    'neighbour (must NOT skip)   ' => 'api/platform/field-config/{id}',
];

foreach (['declared route uri' => $declared, 'concrete address' => $called, 'neighbours' => $neighbours] as $title => $uris) {
    echo "--- {$title}\n";
    foreach ($uris as $label => $uri) {
        printf("  %-27s %-42s skipped=%s\n", $label, $uri, ChangeFloor::skippedPath($uri) ? 'yes' : 'no');
    }
}

// the same, for the config WITHOUT the new entry, to show what the entry changes
$without = $audit;
$without['floor']['skip_paths'] = array_values(array_diff($audit['floor']['skip_paths'], ['api/platform/releases*']));
$app->instance('config', new Illuminate\Config\Repository(['audit' => $without]));

echo "--- the same declared routes WITHOUT the entry (what the floor did before)\n";
foreach ($declared as $label => $uri) {
    printf("  %-27s %-42s skipped=%s\n", $label, $uri, ChangeFloor::skippedPath($uri) ? 'yes' : 'no');
}
