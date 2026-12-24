<?php
$f = __DIR__ . '/../../../../../app/Domain/Onboarding/Proof/Custom/ReadinessGatesProof.php';
$s = file_get_contents($f);
$a = " * Done only when the organisation has gates at all (a brand-new organisation has none yet, and \"nothing is held back\" about nothing would be a false positive) and none is held
 * back. `have` is the gates that are not held back, `need` is all of them.
 */";
$b = " * Done when NONE is held back, and that includes an organisation that has no gate rows yet. The rows are made by a scheduled job (`readiness:recompute`, daily at 02:00)
 * and no screen can make them, so a step that stayed \"to do\" until the job had run would nag a person about something they cannot act on; the old dashboard checklist said
 * the same (no gate computed means nothing is held back). With no rows it reports no sentence and no numbers; with rows, `have` is the gates that are not held back and
 * `need` is all of them.
 */";
echo substr_count($s, $a), "\n";
$s = str_replace($a, $b, $s);
$a2 = "            \$total > 0 && \$heldBack === 0,";
$b2 = "            \$heldBack === 0,";
echo substr_count($s, $a2), "\n";
$s = str_replace($a2, $b2, $s);
file_put_contents($f, $s);
