"""Mutants for the read-only role rules of the Templates screen (23 Dec 2026). Applied and reverted by replacing text in the CURRENT content of each file."""
import os
import subprocess

ROOT = 'C:/Users/MILAN/Downloads/g2gv0/'
TEST = 'lib/talent/offer-templates-panel.test.tsx'
PANEL = 'components/domain/talent/administration/offer-templates-panel.tsx'
EDITOR = 'components/domain/talent/administration/offer-templates-editor.tsx'

M = [
    ('everyone is offered New template', PANEL, '{canWrite && <Button onClick', '{true && <Button onClick'),
    ('the right is read from nowhere: every signed-in role writes', PANEL, 'const canWrite = isHrAdmin(user?.role)', 'const canWrite = Boolean(user)'),
    ('a read-only role is still given Save', EDITOR,
     '          {canWrite && (\n            <Button type="button" disabled={saving || (current !== null && !unsaved)}',
     '          {true && (\n            <Button type="button" disabled={saving || (current !== null && !unsaved)}'),
    ('a read-only role can type into the letter', EDITOR,
     'readOnly={saving || !canWrite}\n              aria-invalid={fieldErrors.body', 'readOnly={saving}\n              aria-invalid={fieldErrors.body'),
    ('a read-only role is still given the formatting toolbar', EDITOR,
     '            {canWrite && (\n              <div role="toolbar"', '            {true && (\n              <div role="toolbar"'),
]

bad = 0
for index, (name, rel, old, new) in enumerate(M):
    path = ROOT + rel
    raw = open(path, encoding='utf-8', newline='').read()
    crlf = '\r\n' in raw
    o = old.replace('\n', '\r\n') if crlf else old
    n = new.replace('\n', '\r\n') if crlf else new
    assert raw.count(o) == 1, (name, 'old text count', raw.count(o))
    assert o != n and n != ''
    open(path, 'w', encoding='utf-8', newline='').write(raw.replace(o, n))
    try:
        r = subprocess.run(['node', '--import', 'tsx', '--test', TEST], capture_output=True, text=True, cwd=ROOT[:-1], env={**os.environ, 'NODE_OPTIONS': '--max-old-space-size=4096'}, timeout=500)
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
