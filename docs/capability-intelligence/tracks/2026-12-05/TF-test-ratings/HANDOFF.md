# Track TF (X1) - the test-ratings flag: HANDOFF (7 Dec 2026, back end only)

## STATUS
DONE (the mechanism only; no row is marked). 31 tests green (TF 28 + EvidenceOnePathTest 3), plus 137 neighbouring reader tests green. Nothing was run against a database except SELECTs through `q.php` (dev and live). Evidence: `Docs/capability-intelligence/_evidence/2026-12-07/tf/`.
Two readers sit in files this track may not touch (REQUESTS 1 and 2). One transient failure (`TestRatingsReadersTest` line 334) appeared once in the first combined run and did not come back in 8 more runs; cause not found (inferred: another track writing a file at that moment).

## FILES (back end only; all LF except KasbaRatingController, which is CRLF and kept so)
Created: `app/Support/Competency/UsableRatings.php` (the one scope), `app/Console/Commands/MarkTestRatingsCommand.php`, `tests/Feature/TestRatings{Readers,Writer,MarkCommand,MigrationDraft}Test.php`, `tests/Unit/TestRatingsOnePathTest.php`, `tests/Support/TodaysProficiencyService.php` (frozen copy of HEAD, for the "off = unchanged" proof), draft `migration-draft/2027_01_10_093000_add_test_data_flag_to_competency_kasba_rating.php`.
Changed (query lines + one `use` each): the 14 reader files below, and `RatingWriter.php` (see below). `routes/api.php`, `bootstrap/app.php`, `routes/console.php`, config: untouched (the command is auto-loaded from app/Console/Commands).

## THE FULL LIST OF READERS of `competency_kasba_rating` (grep of app/, routes/, config/, resources/; "scope" = uses UsableRatings)
| file:line | what it reads | scope |
|---|---|---|
| ProficiencyService:54 (`rollUp`) | LEFT JOIN, in the ON clause so an item stays, unmeasured | yes |
| ProficiencyService:154 (`rollUpMany`) | ratings of many people | yes |
| EngineEvidence:42 | who rated / when, per competency | yes |
| EnginePreview:229, :235 | ratings total, oldest, newest, stale | yes |
| CommandCenterService:395 (`evidenceQuality`) | ratings / self-reported / last rated | yes |
| MeDashboardService:271 | radar join (`items_rated`) | yes |
| MyCapabilityController:119 | LEFT JOIN, shown as "not rated yet" | yes |
| KasbaRatingController:151 | the HR rating screen, LEFT JOIN, same | yes |
| MyRatingController:159, :238 | "is there an assessor's verdict" guard, "my own row to withdraw" | yes |
| CompetencyProfileController:60 | which competencies are rated | yes |
| CompetencyLibraryCrudController:319, :1154 | employees rated | yes |
| AssessmentScoringService:492 | `current_rating` on a proposal | yes |
| NextStepsService:306, :355 | onboarding nudges | yes |
| ReadinessGateRecomputer:100 | capability_coverage gate | yes |
| TalentSources:484 | raw sub-select, `UsableRatings::andSql('r')` | yes |
| RatingWriter `writeRow` (543) | the current row for the decision | mark-aware: a marked row is judged as "no rating" |
| RatingWriter `clearItem` (385, 399) | withdraws the row it names | NOT scoped on purpose (a delete of a named row) |
| RatingWriter `historyFor` (685) | a person's history | `scopeHistory` (bonus, see decisions) |
| SkillDevelopmentController:232 (L1-B) | progress from ratings | **NO - REQUEST 1** |
| CapabilityProgressController:259 | reads `competency_rating_history`, not the table | **NO - REQUEST 2** |
| LegacySkillRatings:320,414,432,467, LegacySkillWrappers:233, LegacySkillReconciler:112,399 (L1-B) | migration bookkeeping | no, on purpose (OPEN 2) |
Not readers (checked): NineBox, RoleFit, CapabilityCoverage, CareerPath, CompetencyGap, EngineStates, ResolvesCompetencyGap (all go through ProficiencyService / EngineEvidence); EmployeeCompetencyProfileController, AssessmentCycleController, Neo4jProjector, GraphSchema/Vocabulary, EventCatalogue (comments or event names only).
The scan test lists every file that names the table: a new reader without the scope fails it, and so does a SECOND query added to a file that already has one.

