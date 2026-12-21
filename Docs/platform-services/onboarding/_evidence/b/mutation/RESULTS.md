# Track B: mutation checks (21 Dec 2026, after the hidden-anchor change AND the ancestor-chain change)

Method, for every row: copy the file to `backup/<id>.<file>.bak` and record its sha256; change ONE protecting line in place; run ONLY the tests that should notice (through `D:/g2g-wpa1-work/phpunit-lock.sh`); require a test count above zero and at least one failure; RESTORE from the backup and check the sha256 equals the backup's. Tooling: `specs.php` (exact search and replacement of each mutation), `b_mutate.php` (apply / restore), `b_run_mutations.sh` (the loop, with a trap that restores if the run is cut off). Raw log: `RESULTS.log`, full output of each run: `out/<id>.txt`.

History kept for honesty: `RESULTS.invalid-first-run.log` (a run where PHPUnit never started, nothing in it counts), `RESULTS.before-ancestor-chain.log` and `RESULTS.before-ancestor-chain.md` (the 29 mutations of the gate as it was before the chain rule), `out_before_chain/` (their output, and the two survivors M10 and M28 below).

M02 and M06 were run again after the FieldsProof rewrite (their line moved into `base()`): 25 tests, 2 failed each, CAUGHT. Baseline before this run: OK (133 tests, 2081 assertions) on `tests/Unit/Onboarding` + `tests/Feature/Onboarding` (`../b_run6_baseline_before_chain_mutations.txt`).

Result: 60 of 60 mutations caught (M01 to M60), 60 of 60 files restored with a matching sha256 (checked again by `b_check_specs.php`: every search string occurs exactly once in the restored files), no survivor left.

TWO MUTATIONS SURVIVED THE FIRST FULL RUN, and were fixed with a test, not waved away:
- M10 (the gate ignores `status` altogether) and M28 (the anchor prefix is `%`) passed all tests (`OK (33 tests, 206 assertions)` and `OK (19 tests, 133 assertions)`, kept in `out_before_chain/M10.survived.txt` and `M28.survived.txt`). Cause: since the chain rule, a status-0 row of a link that is not an anchor is refused TWICE (by the first query, and by the chain, whose rows are the switched-on ones only). Through the whole gate the two layers cannot be told apart, so removing the first layer changed nothing visible. New test `HiddenRightsAnchorsTest::test_the_first_layer_on_its_own_accepts_status_0_only_for_the_anchors` asks the first layer alone (by reflection on the private `menus()`); both mutations now fail it (M10: 34 tests, 1 failed; M28: 20 tests, 1 failed).

