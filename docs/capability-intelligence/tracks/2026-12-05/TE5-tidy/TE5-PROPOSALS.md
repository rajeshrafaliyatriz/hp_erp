# TE5 - data-tidy proposals (read-only)

Written Mon 7 Dec 2026, evening, by Track TE5. **Nothing was changed: no row, no file outside this folder, no server.**
Every number is from a SELECT or SHOW run through `q.php`, labelled **dev** (`mysql`, 202.47.117.220) or **live** (128.199.17.97, MariaDB 10.1). "dev = live" means I ran it on both and got the same.
Kinds of check: **SELECT** (a count) / **source** (a mechanism read in code) / **hand-back** (copied from a track's document, not re-measured).
The command names below are proposals. None exists, none was created, none was run.

## In plain words
Nine things in the data make a number lie or a screen look wrong.
- Small and safe once you say yes: 2 cross-organisation manager links, 104 credentials still marked "valid" that lapsed, 34 old test ratings, 10 missing employee numbers.
- Only your decision: which manager is right for 4 people, whether organisation 1's 25 waiting plans are real, whether organisation 7's 11,111 bulk ratings are real.
- Leave alone on purpose: re-linking organisation 1's old plans would make the screen show the WRONG skill name (section 6); the broken requirement rows exist on dev only (section 8).
**Four things in the brief were not as written:**
- (a) The 62 credentials are already marked expired. The stale ones are **104**, marked "valid" (section 4).
- (b) The "93 and 26" are requirement rows, not competencies, and exist on **dev only**. Live has 0 (section 8).
- (c) The 14 Oct test ratings exist on **live only**. Dev has none (section 1).
- (d) Nothing can honestly be filled for the 11 people by SELECT (section 3).

## How any fix would be written (DB-RULES, every item)
- One new artisan command per item, modelled on `capability:taxonomy-seed` (dry run by default, `--apply`, `--rollback=<summary>`, `--connection=`, a before-image folder).
- Dry run is the default. `--apply` writes. One transaction per organisation. A value that is already right is never overwritten. A re-run changes 0 rows.
- Before the first write a CSV of every row's old values goes to `Docs/capability-intelligence/_evidence/<date>/te5/`, with a summary beside it.
- Dev first. Live only on your "go", named explicitly with `--connection=live`. Before live: SHOW COLUMNS of the table on both hosts and the `migrations` table of both.
- Live is MariaDB 10.1 and not strict: lengths are validated in code. Only item 1 needs a schema change (additive columns, a draft migration sorting after `2027_01_10_090700`, no JSON).

## 1. The 14 Oct test ratings and the 10 self-assessor ratings (live organisation 6; DEC19: "mark as test data")
- **Plain words:** 24 ratings of "1", written in 15 seconds by an account that never logged in, make people 28, 33 and 61 look weak. 10 more are user 28 (the admin test account) rating itself. They should stop counting but stay on file.
- **Count (SELECT, `competency_kasba_rating`):** `... WHERE sub_institute_id=6 AND assessor_id=325` = **live 24, dev 0**. Live: user 28 x12, 33 x6, 61 x6; 13:16:32-47 on 14 Oct; all value 1; notes "Initial capability assessment - ..."; user 325 has `status` 0 and never logged in.
- `... AND source='manual' AND assessor_id=user_id` = **live 10, dev 10** (all user 28, 18 Aug, values 2-4, competencies 423-425). The two groups share no row. Dev t6 has 98 ratings, live t6 126: the fixture was never on dev.
- **The real mechanism (source): there is no flag.** The table's 16 columns (SHOW COLUMNS dev) hold nothing like it, and no code or migration in `app/` or `database/` defines one for competency tables (grep).
- `source` is free text the engine reads (`EngineRules::SELF_SOURCES`). Re-labelling it would change its meaning and erase where a row came from.
- 22 files in `app/` mention the table. Levels are computed in `ProficiencyService`, but about ten other readers query it directly (EngineEvidence, EnginePreview, CommandCenterService, MeDashboardService, MyCapabilityController, CompetencyProfileController ...). A flag must be honoured in all of them (the FO11 lesson: one shared scope class).
- **To build first:** (a) a draft migration adding `is_test_data` tinyint(1) NOT NULL DEFAULT 0, `test_marked_at`, `test_marked_by`, `test_reason` to `competency_kasba_rating`; (b) one `UsableRatings::scope` used by every reader; (c) `RatingWriter::writeRow` must clear the flag when a real person re-rates the same item.
- Why (c): the table is unique per organisation + person + item (`uq_ckr`) and the writer updates in place, so without it a genuine new rating on a flagged row would be silently ignored.
- **Depends on it / effect (SELECT live):** user 28 loses 22 of 22 ratings (6 competencies become unmeasured); 33 loses 6 of 6 (2); 61 loses 6 of 16 (keeps 10 on 423-425).
- Hand-back (01-TENANT-6, 4 Dec engine run, not re-run): gap rows 9 -> 2, unmeasured 2 -> 9, met 5 unchanged. Five open course-request lines (item 9e) hold "measured 1.00" from the same fixture. `competency_rating_history` keeps its 24 rows by 325.
- **Fix:** flag the 34 rows as test data (never delete) and make every reader skip flagged rows.
- **Dry run (proposed):** `php artisan capability:mark-test-ratings --tenant=6 --connection=live`. Lists each row (id, person, item, rating, assessor, rated_at) and the per-person effect. `--only=assessor:325` or `--only=self-assessor` approves the groups separately.
- **Before-image / undo:** CSV of the 34 rows, all columns (flag was 0). Undo = `is_test_data=0` for those ids, or `--rollback=<summary>`.
- **People:** users 28, 33, 61. **Recommendation: do before go-live, but only after (a)-(c) are built and tested.** Flagging first changes nothing on screen; building first changes nothing in data.

## 2. Manager fields: 4 mismatches and one cross-organisation link
- **Plain words:** for four people the old field names Rajesh as manager and the Directory names someone else. Two people in one organisation report to a login of another organisation.
- **Count (SELECT):** `SELECT u.id,u.reporting_manager_id,u.supervisor_opt FROM tbluser u WHERE u.sub_institute_id=6 AND u.status=1 AND u.deleted_at IS NULL AND COALESCE(u.reporting_manager_id,0)<>COALESCE(u.supervisor_opt,0)` = **dev 4, live 4**.
- Directory vs old field: 33 Darshana Hirani 29 vs 42; 34 Zeel Tank 29 vs 42 (29 = Vivek Gajera); 35 Sonika Pansuriya 63 (Milan Baldaniya) vs 42; 43 Abhi Raval 49 (Kalpesh Sheth) vs 42. 42 = Rajesh Rafaliya in all four.
- **Cross-organisation (SELECT):** `... FROM tbluser u JOIN tbluser m ON m.id=u.reporting_manager_id WHERE u.sub_institute_id<>m.sub_institute_id` = **dev 0, live 2**.
- Users 582 Smita Jaju (Department Head) and 583 Vipul Solanki (Admin) of organisation 18 (NAEMD, in group 17) name user 479 "future varsity", an active login of organisation 15 (last login 5 Dec). The other 17 people of organisation 18 name nobody. Dangling, self and zero links: 0 on both hosts.
- **Depends on it (source):** the profile card reads the Directory field since QF9. The assign-task observer suggestion still reads `supervisor_opt` first (`AJAXController.php:2701`). Leave team scope and approval routing read `reporting_manager_id` (a comment in `EmployeeDirectoryController`, not re-read), so the two people route to another organisation's login (inferred).
- `TeamScope` (DA4) already refuses other-organisation managers, so the Dashboard is safe.
- **Fix:** you say which manager is right for each of the 4 (DEC10 default: the Directory). For the 2, clear the link or name someone inside organisation 18 (candidates: 564 Vasudha Surve, Admin; 573 Shweta Tiwari, Department Head; your choice).
- **Dry run (proposed):** `php artisan hrms:tidy-managers --tenant=6,18 --connection=live` prints the 6 rows (old, proposed). `--align-old-field` copies the Directory value into `supervisor_opt` for the 4. `--clear-cross-org` sets the 2 to NULL.
- **Before-image / undo:** CSV id, reporting_manager_id, supervisor_opt (6 rows); write the CSV values back. **People:** 4 + 2.
- **Recommendation:** ask the owner for the 4 (a screen is enough: Directory > person > Reporting Manager). Do the cross-organisation 2 before go-live: it is the one that crosses a boundary.

## 3. The 11 active tenant-6 people with empty facts
- **Count (SELECT):** `SELECT SUM(employee_no IS NULL OR TRIM(employee_no)=''),SUM(joined_date IS NULL),SUM(total_experience IS NULL OR TRIM(total_experience)='') FROM tbluser WHERE sub_institute_id=6 AND status=1 AND deleted_at IS NULL` = **dev = live: 10 / 11 / 11 of 11**.
- Only Dev Sheth (384) has an Employee ID ("2"). "1" belongs to user 372, who is inactive. The numbering rule would give "3" next.
- **Can any be filled from another table? Honestly, no.**
- Employee number: no source; it is an identifier you choose.
- Joining date: `join_year` (year only) exists for 9 of 11 (49 and 384 empty); `created_at` is the day the account was made (3 Nov 2025 - 1 Sep 2026). They disagree (user 42: 2012 vs 2025; user 43: 2022 vs 2025), so any date needs an invented month and day. Confidence: none.
- The one Talent offer start date that matches a person's e-mail (user 43, offer 29, 1 May 2026) is "sent", never accepted, and contradicts 2022. `talent_onboarding_journeys` has 1 row, 0 for tenant 6.
- Experience: nothing. Candidate text such as "Entry Level (0-2 years)" is free text and DEC10 says never parse it.
- **Fix:** you type the real facts (Directory > person > Personal Information; QF13 made all three editable). A script only for numbering, if you want it.
- **Dry run (proposed, numbering only):** `php artisan hrms:fill-employee-numbers --tenant=6 --connection=live`. Uses `EmployeeNumbering` in ascending user id (3 to 12) and never reuses a deleted person's number.
- **Before-image / undo:** CSV of 10 ids (all NULL); set NULL. **People:** 28, 29, 33, 34, 35, 42, 43, 49, 61, 63 (plus 384 for the other two facts).
- **Recommendation:** leave dates and experience to the owner; ask whether he wants numbers 3-12 assigned automatically.

## 4. Credentials past their date but not marked expired
- **Count (SELECT, `s_competency_certifications`, not deleted):** `SELECT status,COUNT(*) FROM s_competency_certifications WHERE deleted_at IS NULL AND expiry_date IS NOT NULL AND DATE(expiry_date)<CURDATE() GROUP BY status` = **dev = live: 167 lapsed = 62 expired + 104 valid + 1 revoked** (of 468 live rows; dev holds 473 including 5 deleted).
- The **104** stale rows: organisation 1 = 18 (4 holders), organisation 3 = 2 (2), organisation 7 = 84 (40): 46 holders. Verification: 91 pending, 12 verified, 1 rejected. 5 rows belong to inactive holders.
- **Would one run of `certifications:scan-expiry` with the 30-day default touch them? Yes (source).** `correctStatus()` runs first on every run, ignores `--expired-within`, filters only by `--tenant`, and sets `status='expired', updated_at=now()` on every non-deleted lapsed row whose status is not revoked or expired. That is exactly the 104, the rejected one and the inactive holders included.
- The 30-day default limits only the new `certification.expired` events: **23 of the 141 announceable** (SELECT live: lapsed, not revoked or rejected, active holder). Up to **25** `certification.expiring` events (expiry within 90 days; SELECT dev = live) would also be recorded.
- On live today the expired sweep would refuse (the PL5 template migration `091300` ran on dev only); the 104 and the 25 would still happen.
- Only 2 `certification.*` events exist on live (SELECT), so the daily 07:00 sweep is probably not running (DEC17), although `correctStatus` has been in `main` since commit `909c5dbb`.
- **Depends on it:** every compliance and expiry screen reads `status`; PL5's expired notices; the Dashboard credential tile.
- **Fix:** run the existing command once per organisation, dry run first.
- **Dry run:** `php artisan certifications:scan-expiry --dry-run --no-expired --tenant=7 --database=live`. It prints "status corrected 84 row(s) (dry run)" plus the "would emit" lines. Then organisations 1 and 3.
- **Before-image / undo:** CSV `id,status,updated_at` of the 104 (all "valid"). Undo: `UPDATE s_competency_certifications SET status='valid', updated_at=<saved> WHERE id IN (<csv ids>)`. Events already recorded cannot be taken back (append-only), which is why the first run should name one organisation.
- **People:** 46 holders. **Recommendation: do before go-live** (dev first, same numbers; live on your go, after migration 091300 is on live). Know that 25 renewal notices and 23 expired notices come with it.

## 5. Development plans waiting for approval (live organisation 1)
- **Count (SELECT, `s_competency_development_plans`):** `... WHERE deleted_at IS NULL AND approval_status='pending_approval'` = **dev = live: 25** (23 active, 2 on hold), all organisation 1 (Triz High School).
- `AND approver_id=user_id` = **8**. Approver inactive (user 23, status 0) = **7**. Union that only an administrator or HR can decide = **13**. The other **12** can be decided by their named, active approver.
- Named approvers: user 1 Admin User (7 plans), 2 (2), 3 (9), 23 (7). All 25 were created at exactly 11:42:17 on different dates: a seed script's fingerprint (inferred; hand-back E-pl1 names `CompetencySeeder.php:467` for organisation 1's 160 plans).
- **Who decides (source, `PlanApproval::refusalToDecide`):** the named approver, or an administrator / HR; nobody decides their own plan unless they are admin or HR. In organisation 1 the active admin is **Admin User (user 1, last login 1 Dec)**; HR Demo (382) has never logged in.
- **Manual route (source, not seen in a browser by me):** Talent > Development & Career Paths > open the plan > Approve / Reject (a rejection needs a reason of up to 500 characters). API: `POST /competency/development-plans/{id}/decision`. **There is no bulk command:** 25 plans = 25 decisions.
- **Fix:** decide each one (approve, with a one-line reason, if organisation 1 is only demo data).
- **Dry run (proposed):** `php artisan competency:decide-pending-plans --tenant=1 --as=1 --decision=approve --reason="Demo data" --connection=live`. Lists id, person, approver, and any plan the rules would refuse. It must call the same `PlanApproval` rules and write the same audit row.
- Live has no `decided_by`, `decided_at`, `decision_reason` columns yet (SHOW COLUMNS live; migration 090900 ran on dev only), so decisions would be kept in the audit row only.
- **Before-image / undo:** CSV `id,approval_status,status,updated_at`; set back to `pending_approval` (audit rows stay as history). **People:** users 1, 2, 3, 23, as approvers and as plan owners.
- **Recommendation: ask the owner whether organisation 1 is real.** If demo: leave, or approve all after migration 090900 is on live. Never reject in bulk.