## TESTS (all through the lock script; counts are tests)
- `TestRatingsReadersTest` 7: off-is-unchanged (no column, and column + nothing marked, against the frozen `TodaysProficiencyService`, byte for byte); a marked rating is skipped by every reader above and unmarking brings the same answers back; all ratings marked = nobody measured; isolation between organisations; the history line; the scope on a query, a join and with no column. Failing-first: `Class "App\Support\Competency\UsableRatings" not found` (x5), then with the class but unscoped readers `Failed asserting that 4.0 is null.` and the gate `1 is identical to 0` (files `failing-first-1/2`).
- `TestRatingsWriterTest` 5 (post, then read back the row, its 4 columns, the history line and the level): a real "1" over a marked "1" is WRITTEN and counts; a self rating over a marked assessor row is WRITTEN; an unmarked row is judged exactly as before; before the migration the writer is as before; marking writes only the 4 columns, is scoped to the organisation, idempotent, emits no event and no history. Failing-first: `was UNCHANGED (silently ignored)` and `skipped_assessor_set` (`failing-first-3`).
- `TestRatingsMarkCommandTest` 10: dry run lists every row and the per-person effect and writes nothing; the two groups; apply = before-image CSV (every column, old values) + exactly the group + readers stop counting; second apply marks 0 and writes no second file; rollback byte-identical, and a dry run of it changes nothing; a rating re-rated since is not taken back; another organisation is never touched (even a hand-edited summary); nothing is guessed (no --tenant, no --only, bad group, unknown connection all refuse, no file); apply refused before the migration; the NAMED connection is the one read and written. Failing-first: `The command "capability:mark-test-ratings" does not exist` x10 (`failing-first-4`).
- `TestRatingsMigrationDraftTest` 2 (written after the draft, no failing-first line): columns added, existing rows 0, runs twice, goes back, table missing = no-op.
- `TestRatingsOnePathTest` 4 (source scan, comments stripped by `token_get_all`): see above; `PENDING_REQUEST` holds the one known hole (SkillDevelopmentController) and a test fails the day it is fixed so the entry gets deleted.
- Breakages (each restored, `cmp` byte-identical): (1) rollUpMany loses its scope -> scan fails (`names the table 2 time(s) and uses UsableRatings 1`) AND readers test fails (`4.0 is null`); (2) the writer judges against a marked row -> 2 writer tests fail; (3) `markAsTestData` loses its organisation filter -> `Failed asserting that 2 is identical to 1`. Files `breakage-1/2/3`.
- Neighbours run, all green: CompetencyEngineCharacterization, EngineOffIsUnchanged, UsableCompetencies Engine-readers / Screens / Dashboard / ArchiveFlow, FoEngineEverywhereReads, MyCapabilityNextStep, EngineSettingsPreviewEndpoint, CompetencyDetails, CareerPathNextRoleExplorer, CourseAlertService, DevelopmentPlanOrigin, TaskEvidenceRecorder (137 tests). `LegacySkillRatingTest` has 7 errors of its own (`Undefined array key "held"`, LegacySkillMigrateCommand:291, L1-B work in progress, not a rating read).

## CHECK FOR THE LEAD (run in this order; I ran none of them)
Measured before (SELECT, 7 Dec): dev `competency_kasba_rating` 1,694 rows, live 12,830; dev tenant 6: 0 rows by account 325, 10 self-assessor; live tenant 6: 24 by 325 (user 28 x12, 33 x6, 61 x6) + 10 self-assessor (user 28), no row in both groups, none without an item.
1. `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Feature/TestRatingsReadersTest.php tests/Feature/TestRatingsWriterTest.php tests/Feature/TestRatingsMarkCommandTest.php tests/Feature/TestRatingsMigrationDraftTest.php tests/Unit/TestRatingsOnePathTest.php tests/Unit/EvidenceOnePathTest.php` -> `OK (31 tests, 2092 assertions)`.
2. Dev migration: copy the draft into `database/migrations/`, `php artisan migrate --path=database/migrations/2027_01_10_093000_add_test_data_flag_to_competency_kasba_rating.php`. Then `q.php mysql`: `SHOW COLUMNS FROM competency_kasba_rating` -> 20 columns (16 + `is_test_data` tinyint(1) NO default 0, `test_marked_at`, `test_marked_by`, `test_reason`); `SELECT COUNT(*), SUM(is_test_data) ...` -> 1694, 0. Live: nothing until the owner's go (then SHOW COLUMNS + `migrations` table on both hosts first).
3. Dry runs (SELECT only; add `--image-dir=Docs/capability-intelligence/_evidence/2026-12-07/tf`; they work before the migration and say so):
   - dev `--tenant=6 --only=assessor:325` -> `ratings to mark 0, already marked 0`, `Nothing to do`.
   - dev `--tenant=6 --only=self-assessor` -> `ratings to mark 10`; `user 28 (...): ratings that stop counting 10 of 10; competencies left unmeasured 3; still measured 0`.
   - live `--connection=live --tenant=6 --only=assessor:325` -> `ratings to mark 24`; user 28: `12 of 22`, unmeasured 3, still 3; user 33: `6 of 6`, 2, 0; user 61: `6 of 16`, 2, 3.
   - live `--only=self-assessor` -> 10; user 28 `10 of 22`, 3, 3. Live `--only=assessor:325,self-assessor` -> 34; user 28 `22 of 22`, 6, 0 (matches TE5: 22 of 22, 6 / 6 of 6, 2 / 6 of 16). These numbers are an independent SQL (`select-expected-numbers-for-the-dry-runs.txt`).
