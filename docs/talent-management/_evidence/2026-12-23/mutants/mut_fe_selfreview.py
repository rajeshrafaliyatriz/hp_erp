"""My own valid mutants of the Employee's self-review screen (23 Dec 2026), independent of the track's list. Oracle: the two test files of the screen.
Every file is restored from a byte copy and compared by sha256; a text that is not found exactly once is an error (no silent skips)."""
import hashlib
import os
import re
import subprocess
import sys

ROOT = 'C:/Users/MILAN/Downloads/g2gv0/'
TESTS = ['lib/talent/my-self-review.test.tsx', 'lib/talent/my-performance-screen.test.tsx']

SELF = 'lib/talent/my-self-review.ts'
SHEET = 'components/domain/talent/performance/my-self-review-sheet.tsx'
SCREEN = 'components/domain/talent/performance/my-performance.tsx'
SERVICE = 'services/talent/performance.ts'

M = [
    ('the server flag is ignored: every review offers the button', SELF,
     "return review.can_self_review === true", "return true"),
    ('a draft flag travels with the words', SELF,
     "return { self_rating: ratingOf(draft.rating), self_comments: comments === '' ? null : comments }",
     "return { self_rating: ratingOf(draft.rating), self_comments: comments === '' ? null : comments, is_draft: false } as SelfReviewPayload"),
    ('everything counts as a change', SELF,
     "return ratingOf(draft.rating) !== ratingOf(saved.self_rating) || normalComments(draft.comments) !== normalComments(saved.self_comments)",
     "return true"),
    ('a 403 is not recognised as "closed"', SELF,
     "return failure.kind === 'refused'", "return false"),
    ('a saved rating that is not a whole point is not offered', SELF,
     "if (kept !== null && !choices.some((choice) => choice.value === ratingKey(kept))) {",
     "if (false && kept !== null && !choices.some((choice) => choice.value === ratingKey(kept))) {"),
    ('the comments limit is one more than the server takes', SELF,
     "export const SELF_COMMENTS_MAX = 5000", "export const SELF_COMMENTS_MAX = 5001"),
    ('Escape on the open choices closes the whole sheet again', SHEET,
     "if (document.querySelector('[role=\"combobox\"][aria-expanded=\"true\"]')) event.preventDefault()",
     "if (false) event.preventDefault()"),
    ('the sheet can be closed while a save is on its way', SHEET,
     "    if (saving) return\n    if (changed && !closed) {", "    /* mutant */\n    if (changed && !closed) {"),
    ('a refused save does not ask the list again', SHEET,
     "      onRefused()\n", "      /* mutant: not asked again */\n"),
    ('Save is on although nothing changed', SHEET,
     "disabled={saving || !changed || tooLong}", "disabled={saving || tooLong}"),
    ('the red tint is back behind the red text', SHEET,
     "rounded-lg border border-destructive/30 px-3 py-2 text-sm text-destructive", "rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive"),
    ('a manager\'s rating travels with the self-review', SERVICE,
     "self_comments: payload.self_comments,", "self_comments: payload.self_comments, manager_rating: 5,"),
    ('after a save the list is not asked again', SCREEN,
     "    setOpen(null)\n    load.retry()", "    setOpen(null)\n    /* mutant: no refresh */"),
    ('the button that opened the sheet is not remembered', SCREEN,
     "    sheetFocus.remember(opener)\n", "    /* mutant: opener forgotten */\n"),
    ('the button is offered on every row', SCREEN,
     "{canSelfReview(review) ? (", "{true ? ("),
]


def read(rel):
    return open(ROOT + rel, 'rb').read()


def run_tests():
    r = subprocess.run(['node', '--import', 'tsx', '--test'] + TESTS, cwd=ROOT, capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=900)
    out = re.sub(r'\x1b\[[0-9;]*m', '', r.stdout)
    fail = re.search(r'^# fail (\d+)', out, re.M)
    tests = re.search(r'^# tests (\d+)', out, re.M)
    return r.returncode, int(tests.group(1)) if tests else -1, int(fail.group(1)) if fail else -1


originals = {rel: read(rel) for rel in {m[1] for m in M}}
shas = {rel: hashlib.sha256(data).hexdigest() for rel, data in originals.items()}

code, tests, fail = run_tests()
print(f'BASELINE (unmutated): exit {code}, tests {tests}, fail {fail}', flush=True)
if code != 0 or fail != 0:
    sys.exit('baseline is not green: stop')

bad = 0
try:
    for index, (name, rel, old, new) in enumerate(M):
        data = originals[rel]
        crlf = b'\r\n' in data
        old_b, new_b = old.encode('utf-8'), new.encode('utf-8')
        if crlf:
            old_b, new_b = old_b.replace(b'\n', b'\r\n'), new_b.replace(b'\n', b'\r\n')
        count = data.count(old_b)
        assert count == 1, (index, name, 'found', count)
        open(ROOT + rel, 'wb').write(data.replace(old_b, new_b))
        code, tests, fail = run_tests()
        killed = code != 0
        print(('KILLED   ' if killed else 'SURVIVED '), f'{index:2d}', name, f'(tests {tests}, fail {fail})', flush=True)
        bad += 0 if killed else 1
        open(ROOT + rel, 'wb').write(data)
finally:
    for rel, data in originals.items():
        open(ROOT + rel, 'wb').write(data)
        assert hashlib.sha256(open(ROOT + rel, 'rb').read()).hexdigest() == shas[rel], 'NOT RESTORED: ' + rel
print('survivors:', bad, '| every file restored byte for byte')
