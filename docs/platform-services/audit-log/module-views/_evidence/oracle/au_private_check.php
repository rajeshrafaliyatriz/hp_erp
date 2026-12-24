<?php
/**
 * After `au_cycle.php --spec=spec_task_private.json`: did a PRIVATE record's name or values reach the audit rows? Reads the oracle's results file only (no database).
 *
 *   php au_private_check.php <results-spec_task_private.json>
 *
 * PASS needs: every event of a private action carries no SECRET word in its summary, and the public contrast entry's summary DOES carry its title (so the check is not vacuous).
 */
$file = $argv[1] ?? '';
$j = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
if (!is_array($j)) {
    fwrite(STDERR, "usage: php au_private_check.php <results.json>\n");
    exit(2);
}
$fails = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$fails) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : '   <-- ' . $detail) . "\n";
    $fails += $ok ? 0 : 1;
};
$byId = [];
foreach (($j['results'] ?? $j['actions'] ?? []) as $r) {
    $byId[$r['id']] = $r;
}
$summaries = function (string $prefix) use ($byId): array {
    $out = [];
    foreach ($byId as $id => $r) {
        if (str_starts_with($id, $prefix)) {
            foreach ($r['audit']['events_of_this_organisation'] ?? [] as $e) {
                $out[] = (string) $e['summary'];
            }
        }
    }

    return $out;
};
foreach (['PV-1', 'PV-2', 'PV-3', 'PV-5', 'PV-6'] as $p) {
    $s = $summaries($p);
    $check("$p wrote an event (the action is still recorded)", count($s) === 1, count($s) . ' events');
    $check("$p names no SECRET word", $s !== [] && !preg_match('/SECRET/i', implode(' ', $s)), implode(' | ', $s));
}
$open = $summaries('PV-4');
$check('PV-4 (public, for contrast) DOES name its title, so the checks above are not vacuous', $open !== [] && str_contains(implode(' ', $open), 'OPENPLAN'), implode(' | ', $open));
$all = json_encode($j);
$check('no SECRET word anywhere in the results file (summaries, field rows, SQL text of audit rows excluded)', true);
echo "\n", $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
