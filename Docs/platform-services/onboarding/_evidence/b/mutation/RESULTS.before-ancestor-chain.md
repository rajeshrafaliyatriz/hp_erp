# Track B: mutation checks (21 Dec 2026)

Method, for every row: copy the file to `backup/<id>.<file>.bak` and record its sha256; change ONE protecting line in place; run ONLY the tests that should notice (through `D:/g2g-wpa1-work/phpunit-lock.sh`); require a test count above zero and at least one failure; RESTORE from the backup and check the sha256 equals the backup's. Tooling: `specs.php` (the exact search and replacement of each mutation), `b_mutate.php` (apply / restore), `b_run_mutations.sh` (the loop, with a trap that restores if the run is cut off). Raw log: `RESULTS.log`, full test output per mutation: `out/<id>.txt`.

A first run of the loop was INVALID (the `out/` folder did not exist, so PHPUnit never started and every line said `summary=[]`): kept as `RESULTS.invalid-first-run.log`; nothing in it counts. Rows M08 to M11 were run a second time after the hidden-anchor change of the gate (CONTRACT section 2, rule 1 amended by the lead); the table gives the second run for those, and M26 to M29 are new with that change.

Baseline before the first valid run: OK (96 tests, 825 assertions). Baseline before the second: OK (119 tests, 2008 assertions, whole `tests/Unit/Onboarding` and `tests/Feature/Onboarding` including Track C's integrity test).

Result: 29 of 29 mutations were caught (at least one test failed each time), 29 of 29 files restored with a matching sha256, no mutation survived. Nothing here was "equivalent" or skipped.

| id | protecting layer mutated | file | tests run | result (tests, failures) |
|---|---|---|---|---|
| M01 | (a) tenant filter in rows proofs | Proof/RowsProof.php | ProofsTest | 20 tests, 2 failed: CAUGHT |
| M02 | (a) tenant filter in the fields proof | Proof/FieldsProof.php | ProofsTest | 20, 1 failed: CAUGHT |
| M03 | (a) tenant filter in the people proof | Proof/PeopleProof.php | ProofsTest, OnboardingApiTest | 46, 3 failed: CAUGHT |
| M04 | (a) tenant filter in the event proof | Proof/EventProof.php | ProofsTest | 20, 1 failed: CAUGHT |
| M05 | (b) soft-delete filter in rows proofs | Proof/RowsProof.php | ProofsTest | 20, 2 failed: CAUGHT |
| M06 | (b) soft-delete filter in the fields proof | Proof/FieldsProof.php | ProofsTest | 20, 1 failed: CAUGHT |
| M07 | (b) soft-delete filter in the people proof | Proof/PeopleProof.php | ProofsTest, OnboardingApiTest | 46, 2 failed: CAUGHT |
| M08 | (c) rights check in the gate (always "held") | Visibility/RightsGate.php | VisibilityMatrixTest, HiddenRightsAnchorsTest | 19, 10 failed: CAUGHT (2nd run) |
| M09 | (c) the gate always asks for `view` instead of the step's right | Visibility/RightsGate.php | VisibilityMatrixTest | 11, 1 error + 6 failed: CAUGHT (the error is a 404 where the test expected a journey: the mutation changed what is shown, which is the point) |
| M10 | (c) the gate ignores the status of the menu row altogether | Visibility/RightsGate.php | VisibilityMatrixTest, HiddenRightsAnchorsTest | 19, 3 failed: CAUGHT (2nd run) |
| M11 | (c) the gate ignores `visibleToTenant` | Visibility/RightsGate.php | VisibilityMatrixTest, HiddenRightsAnchorsTest | 19, 2 failed: CAUGHT (2nd run) |
| M12 | (c) `MenuRight::allowed` reads every profile's rows | app/Support/MenuRight.php | MenuRightAllowedTest, VisibilityMatrixTest | 16, 4 failed: CAUGHT |
| M13 | (c) `MenuRight::allowed` ignores the stamped-row preference | app/Support/MenuRight.php | MenuRightAllowedTest, VisibilityMatrixTest | 16, 2 failed: CAUGHT |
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
| M28 | hidden anchors: the prefix is `%` (every link accepted at status 0) | Visibility/RightsGate.php | HiddenRightsAnchorsTest, VisibilityMatrixTest | 19, 3 failed: CAUGHT |
| M29 | the gate shows soft-deleted menu rows (`withTrashed`) | Visibility/RightsGate.php | VisibilityMatrixTest, HiddenRightsAnchorsTest | 19, 2 failed: CAUGHT |

Two things this table taught while it was being made (both fixed before the valid run): the People right is protected by THREE separate pieces (the route middleware, the service's own check, `ManageRight`), and with the HTTP test alone any one of them could be removed without a failure, because the others still answered 403. M15 and M16 therefore needed two different kinds of test (a route-table test and a direct call of the service); both exist now.
