# Track B (backend engine): progress

Resume here. Scratch files of this track are prefixed `b_`. Never run git add/commit/stash/checkout/reset/push. Dev DB only, one migration file at a time with `--path`.
Last updated: 2026-12-21 (ALL DONE: 60 of 60 mutations caught and restored; final runs OK (255 tests, 4217 assertions: b_run11_final_four_suites.txt; 41 tests, 1250 assertions: b_run12_named_files.txt); waiting only for the lead to commit).

| # | Deliverable | Status |
|---|---|---|
| 1 | Skeleton + `SKELETON-READY` marker + CONTRACT section 11 | DONE |
| 2 | Migrations `2027_01_20_100000_create_g2g_onboarding_state`, `2027_01_20_100100_add_onboarding_menu_row` | DONE on dev; down/up/down/up proven (`b_migration_down_up_dev.txt`); live/db3 NOT touched |
| 3 | Engine (Viewer, RightsGate, ManageRight, StateStore, StepEvaluator, SafeProof, PeopleReport, OnboardingService, MenuRight::allowed, 4 custom proofs) | DONE |
| 4 | Controller + route block | DONE (5 routes, `route:list` shows them) |
| 5 | Audit: `app/Domain/Audit/Catalogue/GettingStarted.php` (new file) + one line in `config/audit.php` `modules` (line 49) | DONE |
| 6 | Tests: `tests/Unit/Onboarding/{ProofsTest,MenuRightAllowedTest,CatalogueStructureTest}`, `tests/Feature/Onboarding/{VisibilityMatrixTest,HiddenRightsAnchorsTest,LifecycleTest,OnboardingApiTest,OnboardingMigrationsTest}` + trait `BuildsGettingStartedWorld` | mine: 103 tests; whole onboarding folders with Track C's: 119 tests, 2008 assertions; with `tests/Unit/Audit` and `ScreenAccessApiTest`: 194 tests, 3377 assertions, all green (`b_run4_full_after_anchor_change.txt`, `b_run5_final.txt`) |
| 7 | Mutation checks | 52 mutations, all caught, all restored with matching sha256: `mutation/RESULTS.md` (table), `RESULTS.log` (raw), `out/` (test output) |
| 8 | Final report | last message of the session |

## If I am cut off during mutation checks
1. Open `mutation/RESULTS.log`. Any `IN PROGRESS` line with no later `RESTORED` line for the same id: run `php mutation/b_mutate.php restore <id>` (it copies `mutation/backup/<id>.<file>.bak` over the live file and compares sha256), then carry on.
2. The files under `app/Domain/Onboarding` are new and untracked: git cannot restore them. `app/Support/MenuRight.php` and `routes/platform.php` are tracked, but carry my additive hunks, so restore them from `backup/` too, not from git.

## Decisions taken (and why)
- `Proof` is an abstract class (static factories + abstract evaluate()/describe()); the contract said "an interface with evaluate() and describe()": an interface cannot hold the static factories, so both live on one abstract class, and `CustomProof` is the interface for the odd ones.
- Overview groups progress by SCOPE: `setup` = organisation steps, `mine` = the person's own (not by kind). Each step still carries `kind` and `scope`.
- People shows each listed person's OWN view (the steps they can see), not limited by what the manager can open; it is gated by its own right.
- A prerequisite (`after`) the person cannot see is ignored (never named); a skipped prerequisite releases the step; data wins over a stale skip.
- skip / acknowledge / reopen are idempotent (saying it twice changes nothing and writes no second audit row). 404 for an invisible step is decided BEFORE the action is judged.
- The gate does not use `MenuRight::idForAccessLink` (cached 300 s, ignores status/delete/tenant); it resolves the whole catalogue's links in one query.
- A proof that throws is reported (`report()`) and reads "not done"; it does not 500 the screen for everybody.
- The gate accepts a menu row at `status = 0` only for the hidden rights anchors (`RightsGate::HIDDEN_ANCHORS`: prefix `/platform-services/`, exact `/platform-services`, `/settings?s=audit`, `/documents`), per CONTRACT section 2 rule 1 as amended by the lead; everything else is still required of those rows.
- The gate also requires the sidebar chain for every non-anchor link (`RightsGate::reachable`): row and all ancestors status 1, undeleted, open to the tenant, viewable (stamped over legacy); missing / NULL parent or a circle hides the step; the row itself must be viewable; a container needs a reachable child. Anchors are exempt. CONTRACT section 2 rule 1 says so.
- `Proof::fields` says "Filled in" / "Still blank: <words>" / "Not started yet" and reports no have/need; optional trailing `?array $labels` (column => words).
- ZERO RULE: ProofResult::counted() and ::numbers() return no sentence and no numbers at zero; between nothing and enough they keep both ("1 person", 1 of 2); every counting proof (rows, people, peopleWithManager, event, the custom counted ones) goes through them.
- READINESS: `ReadinessGatesProof` is done when NO gate is held back, including an organisation with no gate rows (the daily job makes them; no screen can). With no rows: done, no sentence, no numbers.
- `OnboardingService::statusesFor(Viewer, list<string> keys)`: the entries `journey()` presents, for the requested keys the person may see only, from ONE visibility context (menu rows 1, tree 1, rights at most 3, state 1); `NextStepsService` asks it once for its mapped keys. Characterisation before/after in `switch/` (r0 = before, r1 = after the readiness fix, r2 = after the switch).
