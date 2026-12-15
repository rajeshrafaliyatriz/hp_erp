"""Commit ONLY named files or folders on the current branch through a private index, so nothing another session staged or edited is swept in. Version 2 of commit_private.py:
works in either repository (COMMIT_ROOT), takes exact files as well as folders, and can commit a file as "HEAD plus my hunks" while the working tree keeps the rest.

    COMMIT_ROOT=<repo> python commit_private2.py <message file> [--override path=<file holding the content to commit>] <file-or-folder> [...]

The shared index is set to the same blobs afterwards, so a later plain commit by anybody does not revert them. Never pushes.
"""
import os
import subprocess
import sys

ROOT = os.environ.get('COMMIT_ROOT', r'C:\Users\MILAN\Downloads\hp_erp')
TMP_INDEX = r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\60f32e57-53eb-46c1-bda1-4f061667104b\scratchpad\d3\tmp-index-3'


def git(*args, env=None, input=None):
    done = subprocess.run(['git', *args], cwd=ROOT, capture_output=True, env=env, input=input)
    if done.returncode != 0:
        print('git', args, 'failed:', done.stderr.decode('utf-8', 'replace'))
        sys.exit(2)
    return done.stdout


args = sys.argv[1:]
message = open(args[0], encoding='utf-8').read()
overrides = {}
allow_delete = set()
targets = []
i = 1
while i < len(args):
    if args[i] == '--override':
        path, _, source = args[i + 1].partition('=')
        overrides[path] = source
        i += 2
    elif args[i] == '--allow-delete':
        allow_delete.add(args[i + 1].replace('\\', '/'))
        targets.append(args[i + 1])
        i += 2
    else:
        targets.append(args[i])
        i += 1

# One query per target and the results joined: git status gives an incomplete answer for some mixes of pathspecs (an untracked folder next to an unchanged or just-committed file),
# which once dropped 21 untracked evidence files from a commit without a word.
status = []
for target in targets:
    status += git('status', '--porcelain', '-z', '--untracked-files=all', '--', target).decode('utf-8', 'replace').split('\0')
paths = set()
for entry in status:
    if len(entry) < 4:
        continue
    code, path = entry[:2], entry[3:]
    if 'D' in code and path.replace('\\', '/') not in allow_delete:
        print('refusing to commit a deletion without being asked:', path)
        sys.exit(3)
    paths.add(path)
paths |= set(overrides)
paths = sorted(paths)
for p in paths:
    q = p.replace('\\', '/').lower()
    if not any(q == t.replace('\\', '/').lower() or q.startswith(t.replace('\\', '/').lower().rstrip('/') + '/') for t in targets + list(overrides)):
        print('a path outside the named files and folders:', p)
        sys.exit(4)
if not paths:
    print('nothing to commit')
    sys.exit(0)
print('files:', len(paths), '(overridden: %s)' % ', '.join(sorted(overrides)) if overrides else '')

parent = git('rev-parse', 'HEAD').decode().strip()
branch = git('symbolic-ref', '--short', 'HEAD').decode().strip()
env = dict(os.environ, GIT_INDEX_FILE=TMP_INDEX)
if os.path.exists(TMP_INDEX):
    os.remove(TMP_INDEX)
git('read-tree', 'HEAD', env=env)
blobs = {}
deleted = []
for p in paths:
    if p.replace('\\', '/') in allow_delete and not os.path.exists(os.path.join(ROOT, p)):
        git('update-index', '--force-remove', p, env=env)
        deleted.append(p)
        continue
    source = overrides.get(p, os.path.join(ROOT, p))
    blob = git('hash-object', '-w', '--path', p, source).decode().strip()
    blobs[p] = blob
    git('update-index', '--add', '--cacheinfo', '100644,%s,%s' % (blob, p), env=env)
tree = git('write-tree', env=env).decode().strip()
commit = git('commit-tree', tree, '-p', parent, '-m', message, env=env).decode().strip()
git('update-ref', 'refs/heads/' + branch, commit, parent)
for p, blob in blobs.items():
    git('update-index', '--add', '--cacheinfo', '100644,%s,%s' % (blob, p))
for p in deleted:
    git('update-index', '--force-remove', p)
os.remove(TMP_INDEX)
print(branch, commit[:8], 'on top of', parent[:8])
