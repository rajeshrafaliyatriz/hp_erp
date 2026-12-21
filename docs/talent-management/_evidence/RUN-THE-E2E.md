# How to repeat the Talent end-to-end check (local clone, nothing remote is written)

Why a local clone: on 21 Dec 2026 the shared dev database `202.47.117.220` could not take writes (its disk was full), so the run used a copy of the dev data on this PC. Nothing below touches a remote host, sends e-mail, or writes to the company file bucket.

1. **Local database** (XAMPP MariaDB, port 3307, folder `D:\dev\talent-e2e-db`): start `C:\xampp\mysql\bin\mysqld.exe --defaults-file=D:/dev/talent-e2e-db/my.ini --console`. If the folder is gone, rebuild it with `e2e/clone_dev.php` (read-only on dev; see memory note `g2g-dev-db-write-blocked-local-clone`). Create the trigger-definer user once: `CREATE USER 'dev_db'@'%' ...; GRANT ALL ON hp_erp_e2e.* TO 'dev_db'@'%';`.
2. **Backend** (all database connections forced to the clone, mail to the log, uploads to a local folder): `source e2e/e2e_env.sh`, then from `hp_erp/public`: `php -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`.
3. **Sessions** for the two test logins (tenant 6; no password involved, 3-hour tokens): `source e2e/e2e_env.sh && php e2e/mint_session.php` (writes `session_admin.json` / `session_employee.json` next to the script's `$out` folder; `--delete` removes the tokens). Edit `$out` in the script to a folder outside the repository.
4. **Frontend**: from `g2gv0`, `node node_modules/next/dist/bin/next dev -p 3000` (use `localhost`, not `127.0.0.1`). The dev server is shared with other sessions: if port 3000 is already taken, wait for it or stop your own copy only.
5. **Run**: `node browser/shoot.cjs admin before` (screens), `node browser/e2e_ui.cjs run1` (requisition -> candidate -> shortlist -> interview -> offer -> accept -> onboarding -> directory; `RESUME=run1 FROM=5` continues a run), `node browser/a11y.cjs a11y` (axe-core, needs `npm i axe-core` in `D:/dev/talent-e2e-db/axe`). `e2e/lifecycle_api.py` and `e2e/transitions_api.py` run the same lifecycle and the transition rules through the HTTP API.
6. **Clean up**: delete the tokens (`mint_session.php --delete`), stop the servers, delete `D:\dev\talent-e2e-db` (it holds other tenants' rows from the dev data).

Evidence of the 21 Dec runs: `2026-12-21/before`, `before-retry`, `after-f1` (screens), `forms` (every Create form's controls), `e2e-ui-r1` (steps 1-4), `e2e-ui-r8` (steps 5-7).
