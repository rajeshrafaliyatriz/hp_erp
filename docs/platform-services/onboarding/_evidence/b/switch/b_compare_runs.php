<?php
// usage: php b_compare_runs.php <runA.txt> <runB.txt>
// Compares two outputs of a_before_after.php viewer by viewer. The OLD list of a viewer is untouched by anything we change, so it is the CONTROL for data drift on the shared dev
// database (another session's sentinel organisations move between runs): a viewer whose OLD list changed between the runs is "drift" and says nothing about the code.
// For every viewer whose OLD list is identical in both runs, the NEW list must be identical too, or the keys that differ are printed.
[$a, $b] = [parse($argv[1]), parse($argv[2])];

function parse(string $file): array
{
    $viewers = [];
    $current = null;
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^(t\d+\s+u\d+)\s+p\d+\s+(\S+)/', $line, $m)) {
            $current = preg_replace('/\s+/', ' ', $m[1]) . ' ' . $m[2];
            $viewers[$current] = ['old' => null, 'new' => null];
        } elseif ($current && preg_match('/^\s+old:\s*(.*?)\s+dismissed=/', $line, $m)) {
            $viewers[$current]['old'] = $m[1] === '(none)' ? [] : array_map('trim', explode(',', $m[1]));
        } elseif ($current && preg_match('/^\s+new:\s*(.*?)\s+dismissed=/', $line, $m)) {
            $viewers[$current]['new'] = $m[1] === '(none)' ? [] : array_map('trim', explode(',', $m[1]));
        } elseif (str_starts_with($line, 'SUMMARY')) {
            $current = null;
        }
    }

    return $viewers;
}

$same = $drift = $changed = $missing = 0;
$lines = [];
foreach ($a as $who => $x) {
    if (! isset($b[$who])) {
        $missing++;

        continue;
    }
    $y = $b[$who];
    if ($x['old'] !== $y['old']) {
        $drift++;
        $lines[] = sprintf('DRIFT   %-26s old list moved by itself: [%s] -> [%s]; new [%s] -> [%s]', $who, implode(',', $x['old']), implode(',', $y['old']), implode(',', $x['new']), implode(',', $y['new']));

        continue;
    }
    if ($x['new'] === $y['new']) {
        $same++;

        continue;
    }
    $changed++;
    $lines[] = sprintf('CHANGED %-26s new list: [%s] -> [%s]   removed: [%s] added: [%s]', $who, implode(',', $x['new']), implode(',', $y['new']), implode(',', array_diff($x['new'], $y['new'])), implode(',', array_diff($y['new'], $x['new'])));
}

echo implode("\n", $lines), "\n";
printf("viewers compared: %d   identical (old and new): %d   drift (old list moved, not our code): %d   CHANGED (old identical, new differs): %d   missing in run B: %d\n", count($a), $same, $drift, $changed, $missing);
