#!/usr/bin/env python
"""
Runs the whole E2 census in the right order. Re-run with:

    python -I Docs/platform-services/field-settings/_evidence/census/run_all.py

Order (each step reads what the earlier ones wrote, all in this folder):
  1. census_routes.py   php artisan route:list --json on an in-memory SQLite environment (no database is opened)   -> routes-*.csv
  2. census_ui.mjs      reads g2gv0 (components/domain, app, hooks, services, lib); READ-ONLY git for the file states    -> ui-*.csv
  3. menu_tree.php      dev database, SELECT / SHOW only                                                               -> menu-*.csv
  4. census_resolve.py  reads the PHP controllers                                                                      -> controller-tables.csv
  5. census_tables.php  dev database, information_schema SELECT only                                                   -> table-columns.csv
  6. census_entities.py merges everything                                                                              -> entities.csv, CHECKLIST*.md

It starts no server, runs no migration, no PHPUnit, sends nothing, and writes only into this folder. Steps 3 and 5 refuse to run unless the app's default
connection is `mysql` (the dev database named in .env); neither can write because every statement passes a SELECT / SHOW / DESCRIBE / EXPLAIN guard.
"""
import pathlib
import shutil
import subprocess
import sys
import time

HERE = pathlib.Path(__file__).resolve().parent
REPO = HERE.parents[4]


def tool(name, fallbacks):
    found = shutil.which(name)
    if found:
        return found
    for f in fallbacks:
        if pathlib.Path(f).is_file():
            return f
    sys.exit('cannot find %s on PATH' % name)


def main():
    php = tool('php', ['C:/xampp/php/php.exe'])
    node = tool('node', ['C:/Program Files/nodejs/node.exe'])
    py = sys.executable
    steps = [
        ('census_routes.py', [py, '-I', str(HERE / 'census_routes.py')]),
        ('census_ui.mjs', [node, str(HERE / 'census_ui.mjs')]),
        ('menu_tree.php', [php, str(HERE / 'menu_tree.php')]),
        ('census_resolve.py', [py, '-I', str(HERE / 'census_resolve.py')]),
        ('census_tables.php', [php, str(HERE / 'census_tables.php')]),
        ('census_entities.py', [py, '-I', str(HERE / 'census_entities.py')]),
    ]
    for name, cmd in steps:
        print('=' * 20, name, flush=True)
        t = time.time()
        r = subprocess.run(cmd, cwd=str(REPO))
        print('--- %s finished in %.1fs, exit %d' % (name, time.time() - t, r.returncode), flush=True)
        if r.returncode != 0:
            sys.exit('stopped: %s failed' % name)


if __name__ == '__main__':
    main()
