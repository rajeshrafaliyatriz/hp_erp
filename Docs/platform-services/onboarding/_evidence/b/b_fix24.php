<?php
$f = __DIR__ . '/mutation/RESULTS.md';
$s = file_get_contents($f);
$rows = "| M53 | STATUSESFOR: a step the person may not see is returned | OnboardingService.php | StatusesForTest | 12, 5 failed: CAUGHT |
| M54 | STATUSESFOR: a prerequisite is ignored (waiting never decided) | Engine/StepEvaluator.php | StatusesForTest, LifecycleTest | 29, 1 error + 6 failed: CAUGHT |
| M55 | STATUSESFOR: one visibility context per key (cost grows with the keys) | OnboardingService.php | StatusesForTest | 12, 4 failed: CAUGHT |
| M56 | STATUSESFOR: proves every visible step, not only the ones asked for | OnboardingService.php | StatusesForTest | 12, 3 failed: CAUGHT |
| M57 | STATUSESFOR: answers a person with no role | OnboardingService.php | StatusesForTest | 12, 1 failed: CAUGHT |
| M58 | READINESS: no gate rows is not done again (the old false prompt) | Proof/Custom/ReadinessGatesProof.php | ProofsTest | 27, 2 failed: CAUGHT |
| M59 | READINESS: a gate held back is no longer not done | Proof/Custom/ReadinessGatesProof.php | ProofsTest | 27, 1 failed: CAUGHT |
| M60 | READINESS: rows present and none held back is not done | Proof/Custom/ReadinessGatesProof.php | ProofsTest | 27, 1 failed: CAUGHT |
";
$s = str_replace("| M40 | FIELDS detail:", $rows . "| M40 | FIELDS detail:", $s, $c1);
$s = str_replace('52 of 52 mutations caught (M01 to M52), 52 of 52 files restored', '60 of 60 mutations caught (M01 to M60), 60 of 60 files restored', $s, $c2);
file_put_contents($f, $s);
echo "$c1 $c2\n";
$p = __DIR__ . '/PROGRESS-B.md';
$t = file_get_contents($p);
$t = str_replace('52 of 52 mutations caught and restored; final run OK (236 tests, 3880 assertions) in b_run9_final_zero_rule.txt', '60 of 60 mutations caught and restored; final runs OK (255 tests, 4217 assertions: b_run11_final_four_suites.txt; 41 tests, 1250 assertions: b_run12_named_files.txt)', $t);
$t .= "- READINESS: `ReadinessGatesProof` is done when NO gate is held back, including an organisation with no gate rows (the daily job makes them; no screen can). With no rows: done, no sentence, no numbers.\n- `OnboardingService::statusesFor(Viewer, list<string> keys)`: the entries `journey()` presents, for the requested keys the person may see only, from ONE visibility context (menu rows 1, tree 1, rights at most 3, state 1); `NextStepsService` asks it once for its mapped keys. Characterisation before/after in `switch/` (r0 = before, r1 = after the readiness fix, r2 = after the switch).\n";
file_put_contents($p, $t);
