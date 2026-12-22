<?php
$f = __DIR__ . '/mutation/RESULTS.md';
$s = file_get_contents($f);
$s = str_replace('Result: 39 of 39 mutations caught, 39 of 39 files restored with a matching sha256', 'Result: 43 of 43 mutations caught (M01 to M43), 43 of 43 files restored with a matching sha256', $s, $c1);
$s = str_replace("| M39 | CHAIN: a missing parent counts as a root | Visibility/RightsGate.php | MenuChainTest | 14, 4 failed: CAUGHT |",
"| M39 | CHAIN: a missing parent counts as a root | Visibility/RightsGate.php | MenuChainTest | 14, 4 failed: CAUGHT |
| M40 | FIELDS detail: \"Not started yet\" when there is no row | Proof/FieldsProof.php | ProofsTest | 25, 1 failed: CAUGHT |
| M41 | FIELDS detail: reports have/need again (the screen would print \"Found 1 of 1\") | Proof/FieldsProof.php | ProofsTest | 25, 1 failed: CAUGHT |
| M42 | FIELDS detail: names ALL columns as blank instead of the blank ones | Proof/FieldsProof.php | ProofsTest | 25, 2 failed: CAUGHT |
| M43 | FIELDS detail: the row closest to complete speaks | Proof/FieldsProof.php | ProofsTest | 25, 1 failed: CAUGHT |", $s, $c2);
$s = str_replace('Baseline before this run: OK (133 tests, 2081 assertions)', 'M02 and M06 were run again after the FieldsProof rewrite (their line moved into `base()`): 25 tests, 2 failed each, CAUGHT. Baseline before this run: OK (133 tests, 2081 assertions)', $s, $c3);
echo "$c1 $c2 $c3\n";
file_put_contents($f, $s);
