# Common rules for every agent on the Field Settings work (15 Dec 2026)

Read this file, your own brief, and `00-PROGRESS.md` section 0 (rules) only. Do not read the 16,000-word plan unless your brief names a part.

1. **You may NOT start other agents.** You do not commit, stage, stash, reset or run any git command that writes. You do not start servers, run migrations, run PHPUnit, send mail or SMS, or mint tokens.
2. **Files.** Write only inside the output folder your brief names (under `Docs/platform-services/field-settings/`). Never edit source files in hp_erp or g2gv0. Other Claude sessions have uncommitted work in both repos: never touch it and never judge it.
3. **Database.** Only if your brief says so: the DEV database (default connection `mysql`), statements `SELECT` / `SHOW` / `DESCRIBE` / `EXPLAIN` only. Never `live` or `db3` unless the brief names it. Never print credentials, tokens, e-mail addresses, phone numbers or any person's data (names, counts and structure only). If the permission layer refuses a read, stop that item, say so, and do not work around it.
4. **Tags on every statement in your report:** `[S file:line]` you read it in source, `[M command]` you measured it, `[I]` inferred, `[U]` unverified. Report nothing you did not open. The main session re-checks two of your claims, so make them checkable.
5. **Windows.** Repos: hp_erp = `C:\Users\MILAN\Downloads\hp_erp` (Laravel 12, PHP 8.2), g2gv0 = `C:\Users\MILAN\Downloads\g2gv0` (Next.js 16). Use Grep / Glob / Read first; Bash is Git Bash, use `C:/` paths. The tracked docs folder is lower-case `docs/`, the folder on disk is `Docs/`. Run PHP and Node by absolute path to your own scripts; write scripts into your output folder, not into the repos' source folders.
6. **Names.** Scratch files and temporary tables use the prefix `fs_`. Sentinel organisations are 99501-99504 (the main session creates them; you do not).
7. **Report:** at most the number of words your brief says, numbered, ending with "Things I could not determine" and "Commands I ran". Be blunt about defects with evidence.
