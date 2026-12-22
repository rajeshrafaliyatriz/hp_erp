# Brief S2-GM: pin what the old onboarding launcher does TODAY (Stage B, step S2), before anybody changes it

Read `briefs/AGENT-RULES.md` first; everything in it binds you. This brief only adds to it.

## Why this exists

When somebody is hired, `App\Services\Events\OnboardingLauncher` (a reactor run by `events:react`) starts an onboarding journey through `App\Services\Talent\OnboardingJourneyFactory::fromOffer`. **No test anywhere covers either class** (the lead grepped `tests/`: nothing). The lead is going to (a) move the "find the offer and start the journey" part into a new method of the factory, so that a workflow step can call the same code, and (b) make the reactor call that method. Both are refactors of old code and must change **nothing** a person or a database can see. Your job is the safety net: tests that describe exactly what the code does now, written against the code as it is. Do not edit the application code to make a test pass: if a test cannot pass against today's code, the test is wrong or the behaviour is an oddity to REPORT.

## Your files (the only files you may create or edit)

- `tests/Feature/Talent/OnboardingLauncherCharacterisationTest.php`
- `tests/Support/BuildsOnboardingWorld.php` (the sqlite world: use ONE trait, no combining with other world traits)
- scratch files under your own scratchpad folder `...\scratchpad\s2gm\`

Everything under `app/` is **read-only**. The lead edits `app/Services/Talent/OnboardingJourneyFactory.php`, `app/Services/Events/OnboardingLauncher.php`, `app/Domain/Automation/**` and `config/automation.php` after you report; do not wait for that and do not touch them.

## What to pin (one test per line; name each test as a sentence; assert the rows, not just "no exception")

Through `OnboardingLauncher::dispatch($event)` (build `$event` the way `events:react` passes it: an object with `id`, `type`, `sub_institute_id`, `entity_id`, `payload` as a JSON string or an array; read `app/Console/Commands/ReactEvents.php` and `DrivesFromEventStore` to see the real shape):

1. an event of another type does nothing: no journey, no delivery row;
2. a delivery already `done` for this event and consumer `onboarding_launcher` is left alone: no change, no second journey;
3. a hire with no `offer_id` (absent, 0, or empty) is recorded `skipped` with the exact reason text, and creates no journey;
4. an `offer_id` that does not exist in this organisation (and one that exists only in ANOTHER organisation) is `skipped` with the exact reason text; nothing is created;
5. a real offer: the journey row (every column the factory fills: organisation, offer, application, candidate name, e-mail, phone, position, start date, reporting manager, department from the event payload, employee linked from `talent_offer_acceptances.accepted_employee_id` when that row exists and is `accepted`, the actor NULL), its stage rows (count, names, order), its template tasks with due dates (use a template if the factory reads one; say so if it does not), and whatever event the factory records; then the delivery row `done` with a NULL error and `attempts` 1;
6. a second event for the same offer creates NOTHING new (same journey id, same row counts) and the delivery row says `done` with the exact "journey already existed (...)" text;
7. when the factory throws, the delivery row is `failed` with the message cut to 500 characters and nothing half-written stays (say what does stay, if anything: that is a finding, not a fix);
8. while replaying (`ReplayMode`), `dispatch` throws before reading anything;
9. a candidate with no first or last name gets the exact fallback name the factory writes;
10. a second ORGANISATION's offer with the same numeric id is never used for the first organisation's hire.

Also call `OnboardingJourneyFactory::fromOffer` directly for the same offer twice and pin its return shape (`journey`, `created`, `reason`).

## How to build the world

Use the real migrations wherever they run on sqlite (`database/migrations/2026_07_30_120000_create_talent_onboarding_tables.php`, `2026_07_31_100000_create_onboarding_module_tables.php`, the offers and acceptances tables, the event tables). Where a migration cannot run on sqlite (it references a table that does not exist here, or uses a MariaDB-only statement), hand-build the table with only the columns the code reads and write one comment saying why, as `tests/Support/BuildsDomainApprovalWorld.php` does. Look at it for the style. Never touch a real database: PHPUnit here uses in-memory sqlite.

## Proof that your tests bite

After they pass, break the application code ONE thing at a time (at least 8 mutants: the `done` short-circuit, the no-offer skip, the tenant filter on the offer lookup, the tenant filter on the application join, the department assignment, the failed-ledger path, the replay guard, the "already exists" reason) and show each makes a test fail. Only through `bash D:/g2g-wpa1-work/phpunit-lock.sh`, and ONLY while holding the lock for the whole of break-run-restore (the mutation script `docs/platform-services/workflows-schedules/_evidence/mutation/mutate_automation_backend.py` shows how: lock directory `D:\g2g-wpa1-work\phpunit.lock`, original bytes in memory, restore in `finally`, SHA-256 check). Keep your own copy of the script in your scratchpad; do not edit that one. **Every mutated file must be restored byte for byte and you must say you checked.**

## Your report (final message)

1. The exact PHPUnit result line of your test file (`OK (N tests, M assertions)`), run through the lock script.
2. A table: behaviour, test name, what it asserts (tagged `verified` = you ran it).
3. Oddities you saw in the old code (do not fix; say "observed, not endorsed").
4. The mutation table: mutant, caught or not, by which test; and the restore check.
5. What you could NOT pin and why.
6. Anything outside your files that the lead must change.
