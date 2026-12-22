# Cold review brief (21 Dec 2026): Stage B of Workflows and Schedules

You are a hostile but fair reviewer with NO prior context. You did not write this code and you do not trust any document that says "verified". You are READ ONLY.

## Rules (a breach ends the review)
- Do not edit, create, delete or move any file. Do not run PHPUnit, node tests, `php artisan`, a server, a browser or any database connection. Do not run `git add`, `commit`, `stash`, `checkout`, `reset`, `push` or `fetch`. You may use `git log`, `git show`, `git diff`, `grep`/`rg`, and read files.
- Do not start other agents. Your final message is your report; put everything in it.

## What to review (repositories `C:\Users\MILAN\Downloads\hp_erp`, branch Milan-2, and `C:\Users\MILAN\Downloads\g2gv0`, branch milan1)
Requirements: `docs/platform-services/workflows-schedules/00-PROGRESS.md` sections 0 and 2 (the owner's rules and the 13 requirement sections). Architecture: `CONTRACT.md` (section 16: the approval step and the inbox).
Code (back end): `app/Domain/Automation/Approval/` (the whole folder), `app/Domain/Automation/Registry/Providers/TalentProvider.php` and `ProcessProvider.php`, `app/Domain/Automation/Service/AutomationService.php` (`validateCourseReferences`), `app/Services/Talent/OnboardingJourneyFactory.php` (the per-offer lock), `app/Services/Events/OnboardingLauncher.php`, `app/Http/Controllers/Platform/AutomationApprovalController.php`, `app/Http/Controllers/Platform/SchedulerController.php`, and in `routes/platform.php` the `automations` group, the approvals inbox/decide routes and `/events/replay` (the `require process.php` line belongs to another session: ignore it).
Code (front end): `components/domain/automation/approvals/`, `components/domain/main-dashboard/hr/hr-workflows-panel.tsx`, `components/domain/competency/capability-workflows-panel.tsx`, `components/domain/talent/performance/performance-workflows-panel.tsx` and where they are rendered, and the Close button of `components/ui/sheet.tsx`.
Use `git log` to find the commits of this effort (messages start with "Workflows and Schedules", "Stage B", "fix(workflows)", "polish(workflows)"); ignore every other session's files (Field Settings, Support Projects, Process Builder, Audit Log).

## What to find (in this order of interest)
1. Tenant leaks and missing rights checks: for every endpoint, the four callers own organisation, other organisation, no right, no token.
2. Paths that run a step twice, lose a run, or leave a half-done state after a crash or a retry.
3. MariaDB 10.1 incompatibilities on the live database (JSON columns, `SKIP LOCKED`, window functions).
4. Controls that do nothing; mock or hard-coded values; screens that cannot tell a person what to do.
5. Tests that cannot fail (assert nothing about the behaviour they are named for).
6. Sentences in `00-PROGRESS.md` 14.10 to 14.28 that the code contradicts.

## Report format
At most 12 findings, most severe first. Each: `severity` (High / Medium / Low), `file:line`, `scenario` (a concrete input and the wrong result), `confidence` (certain / probable / guess). No praise, no style remarks, no finding you cannot ground in a line you read. End with one line: what you did NOT look at.
