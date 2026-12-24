<?php
/**
 * THE COVERAGE CHECKLIST, PER MODULE AND SECTION, FROM THE REAL ROUTE TABLE (21 Dec 2026). Read-only: boots the application, reads the router and the declarations. Re-runnable.
 *
 *   php au_coverage_table.php [--md=<file>] [--json=<file>]
 *
 * For every change route (POST/PUT/PATCH/DELETE) it says how an action on it is recorded, by what the code says (NOT proof: the oracle's verdicts are the proof):
 *   declared      a route declaration (app/Domain/Audit/Routes/*.php): the floor writes a rich event with before/after
 *   own-event     the controller's file calls Audit::event / EventRecorder / TaskAuditService / GtmAudit / LmsAudit / a log...Activity helper (a hint: read the code)
 *   generic       only the floor's generic "a change was made" line (no values)
 *   skipped       the floor skips it by path or by name (sign-in, search, preview, export, a read by POST)
 *   BLIND         not under api/ (a session page): the floor cannot see it
 * grouped by the module view (scope) and the audit section the floor files it under.
 */
require __DIR__ . '/au_module_common.php';

use App\Domain\Audit\AuditScopes;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;

au_boot(false);
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $a, $m)) {
        $opts[$m[1]] = $m[2];
    }
}

$declared = RouteDeclarations::all();
$hint = '/Audit::event\(|EventRecorder|TaskAuditService|GtmAudit|LmsAudit|record(Crm)?Audit\(|log\w*Activity\(|->record\(/';
$fileHint = [];
$rows = [];

foreach (app('router')->getRoutes() as $route) {
    $methods = array_values(array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']));
    if ($methods === []) {
        continue;
    }
    $uri = ltrim($route->uri(), '/');
    $action = $route->getActionName();
    $short = substr($action, strlen('App\\Http\\Controllers\\'));
    $module = ChangeFloor::moduleOf($action, $uri);
    $scope = AuditScopes::scopeOf($module) ?? '(central log only)';

    $isDeclared = isset($declared[$methods[0] . ' ' . $uri]) || isset($declared[$short]);
    $kind = 'generic';

    if (!str_starts_with($uri, 'api/')) {
        $kind = 'BLIND';
    } elseif ($isDeclared) {
        $kind = 'declared';
    } elseif (ChangeFloor::skippedPath($uri) || ChangeFloor::readsOnly($action)) {
        $kind = 'skipped';
    } elseif (str_contains($action, '@')) {
        $class = explode('@', $action)[0];
        if (!array_key_exists($class, $fileHint)) {
            try {
                $file = (new ReflectionClass($class))->getFileName();
                $fileHint[$class] = $file && preg_match($hint, (string) file_get_contents($file)) === 1;
            } catch (Throwable) {
                $fileHint[$class] = false;
            }
        }
        $kind = $fileHint[$class] ? 'own-event' : 'generic';
    }

    $rows[$scope][$module][$kind] = ($rows[$scope][$module][$kind] ?? 0) + 1;
}

$kinds = ['declared', 'own-event', 'generic', 'skipped', 'BLIND'];
$lines = ['| Module view | Audit section | Change routes | Declared (rich event) | Own event (controller) | Generic line only | Skipped (read/sign-in) | BLIND (session page) |', '|---|---|---:|---:|---:|---:|---:|---:|'];
$tot = array_fill_keys($kinds, 0);
$json = [];
ksort($rows);

foreach ($rows as $scope => $modules) {
    ksort($modules);
    foreach ($modules as $module => $counts) {
        $n = array_sum($counts);
        $lines[] = sprintf('| %s | %s | %d | %d | %d | %d | %d | %d |', $scope, $module, $n, ...array_map(fn ($k) => $counts[$k] ?? 0, $kinds));
        foreach ($kinds as $k) {
            $tot[$k] += $counts[$k] ?? 0;
        }
        $json[] = ['scope' => $scope, 'section' => $module, 'routes' => $n] + array_map(fn ($k) => $counts[$k] ?? 0, array_combine($kinds, $kinds));
    }
}

$lines[] = sprintf('| **Total** | | **%d** | **%d** | **%d** | **%d** | **%d** | **%d** |', array_sum($tot), ...array_map(fn ($k) => $tot[$k], $kinds));
$out = implode("\n", $lines) . "\n";

echo $out;

if (!empty($opts['md'])) {
    file_put_contents($opts['md'], "# Coverage checklist per module view and audit section (generated " . date('c') . ")\n\nBy what the code says; the oracle's verdicts are the proof. Re-run: `php au_coverage_table.php --md=<file>`.\n\n" . $out);
}
if (!empty($opts['json'])) {
    file_put_contents($opts['json'], json_encode($json, JSON_PRETTY_PRINT) . "\n");
}
