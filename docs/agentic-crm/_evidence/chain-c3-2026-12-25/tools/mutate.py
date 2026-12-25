"""Mutation runner for Track C3.

usage: python -I mutate.py <spec.json> <out.txt>

For every distinct test file of the spec the UNMUTATED baseline is run first (a command error looks like a 100 % kill otherwise). Then, for each mutation: the target file is saved
OUTSIDE the repo trees (scratchpad/c3/mutation/<label>.orig), the mutation is applied by exact string replacement (each `old` must occur exactly once), ONE test file is run, and the
file is restored in a `finally`, then compared byte for byte with the saved copy. A shared file (restore: "inverse") is restored by undoing only the replaced text, so another session's
concurrent edit to the same file is never overwritten; the saved copy is then compared only as information.

spec: {"runner": "phpunit" | "node", "root": "...", "mutations": [{"label","target","replace":[[old,new],...],"test","restore":"copy"|"inverse"}]}
"""
import json
import os
import re
import subprocess
import sys
import time

HERE = os.path.dirname(os.path.abspath(__file__))
MUT = os.path.join(HERE, 'mutation')
os.makedirs(MUT, exist_ok=True)

spec = json.load(open(sys.argv[1], encoding='utf-8'))
out_path = sys.argv[2]
root = spec['root']
runner = spec.get('runner', 'phpunit')
lines = []


def say(text=''):
    print(text, flush=True)
    lines.append(text)


def run_test(test):
    if runner == 'phpunit':
        p = subprocess.run(['bash', 'D:/g2g-wpa1-work/phpunit-lock.sh', test], capture_output=True, text=True, cwd=root, timeout=1500, encoding='utf-8', errors='replace')
    else:
        p = subprocess.run(['node', '--import', 'tsx', '--test', test], capture_output=True, text=True, cwd=root, timeout=1500, encoding='utf-8', errors='replace')
    out = (p.stdout or '') + (p.stderr or '')
    if runner == 'phpunit':
        ok = re.search(r'^OK \((\d+) tests?, (\d+) assertions?\)', out, re.M)
        bad = re.search(r'^Tests: (\d+), Assertions: (\d+)(.*)$', out, re.M)
        names = re.findall(r'^\d+\) (\S+)', out, re.M)
        if ok:
            return {'green': True, 'summary': ok.group(0), 'failing': []}
        if bad:
            return {'green': False, 'summary': bad.group(0), 'failing': names}
        return {'green': False, 'summary': 'NO RESULT LINE (command error?): ' + out.strip()[-300:].replace('\n', ' | '), 'failing': names, 'error': True}
    tests = re.search(r'^# tests (\d+)', out, re.M)
    fail = re.search(r'^# fail (\d+)', out, re.M)
    names = re.findall(r'^\s*not ok \d+ - (.+)$', out, re.M)
    if tests and fail:
        return {'green': fail.group(1) == '0', 'summary': f"# tests {tests.group(1)} # fail {fail.group(1)}", 'failing': names}
    return {'green': False, 'summary': 'NO RESULT LINE (command error?): ' + out.strip()[-300:].replace('\n', ' | '), 'failing': names, 'error': True}


say(f"# mutation run {time.strftime('%Y-%m-%dT%H:%M:%S')}  runner={runner}  spec={os.path.basename(sys.argv[1])}")
say('## baseline of every test file, unmutated')
tests = []
for m in spec['mutations']:
    if m['test'] not in tests:
        tests.append(m['test'])
base = {}
for t in tests:
    r = run_test(t)
    base[t] = r
    say(f"- {t}: {r['summary']}")
    if not r['green']:
        say('BASELINE IS NOT GREEN: stopping, no mutation was applied.')
        open(out_path, 'w', encoding='utf-8').write('\n'.join(lines) + '\n')
        sys.exit(2)

say('')
say('## mutations')
survivors = []
for m in spec['mutations']:
    label = m['label']
    target = os.path.join(root, m['target'])
    orig = open(target, 'rb').read()
    saved = os.path.join(MUT, label + '.orig')
    open(saved, 'wb').write(orig)
    crlf = b'\r\n' in orig
    text = orig.decode('utf-8')
    mutated = text
    problem = None
    for old, new in m['replace']:
        if crlf:
            old = old.replace('\r\n', '\n').replace('\n', '\r\n')
            new = new.replace('\r\n', '\n').replace('\n', '\r\n')
        n = mutated.count(old)
        if n != 1:
            problem = f"the text to replace occurs {n} times (must be exactly 1): {old[:90]!r}"
            break
        mutated = mutated.replace(old, new)
    if problem:
        say(f"- {label}: NOT RUN, {problem}")
        survivors.append(label + ' (not run)')
        continue
    result = None
    try:
        open(target, 'wb').write(mutated.encode('utf-8'))
        result = run_test(m['test'])
    finally:
        if m.get('restore') == 'inverse':
            cur = open(target, 'rb').read().decode('utf-8')
            for old, new in reversed(m['replace']):
                if crlf:
                    old = old.replace('\r\n', '\n').replace('\n', '\r\n')
                    new = new.replace('\r\n', '\n').replace('\n', '\r\n')
                if cur.count(new) == 1:
                    cur = cur.replace(new, old)
            open(target, 'wb').write(cur.encode('utf-8'))
        else:
            open(target, 'wb').write(orig)
    same = open(target, 'rb').read() == orig
    killed = (not result['green']) and not result.get('error')
    if not killed:
        survivors.append(label)
    say(f"- {label}: {'KILLED' if killed else 'SURVIVED'} | {result['summary']} | failing: {', '.join(result['failing'][:4]) or '-'} | restored byte for byte: {same}")

say('')
say(f"survivors: {survivors if survivors else 'none'}")
open(out_path, 'w', encoding='utf-8').write('\n'.join(lines) + '\n')
