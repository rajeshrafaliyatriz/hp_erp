# Track A progress: absorb the old "What to do next" checklist into the onboarding engine

Tags: [V] verified by a command whose output is in this folder, [R] read in source, [I] inferred, [U] unverified.

## Step 0: read and baseline (21 Dec 2026)
- Read CONTRACT.md, 00-PROGRESS.md, CATALOGUE.md, plan D9, NextStepsService, NextStepsController, OrganizationSetupController, OnboardingService, Viewer, StepEvaluator, RightsGate, the engine proofs, the FE panel and service. [R]
- Baseline of the four named test files before any change: 22 tests, 1047 assertions, green [V] (`bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Feature/GroupDelegateNextStepsTest.php tests/Feature/LoginResponseCharacterizationTest.php tests/Feature/MenuRightsEnforcementRulesTest.php tests/Unit/TenantProvisionerAcademicTermTest.php`).
- Old files backed up: `backup/NextStepsService.HEAD.php`, `backup/GroupDelegateNextStepsTest.HEAD.php`, hashes in `backup/sha256-originals.txt`.
- FINDING: `tests/Unit/Onboarding/CatalogueIntegrityTest.php` (Track C's) reads `NextStepsService.php` and requires exactly the 13 old keys as `'key' => '<old key>'`. The adapter keeps its 13 old keys as rows with a `'key'` field, so that guard still holds without editing Track C's file.
- FINDING: `GroupDelegateNextStepsTest` reaches into the OLD private `catalogue()` and the `measure` closures by reflection. It must be rewritten to pin the same behaviour through `forUser()`.

## Step 1: characterisation script (before any change)
- `a_before_after.php`: old class loaded from `git show HEAD:...` under another name; read-only; prints old keys and new keys per viewer and a cause tag per difference.
- CONTROL RUN (old vs the UNCHANGED working copy): `control-quick.txt` (17 viewers) = 0 differences [V]. Full control run: `control-full.txt`.

## Step 2: the adapter, its tests, the mutation proofs (21 Dec 2026)
- `app/Services/Onboarding/NextStepsService.php` rewritten as an adapter [R/V]: 13 old keys in a `STEPS` table (rows with a `'key'` so Track C's `CatalogueIntegrityTest` keeps guarding the list), `forUser()` asks `OnboardingService::journey()` for the journeys that can hold a mapped step for the person's role, returns only `todo` steps in the panel's old order, same response shape; `dismiss()`/`restore()` unchanged (rows keep the old keys); `enable_modules` is the one local rule.
- `tests/Feature/GroupDelegateNextStepsTest.php` rewritten to pin what the person sees through `forUser()` over the REAL catalogue (5 tests); the delegate pin was shown to bite on the marker alone (what-if run with the marker column unknown: 1 failure).
- `tests/Feature/Onboarding/NextStepsAdapterTest.php`: 18 tests, 191 assertions green [V].
- Mutation proofs (`mutation-run.txt`, helper `a_mutate.php`, backup + sha256 verified after each): M1 leak (SURVIVED the first time: the missing menu row hid it; the test now creates the rows, killed on re-run), M1b role forced, M1c wrong profile, M2 dismissal ignored, M3a/M3b/M3c enable_modules, M4 waiting/done shown, M5 legacy row beats stamped row: all killed.

## Step 3: frontend, setup-status decision, final re-run (21 Dec 2026)
- g2gv0 `components/domain/onboarding/next-steps-panel.tsx`: one quiet header link "See all setup steps" -> `/platform-services/onboarding` (+ import and a doc paragraph; CRLF kept). `services/onboarding/next-steps.ts`: one doc line. New test `lib/next-steps-panel/next-steps-panel.test.tsx`: 6 tests green [V]; link-removed mutant fails 2 tests, file restored, sha256 verified [V]. eslint on the three files: clean; scoped tsc (`tsconfig.a.json` in the scratchpad, 3 files + imports): 0 errors [V].
- `/api/organization/setup-status` (OrganizationSetupController): LEFT UNTOUCHED. Evidence `a_setup_status_parity-output.txt` (40 organisations): the five measured steps agree with the engine's proofs on 37 to 40 of 40 (profile 37: the wizard also demands the registration number `cin`; the engine does not), BUT (1) the wizard's `modules` step has no engine step (rejected in CATALOGUE.md: a module switch, not a measured action); (2) the answer is the organisation's six steps for anyone with a token, the engine returns only the steps THIS person may see, so an administrator without `edit` on the profile would lose a rail step; (3) `capability` is two engine steps; (4) the response carries `inline_action` and `link: null` for a step completed in place, and POST `/setup/roles` is an action. `app/organization/setup/page.tsx` and `lib/onboarding-steps.ts` are in use (the wizard imports `firstOutstanding`, `toStepperSteps`, `REVIEW_STEP_KEY`): not deleted.
- enable_modules parity: old `viewableMenus` count against new `openableScreens` for ALL 205 profiles on dev: 0 mismatches (`a_enable_modules_parity-output.txt`). No active administrator on dev can open no screen, so the rule's positive case is covered by tests only.
- Cost: 2 to 4 times the queries of the old checklist (`a_query_count-output.txt`: administrator t3 23 -> 52 queries, employee 10 -> 19).
- FINAL characterisation `final.txt` (72 viewers, all 9 roles + no-role, tenants 1,3,6,7,14,15 + every other dev organisation + sentinel orgs): 0 UNEXPLAINED differences; harness control (old vs old, 66 viewers) 0 differences.
- Final test run: `bash D:/g2g-wpa1-work/phpunit-lock.sh` on GroupDelegateNextStepsTest, LoginResponseCharacterizationTest, MenuRightsEnforcementRulesTest, TenantProvisionerAcademicTermTest, tests/Feature/Onboarding, tests/Unit/Onboarding: OK (182 tests, 3396 assertions) [V].
