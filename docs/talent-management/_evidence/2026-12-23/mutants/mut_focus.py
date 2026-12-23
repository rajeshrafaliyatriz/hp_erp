"""Mutants for the focus-return guards (23 Dec 2026). Each one removes one guard; the named test file must then FAIL.
A mutant is applied and reverted by replacing text in the CURRENT content of the file (never by writing back an old copy), so an edit another session makes to a shared
file during the run is never overwritten."""
import subprocess
import sys

ROOT = 'C:/Users/MILAN/Downloads/g2gv0/'
FOCUS = 'lib/talent/focus-return.test.tsx'
EXIT = 'lib/talent/my-talent-exit.test.tsx'

M = [
    # (name, file, old, new, test file)
    ('the bar button is not remembered', 'components/domain/talent/recruitment/recruitment-center.tsx',
     'onClick={(event) => { bulkFocus.remember(event.currentTarget); setBulkDialog(action.id) }}', 'onClick={() => { setBulkDialog(action.id) }}', FOCUS),
    ('the bulk dialog frame does not hand the hook to Radix', 'components/domain/talent/recruitment/bulk-dialog-parts.tsx',
     'overflow-y-auto sm:max-w-lg" onCloseAutoFocus={onCloseAutoFocus}>', 'overflow-y-auto sm:max-w-lg">', FOCUS),
    ('the e-mail question forgets its opener', 'components/domain/talent/recruitment/bulk-email-dialog.tsx',
     '    confirmFocus.remember(event.currentTarget)\n', '    // GUARD REMOVED (mutant)\n', FOCUS),
    ('the recruiter question forgets its opener', 'components/domain/talent/recruitment/bulk-recruiter-dialog.tsx',
     'onClick={(event) => { confirmFocus.remember(event.currentTarget); setConfirming(true) }}', 'onClick={() => { setConfirming(true) }}', FOCUS),
    ('the shared question ignores the hook', 'components/ui/confirm-dialog.tsx',
     'max-w-lg" onCloseAutoFocus={onCloseAutoFocus}>', 'max-w-lg">', FOCUS),
    ('the Templates panel does not remember the button', 'components/domain/talent/administration/offer-templates-panel.tsx',
     '    sheetFocus.remember(opener)\n', '    // GUARD REMOVED (mutant)\n', FOCUS),
    ('the Templates sheet does not hand the hook to Radix', 'components/domain/talent/administration/offer-templates-editor.tsx',
     'sm:max-w-6xl" onCloseAutoFocus={onCloseAutoFocus}>', 'sm:max-w-6xl">', FOCUS),
    ('the discard question does not remember where the person was', 'components/domain/talent/administration/offer-templates-editor.tsx',
     '      discardFocus.remember()\n', '    // GUARD REMOVED (mutant)\n', FOCUS),
    ('the archive question forgets its opener', 'components/domain/talent/administration/offer-templates-editor.tsx',
     'onClick={(event) => { statusFocus.remember(event.currentTarget); setConfirming(archived ? \'restore\' : \'archive\') }}', 'onClick={() => { setConfirming(archived ? \'restore\' : \'archive\') }}', FOCUS),
    ('Withdraw forgets its opener', 'components/domain/talent/offboarding/my-exit.tsx',
     'onClick={(event) => { confirmFocus.remember(event.currentTarget); setConfirming(true) }}', 'onClick={() => { setConfirming(true) }}', EXIT),
    ('Submit forgets its opener', 'components/domain/talent/offboarding/my-exit.tsx',
     '      confirmFocus.remember((event.nativeEvent as SubmitEvent).submitter)\n', '    // GUARD REMOVED (mutant)\n', EXIT),
    ('the withdraw wording promises HR keeps the record again', 'components/domain/talent/offboarding/my-exit.tsx',
     'you will stay in your job. If you change your mind again,', 'you will stay in your job. HR keeps the record of it in their history. If you change your mind again,', EXIT),
]

only = sys.argv[1:]
bad = 0
for index, (name, rel, old, new, test) in enumerate(M):
    if only and str(index) not in only:
        continue
    path = ROOT + rel
    raw = open(path, encoding='utf-8', newline='').read()
    crlf = '\r\n' in raw
    o = old.replace('\n', '\r\n') if crlf else old
    n = new.replace('\n', '\r\n') if crlf else new
    assert raw.count(o) == 1, (name, 'old text count', raw.count(o))
    open(path, 'w', encoding='utf-8', newline='').write(raw.replace(o, n))
    try:
        r = subprocess.run(['node', '--import', 'tsx', '--test', test], capture_output=True, text=True, cwd=ROOT[:-1], env={**__import__('os').environ, 'NODE_OPTIONS': '--max-old-space-size=4096'}, timeout=500)
        failed = [line.split(' - ', 1)[1][:90] for line in r.stdout.splitlines() if line.startswith('    not ok')]
        killed = '# fail 0' not in r.stdout
        print(('KILLED   ' if killed else 'SURVIVED '), index, name, '->', failed[:2], flush=True)
        if not killed:
            bad += 1
    finally:
        cur = open(path, encoding='utf-8', newline='').read()
        assert cur.count(n) == 1, ('cannot revert', name, cur.count(n))
        open(path, 'w', encoding='utf-8', newline='').write(cur.replace(n, o))
print('survivors:', bad)
