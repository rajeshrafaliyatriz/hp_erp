Wave 2 gates of the interviewer programme, 26 Dec 2026 (clean detached worktrees on D:/dev/w1-scratch, a REAL copy of vendor / a node_modules junction, no .env: a throwaway APP_KEY).

BACK END (php, in-memory sqlite, tests/Feature/Talent file by file + the pinned folders): origin/Milan-2 + S0 + S1 + S2 + S3 + S4 (head 81bb7080c)
  110 targets, 2,069 tests, 29,241 assertions, 0 failures   (GATE-W2-final-be-S0-S4.txt; the baseline of pristine origin/Milan-2 was 87 / 1,736 / 25,349, 0 failures)
  S3 alone, earlier, in the same clean tree: 22 targets, 399 tests, 6,211 assertions, 0 failures   (GATE-W2-S3-targeted-be.txt)
  The throttle fix (c2d85eb72 / f8fd16a4b in the clean tree) was added afterwards: its test and the public-route suites pass.

FRONT END (node --import tsx --test, fake DOM; origin/milan1 ceec8e34 + S1 + S2 + S3/S4, head da0fa6d4):
  extra files 37/37, lib/talent whole folder 1,615/1,615, lib/hrms 112/112, lib/organization + lib/fields 78/78, kit 49/49, competency 27/27, lib/platform + automation 46/48:
  THE TWO FAILURES ARE NOT FROM THIS WORK (lib/platform/registry-onboarding.test.tsx, "the strip keeps its Knowledge Graph pill": identical on pristine origin/milan1 ceec8e34).

NOT RUN: a browser, a real model call, any migration on a real database (the migrations 2027_02_04_080000 ... 120000 are not applied anywhere).
