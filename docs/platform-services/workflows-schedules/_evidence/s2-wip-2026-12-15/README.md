# Step S2 (Talent onboarding step): the work in progress at the safe stop of 15 Dec 2026 (BACKUP, not live code)

Nothing here is executed or autoloaded: the PHP files carry a `.txt` suffix on purpose. The LIVE copies are still in the working tree, **uncommitted**, at the paths
below. This folder exists only so that a `git stash`, a `git checkout .` or a lost working tree by another session cannot destroy the work. Delete this folder when S2
has landed in `app/` and `tests/` (commit by explicit path).

| Backup file | Real path |
|---|---|
| `s2-tracked-changes.patch` | the 5 tracked files below (`git apply` it to restore): `app/Domain/Automation/Definition/DefinitionValidator.php`, `Registry/FieldDef.php`, `Registry/Providers/HrmsProvider.php`, `Registry/TriggerDef.php`, `Service/Templates.php` |
| `TalentProvider.php.txt` | `app/Domain/Automation/Registry/Providers/TalentProvider.php` (new) |
| `TalentProviderTest.php.txt` | `tests/Feature/Automation/TalentProviderTest.php` (new; 11 tests, 63 assertions, run green by the lead) |
| `OnboardingLauncherCharacterisationTest.php.txt` | `tests/Feature/Talent/OnboardingLauncherCharacterisationTest.php` (new; written by agent S2-GM; 31 tests, 253 assertions, green by the agent's own report, NOT re-run by the lead) |
| `BuildsOnboardingWorld.php.txt` | `tests/Support/BuildsOnboardingWorld.php` (new; the sqlite world for the test above) |
| `s2gm_mutate.py.txt`, `s2gm_mutation_run1_output.txt` | the agent's mutation script (51 mutants prepared, 14 run, all 14 caught) and its output; the script expects to be run from a scratchpad folder, check its paths first |

What is NOT done: `OnboardingJourneyFactory::fromHire` does not exist yet (`TalentProvider` calls it), `config/automation.php` does not list `TalentProvider`, so the step
is inert. See `HANDOVER-SAFE-STOP-workflows-schedules-2026-12-15.md` section 7 for the exact next steps.