4. Dev round trip (reversible; user 28 is an approved test identity): `php artisan capability:mark-test-ratings --tenant=6 --only=self-assessor --apply --image-dir=...` -> `Ratings marked as test data: 10 (organisation 6)`, a `*-before.csv` (header = the 20 columns, 10 data rows, flag 0) and a `*-summary.json`. `q.php mysql`: `SELECT COUNT(*) FROM competency_kasba_rating WHERE is_test_data=1` -> 10, total still 1694. Run it again -> `ratings to mark 0, already marked 10`, `Nothing to do`. `--rollback=<summary>` (dry) -> `Ratings marked now and would be restored: 10 of 10`; with `--apply` -> `Ratings restored: 10`; marked count -> 0. While marked, the engine preview `facts.ratings_total` for tenant 6 should fall by 10 (inferred, not measured).
5. After L1-B and EV-C merge: rerun step 1. The scan fails by name if one of their new files reads the table without the scope.

## MIGRATION DRAFT
`Docs/capability-intelligence/tracks/2026-12-05/TF-test-ratings/migration-draft/2027_01_10_093000_add_test_data_flag_to_competency_kasba_rating.php`: four columns on `competency_kasba_rating` - `is_test_data TINYINT(1) NOT NULL DEFAULT 0`, `test_marked_at DATETIME NULL`, `test_marked_by BIGINT UNSIGNED NULL`, `test_reason VARCHAR(191) NULL`. Additive, guarded per column through information_schema, repeatable, no JSON, no index, no foreign key; raw DDL on MariaDB, Blueprint on sqlite. Existing rows get 0.

## DECISIONS I MADE (change any of them)
1. A marked row is "no rating" for the writer: a real person's rating over it is judged as a FIRST rating (never `unchanged`, `would_lower` or `assessor_set`), updates the row in place and clears the 4 columns in the same UPDATE; its history line has `old_rating` NULL.
2. The two screens where a person is rated (My capability, the HR rating screen) show a marked rating as "not rated yet", which is what the engine says, so it can be re-rated.
3. Marking writes ONLY the 4 columns (not `updated_at`), adds no history line and emits no event (no value changed, so no course is assigned and nobody is told). The write sits in `RatingWriter::markAsTestData / unmarkTestData` because `EvidenceOnePathTest` allows only RatingWriter to write the table.
4. `UsableRatings::scopeHistory` (not asked): hides the history line that wrote a currently marked rating (live: all 24 lines match their rating on person, item and second). Used by `RatingWriter::historyFor`.
5. The column check asks information_schema once per connection object and keeps only a positive answer (a column does not vanish; `UsableRatings::forget()` for tests); before the migration each reader pays one tiny query.

## OWNER NOTE
A rating can now be marked as test data. A marked rating stops counting everywhere (levels, gaps, the Dashboard, My capability, the readiness gate, the counts) but is never deleted and keeps its value, date and assessor; taking the mark off brings it back. Nothing is marked yet: which ratings are test data is your decision, one group at a time (the 24 written by account 325 in organisation 6 and the 10 ratings user 28 gave himself). Example: three people on live organisation 6 look weak because of 24 ratings of "1" written in 15 seconds on 14 Oct; marking them makes those competencies "not measured" instead of "weak". If a real person later rates the same item, the new rating counts and the mark comes off by itself. Next: you say which group, the lead runs the dry run, you read the list, then it is applied with a before-image.

## DOC ROWS
- PROGRESS: `X1 test-ratings flag - back end built and tested (28 TF tests); draft migration 2027_01_10_093000; command capability:mark-test-ratings dry-run-first; nothing marked; waits for REQUESTS 1-2, the dev migration and the owner's word per group.`
- 07-TEST-LOG: `X1: TestRatings{Readers,Writer,MarkCommand,MigrationDraft}Test + Unit/TestRatingsOnePathTest = 28 tests; with EvidenceOnePathTest 31 tests / 2092 assertions green; 3 breakages caught and restored; 137 neighbour tests green.`

## REQUESTS (files I do not own)
1. L1-B, `app/Http/Controllers/Api/SkillDevelopmentController.php:232`: `$query = DB::table('competency_kasba_rating as r')` -> `$query = UsableRatings::scope(DB::table('competency_kasba_rating as r'), 'r')` and `use App\Support\Competency\UsableRatings;`. Then delete its line from `PENDING_REQUEST` in `tests/Unit/TestRatingsOnePathTest.php` (a test tells you when).
2. EV-C (owner of CapabilityProgressController), `CapabilityProgressController.php:259` (roster of "who has moved"): `$movement = DB::table('competency_rating_history')` -> `$movement = UsableRatings::scopeHistory(DB::table('competency_rating_history'))` + the `use`. Without it the roster still counts the 12 / 6 / 6 test history lines of users 28 / 33 / 61 as "changes" (live, SELECT).

## OPEN QUESTIONS
1. The graph (Neo4j / g2g graph projection) keeps an edge for a marked rating: it is built from the event stream, not the table. Does the owner want marked ratings out of the graph too? (Not built.)
2. L1-B's migration reads (list above) deliberately see every row, marked or not (an item holding any rating on file is never removed). Confirm with L1-B; they write only through RatingWriter, which treats a marked row as no rating.
3. Five open course-request lines hold "measured 1.00" text from the same fixture (TE5 item 9e): stored text, not changed by marking; a separate tidy.
