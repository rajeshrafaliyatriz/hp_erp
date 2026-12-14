"""My own spot-check of the front-end track (the agent reported 28 mutations caught; this re-does four of them independently): put a safeguard back out, one at a time,
expect the screen's tests to go red, and always restore every file byte for byte.

    python Docs/platform-services/roles-permissions/_evidence/mutate_rp_frontend_spotcheck.py [F1 F2 ...]

Run it with nothing else using the g2gv0 working tree (a dev server would compile a half-mutated file).
"""
import hashlib
import os
import re
import subprocess
import sys

ROOT = r'C:\Users\MILAN\Downloads\g2gv0'
TEST = ['--import', 'tsx', '--test', 'lib/role-permissions/*.test.ts', 'lib/role-permissions/*.test.tsx']

LIB = 'lib/role-permissions.ts'
VIEW = 'components/domain/organization/role-permissions-view.tsx'
SERVICE = 'services/navigation/menu-rights.ts'

MUTATIONS = [
    ('F1 the tree is cut at three levels again (the fourth-level screens are neither shown nor sent: a save wipes them)', LIB,
     "return (rows ?? []).map((row) => toNode(row, level, toBranch(row.submenus, level + 1)))",
     "return (rows ?? []).map((row) => toNode(row, level, []))"),
    ('F2 ticking a screen no longer gives View to the menus above it', LIB,
     "    target.actions.view = true\n    path.slice(0, -1).forEach((ancestor) => {\n      ancestor.actions.view = true\n    })",
     "    target.actions.view = true"),
    ('F3 a person who cannot manage still gets editable checkboxes', VIEW,
     "readOnly={!canManage}", "readOnly={false}"),
    ('F4 the revision is not sent with a save (a stale save would overwrite)', SERVICE,
     "...(revision ? { revision } : {}),", "...({}),"),
    ('F5 a refused (403) roles call is not explained in words', LIB,
     "message: 'You do not have access to Role and Permissions. Ask an administrator to give your role View on this screen.', canRetry: false",
     "message: 'Could not load roles', canRetry: true"),
]

files = sorted({m[1] for m in MUTATIONS})
originals = {f: open(os.path.join(ROOT, f), 'rb').read() for f in files}
digests = {f: hashlib.sha256(b).hexdigest() for f, b in originals.items()}


def run_tests():
    r = subprocess.run(['node', '--max-old-space-size=1024', *TEST], cwd=ROOT, capture_output=True, text=True, timeout=400)
    out = r.stdout + r.stderr
    fail = re.search(r'# fail (\d+)', out)
    tests = re.search(r'# tests (\d+)', out)
    failed_names = re.findall(r'^\s*not ok \d+ - (.+)$', out, re.M)
    return (int(fail.group(1)) if fail else -1), (int(tests.group(1)) if tests else -1), failed_names


selected = [m for m in MUTATIONS if not sys.argv[1:] or m[0].split()[0] in sys.argv[1:]]
caught = 0
try:
    for name, path, old, new in selected:
        text = originals[path].decode('utf-8')
        crlf = '\r\n' in text
        norm = text.replace('\r\n', '\n')
        if norm.count(old) != 1:
            print(f'{name}: SKIPPED (pattern found {norm.count(old)} times)')
            continue
        mutated = norm.replace(old, new)
        data = (mutated.replace('\n', '\r\n') if crlf else mutated).encode('utf-8')
        open(os.path.join(ROOT, path), 'wb').write(data)
        fail, tests, names = run_tests()
        open(os.path.join(ROOT, path), 'wb').write(originals[path])
        red = fail != 0
        caught += 1 if red else 0
        print(f'{name}: {"CAUGHT" if red else "NOT CAUGHT"} ({fail} of {tests} tests red' + (': ' + '; '.join(names[:3]) if names else '') + ')')
finally:
    for f, b in originals.items():
        open(os.path.join(ROOT, f), 'wb').write(b)
    ok = all(hashlib.sha256(open(os.path.join(ROOT, f), 'rb').read()).hexdigest() == digests[f] for f in files)
    print(f'{caught} of {len(selected)} caught; every file restored byte for byte: {ok}')
    sys.exit(0 if ok else 1)
