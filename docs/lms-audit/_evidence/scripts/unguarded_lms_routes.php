<?php
// Static: for every LMS-area api/* route whose ROUTE middleware is only ['api'], does the controller METHOD
// (or the controller constructor / a trait it calls) reference any identity or guard helper?
// A method with none is a candidate for "reachable without a token". Candidates are READ BY HAND afterwards.
require __DIR__ . '/../../../../vendor/autoload.php';
$routes = json_decode(file_get_contents(__DIR__ . '/../route-list-full.json'), true);
$needles = ['guardLms', 'lmsIdentity', 'guardApiToken', 'resolveApiIdentity', 'tenantId(', 'lmsTenantId', 'bearerToken', 'PersonalAccessToken', 'Auth::', 'auth()', 'findToken', 'currentUser', 'authUser', 'user()'];
$out = [];
foreach ($routes as $r) {
    $u = $r['uri'];
    if (!str_starts_with($u, 'api/')) continue;
    if (!preg_match('#^api/(lms|lmsAssignment|enroll|enrolled_courses|available_courses|skill-development|verify/certificate|competency/(course-|learning-assign))#', $u)) continue;
    $mw = array_values(array_filter($r['middleware'] ?? [], fn($m) => $m !== 'api'));
    $a = $r['action'];
    if (!is_string($a) || !str_contains($a, '@')) { $out[] = ['uri' => $u, 'method' => $r['method'], 'action' => (string)$a, 'route_mw' => $mw, 'verdict' => 'closure/unknown']; continue; }
    [$cls, $m] = explode('@', $a, 2);
    if (!class_exists($cls) || !method_exists($cls, $m)) continue;
    $rm = new ReflectionMethod($cls, $m);
    $lines = file($rm->getFileName());
    $body = implode('', array_slice($lines, $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
    $hit = [];
    foreach ($needles as $n) if (str_contains($body, $n)) $hit[] = $n;
    $rc = new ReflectionClass($cls);
    $ctorHit = false;
    if ($rc->hasMethod('__construct')) {
        $c = $rc->getMethod('__construct');
        $cb = implode('', array_slice(file($c->getFileName()), $c->getStartLine() - 1, $c->getEndLine() - $c->getStartLine() + 1));
        foreach ($needles as $n) if (str_contains($cb, $n)) $ctorHit = true;
    }
    $guardedByRoute = (bool) array_filter($mw, fn($x) => preg_match('/(Auth|auth|RequireAnyAccess|sanctum|ProfileGate|SubjectGate|token|profile|platformright|capgate)/i', $x));
    $out[] = ['uri' => $u, 'method' => str_replace('|HEAD', '', $r['method']), 'action' => substr($a, strrpos($a, chr(92)) + 1), 'route_mw' => $mw, 'body_helpers' => $hit, 'ctor_helper' => $ctorHit,
              'verdict' => ($guardedByRoute || $hit || $ctorHit) ? 'guarded' : 'NO GUARD FOUND'];
}
file_put_contents(__DIR__ . '/../unguarded-lms-candidates.json', json_encode($out, JSON_PRETTY_PRINT));
$by = []; foreach ($out as $o) $by[$o['verdict']] = ($by[$o['verdict']] ?? 0) + 1;
echo json_encode($by) . "\n";
foreach ($out as $o) if ($o['verdict'] !== 'guarded') echo "{$o['method']} {$o['uri']} -> {$o['action']}  [{$o['verdict']}]\n";
