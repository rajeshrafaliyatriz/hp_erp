# S3: competency-to-course links, management findings with "Create task", verify and smoke-test the release

Read `00-CONTRACT.md` first. Suggested back-end port 8013. Progress file: `PROGRESS-S3.md`. About 12 hours of work.
Order: A, B, then C (verify and smoke test last, so it also sees what the other sessions pushed). Milan's messages in your session beat this file.
No AI in this track by default: no draft-course queueing, no model call. `InsightService` says of itself that it does not persist, cache, dispatch or call a model; keep it that way.

## A. Repair competency-to-course links (week-plan row 9, about 3 h)

Audit numbers from dev on 26 Dec (re-measure): 288 competencies, 98 course links, 21 of them point to a course that does not exist and 9 to a competency that does not exist; 210 competencies have no course at all.
What to build:
1. Find the link table(s). Start from `app/Console/Commands/CompetencyCourseAutopilot.php`, `LmsRepairTenantDataCommand.php`, `LmsSeedCapabilityLoop.php`, `BackfillEvidenceLmsCommand.php` and `database/migrations/2026_08_07_100000_phase3_foundation_join_tables.php`. Count the broken links per organisation yourself.
2. A data command (contract section 7: dry run by default, `--apply` to write, one transaction per organisation, a re-run changes nothing, the summary saved under `Docs/week-2026-12-28/evidence-s3/`). For each broken link it proposes ONE of: relink to an existing course with the same title in the same organisation, or mark the link retired. It deletes no row and leaves a healthy link alone. A person reads the dry-run list and says go. Dev: run, read, apply, show before and after. Live: prepare the exact commands and the dry-run output and wait for Milan's "go".
3. The ranked list of competencies without a course: rank by how many people have a gap on it and how important it is for their roles (use data that exists: gap and rating rows, role requirements). Top 20 first. Show it inside an existing capability or learning screen (find the nearest, extend it, tell Milan where). Each row has a plain "Add a course" action that opens a picker of existing LMS courses and writes one link; that is how the list gets shorter without AI. The 1,798 ratings (126 seeded) are not touched.
Done when: on dev the broken links are 0 after review, the dry-run evidence is saved, the top-20 list shows in an existing screen, and one "Add a course" click writes a link that reads back.

## B. Management findings with an action (week-plan row 10, about 4 h)

Show a manager the top five findings from the existing `InsightService`, each with "Create task". No new engine, no new detector.
What to build:
1. Read `app/Domain/Intelligence/InsightService.php` and `app/Http/Controllers/Api/Intelligence/IntelligenceController.php`. Its order of work is a safety design: authorise first, isolate failures, suppress small groups, then filter and sort. Keep every guard; your new code asks the service and never reads a detector's table itself.
2. Choose the five: highest severity first, then newest, one per detector where possible so the list is not five copies of one thing. A finding shows a plain title, who or what it is about (as the small-group guard allows), the number behind it, and its source in words ("Attendance, last 30 days"). Fewer than five: show what exists. None: "Nothing needs your attention right now", and when it was last checked.
3. Put it where managers already land (the HR / manager dashboard under `components/domain/main-dashboard/`) as one card, "Needs your attention". No new sidebar entry. If S1 has pushed the overdue-task rule, the task findings read it (check the PR comment); if not, do not wait.
4. "Create task" opens the normal create-task flow pre-filled (title from the finding, due a week out, assignee the manager, a link back to the finding); the manager edits and saves; it creates a real task through the existing task endpoint, not a copy of its logic. After saving, the card shows "Task created" for that finding.
5. Rights: the people who can call the Intelligence endpoint; anyone else sees no card, not an error.
6. Tests: "five findings with source", "Create task writes a real task and reads back", "no access = no card".
Done when: five live findings with their source show on the dev dashboard for a manager login, and one became a real task (keep its id as evidence, then remove that test task).

## C. Verify and smoke-test the release (week-plan rows 4, 7 and the migration check from row 2, about 3 h)

Not a test suite: a pass/fail sheet with links, 3 to 4 minutes per flow. Use your own back-end server and the dev database (writes are fine there). Read `Docs/agentic-crm/00-PROGRESS.md` and `SESSION-RULES.md` before CRM work and add one log line at the end. Nothing is sent: never press "Send quote", "Send reminder", "Send e-mail" or anything that sends (the local mail profile is a real Gmail). "Convert to order" is fine.
1. Flows of the 26 Dec release: quote to order; ticket to task card; Repeat on a task; the Time tab; task templates; the Talent filters. One run each: does it open, show real rows, does the main action work and read back.
2. "My interviews" (week-plan row 4, built, merged and deployed 28 Dec: g2gv0 #507 #509, hp_erp #713 #716). With an ordinary Employee login on dev check that the person sees only their own interviews, opens the brief (a band and competency gaps, never exact marks, salary, offer or notes), submits feedback without HR rights, and cannot see other panel members' scorecards before their own is submitted. Fix real defects with a small test each.
3. Talent migrations (week-plan row 2). Audit says the round-2 migrations are not applied; memory says live 26 Dec and dev 28 Dec. Measure: `python docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools/w4db.py <dev|live> -- php docs/agentic-crm/_evidence/db-sync-2026-12-28/tools/pending_migrations.php <dev|live> database/migrations` (read-only). Confirm `talent_team_roles` and `talent_candidate_competency_scores` exist on both hosts and that `role_id`, `fit_percent`, `strategy` exist (`SHOW COLUMNS`, never a bound `LIKE ?` on live). Table in your progress file: each pending file, dev or live, what it does, safe or not (a DROP, or a seed touching every organisation, needs Milan's word), his "go" line to copy. Apply nothing to live. Also check on dev that hiring roles save and competency fit shows on a candidate.
4. Run only the `lib/signals` front-end tests (4 failed on 26 Dec). A small fix in a file that is not Social and not the Connectors-tab AI sources: fix it. The rest: list with test name and one-line cause, owner Harshit or the Social session.
Output: `Docs/week-2026-12-28/SMOKE-SHEET.md`: one table (flow, pass or fail, what you did in one line, link or screenshot path, owner of the fix). A failing flow in code that is not another session's: fix it with a small test, or list it with the cause.
Live: a read-only look only if Milan gives you a login in this session; otherwise write "not verified on live".

## Finish line

PR links, `PROGRESS-S3.md`, the dry-run evidence and the live "go" lines, `SMOKE-SHEET.md`, and a Gujarati summary with one picture of the "Needs your attention" card.
