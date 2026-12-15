<?php
/**
 * WHAT THE COVERAGE FLOOR ADDS (15 Dec 2026), from the generated route universe. Reads `route-universe-dev.json` (written by au_route_universe.php, so run that first) and applies the
 * floor's OWN rules (App\Domain\Audit\Floor\ChangeFloor::skippedPath and ::readsOnly, the same code and the same config) to every mutating route that writes no event of its own.
 *
 *   php docs/platform-services/audit-log/_evidence/coverage/au_floor_coverage.php
 *
 * Output: floor-coverage.md next to this file. It is a STATIC estimate: it cannot know which request carries a token (the floor only sees requests that do) and treats every `api/*` route
 * as able to. Said plainly in the output.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Audit\Floor\ChangeFloor;

$routes = json_decode(file_get_contents(__DIR__ . '/route-universe-dev.json'), true);
$modules = [];
$totals = ['mutating' => 0, 'own_event' => 0, 'floor' => 0, 'web_only' => 0, 'skipped_path' => 0, 'reads_only' => 0, 'dead_route' => 0];

foreach ($routes as $r) {
    $m = (string) ($r['module'] ?? '(none)');
    $modules[$m] ??= $totals;
    $class = (string) $r['classification'];
    $bucket = null;

    $totals['mutating']++;
    $modules[$m]['mutating']++;

    if (in_array($class, ['recorded', 'delegated'], true)) {
        $bucket = 'own_event';
    } elseif ($class === 'method-missing') {
        $bucket = 'dead_route';
    } else {
        $uri = (string) $r['uri'];
        $action = (string) ($r['action'] ?? '');

        if (! str_starts_with($uri, 'api/')) {
            $bucket = 'web_only';
        } elseif (ChangeFloor::skippedPath($uri)) {
            $bucket = 'skipped_path';
        } elseif (ChangeFloor::readsOnly($action)) {
            $bucket = 'reads_only';
        } else {
            $bucket = 'floor';
        }
    }

    $totals[$bucket]++;
    $modules[$m][$bucket]++;
}

$pct = fn (int $n) => $totals['mutating'] > 0 ? sprintf('%.1f%%', 100 * $n / $totals['mutating']) : '0%';
$md = "# What the coverage floor adds (generated)\n\nGenerated `" . date('c') . "` by `au_floor_coverage.php` from `route-universe-dev.json` (the route table of the working tree, " . $totals['mutating'] . " mutating routes). **Static estimate** (`inferred`): it applies the floor's own skip and read-only rules to each route and assumes every `api/*` route can carry a token; the real proof is `_evidence/oracle/au_oracle.php` on the running stack.\n\n";
$md .= "| What | Routes | Share |\n| --- | --- | --- |\n";
$md .= '| mutating routes | ' . $totals['mutating'] . " | 100% |\n";
$md .= '| write an audit event of their own (recorded or delegated) | ' . $totals['own_event'] . ' | ' . $pct($totals['own_event']) . " |\n";
$md .= '| **covered by the floor** (a coarse "made a change in X: Y" line, no values) | ' . $totals['floor'] . ' | ' . $pct($totals['floor']) . " |\n";
$md .= '| not counted: a web page, not an `api/` route (covered only when the call carries a token parameter; a Blade page that signs in by session is NOT covered) | ' . $totals['web_only'] . ' | ' . $pct($totals['web_only']) . " |\n";
$md .= '| not covered: skipped on purpose (sign-in, password, search, export, preview and the like) | ' . $totals['skipped_path'] . ' | ' . $pct($totals['skipped_path']) . " |\n";
$md .= '| not covered: the action only reads (named like a read) | ' . $totals['reads_only'] . ' | ' . $pct($totals['reads_only']) . " |\n";
$md .= '| not reachable: the route names a controller method that does not exist | ' . $totals['dead_route'] . ' | ' . $pct($totals['dead_route']) . " |\n\n";
$md .= "Never covered by either: changes with no HTTP request (artisan, queue, scheduler), anonymous public forms (no token), and a refused request (the floor writes only successes).\n\n";
$md .= "## By module (controller namespace)\n\n| module | mutating | own event | floor | web only | skipped | reads only | dead |\n| --- | --- | --- | --- | --- | --- | --- | --- |\n";
uasort($modules, fn ($a, $b) => $b['mutating'] <=> $a['mutating']);
foreach ($modules as $name => $t) {
    $md .= "| {$name} | {$t['mutating']} | {$t['own_event']} | {$t['floor']} | {$t['web_only']} | {$t['skipped_path']} | {$t['reads_only']} | {$t['dead_route']} |\n";
}

file_put_contents(__DIR__ . '/floor-coverage.md', $md);
echo json_encode($totals) . "\n";
