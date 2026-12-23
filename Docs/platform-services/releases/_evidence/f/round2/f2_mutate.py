"""
Mutation proofs for the second round. For each mutation: one behaviour of the fix is broken on purpose, the tests that guard it are run, the file is put back, and at the end the hash of
every file touched is checked against the hash it had before. "fail N" is how many tests caught it. Run with: python -I f2_mutate.py   (one node process at a time).
"""
import hashlib
import re
import subprocess
import sys

ROOT = r'C:\Users\MILAN\Downloads\g2gv0'
SCREEN = r'lib\releases\releases-screen.test.tsx'
C = r'components\domain\releases'

MUTATIONS = [
    ('M1  the form is compared with what it was opened with, even after a save whose read failed',
     C + r'\release-editor.tsx',
     'const dirty = isDirty(draft, stored ?? baseline)', 'const dirty = isDirty(draft, baseline)',
     'does not say no about text the server already holds'),
    ('M2  a button that was disabled while its request was out does not give the keyboard back to Save',
     C + r'\release-editor.tsx',
     'if (active === null || active === document.body || !active.isConnected) saveButton.current?.focus()', 'if (active === null && false) saveButton.current?.focus()',
     'keeps the keyboard on Save through a save'),
    ('M3  the question that is closed does not hand the keyboard to Save when its button is gone',
     C + r'\release-editor.tsx',
     '    event.preventDefault()\n    saveButton.current?.focus()\n  }', '    event.preventDefault()\n  }',
     'goes to Save when the button that asked'),
    ('M4  the highlighted hit is scrolled to the middle instead of by as little as it takes',
     C + r'\search-dialog.tsx',
     "scrollIntoView({ block: 'nearest' })", "scrollIntoView({ block: 'center' })",
     'scrolls the highlighted hit into view'),
    ('M5  a heading inside a quote forgets the offset',
     C + r'\safe-markdown.tsx',
     'blocksOf(block.children, idPrefix, offset)', 'blocksOf(block.children, idPrefix, 0)',
     "draws the doc's own headings below"),
    ('M6  the plain notice carries a role of its own again (it appears already filled)',
     C + r'\release-editor.tsx',
     '<Notice tone="plain" live={false} message={feedback.message} className="mb-3" />', '<Notice tone="plain" message={feedback.message} className="mb-3" />',
     'says "Saved" in a live region'),
    ('M7  a doc that has text is removed at once',
     C + r'\editor-docs.tsx',
     'if (length === 0) {', 'if (length >= 0) {',
     'asks first, says what is lost'),
    ('M8  the heading of the version does not take the keyboard when the editor closes',
     C + r'\release-strip.tsx',
     'if (!takeFocus) return', 'return',
     'goes back to the version it came from'),
    ('M9  the sentence of the empty page does not take the keyboard when the first form is cancelled',
     C + r'\release-parts.tsx',
     'if (!takeFocus) return', 'return',
     'goes back to what was on the page'),
    ('M10 the Doc select does not keep the keyboard',
     C + r'\release-docs.tsx',
     '&& document.activeElement !== select.current', '',
     'leaves the keyboard on the Doc select'),
    ('M11 the editor does not start at its heading',
     C + r'\release-editor.tsx',
     '    heading.current?.focus()\n', '',
     'starts at the heading of the editor'),
    ('M12 a move goes to the button that was pressed even at the end of the list',
     r'lib\releases\editor.ts',
     "  if (direction === -1) return reachedTheEnd ? 'down' : 'up'\n\n  return reachedTheEnd ? 'up' : 'down'", "  if (direction === -1) return 'up'\n\n  return 'down'",
     'stays on a move button that still works|does the same for docs'),
    ('M13 search hits are shown whatever is typed (the old behaviour)',
     C + r'\search-dialog.tsx',
     'const results = settled ? (search.data?.results ?? []) : []', 'const results = search.data?.results ?? []',
     'shows no hits, and Enter opens nothing'),
]


def sha(path):
    with open(path, 'rb') as handle:
        return hashlib.sha256(handle.read()).hexdigest()


def run(pattern):
    command = ['node', '--import', 'tsx', '--test', '--test-force-exit', f'--test-name-pattern={pattern}', SCREEN]
    done = subprocess.run(command, cwd=ROOT, capture_output=True, text=True, timeout=280, encoding='utf-8', errors='replace')
    text = done.stdout + done.stderr
    passed = re.search(r'^# pass (\d+)', text, re.M)
    failed = re.search(r'^# fail (\d+)', text, re.M)

    return (int(passed.group(1)) if passed else -1), (int(failed.group(1)) if failed else -1)


def main():
    only = set(sys.argv[1:])
    before = {}
    log = []

    for number, (name, rel, old, new, pattern) in enumerate(MUTATIONS, start=1):
        if only and f'M{number}' not in only:
            continue

        path = f'{ROOT}\\{rel}'
        before.setdefault(path, sha(path))

        with open(path, 'rb') as handle:
            original = handle.read()

        text = original.decode('utf-8')

        if text.count(old) != 1:
            log.append(f'{name}: NOT APPLIED (the text to change was found {text.count(old)} times)')
            print(log[-1], flush=True)
            continue

        try:
            with open(path, 'wb') as handle:
                handle.write(text.replace(old, new).encode('utf-8'))

            passed, failed = run(pattern)
        finally:
            with open(path, 'wb') as handle:
                handle.write(original)

        verdict = 'CAUGHT' if failed > 0 else 'NOT CAUGHT'
        log.append(f'{name:<100} pass {passed}, fail {failed}  {verdict}')
        print(log[-1], flush=True)

    clean = all(sha(path) == digest for path, digest in before.items())
    log.append('RESTORED: every file touched is byte-identical to before' if clean else 'RESTORE FAILED: CHECK THE FILES')
    print(log[-1], flush=True)

    with open(r'D:\dev\releases-evidence\round2\f2_mutation-log.txt', 'w', encoding='utf-8') as handle:
        handle.write('Mutation proofs, second round (23 Dec 2026). One behaviour of the fix was broken on purpose, the tests that guard it were run, the file was put back, and its hash was checked.\n')
        handle.write('"fail N" is how many tests caught it.\n\n')
        handle.write('\n'.join(log) + '\n')


main()
