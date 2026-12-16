# A2 work log: backend tests for the eight splices (Track A2)

Owner: Track A2 (one agent, 16 Dec 2026). Repository: hp_erp, branch Milan-2. Brief: the lead's message of 16 Dec 2026 (tests for splices 2, 4, 7, 8 a-c, 9, 10 of `briefs/A-splices.md`). Report: `_evidence/backend/A2-report.md` (27 lines).
Evidence tags: verified (I ran or read the primary source myself) / read in source / inferred / unverified.

## State: SAFE STOP, 16 Dec 2026 ~11:20 (the lead's stop message: usage limit)

DONE and GREEN [verified]: `SpliceReadersTest` OK (30 tests, 1593 assertions); `tests/Feature/SupportProjects` OK (252 tests, 3337 assertions), run once; `tests/Unit/SupportProjects` OK (35 tests, 40 assertions). Neighbouring suites (the eight `A-splices.md` names, five more, three Unit guards): all green, numbers in the report. Nothing is half-edited; no commit, push, migration, server or database command; no file under app/, routes/, database/, config/ and no existing test was edited; the phpunit lock was not touched.
STOPPED on purpose: the final-file mutation pass (13 subjects) in the scratch copy: the 19 splice mutants ran (18 killed, `s2_ignores_archived` interrupted, killed in the 12-subject pass); the 24 mutants of `ProjectVisibility`, `TaskEditAccess` and the wrong splices were not re-run on the final file (all killed by the 12-subject file except `pv_seesAll_only_viewright`, which I ran alone on the final file: killed by 8 tests). The background runs were stopped and the scratch product files restored byte for byte from the repository (checked); the 61 vendor junctions of the scratch copy were removed (`cmd /c rmdir`; the repository's vendor was checked intact: 62 dirs, laravel/framework and phpunit present), so the copy cannot run PHPUnit any more.

## Files (mine)

* `tests/Feature/SupportProjects/SpliceWorld.php` (trait, NEW) and `SpliceReadersTest.php` (NEW, 30 tests, 13 subjects); this log; `_evidence/backend/A2-report.md`.
* Scratch, outside the repo: `D:/dev/sp-scratch/a2/` (`a2_*` tools and runners, `out*/` results, `neigh/` neighbour outputs, `repo/` the copy with the three probe tests; first pass `out_batch1_first_draft/`, 12-subject pass `out_pass2_12subjects/`, `out_discarded_cr/` = an empty pass where a carriage return in the names applied nothing).

## Coverage (group run last lines; test names in the report)

fixture 1 / 45; (a) search 5 / 215; (b) CRM tabs 3 / 187; (c) calendar milestones, checkpoints, .ics 4 / 222; (d) event link create and update 5 / 277; (e) bulk import JSON and CSV 5 / 355; (f) Dashboard save 5 / 174; across (view-right deny, host before the migration) 2 / 118. Sum 30 / 1593.

## Found (details and file:line in the report s.4)

Splice 2 also widens `updateVisibility` (WorkspaceController.php:238) and `followUp` (:559); `CalendarController::linkedEvents` (405-450) and `show` (115-128) expose events linked to a hidden Support Project; the importer's `user_id` comes from the body (BulkTaskController.php:43); task chips still name a hidden project (Q20). The existing `ProjectVisibilityReadersTest` lets three `ProjectVisibility` mutants live (the privileged branch of `seesAll`, membership of ANY project in `canSee` and in `visibleSql`); `SpliceReadersTest` kills them.

## Resume point

Nothing is pending in the repository. If work resumes: (1) the lead's own mutation round in the repository (the scratch definitions are in `a2_mutants.py` / `a2_mutants2.py`: file, exact old text, new text); (2) decisions on report s.4 items 1 to 3 (a test can be added once decided); (3) the lead may add the two extra subjects (Tess, Hana) to `ProjectVisibilityReadersTest`; (4) the scratch copy can be deleted: remove nothing with `rm -r` on `repo/vendor` before checking it holds no junction (none are left).
