r"""Mutation proof for the Workflows and Schedules FRONT END (the screens, their logic and the builder).

A suite that is green proves nothing until it is shown to go RED when the code is made wrong. Both front-end agents said their tests passed first time more often than they
liked. This breaks the code ONE SMALL THING AT A TIME, runs the tests that should notice, and requires a failure. It restores every file byte for byte and proves it with SHA-256,
in a `finally` and again at exit.

    python Docs/platform-services/workflows-schedules/_evidence/mutation/mutate_automation_frontend.py --nobody-is-editing [--operators N] [--seed S] [ID ID ...]

Two sources of mutants:
  1. `frontend-mutants.json`, hand written: a safeguard put back to the dangerous state it exists to prevent (id, what, file, [[exact text, replacement]], [targeted test files]).
  2. `--operators N`: N mutants chosen with a fixed seed from the logic files (`lib/automation/*.ts` and `lib/automation/builder/*.ts`, never tests or fixtures): one comparison
     (`<` `>` `<=` `>=` `===` `!==`) or one boolean joiner (`&&` `||`) turned into its opposite on one line. Many of these are EQUIVALENT (the same behaviour either way) and
     survive honestly; the survivors are listed so that a person can tell a missing test from an equivalent change.

Each mutant is tried against, in order: (a) the test file of the same name (the unit test), (b) every pure test of the folder, (c) the screen tests of the folder. The verdict says
which stage first noticed: CAUGHT-BY-UNIT, CAUGHT-BY-PURE, CAUGHT-BY-SCREEN, or SURVIVED. INVALID means the change did not apply once or broke compilation (it proves nothing and
is never counted).

The front-end repository has no lock the way the PHP tests do, so THIS SCRIPT REFUSES TO RUN unless you say, with `--nobody-is-editing`, that no agent and no editor is changing
files under components/domain/automation, lib/automation, lib/platform or app/platform-services right now; and it checks that nothing there changed in the last 90 seconds.
It refuses to start unless the baseline is green. Tests run with `node --import tsx --test`, never `npx`.
"""
import atexit
import datetime
import glob
import hashlib
import json
import os
import random
import re
import subprocess
import sys
import time

ROOT = r'C:\Users\MILAN\Downloads\g2gv0'
HP = r'C:\Users\MILAN\Downloads\hp_erp'
OUT = os.path.join(HP, 'docs', 'platform-services', 'workflows-schedules', '_evidence', 'mutation')
WATCHED = ['components/domain/automation', 'lib/automation', 'lib/platform', 'app/platform-services']
FULL = ['lib/automation/**/*.test.ts', 'lib/automation/**/*.test.tsx', 'lib/platform/automations.test.ts', 'lib/platform/workflow-tabs.test.ts', 'lib/platform/workflow-tabs-screen.test.tsx', 'lib/platform/my-approvals-screen.test.tsx']
MUTATIONS_FILE = os.path.join(OUT, 'frontend-mutants.json')
NOT_LOGIC = ('fixtures.ts', 'screen-kit.ts', 'real-server.ts', 'jobs-fixtures.ts', 'machine-zone.ts', 'builder-kit.ts', 'test-fixtures.ts')
OPERATORS = [(' === ', ' !== '), (' !== ', ' === '), (' && ', ' || '), (' || ', ' && '), (' <= ', ' < '), (' >= ', ' > '), (' < ', ' <= '), (' > ', ' >= ')]

ORIGINALS = {}


def sha(data):
    return hashlib.sha256(data).hexdigest()


def restore_all():
    for path, (raw, digest) in ORIGINALS.items():
        if os.path.exists(path) and sha(open(path, 'rb').read()) != digest:
            open(path, 'wb').write(raw)


atexit.register(restore_all)


def newest_change_age_seconds():
    newest = 0.0
    for rel in WATCHED:
        for d, _, files in os.walk(os.path.join(ROOT, rel)):
            for f in files:
                try:
                    newest = max(newest, os.path.getmtime(os.path.join(d, f)))
                except OSError:
                    pass
    return time.time() - newest


