<?php
/**
 * THE CHANGE ROUTES OF ONE AUDIT MODULE, as the floor sees them (read-only; no database access beyond booting the application).
 *
 *   php au_routes_of.php <audit-module-key> [<audit-module-key> ...]      e.g.  task  support  competency
 *
 * For every mutating API route (POST/PUT/PATCH/DELETE, under api/, not skipped by the floor's path rules, not a read by name) whose floor module is one of the keys, prints:
 *   DECLARED|-    METHOD  uri   Controller@method   [own-event]
 * `DECLARED` = a declaration in app/Domain/Audit/Routes/*.php already covers it. `own-event` = the controller file calls `Audit::event(`, `EventRecorder`, `TaskAuditService`,
 * `GtmAudit`, `LmsAudit` or a `log...Activity` helper somewhere (a hint to read the code, NOT proof that this route records anything).
 * Routes the floor cannot see (session pages: not under api/) are listed at the end as BLIND with their count.
 */
require __DIR__ . '/au_module_common.php';

use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;

au_boot(false);
$wanted = array_slice($argv, 1);

if ($wanted === []) {
    fwrite(STDERR, "usage: php au_routes_of.php <audit-module-key> [...]\n");
    exit(2);
}

$declared = RouteDeclarations::all();
$rows = [];
$blind = 0;
$hint = '/Audit::event\(|EventRecorder|TaskAuditService|GtmAudit|LmsAudit|record(Crm)?Audit\(|log\w*Activity\(/';

foreach (app('router')->getRoutes() as $route) {
    $methods = array_values(array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']));
    if ($methods === []) {
        continue;
    }
    $uri = ltrim($route->uri(), '/');
    $action = $route->getActionName();

    if (!str_starts_with($uri, 'api/')) {
        if (in_array(ChangeFloor::moduleOf($action, $uri), $wanted, true)) {
            $blind++;
        }
        continue;
    }

    $declaredDirect = $declared[$methods[0] . ' ' . $uri] ?? $declared[substr($action, strlen('App\\Http\\Controllers\\'))] ?? null;

    if (ChangeFloor::skippedPath($uri) || (ChangeFloor::readsOnly($action) && $declaredDirect === null)) {
        continue;
    }

    $module = ChangeFloor::moduleOf($action, $uri);
    if (!in_array($module, $wanted, true)) {
        continue;
    }

    $own = '';
    if (str_contains($action, '@')) {
        $class = explode('@', $action)[0];
        try {
            $file = (new ReflectionClass($class))->getFileName();
            $own = $file && preg_match($hint, (string) file_get_contents($file)) ? 'own-event' : '';
        } catch (Throwable) {
        }
    }

    $rows[] = sprintf('%-9s %-6s %-70s %s %s', $declaredDirect !== null ? 'DECLARED' : '-', $methods[0], $uri, substr($action, strlen('App\\Http\\Controllers\\')), $own);
}

sort($rows);
echo implode("\n", $rows), "\n";
echo count($rows), ' change routes (module ' . implode('+', $wanted) . '), ', count(array_filter($rows, fn ($r) => str_starts_with($r, 'DECLARED'))), ' declared; ', $blind, " BLIND session routes the floor cannot see\n";
