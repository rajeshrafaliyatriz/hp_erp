"""My own mutation check of the sidebar tab-cache guard (D10, 14 Dec 2026): put each guard back to the old behaviour, expect the tests to go red, restore byte for byte."""
import hashlib
import os
import re
import subprocess
import sys

ROOT = r'C:\Users\MILAN\Downloads\g2gv0'
HOOK = 'hooks/use-sidebar-navigation.ts'
TESTS = ['lib/screen-access/sidebar-loaded.test.tsx']

MUTATIONS = [
    ('X1 an empty menu is written to the tab again', HOOK,
     "if (cacheKey && hasMenu(res) && typeof window !== 'undefined') {", "if (cacheKey && res?.data && typeof window !== 'undefined') {"),
    ('X2 an empty menu left in the tab is served again', HOOK,
     "return hasMenu(menu) ? menu : undefined", "return menu"),
    ('X3 hasMenu calls everything a menu', HOOK,
     "return !!response && Array.isArray(response.data) && response.data.length > 0", "return !!response"),
    ('X4 hasMenu calls an empty list a menu', HOOK,
     "return !!response && Array.isArray(response.data) && response.data.length > 0", "return !!response && Array.isArray(response.data)"),
]

original = open(os.path.join(ROOT, HOOK), 'rb').read()
digest = hashlib.sha256(original).hexdigest()
text = original.decode('utf-8')
crlf = '\r\n' in text
norm = text.replace('\r\n', '\n')

caught = 0
try:
    for name, path, old, new in MUTATIONS:
        if norm.count(old) != 1:
            print(f'{name}: SKIPPED (pattern found {norm.count(old)} times)')
            continue
        mutated = norm.replace(old, new)
        open(os.path.join(ROOT, path), 'wb').write((mutated.replace('\n', '\r\n') if crlf else mutated).encode('utf-8'))
        result = subprocess.run(['node', '--max-old-space-size=1536', '--import', 'tsx', '--test', '--test-timeout=60000', '--test-force-exit', *TESTS],
                                cwd=ROOT, capture_output=True, text=True, timeout=420)
        out = re.sub(r'\x1b\[[0-9;]*m', '', result.stdout + result.stderr)
        fails = re.search(r'# fail (\d+)', out)
        red = result.returncode != 0 or (fails and int(fails.group(1)) > 0)
        caught += 1 if red else 0
        names = re.findall(r'^\s*not ok \d+ - (.+)$', out, re.M)
        print(f'{name}: {"CAUGHT" if red else "NOT CAUGHT (too weak)"}' + (f' ({fails.group(1) if fails else "?"} failing: {"; ".join(n[:70] for n in names[:2])})' if red else ''))
        open(os.path.join(ROOT, path), 'wb').write(original)
finally:
    open(os.path.join(ROOT, HOOK), 'wb').write(original)
    ok = hashlib.sha256(open(os.path.join(ROOT, HOOK), 'rb').read()).hexdigest() == digest
    print(f'{caught} of {len(MUTATIONS)} caught; file restored byte for byte: {ok}')
    sys.exit(0 if ok else 1)
