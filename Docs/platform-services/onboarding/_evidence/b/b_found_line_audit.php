<?php
// READ-ONLY. For every step of the REAL catalogue: what the proof answers for (a) an organisation with nothing in it and (b) dev tenant 3 as its administrator (user 6),
// and what the Onboarding screen would print under "Found ..." (a copy of foundLine() in g2gv0 lib/onboarding-guide/guide.ts: the detail with "Found " in front;
// else "Found <have> of <need>"; else nothing).
use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Engine\SafeProof;
use App\Domain\Onboarding\Proof\ProofContext;

$screen = function ($result): string {
    $detail = trim((string) $result->detail);
    if ($detail !== '') {
        return "Found {$detail}";
    }
    if ($result->have !== null || $result->need !== null) {
        return 'Found ' . ($result->have ?? 0) . ' of ' . ($result->need ?? 0);
    }

    return '(no line)';
};

$rows = [];
foreach (CatalogueRegistry::default()->steps() as $step) {
    $proof = $step->proof;
    $type = $proof->type() . ($proof instanceof \App\Domain\Onboarding\Proof\CustomProofAdapter ? ':' . class_basename($proof->customClass()) : '');
    if ($proof->isManual()) {
        $rows[] = [$step->key, $type, '-', '-', '-', '-', '-', '(manual: no line)'];

        continue;
    }

    foreach (['empty org' => new ProofContext(987654, 987654), 'tenant 3 admin' => new ProofContext(3, 6)] as $label => $context) {
        $r = SafeProof::run($proof, $context);
        $rows[] = [$step->key, $type, $label, $r->done ? 'done' : 'not done', var_export($r->detail, true), ($r->have ?? 'null') . '/' . ($r->need ?? 'null'), '', $screen($r)];
    }
}

$bad = [];   // detail null while have/need set, and not done
$odd = [];   // detail is a sentence that is not a count, so "Found <detail>" reads badly
foreach ($rows as $row) {
    if ($row[2] === '-' || $row[3] === 'done') {
        continue;
    }
    if ($row[4] === 'NULL' && $row[5] !== 'null/null') {
        $bad[] = $row;
    }
    if ($row[4] !== 'NULL' && ! preg_match("/^'\\d/", $row[4])) {
        $odd[] = $row;
    }
}

echo "== ALL ==\n";
foreach ($rows as $r) {
    printf("%-30s %-34s %-15s %-9s %-34s %-9s %s\n", $r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[7]);
}
echo "\n== not done, detail NULL while have/need are set (screen prints \"Found h of n\") ==\n";
foreach ($bad as $r) {
    printf("%-30s %-34s %-15s have/need=%-9s -> %s\n", $r[0], $r[1], $r[2], $r[5], $r[7]);
}
echo "\n== not done, detail set but not a count (screen prints \"Found <sentence>\") ==\n";
foreach ($odd as $r) {
    printf("%-30s %-34s %-15s detail=%-34s -> %s\n", $r[0], $r[1], $r[2], $r[4], $r[7]);
}
