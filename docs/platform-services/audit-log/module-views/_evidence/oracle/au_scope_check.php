<?php
/**
 * THE READ SIDE, THROUGH THE REAL KERNEL (21 Dec 2026): who sees what in the central log and in a module view.
 *
 *   php au_scope_check.php <session.json> <scope> <expected-type-prefix>
 *
 * READ-ONLY (only GET requests; nothing is written). For the sentinel people of au_module_seed.php it asks `/api/audit/events` the same question four ways and checks the
 * invariants the module views promise, with real tokens, real middleware and the real Audit-right check:
 *   1. the central list (no scope) of an administrator CONTAINS the events a write action produced (e.g. `task.`);
 *   2. the same list with `scope=<scope>` CONTAINS them too and shows ONLY events of that module's sections (no other module's);
 *   3. `scope=<another module>` does NOT contain them (the contextual view excludes unrelated records);
 *   4. every id seen in a scoped list is also in the person's central list (a scope narrows, never widens);
 *   5. the plain employee is refused by the central AND the scoped list (no Audit right: a scope grants nothing);
 *   6. the other organisation's administrator sees none of organisation A's events in either list;
 *   7. an unknown scope is a 422; `/api/audit/facets` lists the module views.
 * Prints PASS/FAIL per check and exits non-zero on any FAIL.
 */
require __DIR__ . '/au_module_common.php';

use Illuminate\Http\Request;

$boot = au_boot(true);
$kernel = $boot->kernel;
$app = $boot->app;
[$sessionFile, $scope, $prefix] = array_pad(array_slice($argv, 1), 3, null);

if (!$sessionFile || !$scope || !$prefix) {
    fwrite(STDERR, "usage: php au_scope_check.php <session.json> <scope> <expected-type-prefix>\n");
    exit(2);
}

$session = json_decode((string) file_get_contents($sessionFile), true);
$fails = 0;

function ask(string $uri, string $who): array
{
    global $kernel, $session, $app;
    $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $session[$who]['token']];
    $request = Request::create($uri, 'GET', [], [], [], $server);
    $app['auth']->forgetGuards();
    $response = $kernel->handle($request);
    $out = ['status' => $response->getStatusCode(), 'json' => json_decode((string) $response->getContent(), true)];
    $kernel->terminate($request, $response);

    return $out;
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : '   <-- ' . $detail) . "\n";
    $fails += $ok ? 0 : 1;
}

/** @return array{ids:list<int>, types:list<string>, modules:list<string>} */
function entries(array $r): array
{
    $e = $r['json']['data']['entries'] ?? [];

    return ['ids' => array_map(fn ($x) => (int) $x['id'], $e), 'types' => array_map(fn ($x) => (string) $x['action']['type'], $e), 'modules' => array_values(array_unique(array_map(fn ($x) => (string) $x['module']['key'], $e)))];
}

$central = ask('/api/audit/events?limit=100', 'a_admin');
$scoped = ask("/api/audit/events?limit=100&scope={$scope}", 'a_admin');
$other = ask('/api/audit/events?limit=100&scope=' . ($scope === 'talent' ? 'task' : 'talent'), 'a_admin');
$facets = ask('/api/audit/facets', 'a_admin');
$c = entries($central);
$s = entries($scoped);
$o = entries($other);
$mine = array_values(array_filter($c['types'], fn ($t) => str_starts_with($t, $prefix)));

check('1. the administrator\'s central list answers 200 and holds the new events (' . count($mine) . ' of type ' . $prefix . '*)', $central['status'] === 200 && count($mine) > 0, 'status ' . $central['status'] . ', found ' . count($mine));
check('2a. the module view answers 200 and holds the same kind of events', $scoped['status'] === 200 && count(array_filter($s['types'], fn ($t) => str_starts_with($t, $prefix))) === count($mine), json_encode([$scoped['status'], count($s['types'])]));

$sections = array_column(array_column((array) ($facets['json']['data']['scopes'] ?? []), 'sections', 'key')[$scope] ?? [], 'key');
check('2b. the module view shows ONLY events of this module\'s sections (' . implode(',', $sections) . ')', $s['modules'] !== [] && array_diff($s['modules'], $sections) === [], 'modules seen: ' . implode(',', $s['modules']));
check('3. another module\'s view does not contain them', $other['status'] === 200 && array_intersect($o['ids'], array_filter($c['ids'], fn ($i) => in_array($i, $s['ids'], true))) === [], 'the other view shares ids');
check('4. every id in the module view is in the central list (a scope narrows, never widens)', array_diff($s['ids'], $c['ids']) === [], implode(',', array_diff($s['ids'], $c['ids'])));
check('7a. the filter facets list the module views', $facets['status'] === 200 && in_array($scope, array_column((array) ($facets['json']['data']['scopes'] ?? []), 'key'), true), 'status ' . $facets['status']);
$bad = ask('/api/audit/events?scope=no-such-module', 'a_admin');
check('7b. an unknown module view is refused with 422, not an empty list', $bad['status'] === 422, 'status ' . $bad['status']);

$empCentral = ask('/api/audit/events', 'a_employee');
$empScoped = ask("/api/audit/events?scope={$scope}", 'a_employee');
check('5. a plain employee is refused by the central list AND the module view (a scope grants nothing)', in_array($empCentral['status'], [401, 403], true) && in_array($empScoped['status'], [401, 403], true), $empCentral['status'] . '/' . $empScoped['status']);

$bCentral = entries(ask('/api/audit/events?limit=100', 'b_admin'));
$bScoped = entries(ask("/api/audit/events?limit=100&scope={$scope}", 'b_admin'));
check('6. the other organisation\'s administrator sees none of organisation A\'s events, centrally or in the module view', array_intersect($bCentral['ids'], $c['ids']) === [] && array_intersect($bScoped['ids'], $c['ids']) === [], 'shared ids');

echo "\n", $fails === 0 ? "ALL PASS\n" : "{$fails} FAILED\n";
exit($fails === 0 ? 0 : 1);