| id | protecting layer mutated | file | tests run | result (tests, failures) |
|---|---|---|---|---|
| M01 | (a) tenant filter in rows proofs | Proof/RowsProof.php | ProofsTest | 20, 2 failed: CAUGHT |
| M02 | (a) tenant filter in the fields proof | Proof/FieldsProof.php | ProofsTest | 20, 1 failed: CAUGHT |
| M03 | (a) tenant filter in the people proof | Proof/PeopleProof.php | ProofsTest, OnboardingApiTest | 46, 3 failed: CAUGHT |
| M04 | (a) tenant filter in the event proof | Proof/EventProof.php | ProofsTest | 20, 1 failed: CAUGHT |
| M05 | (b) soft-delete filter in rows proofs | Proof/RowsProof.php | ProofsTest | 20, 2 failed: CAUGHT |
| M06 | (b) soft-delete filter in the fields proof | Proof/FieldsProof.php | ProofsTest | 20, 1 failed: CAUGHT |
| M07 | (b) soft-delete filter in the people proof | Proof/PeopleProof.php | ProofsTest, OnboardingApiTest | 46, 2 failed: CAUGHT |
| M08 | (c) rights check in the gate (the verb is never required) | Visibility/RightsGate.php | VisibilityMatrixTest, HiddenRightsAnchorsTest, MenuChainTest | 33, 8 failed: CAUGHT |
| M09 | (c) the gate asks for `view` instead of the step's verb | Visibility/RightsGate.php | VisibilityMatrixTest, MenuChainTest | 25, 2 failed: CAUGHT |
| M10 | (c) the gate ignores the status of the menu row altogether | Visibility/RightsGate.php | VisibilityMatrixTest, HiddenRightsAnchorsTest, MenuChainTest | first run: SURVIVED (equivalent through the whole gate); after the new layer-1 test: 34, 1 failed: CAUGHT |
| M11 | (c) the gate ignores `visibleToTenant` (menu rows of the links) | Visibility/RightsGate.php | VisibilityMatrixTest, HiddenRightsAnchorsTest, MenuChainTest | 33, 1 failed: CAUGHT |
| M12 | (c) `MenuRight::allowed` reads every profile's rows | app/Support/MenuRight.php | MenuRightAllowedTest, VisibilityMatrixTest, MenuChainTest | 30, 10 failed: CAUGHT |
| M13 | (c) `MenuRight::allowed` ignores the stamped-row preference | app/Support/MenuRight.php | MenuRightAllowedTest, VisibilityMatrixTest, MenuChainTest | 30, 3 failed: CAUGHT |
| M14 | (d) a step is visible only if the role is in its audience | Engine/StepEvaluator.php | VisibilityMatrixTest | 11, 3 failed: CAUGHT |
| M15 | (e) People right gate, layer 1: the route middleware | routes/platform.php | OnboardingApiTest | 26, 1 failed (the route table test): CAUGHT |
| M16 | (e) People right gate, layer 2: the service's own check | OnboardingService.php | OnboardingApiTest | 26, 1 failed (the direct-service test): CAUGHT |
| M17 | (e) People right gate, layer 3: `ManageRight` always yes | Visibility/ManageRight.php | OnboardingApiTest | 26, 3 failed: CAUGHT |
| M18 | state rows of another organisation (`StateStore::load` tenant filter) | State/StateStore.php | LifecycleTest | 17, 1 failed: CAUGHT |
| M19 | a step the person cannot see is "not found" (setState) | OnboardingService.php | OnboardingApiTest, LifecycleTest | 43, 3 failed: CAUGHT |
| M20 | a derived step cannot be acknowledged | OnboardingService.php | OnboardingApiTest | 26, 1 failed: CAUGHT |
| M21 | only a skippable step can be skipped | OnboardingService.php | OnboardingApiTest, LifecycleTest | 43, 2 failed: CAUGHT |
| M22 | group delegates are not people | Proof/PeopleProof.php | ProofsTest, OnboardingApiTest | 46, 2 failed: CAUGHT |
| M23 | people with `status` 0 are not people | Proof/PeopleProof.php | ProofsTest, OnboardingApiTest | 46, 2 failed: CAUGHT |
| M24 | a per-user rows proof reads only the asker's rows | Proof/RowsProof.php | ProofsTest, LifecycleTest | 37, 3 failed: CAUGHT |
| M25 | an organisation step's manual state is stored for the organisation (user 0) | OnboardingService.php | LifecycleTest, OnboardingApiTest | 43, 6 failed: CAUGHT |
| M26 | hidden anchors: the three exact links are not accepted at status 0 | Visibility/RightsGate.php | HiddenRightsAnchorsTest | 8, 3 failed: CAUGHT |
| M27 | hidden anchors: the `/platform-services/` prefix is not accepted at status 0 | Visibility/RightsGate.php | HiddenRightsAnchorsTest | 8, 6 failed: CAUGHT |
| M28 | hidden anchors: the prefix is `%` (every link accepted at status 0) | Visibility/RightsGate.php | HiddenRightsAnchorsTest, VisibilityMatrixTest | first run: SURVIVED (equivalent through the whole gate); after the new layer-1 test: 20, 1 failed: CAUGHT |
| M29 | the gate shows soft-deleted menu rows | Visibility/RightsGate.php | VisibilityMatrixTest, HiddenRightsAnchorsTest, MenuChainTest | 33, 1 failed: CAUGHT |
| M30 | CHAIN: no chain check at all | Visibility/RightsGate.php | MenuChainTest, VisibilityMatrixTest | 25, 8 failed: CAUGHT |
| M31 | CHAIN: the tenant filter on the rows of the chain (`visibleToTenant`) | Visibility/RightsGate.php | MenuChainTest | 14, 3 failed: CAUGHT |
| M32 | CHAIN: the view right on the chain and on the row itself | Visibility/RightsGate.php | MenuChainTest | 14, 4 failed: CAUGHT |
| M33 | CHAIN: the view right on the PARENTS only (the row's own still checked) | Visibility/RightsGate.php | MenuChainTest | 14, 3 failed: CAUGHT |
| M34 | CHAIN: `status = 1` on the rows of the chain | Visibility/RightsGate.php | MenuChainTest | 14, 3 failed: CAUGHT |
| M35 | CHAIN: soft-deleted rows in the chain (`withTrashed`) | Visibility/RightsGate.php | MenuChainTest | 14, 2 failed: CAUGHT |
| M36 | CHAIN: the sidebar drops a container with no reachable child | Visibility/RightsGate.php | MenuChainTest | 14, 1 failed: CAUGHT |
| M37 | CHAIN: a NULL parent id counts as a root | Visibility/RightsGate.php | MenuChainTest | 14, 1 failed: CAUGHT |
| M38 | CHAIN: the hidden anchors are no longer exempt from the chain | Visibility/RightsGate.php | MenuChainTest, HiddenRightsAnchorsTest | 22, 2 errors + 6 failed: CAUGHT |
| M39 | CHAIN: a missing parent counts as a root | Visibility/RightsGate.php | MenuChainTest | 14, 4 failed: CAUGHT |
| M44 | ZERO RULE: `counted()` at zero says nothing (guard removed) | Proof/ProofResult.php | ProofsTest, LifecycleTest | 44, 2 failed: CAUGHT |
| M45 | ZERO RULE: `numbers()` at zero says nothing | Proof/ProofResult.php | ProofsTest, LifecycleTest | 44, 2 failed: CAUGHT |
| M46 | NON-ZERO RULE: `counted()` between nothing and enough keeps have/need | Proof/ProofResult.php | ProofsTest, OnboardingApiTest | 53, 5 failed: CAUGHT |
| M47 | NON-ZERO RULE: `numbers()` keeps have/need | Proof/ProofResult.php | ProofsTest | 27, 3 failed: CAUGHT |
| M48 | ZERO RULE: the standard roles proof at zero | Proof/Custom/StandardRolesProof.php | ProofsTest | 27, 1 failed: CAUGHT |
| M49 | ZERO RULE: the usable ratings proof (organisation) at zero | Proof/Custom/UsableRatingsProof.php | ProofsTest | 27, 1 failed: CAUGHT |
| M50 | ZERO RULE: the usable ratings proof (the person) at zero | Proof/Custom/MyUsableRatingsProof.php | ProofsTest | 27, 1 failed: CAUGHT |
| M51 | ZERO RULE: the event proof at zero | Proof/EventProof.php | ProofsTest | 27, 1 failed: CAUGHT |
| M52 | ZERO RULE: rows without a noun at zero | Proof/RowsProof.php | ProofsTest, LifecycleTest | 44, 2 failed: CAUGHT |
| M53 | STATUSESFOR: a step the person may not see is returned | OnboardingService.php | StatusesForTest | 12, 5 failed: CAUGHT |
| M54 | STATUSESFOR: a prerequisite is ignored (waiting never decided) | Engine/StepEvaluator.php | StatusesForTest, LifecycleTest | 29, 1 error + 6 failed: CAUGHT |
| M55 | STATUSESFOR: one visibility context per key (cost grows with the keys) | OnboardingService.php | StatusesForTest | 12, 4 failed: CAUGHT |
| M56 | STATUSESFOR: proves every visible step, not only the ones asked for | OnboardingService.php | StatusesForTest | 12, 3 failed: CAUGHT |
| M57 | STATUSESFOR: answers a person with no role | OnboardingService.php | StatusesForTest | 12, 1 failed: CAUGHT |
| M58 | READINESS: no gate rows is not done again (the old false prompt) | Proof/Custom/ReadinessGatesProof.php | ProofsTest | 27, 2 failed: CAUGHT |
| M59 | READINESS: a gate held back is no longer not done | Proof/Custom/ReadinessGatesProof.php | ProofsTest | 27, 1 failed: CAUGHT |
| M60 | READINESS: rows present and none held back is not done | Proof/Custom/ReadinessGatesProof.php | ProofsTest | 27, 1 failed: CAUGHT |
| M40 | FIELDS detail: "Not started yet" when there is no row | Proof/FieldsProof.php | ProofsTest | 25, 1 failed: CAUGHT |
| M41 | FIELDS detail: reports have/need again (the screen would print "Found 1 of 1") | Proof/FieldsProof.php | ProofsTest | 25, 1 failed: CAUGHT |
| M42 | FIELDS detail: names ALL columns as blank instead of the blank ones | Proof/FieldsProof.php | ProofsTest | 25, 2 failed: CAUGHT |
| M43 | FIELDS detail: the row closest to complete speaks | Proof/FieldsProof.php | ProofsTest | 25, 1 failed: CAUGHT |

Not mutated, and why: the cycle guard (`isset($seen[$current])`). Removing it makes the loop in `reachable()` run for ever on a circle of parent ids, which would hang the test run for every session, not fail it. The circle cases are tested (`MenuChainTest::test_a_row_with_no_parent_or_a_missing_parent_or_a_circle_is_hidden_and_never_loops_or_fails`, three kinds of circle, each of which would not return without the guard) but not by a mutation.

Findings from making this table: the People right has three separate protecting pieces (route middleware, the service's own check, `ManageRight`), so HTTP tests alone cannot tell if one is removed; a route-table test and a direct-service test exist for that. And: a layer that is made redundant by a later one (M10, M28 after the chain rule) survives a mutation of the whole gate; it has to be asked on its own.
