# Agent rules for the Audit Log work (every agent reads this first)

You work for the Audit Log session. Its log is `docs/platform-services/audit-log/00-PROGRESS.md`. Other sessions (Roles, Workflows, Communication) are editing the same two repos right now, so stay inside your lane.

1. **Where you may write:** only inside the folder your brief names (`docs/platform-services/audit-log/_evidence/<track>/`), plus the scratchpad directory your brief names for raw samples. Never edit application code, tests, routes, migrations, configs, or another session's files unless your brief lists that exact file.
2. **Database:** the dev connection only (the app's own default `mysql` connection). `SELECT`, `SHOW`, `EXPLAIN` only. Never INSERT, UPDATE, DELETE or run DDL. Never contact db3/live (`128.199.17.97`). Never print passwords, tokens or `.env` values. Count with `COUNT(*)`, never `information_schema.TABLE_ROWS`.
3. **Git:** never commit, stash, checkout, reset or `git add`. `git status`, `git log`, `git diff` are fine.
4. **No servers, no other agents.** Do not start `php artisan serve` or any dev server, and do not start sub-agents.
5. **Tags:** every claim is `verified` (you ran it and saw the output), `read in source` (give `file:line`), `inferred`, or `unverified`. If something cannot be done, say so plainly. Do not guess names: open the file.
6. **Scratch names:** every scratch file starts with your track prefix (`P1A_`, `P1B_`, `P1C_`).
7. **Personal data:** raw payload samples can contain people's data. In the repo keep only key sets, types, lengths and counts. Raw samples go only in the scratchpad.
8. **Finish:** your last action is to write a file named `<PREFIX>DONE.txt` in your folder containing one line (`done` plus the time). Then report in at most 500 words: the 5 facts that matter most first, then tables, then the list of files you wrote. Tell me what you could NOT do.
