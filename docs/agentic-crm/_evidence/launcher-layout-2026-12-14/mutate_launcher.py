"""Mutation proof for platform-launcher-panel.test.tsx: break the panel seven ways, expect the test to go red each time, always restore the file."""
import hashlib
import os
import re
import subprocess
import sys

ROOT = r'C:\Users\MILAN\Downloads\g2gv0'
PANEL = os.path.join(ROOT, 'components', 'shell', 'platform-launcher-panel.tsx')
TEST = os.path.join('lib', 'ui-regression', 'platform-launcher-panel.test.tsx')

original = open(PANEL, 'rb').read()
digest = hashlib.sha256(original).hexdigest()

MUTATIONS = [
    (
        'M1 Esc no longer marks the key handled',
        b"          event.preventDefault()\n          setDropdown(null)",
        b"          setDropdown(null)",
    ),
    (
        'M2 the floating list is absolute, not fixed',
        b"'fixed z-10 shadow-lg'",
        b"'absolute z-10 shadow-lg'",
    ),
    (
        'M3 columns may be 13 rows tall',
        b"export const MAX_ROWS_PER_COLUMN = 7",
        b"export const MAX_ROWS_PER_COLUMN = 13",
    ),
    (
        'M4 the row no longer wraps',
        b"sm:flex-row sm:flex-wrap sm:items-start",
        b"sm:flex-row sm:items-start",
    ),
    (
        'M5 a phone gets the floating list too',
        b"if (!window.matchMedia(OVERLAY_QUERY).matches) {",
        b"if (false) {",
    ),
    (
        'M6 any scroll closes the floating list',
        b"!rect ||\n        Math.abs(rect.bottom + DROPDOWN_OFFSET - dropdown.top) > 0.5 ||\n        Math.abs(rect.left - dropdown.left) > 0.5",
        b"true",
    ),
    (
        'M7 a column is back to 220px',
        b"'sm:grid-cols-[repeat(2,228px)]'",
        b"'sm:grid-cols-[repeat(2,220px)]'",
    ),
    (
        'M8 leaving the row by keyboard leaves the list open',
        b"if (!event.currentTarget.contains(event.relatedTarget)) {",
        b"if (false) {",
    ),
]
if len(sys.argv) > 1:
    MUTATIONS = [m for m in MUTATIONS if m[0].startswith(tuple(sys.argv[1:]))]


def run_tests():
    result = subprocess.run(
        ['node', '--max-old-space-size=1024', '--import', 'tsx', '--test', TEST],
        cwd=ROOT, capture_output=True, text=True, timeout=300,
    )
    out = result.stdout + result.stderr
    passed = re.search(r'^# pass (\d+)', out, re.M)
    failed = re.search(r'^# fail (\d+)', out, re.M)
    names = re.findall(r'^\s+not ok \d+ - (.+)$', out, re.M)
    return (int(passed.group(1)) if passed else None, int(failed.group(1)) if failed else None, names)


try:
    for name, old, new in MUTATIONS:
        if original.count(old) != 1:
            print(f'{name}: SKIPPED, pattern found {original.count(old)} times')
            continue
        open(PANEL, 'wb').write(original.replace(old, new))
        passed, failed, names = run_tests()
        verdict = 'CAUGHT' if failed else 'NOT CAUGHT (test is too weak)'
        print(f'{name}: {verdict}; pass={passed} fail={failed}')
        for n in names:
            print(f'    red: {n}')
finally:
    open(PANEL, 'wb').write(original)
    ok = hashlib.sha256(open(PANEL, 'rb').read()).hexdigest() == digest
    print('panel file restored byte for byte:', ok)
    sys.exit(0 if ok else 1)
