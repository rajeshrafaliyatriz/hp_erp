<?php
$root = __DIR__ . '/../../../../../';
$f = $root . 'app/Domain/Onboarding/Proof/Custom/ReadinessGatesProof.php';
$s = file_get_contents($f);
$a = "        \$ready = \$total - \$heldBack;

        return new ProofResult(
            \$total > 0 && \$heldBack === 0,
            \$total === 0 ? null : (\$heldBack === 0 ? 'Nothing is being held back' : \"{\$heldBack} waiting on your data\"),
            \$ready,
            max(\$total, 1),
        );";
$b = "        \$ready = \$total - \$heldBack;
        \$noun = fn (int \$n) => \$n === 1 ? '1 capability' : \"{\$n} capabilities\";

        // the screen reads \"Found <this>\": a count and what it counts, in either case
        return new ProofResult(
            \$total > 0 && \$heldBack === 0,
            \$total === 0 ? 'no capability measured yet' : (\$heldBack === 0 ? \$noun(\$ready) . ' ready' : \$noun(\$heldBack) . ' waiting on your data'),
            \$total === 0 ? null : \$ready,
            \$total === 0 ? null : \$total,
        );";
echo substr_count($s, $a), "\n";
file_put_contents($f, str_replace($a, $b, $s));
