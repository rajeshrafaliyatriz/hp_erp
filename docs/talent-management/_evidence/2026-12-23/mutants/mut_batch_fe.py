"""Mutants for the bulk e-mail reference and check (front end, 23 Dec 2026). Each file is restored from a byte copy and compared."""
import hashlib
import os
import subprocess
import sys

ROOT = 'C:/Users/MILAN/Downloads/g2gv0/'
DIALOG = 'components/domain/talent/recruitment/bulk-email-dialog.tsx'
SERVICE = 'services/talent/recruitment-bulk.ts'
TESTS = ['lib/talent/recruitment-bulk-service.test.ts', 'lib/talent/recruitment-bulk-email.test.tsx']

M = [
    ('the dialog sends no reference', DIALOG, "{ subject, body, batchId: batchId() }", "{ subject, body }"),
    ('a new reference on every press (a retry is a new message)', DIALOG, "if (!batch.current || batch.current.key !== key) batch.current = { key, id: newBatchId() }", "batch.current = { key, id: newBatchId() }"),
    ('an edited message keeps the old reference', DIALOG, "const key = JSON.stringify([candidates.map((candidate) => candidate.id), subject.trim(), body.trim()])", "const key = JSON.stringify([candidates.map((candidate) => candidate.id)])"),
    ('a closed gate keeps its reference', DIALOG, "      batch.current = null\n      setMailOff(true)", "      setMailOff(true)"),
    ('Check is offered after every failure', DIALOG, "{send.failure?.unsure && (", "{send.failure && ("),
    ('Check is never offered', DIALOG, "{send.failure?.unsure && (", "{false && ("),
    ('a "no record" answer leaves the doubt standing', DIALOG, "    if (!found) {\n      send.clearFailure()\n      setCheckNote(CHECK_NOT_FOUND_SENTENCE)", "    if (!found) {\n      setCheckNote(CHECK_NOT_FOUND_SENTENCE)"),
    ('a stopped batch is announced even when the gate is closed', DIALOG, "if (!outcome.mail_open || outcome.not_attempted.length === 0) return null", "if (outcome.not_attempted.length === 0) return null"),
    ('a repeat is not told as a repeat', DIALOG, "{outcome.replayed && <p", "{false && <p"),
    ('the service leaves the reference out', SERVICE, "      ...(message.batchId ? { batch_id: message.batchId } : {}),\n", ""),
    ('the check throws on "no record"', SERVICE, "if (error instanceof ApiError && error.status === 404) return null", "if (false) return null"),
    ('the check asks for no batch in particular', SERVICE, "`${BULK_EMAIL_PATH}/${encodeURIComponent(batchId)}`", "`${BULK_EMAIL_PATH}`"),
    ('"replayed" is read from the wrong key', SERVICE, "replayed: data?.replayed === true,", "replayed: data?.repeated === true,"),
    ('any 404 is "no record", even a server that has no such route', SERVICE, "error.status === 404 && NO_SUCH_BATCH.test(error.message)", "error.status === 404"),
    ('the dialog does not say it cannot tell', DIALOG, "check.failure?.kind === 'missing' ? CHECK_UNAVAILABLE_SENTENCE : failureSentence", "failureSentence"),
]

bad = 0
only = sys.argv[1:]
for index, (name, rel, old, new) in enumerate(M):
    if only and str(index) not in only:
        continue
    path = ROOT + rel
    orig = open(path, 'rb').read()
    sha = hashlib.sha256(orig).hexdigest()
    text = orig.decode('utf-8')
    assert text.count(old) == 1, (name, text.count(old))
    try:
        open(path, 'wb').write(text.replace(old, new).encode('utf-8'))
        r = subprocess.run(['node', '--import', 'tsx', '--test', *TESTS], capture_output=True, text=True, cwd=ROOT[:-1], env={**os.environ, 'NODE_OPTIONS': '--max-old-space-size=4096'}, timeout=500)
        failed = [line.split(' - ', 1)[1][:80] for line in r.stdout.splitlines() if line.startswith('    not ok')]
        killed = '# fail 0' not in r.stdout
        print(('KILLED   ' if killed else 'SURVIVED '), index, name, '->', failed[:1], flush=True)
        bad += 0 if killed else 1
    finally:
        open(path, 'wb').write(orig)
        assert hashlib.sha256(open(path, 'rb').read()).hexdigest() == sha, ('NOT RESTORED', rel)
print('survivors:', bad, '| every file restored byte for byte')
