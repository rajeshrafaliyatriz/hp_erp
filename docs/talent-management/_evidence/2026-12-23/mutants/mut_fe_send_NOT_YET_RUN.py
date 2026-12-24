"""My own valid mutants of "Send to my manager" on the Employee's self-review screen (23 Dec 2026), independent of the track's list of 56. Oracle: the two test files of the screen.
Every file is restored from a byte copy and compared by sha256; a text that is not found exactly once is an error (no silent skips). Run it only when nobody else is editing or testing in g2gv0."""
import hashlib
import re
import subprocess
import sys

ROOT = 'C:/Users/MILAN/Downloads/g2gv0/'
TESTS = ['lib/talent/my-self-review.test.tsx', 'lib/talent/my-performance-screen.test.tsx']

SELF = 'lib/talent/my-self-review.ts'
SHEET = 'components/domain/talent/performance/my-self-review-sheet.tsx'
SCREEN = 'components/domain/talent/performance/my-performance.tsx'
SERVICE = 'services/talent/performance.ts'
HOOK = 'hooks/use-my-performance.ts'

M = [
    ('everything counts as something to send', SELF,
     "return ratingOf(draft.rating) !== null || normalComments(draft.comments) !== ''", "return true"),
    ('comments alone are not enough to send', SELF,
     "return ratingOf(draft.rating) !== null || normalComments(draft.comments) !== ''", "return ratingOf(draft.rating) !== null"),
    ('the pill ignores what is saved', SELF,
     "if (canSelfReview(review) && hasSavedSelfReview(review)) return { label: SAVED_NOT_SENT, tone: 'pending' }", "if (false) return { label: SAVED_NOT_SENT, tone: 'pending' }"),
    ('after a send the row still offers the self-review', SELF,
     "return { stage: stage ?? 'manager_review', can_self_review: false }", "return { stage: stage ?? 'manager_review', can_self_review: true }"),
    ('after a send the row stays at the self-review stage', SELF,
     "return { stage: stage ?? 'manager_review', can_self_review: false }", "return { stage: stage ?? 'self_review', can_self_review: false }"),
    ('unsaved words are never saved before the send', SHEET,
     "    if (changed) {\n      const kept = await save(review.id, payloadOf(draft))", "    if (false) {\n      const kept = await save(review.id, payloadOf(draft))"),
    ('a refused save does not stop the send', SHEET,
     "        refuse(kept.failure)\n        return null\n", "        refuse(kept.failure)\n"),
    ('a double press sends twice', SHEET,
     "    if (going.current) return\n", "    /* mutant: no latch */\n"),
    ('Send stays on while a save or a send is on its way', SHEET,
     "const canSend = hasSomethingToSend(draft) && !tooLong && !busy", "const canSend = hasSomethingToSend(draft) && !tooLong"),
    ('Send is never off', SHEET,
     "disabled={!canSend} onClick={(event) => askToSend(event.currentTarget)}", "disabled={false} onClick={(event) => askToSend(event.currentTarget)}"),
    ('the sheet can be closed while it is being sent', SHEET,
     "    if (busy) return\n    if (changed && !closed) {", "    /* mutant */\n    if (changed && !closed) {"),
    ('confirming does nothing', SHEET,
     "onConfirm={() => void sendIt()}", "onConfirm={() => {}}"),
    ('the button never says Sending', SHEET,
     "{handing ? 'Sending…' : 'Send to my manager'}", "{'Send to my manager'}"),
    ('a person and an organisation travel with the send', SERVICE,
     "`/performance/reviews/${id}/send-to-manager`, undefined)", "`/performance/reviews/${id}/send-to-manager`, { user_id: 1, sub_institute_id: 6 })"),
    ('the send goes to the advance route', SERVICE,
     "`/performance/reviews/${id}/send-to-manager`, undefined)", "`/performance/reviews/${id}/advance`, undefined)"),
    ('a 200 that says "not done" is taken as a success', HOOK,
     "if (response.status !== 1) return { ok: false, failure: { kind: 'fault', message: refusal(response.message).message, fields: {} } }\n      return { ok: true, sent: sentPatch(response.data) }",
     "if (false) return { ok: false, failure: { kind: 'fault', message: refusal(response.message).message, fields: {} } }\n      return { ok: true, sent: sentPatch(response.data) }"),
    ('after a send the notice says Saved', SCREEN,
     "    setNotice(SENT_NOTICE)\n    setOpen(null)\n    load.retry()", "    setNotice(SAVED_NOTICE)\n    setOpen(null)\n    load.retry()"),
    ('after a send the list is not asked again', SCREEN,
     "    setNotice(SENT_NOTICE)\n    setOpen(null)\n    load.retry()", "    setNotice(SENT_NOTICE)\n    setOpen(null)\n    /* mutant: no refresh */"),
]


def read(rel):
    return open(ROOT + rel, 'rb').read()


def run_tests():
    r = subprocess.run(['node', '--import', 'tsx', '--test'] + TESTS, cwd=ROOT, capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=1200)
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

START = int(sys.argv[1]) if len(sys.argv) > 1 else 0
bad = 0
try:
    for index, (name, rel, old, new) in enumerate(M):
        if index < START:
            continue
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
