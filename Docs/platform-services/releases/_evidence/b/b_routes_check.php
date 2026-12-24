<?php
// Track B evidence: the routes of CONTRACT section 6, read from the router itself (app('router')->getRoutes()), NOT from `route:list` (which collapses rows that share a URI).
// Read-only: boots the application and inspects the route table; no database is touched.
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Http\Request;

$failed = false;
$line = function (string $text, bool $ok) use (&$failed) { echo ($ok ? 'PASS  ' : 'FAIL  '), $text, "\n"; if (!$ok) { $failed = true; } };

$found = [];
echo "== every route under api/platform/releases, in the order the router holds them ==\n";
foreach (app('router')->getRoutes()->getRoutes() as $position => $route) {
    if (!str_starts_with($route->uri(), 'api/platform/releases')) { continue; }
    $key = $route->methods()[0] . ' /' . $route->uri();
    $middleware = array_map(fn ($m) => is_string($m) ? str_replace('App\\Http\\Middleware\\', '', $m) : 'closure', $route->gatherMiddleware());
    $found[$key] = ['position' => $position, 'action' => class_basename($route->getActionName()), 'middleware' => $middleware, 'where' => $route->wheres];
    printf("#%-4d %-6s %-52s -> %-28s [%s]%s\n", $position, $route->methods()[0], '/' . $route->uri(), class_basename($route->getActionName()), implode(', ', $middleware), $route->wheres ? '  where ' . json_encode($route->wheres) : '');
}

echo "\n== CONTRACT section 6: the ten routes ==\n";
$expect = [
    'GET /api/platform/releases/summary' => false, 'GET /api/platform/releases/search' => false, 'GET /api/platform/releases' => false,
    'GET /api/platform/releases/{version}' => false, 'GET /api/platform/releases/{version}/docs/{slug}' => false,
    'GET /api/platform/releases/modules' => true, 'POST /api/platform/releases' => true, 'PUT /api/platform/releases/{id}' => true,
    'POST /api/platform/releases/{id}/status' => true, 'DELETE /api/platform/releases/{id}' => true,
];
$line('exactly ten routes are declared under api/platform/releases (found ' . count($found) . ')', count($found) === 10);
foreach ($expect as $key => $ownerOnly) {
    $r = $found[$key] ?? null;
    $line("{$key} exists", $r !== null);
    if ($r === null) { continue; }
    $line("  {$key}: AiAuth, AiRateLimit:platform and AiContextHydrator are in front of it", in_array('AiAuth', $r['middleware'], true) && in_array('AiContextHydrator', $r['middleware'], true) && in_array('AiRateLimit:platform', $r['middleware'], true));
    $line("  {$key}: " . ($ownerOnly ? 'platform.owner is on it' : 'no platform.owner and no platformright (the token alone)'), $ownerOnly
        ? in_array('platform.owner', $r['middleware'], true)
        : (!in_array('platform.owner', $r['middleware'], true) && count(array_filter($r['middleware'], fn ($m) => str_starts_with($m, 'platformright'))) === 0));
}

echo "\n== the static paths are declared before the version routes ==\n";
foreach (['summary', 'search', 'modules'] as $static) {
    $line("GET /api/platform/releases/{$static} (#" . $found["GET /api/platform/releases/{$static}"]['position'] . ') is before GET /{version} (#' . $found['GET /api/platform/releases/{version}']['position'] . ')',
        $found["GET /api/platform/releases/{$static}"]['position'] < $found['GET /api/platform/releases/{version}']['position']);
}
$line('the version routes carry a pattern: ' . json_encode($found['GET /api/platform/releases/{version}']['where']), ($found['GET /api/platform/releases/{version}']['where']['version'] ?? '') === '[0-9]+\.[0-9]+\.[0-9]+');
$line('the write routes carry a number pattern on {id}', ($found['PUT /api/platform/releases/{id}']['where']['id'] ?? '') !== '' && ($found['DELETE /api/platform/releases/{id}']['where']['id'] ?? '') !== '' && ($found['POST /api/platform/releases/{id}/status']['where']['id'] ?? '') !== '');

echo "\n== which route answers what (Router::match on a real request, as the framework would) ==\n";
$match = function (string $method, string $uri): string {
    try { return class_basename(app('router')->getRoutes()->match(Request::create($uri, $method))->getActionName()); }
    catch (Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException) { return '405 method not allowed'; }
    catch (Symfony\Component\HttpKernel\Exception\NotFoundHttpException) { return '404 no route'; }
};
foreach ([
    ['GET', '/api/platform/releases/summary', 'ReleaseController@summary'],
    ['GET', '/api/platform/releases/search?q=ab', 'ReleaseController@search'],
    ['GET', '/api/platform/releases/modules', 'ReleaseController@modules'],
    ['GET', '/api/platform/releases', 'ReleaseController@index'],
    ['GET', '/api/platform/releases/1.0.0', 'ReleaseController@show'],
    ['GET', '/api/platform/releases/1.10.0', 'ReleaseController@show'],
    ['GET', '/api/platform/releases/1.0.0/docs/how-releases-work', 'ReleaseController@doc'],
    ['POST', '/api/platform/releases', 'ReleaseController@store'],
    ['PUT', '/api/platform/releases/12', 'ReleaseController@update'],
    ['POST', '/api/platform/releases/12/status', 'ReleaseController@status'],
    ['DELETE', '/api/platform/releases/12', 'ReleaseController@destroy'],
    ['GET', '/api/platform/releases/1.0', '404 no route'],
    ['GET', '/api/platform/releases/1.0.0.0', '404 no route'],
    ['GET', '/api/platform/releases/1.0.0/docs/Not_A_Slug', '404 no route'],
    ['PUT', '/api/platform/releases/summary', '405 method not allowed'],
    ['DELETE', '/api/platform/releases/1.0.0', '405 method not allowed'],
] as [$method, $uri, $expected]) {
    $got = $match($method, $uri);
    $line(sprintf('%-6s %-58s answered by %s', $method, $uri, $got), $got === $expected);
}

echo "\n", $failed ? "RESULT: FAILED\n" : "RESULT: all checks passed\n";
exit($failed ? 1 : 0);