def run_tests(files):
    if not files:
        return {'code': 0, 'tests': 0, 'fail': 0, 'broken': False, 'failing': [], 'seconds': 0}
    env = dict(os.environ, NODE_OPTIONS='--max-old-space-size=4096')
    started = time.time()
    try:
        done = subprocess.run(['node', '--import', 'tsx', '--test', '--test-timeout=120000'] + files, cwd=ROOT, capture_output=True, text=True, timeout=1500, env=env)
    except subprocess.TimeoutExpired:
        # A mutant that makes the code loop for ever is noticed by the tests, as surely as one that makes them fail.
        return {'code': 1, 'tests': -1, 'fail': 1, 'broken': False, 'failing': ['(the tests did not finish: the mutant made the code loop)'], 'seconds': round(time.time() - started, 1)}
    text = done.stdout + done.stderr
    num = lambda name: int((re.search(r'^# %s (\d+)' % name, text, re.M) or [0, -1])[1])
    broken = bool(re.search(r'SyntaxError|Transform failed|ERR_MODULE_NOT_FOUND|Cannot find module|Unexpected token|Expected ', text)) and num('tests') <= 0
    failing = re.findall(r'^\s*not ok \d+ - (.+)$', text, re.M)

    return {'code': done.returncode, 'tests': num('tests'), 'fail': num('fail'), 'broken': broken, 'failing': failing[:3], 'seconds': round(time.time() - started, 1)}


def tests_for(rel):
    """The three stages of tests for a file: its own unit test, every pure test beside it, the screen tests beside it."""
    folder = os.path.dirname(rel)
    stem = os.path.splitext(os.path.basename(rel))[0]
    own = [f for f in (folder + '/' + stem + '.test.ts', folder + '/' + stem + '.test.tsx') if os.path.exists(os.path.join(ROOT, f.replace('/', os.sep)))]
    pure = sorted(f.replace(os.sep, '/') for f in glob.glob(os.path.join(ROOT, folder.replace('/', os.sep), '*.test.ts')))
    pure = [os.path.relpath(f, ROOT).replace(os.sep, '/') for f in pure]
    screen = [os.path.relpath(f, ROOT).replace(os.sep, '/') for f in sorted(glob.glob(os.path.join(ROOT, folder.replace('/', os.sep), '*.test.tsx')))]
    return own, pure, screen


def operator_mutants(count, seed):
    candidates = []
    for sub in ('lib/automation', 'lib/automation/builder'):
        for path in sorted(glob.glob(os.path.join(ROOT, sub.replace('/', os.sep), '*.ts'))):
            name = os.path.basename(path)
            if name.endswith('.test.ts') or name in NOT_LOGIC or name.endswith('.d.ts'):
                continue
            rel = sub + '/' + name
            text = open(path, encoding='utf-8').read()
            lines = text.split('\n')
            for number, line in enumerate(lines):
                stripped = line.strip()
                if stripped.startswith(('//', '*', '/*', 'import ', 'export type', 'type ', 'interface ', 'export interface')) or '=>' in stripped and ' < ' in stripped and '<' in stripped.split('=>')[0]:
                    continue
                if text.count(line) != 1:
                    continue
                for old_op, new_op in OPERATORS:
                    for match in re.finditer(re.escape(old_op), line):
                        before = line[:match.start()]
                        if before.count("'") % 2 or before.count('"') % 2 or before.count('`') % 2:
                            continue  # inside a string
                        mutated = line[:match.start()] + new_op + line[match.end():]
                        candidates.append({'file': rel, 'line': number + 1, 'edits': [[line, mutated]], 'what': '%s:%d  %s -> %s   %s' % (name, number + 1, old_op.strip(), new_op.strip(), stripped[:70])})
    random.Random(seed).shuffle(candidates)
    chosen = candidates[:count]
    for index, m in enumerate(chosen, 1):
        m['id'] = 'OP-%03d' % index

    return chosen, len(candidates)


def try_mutant(m, base_full):
    path = os.path.join(ROOT, m['file'].replace('/', os.sep))
    raw = open(path, 'rb').read()
    ORIGINALS[path] = (raw, sha(raw))
    text = raw.decode('utf-8')
    crlf = '\r\n' in text
    verdict, note, failing = 'INVALID', '', []
    try:
        changed = text
        for old, new in m['edits']:
            o = old.replace('\n', '\r\n') if crlf else old
            n = new.replace('\n', '\r\n') if crlf else new
            if changed.count(o) != 1:
                raise ValueError('text found %d times, not once: %s' % (changed.count(o), old[:60]))
            changed = changed.replace(o, n)
        open(path, 'wb').write(changed.encode('utf-8'))
        if m.get('tests'):
            stages = [('UNIT', m['tests'])]
        else:
            own, pure, screen = tests_for(m['file'])
            stages = [('UNIT', own), ('PURE', [f for f in pure if f not in own]), ('SCREEN', screen)]
        for stage, files in stages:
            if not files:
                continue
            result = run_tests(files)
            if result['broken']:
                verdict, note = 'INVALID', 'the mutation broke compilation'
                break
            if result['code'] != 0 or result['fail'] > 0:
                verdict, failing = 'CAUGHT-BY-' + stage, result['failing']
                break
        else:
            verdict, note = 'SURVIVED', m.get('believes', 'no test noticed')
    except Exception as error:  # noqa: BLE001
        verdict, note = 'INVALID', str(error)
    finally:
        open(path, 'wb').write(raw)
        if sha(open(path, 'rb').read()) != ORIGINALS[path][1]:
            print('!!! FILE NOT RESTORED: ' + path)
            sys.exit(3)

    return verdict, note, failing


