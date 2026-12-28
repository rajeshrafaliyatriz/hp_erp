"""Apply ONE additive migration on a shared database host with the safeguards: the before-image of the tables it touches, a dry run (--pretend), the real run (--path, never a plain migrate),
the read-back, and the evidence file.  The owner's word for these changes: 24 Dec 2026 ("database db3 ma live kr").
usage: python apply_live.py [--no-pretend] <live|mysql> <migration-file-name-without-path> <table> [<table> ...]
--no-pretend: only for a migration that READS the host's column type (--pretend cannot answer a SELECT, so it stops); the scratch-table rehearsal (rehearse_live.php, its evidence file
rehearsal_<name>.txt) takes the dry run's place and the script says so in the evidence.
Run it in a shell WITHOUT the local-clone environment (it prints the host).  The undo is the migration's down(), or `php artisan migrate:rollback --path=<file> --database=<name> --force`."""
import datetime
import os
import re
import subprocess
import sys

REPO = r'C:\Users\MILAN\Downloads\hp_erp'
OUT = os.path.join(REPO, 'Docs', 'talent-management', '_evidence', '2026-12-24', 'finish')
argv = [a for a in sys.argv[1:] if a != '--no-pretend']
no_pretend = len(argv) != len(sys.argv) - 1
name, migration, tables = argv[0], argv[1], argv[2:]
if name not in ('live', 'mysql'):
    raise SystemExit('host must be live or mysql')
if not migration.endswith('.php'):
    migration += '.php'
path = f'database/migrations/{migration}'
if not os.path.isfile(os.path.join(REPO, path)):
    raise SystemExit('no such migration file: ' + path)

lines = []


def say(text=''):
    print(text, flush=True)
    lines.append(text)


def run(*args, timeout=900):
    r = subprocess.run(list(args), cwd=REPO, capture_output=True, text=True, timeout=timeout)
    return r.returncode, re.sub(r'\x1b\[[0-9;]*m', '', r.stdout + r.stderr)


def columns(table):
    code, out = run('php', os.path.join(OUT, '..', 'closure-audit', 'columns_state.php'), name, table)
    return '\n'.join(l for l in out.splitlines() if l.startswith('  ') or l.startswith('connection') or l.startswith('server'))


say(f'=== {migration} on {name}, {datetime.datetime.now():%Y-%m-%d %H:%M} IST')
for table in tables:
    say(f'--- BEFORE: {table}')
    say(columns(table))

if no_pretend:
    say('--- DRY RUN (--pretend) SKIPPED: this migration reads the host\'s column type, which --pretend cannot answer. The scratch-table rehearsal on the same host replaces it: rehearsal_' + migration[:-4] + '.txt')
else:
    code, out = run('php', 'artisan', 'migrate', f'--path={path}', f'--database={name}', '--pretend')
    say('--- DRY RUN (--pretend): exit ' + str(code))
    say('\n'.join(l[:230] for l in out.splitlines() if l.strip())[:3000])
    if code != 0:
        open(os.path.join(OUT, f'live_apply_{migration[:-4]}.txt'), 'w', encoding='utf-8').write('\n'.join(lines))
        raise SystemExit('dry run failed: nothing applied')

code, out = run('php', 'artisan', 'migrate', f'--path={path}', f'--database={name}', '--force')
say('--- APPLY: exit ' + str(code))
say('\n'.join(l[:200] for l in out.splitlines() if l.strip())[:1500])

for table in tables:
    say(f'--- AFTER: {table}')
    say(columns(table))

open(os.path.join(OUT, f'live_apply_{migration[:-4]}.txt'), 'w', encoding='utf-8').write('\n'.join(lines))
print('evidence written')
