Wave 1 gates of the interviewer programme, 26 Dec 2026 (clean detached worktrees on D:\dev\w1-scratch, a REAL copy of vendor / a node_modules junction, no .env: a throwaway APP_KEY).

BACK END (php, in-memory sqlite, one PHPUnit process at a time, tests/Feature/Talent file by file + the pinned folders):
  baseline  pristine origin/Milan-2 19583806f ............ 87 targets, 1,736 tests, 25,349 assertions, 0 failures   (GATE-W1-baseline-be-pristine-origin-Milan-2.txt)
  final     origin/Milan-2 + S0 + S1 + S2 (head 01d5b1dad) 98 targets, 1,966 tests, 27,719 assertions, 0 failures   (GATE-W1-final-be-S0-S1-S2.txt)
            (the new S1 / S2 test files are named first as extra targets and then run again in the folder sweep: some tests are counted twice)

FRONT END (node --import tsx --test, fake DOM, in the scratch tree origin/milan1 ceec8e34 + S1 + S2, head 1daac06e):
  extra (the new tests) 80/80, lib/talent whole folder 1,523/1,523, lib/hrms drawer + hire terms 112/112, lib/organization + lib/fields pins 78/78, dashboard kit + scaffolds 49/49, competency cmB 27/27,
  lib/platform + automation pins 46/48. THE TWO FAILURES ARE NOT FROM THIS WORK: lib/platform/registry-onboarding.test.tsx ("the strip keeps its Knowledge Graph pill") fails identically on the pristine origin/milan1 ceec8e34
  (the other session's Platform Services strip).  (GATE-W1-final-fe-S1-S2.txt)

NOT RUN: a browser, a real model call, any migration on a real database (the wave 1 migrations 2027_02_04_080000 and 2027_02_04_090000 are not applied anywhere).