def main():
    if '--nobody-is-editing' not in sys.argv:
        print('refusing: say --nobody-is-editing once you have checked that no agent or editor is changing the front-end files')
        sys.exit(2)
    age = newest_change_age_seconds()
    if age < 90:
        print('refusing: a file under the watched folders changed %.0f seconds ago; somebody is editing' % age)
        sys.exit(2)
    args = sys.argv[1:]
    count = int(args[args.index('--operators') + 1]) if '--operators' in args else 0
    seed = int(args[args.index('--seed') + 1]) if '--seed' in args else 20261215
    wanted = {a for a in args if re.match(r'^[A-Z]+-\d+$', a)}

    mutants = []
    if os.path.exists(MUTATIONS_FILE):
        mutants += json.load(open(MUTATIONS_FILE, encoding='utf-8'))
    pool = 0
    if count:
        generated, pool = operator_mutants(count, seed)
        mutants += generated
    mutants = [m for m in mutants if not wanted or m['id'] in wanted]

    base = run_tests(FULL)
    print('BASELINE (no mutation): code=%s tests=%s fail=%s (%ss); %d mutants%s' % (base['code'], base['tests'], base['fail'], base['seconds'], len(mutants), (' chosen from %d operator candidates (seed %d)' % (pool, seed)) if count else ''))
    if base['code'] != 0 or base['fail'] != 0:
        print('the baseline is not green; a red run would prove nothing. Stopping.')
        sys.exit(1)

    results = []
    for m in mutants:
        verdict, note, failing = try_mutant(m, base)
        results.append({'id': m['id'], 'what': m['what'], 'file': m['file'], 'verdict': verdict, 'by': failing[:1], 'note': note})
        print('%-7s %-20s %s %s' % (m['id'], verdict, m['what'][:90], ('| ' + failing[0][:60]) if failing else ('| ' + note[:60] if note else '')), flush=True)

    tally = {}
    for r in results:
        tally[r['verdict']] = tally.get(r['verdict'], 0) + 1
    valid = sum(v for k, v in tally.items() if k != 'INVALID')
    caught = sum(v for k, v in tally.items() if k.startswith('CAUGHT'))
    print('\nTOTAL:', ', '.join('%s %d' % (k, v) for k, v in sorted(tally.items())), '| killed %d of %d valid (%.0f%%)' % (caught, valid, 100.0 * caught / valid if valid else 0))
    stamp = datetime.datetime.now().strftime('%Y%m%d-%H%M')
    json.dump({'at': stamp, 'seed': seed, 'operator_pool': pool, 'baseline': base, 'results': results, 'tally': tally}, open(os.path.join(OUT, 'frontend-results-%s.json' % stamp), 'w', encoding='utf-8'), indent=2)
    survivors = [r for r in results if r['verdict'] == 'SURVIVED']
    with open(os.path.join(OUT, 'frontend-results-%s.txt' % stamp), 'w', encoding='utf-8') as out:
        out.write('FRONT-END MUTATION PROOF %s   baseline: %s tests, %s fail\n\n' % (stamp, base['tests'], base['fail']))
        for r in results:
            out.write('%-7s %-20s %s\n' % (r['id'], r['verdict'], r['what']))
            if r['by']:
                out.write('        by: %s\n' % r['by'][0])
        out.write('\nTOTAL: %s\n' % ', '.join('%s %d' % (k, v) for k, v in sorted(tally.items())))
        out.write('SURVIVORS (a missing test or an equivalent change; a person decides which):\n')
        for r in survivors:
            out.write('  %s %s\n' % (r['id'], r['what']))
    changed_files = [p for p, (raw, digest) in ORIGINALS.items() if sha(open(p, 'rb').read()) != digest]
    print('files still different from before the run:', changed_files or 'none (every file restored byte for byte)')


if __name__ == '__main__':
    main()