## 6. Completed plans that point at an older skill, not a competency (organisation 1)
- **Count (SELECT):** `SELECT COUNT(*),SUM(status='completed') FROM s_competency_development_plans WHERE deleted_at IS NULL AND sub_institute_id=1` = **dev = live: 160 / 45**.
- All 160 hold a skill number (each exists in `s_users_skills` of organisation 1). 148 also match a competency number, but that competency was made later (11 Aug).
- **Does a mapping exist? Yes.** `competency_kasba_item` rows of type 'skill' (199 rows, 199 distinct skills, organisation 1) tie each skill to its competency, and skill title = competency name gives the same answer.
- **158 of 160 plans (44 of 45 completed) map; 0 disagree.** The 2 left (plans 2107 and 2224, skill 202 "Non-destructive Testing (Ultrasonic Inspection)") have no competency.
- **The risk that decides it (source `CompetencyNames` rule 3 + SELECT live):** the name of a saved number is chosen by AGE. A number that is both a skill and a competency counts as a skill when the row was saved before the competency existed.
- The plan rows are older than the competencies, and **all 158 mapped competency numbers are also skill numbers**. After a re-link all 158 would STILL be named from the wrong skill. A re-link without changing that rule (or falsifying `created_at`) makes the screen lie.
- Also: organisation 1 has **0 ratings on live (2 on dev)**, so even a correct re-link leaves every plan "not measured". PL1 advised against a back-fill. The plans are a seed (a random competency each; hand-back E-pl1). The 377 plan actions carry numbers of the same skill-era kind (QF3's measure; not mapped by me).
- **Fix (if ever):** change `CompetencyNames` first, then re-link plans, actions and framework rows together.
- **Dry run (proposed):** `php artisan competency:relink-skill-ids --tenant=1 --connection=live` (160 lines: plan, old skill id and title, new competency id and name, or "no match"). **Before-image / undo:** CSV plan id + old id; write them back.
- **People:** users 1, 2, 3, 23 (demo). **Recommendation: leave.** Turning PL2b's close switch on for organisation 1 would need a reason per plan; that is the cheaper path.

## 7. 199 competencies typed "migrated", and mixed spellings
- **Count (SELECT):** `SELECT sub_institute_id,competency_type,COUNT(*) FROM competency WHERE deleted_at IS NULL GROUP BY 1,2` = **live: organisation 1 = 199 "migrated" (all its competencies); organisation 6 = 2 with no type; organisation 3 = "Behavior" 1 + "behavioural" 1**. Organisation 6 also has "Functional" 6 vs "technical" 22 (capitals differ, the words do not clash). Dev: organisation 1 = 199; the rest has fewer rows.
- **The seed's dry run already covers it** (`_evidence/2026-12-05/fo2/dryrun-live-all-2026-12-07.txt`, read-only on live): 14 groups, 14 "General" categories, 65 competencies filed, **201 stay in a "needs a category" queue** (199 + 2). The one spelling merge is organisation 3 (`--case-only` keeps them apart). The taxonomy tables are not on live yet.
- **Command:** `php artisan capability:taxonomy-seed --all --connection=live` (dry run); `--apply --tenant=3,6,7,15` writes with a before-image; `--rollback=<summary>` takes it back. **Depends on it:** the Category column, FO8 group weights and Role fit %.
- **Recommendation:** not a TE5 job; follow the FO2 plan (hand-back I-fo2) once you answer its three small questions.

## 8. Requirement rows on missing or soft-deleted competencies (dev only)
- **Count (SELECT, `jobrole_competency_map` joined to `competency`):** `... WHERE c.deleted_at IS NOT NULL AND c.sub_institute_id<>m.sub_institute_id` = **dev: organisation 7 = 93 rows (81 roles), organisation 15 = 26 rows (12 roles, all its requirements); live: 0** (of 2,251 and 26 rows, all usable).
- Dev also has 165 organisation-7 rows with no competency row at all (165 roles) and 2 in organisation 6; live 0.
- **Effect if hidden:** dev organisation 7 loses 93 of 2,251 requirements (4%); dev organisation 15 loses all 26; **live changes by 0**. FO11 kept them on purpose (hand-back W-fo11, decision 1).
- **Fix:** none on live. A clean dev needs a fresh copy of live, not a script. **Recommendation: leave.**

## 9. Five more things that make an engine number lie (each measured)
- **9a. Organisation 7's bulk ratings (live).** `SELECT source,COUNT(*),MIN(rated_at),MAX(rated_at) FROM competency_kasba_rating WHERE sub_institute_id=7 GROUP BY source`: `self_assessment` **11,111** in 3 minutes 21 seconds (1 Oct 11:49:34-11:52:55); `hr` 477 and `manager` 477 within 7 minutes and `self` 478 (30 Sep); `manual` 1. In all 12,544 ratings, 196 people. Dev: 1,432 ratings (the 30 Sep three only).
- The engine already counts them as self-ratings (`SELF_SOURCES`), so with FO1b on they read "unverified". Whether they are real is your call; a flag would reuse item 1's. **Recommendation: ask the owner; do not flag without his word.**
- **9b. Requirements with no target level.** `SELECT COUNT(*) FROM jobrole_competency_map WHERE sub_institute_id=7 AND (required_proficiency IS NULL OR required_proficiency=0)` = **dev = live: 628 of 2,251** (162 of 165 roles; the other organisations have none). Today these pass everyone as "met" (GAP2; the FO1a no-target switch is the cure). A level per row has to be set by HR; it cannot be guessed. **Recommendation: leave until you decide the switch; give HR the 162-role list.**
- **9c. No competency is approved.** `SELECT sub_institute_id,approve_status,COUNT(*) FROM competency WHERE deleted_at IS NULL GROUP BY 1,2` = **live: 263 with no status, 3 "Pending" (organisation 6), 0 approved; dev: none approved**. Switching the approval gate ON would empty every requirement (hand-back W-fo11: organisation 6 22 of 22, 1 7 of 7, 7 2,251 of 2,251, 15 26 of 26).
- Fix: the existing "approve existing" (`GET/POST /competency/approvals/approve-existing`, admin / HR only, preview first). **Recommendation: do it for organisation 6 on your word before anyone switches the gate on; the others only if they are real.**
- **9d. Readiness gates are stale.** `SELECT sub_institute_id,MIN(computed_at),MAX(computed_at) FROM tenant_readiness_gate GROUP BY 1` = **dev = live: 13 organisations, last computed 8 Sep (organisation 6: 28 Sep; organisation 7: 1 Oct)**. `readiness:recompute` has no dry run and is scheduled (`routes/console.php:39`): this is the scheduler question (DEC17), not data. **Recommendation: leave; add it to the "set up the scheduler" task.**
- **9e. Course-request lines never resolved (live organisation 6).** `SELECT COUNT(*) FROM capability_course_request_subjects s JOIN capability_course_requests r ON r.id=s.request_id WHERE s.resolved_at IS NULL AND r.status='course_created'` = **live 5** (users 28 x1, 33 x2, 61 x2; "measured 1.00" from item 1's fixture), **dev 0**. The courses (201-203) exist (hand-back 01-TENANT-6). They feed "capability gaps needing a course". They should resolve once item 1 is done and the responder runs; do not hand-edit. **Recommendation: leave until item 1.**

## Owner table
| Item | Rows (live / dev) | Risk | Recommendation | Order |
|---|---|---|---|---|
| 2b cross-organisation manager link | 2 / 0 | low: 2 rows, reversible; changes who gets their leave approvals (inferred) | do before go-live; you pick who, or nobody | 1 |
| 4 lapsed credentials marked "valid" | 104 / 104 | low-medium: 46 people see "Expired"; 23 + 25 notices follow | do before go-live, one organisation at a time, after template migration 091300 | 2 |
| 1 test ratings (24 + 10) | 34 / 10 | medium: needs a flag and every reader changed first | do before go-live, after the build | 3 |
| 2 four manager mismatches | 4 / 4 | low | ask the owner (the Directory is the default) | 4 |
| 9c approve existing (organisation 6) | 30 / 22 | medium: only then may the gate go on | do on your word before the gate | 5 |
| 5 plans waiting for approval | 25 / 25 | low if demo data | ask whether organisation 1 is real | 6 |
| 3 empty facts of 11 people | 10, 11, 11 / same | low | you type the dates; ask about numbering | 7 |
| 7 taxonomy ("migrated", spellings) | 201 in queue / 0 | low: own track, has a before-image | follow the FO2 plan | 8 |
| 9a organisation 7 bulk ratings | 12,544 / 1,432 | high if flagged wrongly | ask the owner | 9 |
| 9b requirements with no level | 628 / 628 | none (HR work) | leave; give HR the 162-role list | 10 |
| 6 plans on older skills | 160 (158 mappable) / same | high: the screen would show the wrong skill | leave | none |
| 8 dead requirement rows | 0 / 119 (93 + 26) | none on live | leave | none |
| 9d stale readiness gates | 13 organisations / same | none | leave; scheduler task | none |
| 9e unresolved course lines | 5 / 0 | none | leave until item 1 | none |

Only the owner can answer: which manager is right for 33, 34, 35 and 43; who manages 582 and 583 (or nobody); whether organisation 1 is real; whether organisation 7's 11,111 ratings are real; whether numbers 3-12 may be assigned; whether the 25 + 23 renewal notices may go out.
