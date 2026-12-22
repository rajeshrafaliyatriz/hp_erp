<?php
// Routes whose controller class or method does not exist (static check, no DB, no request).
// Input: Docs/lms-audit/_evidence/route-list-full.json. Output: dangling-routes.json
require __DIR__ . '/../../../../vendor/autoload.php';
$routes = json_decode(file_get_contents(__DIR__ . '/../route-list-full.json'), true);
$bad = [];
$checked = 0;
foreach ($routes as $r) {
    $a = $r['action'];
    if (!is_string($a) || $a === 'Closure' || strpos($a, '@') === false) {
        if (is_string($a) && $a !== 'Closure' && class_exists($a)) {
            // invokable controller
            if (!method_exists($a, '__invoke')) {
                $bad[] = ['uri' => $r['uri'], 'method' => $r['method'], 'action' => $a, 'why' => 'no __invoke'];
            }
            $checked++;
        }
        continue;
    }
    [$cls, $m] = explode('@', $a, 2);
    $checked++;
    if (!class_exists($cls)) {
        $bad[] = ['uri' => $r['uri'], 'method' => $r['method'], 'action' => $a, 'why' => 'class missing'];
    } elseif (!method_exists($cls, $m)) {
        $bad[] = ['uri' => $r['uri'], 'method' => $r['method'], 'action' => $a, 'why' => 'method missing'];
    }
}
file_put_contents(__DIR__ . '/../dangling-routes.json', json_encode($bad, JSON_PRETTY_PRINT));
echo "checked=$checked dangling=" . count($bad) . "\n";
$by = [];
foreach ($bad as $b) {
    $k = explode('@', $b['action'])[0];
    $by[$k] = ($by[$k] ?? 0) + 1;
}
arsort($by);
foreach (array_slice($by, 0, 30, true) as $k => $n) echo "$n  $k\n";
