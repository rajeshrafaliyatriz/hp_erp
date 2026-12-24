"""Commit ONLY the listed paths to a branch through a PRIVATE index (the shared index may hold other sessions' staged work).
usage: python commit_private.py <repo> <branch> <message-file> <paths-file> [--dry]
 - paths are working-tree paths relative to the repo; 'Docs/' is stored as 'docs/' (the repo tracks lower case)
 - then the SAME blobs are written into the shared index for those paths, so a later plain `git commit` by anybody neither reverts nor re-commits them
Prints the new commit id and the list of files. Refuses an empty list, a missing file, or a non-fast-forward ref update."""
import os, subprocess, sys, tempfile, uuid

repo, branch, msgfile, pathsfile = sys.argv[1:5]
dry = '--dry' in sys.argv


def git(*args, env=None, check=True, text=True):
    r = subprocess.run(['git', *args], cwd=repo, env=env, capture_output=True, text=text)
    if check and r.returncode != 0:
        raise SystemExit(f"git {' '.join(args)} failed: {r.stderr.strip()[:400]}")
    return r.stdout


entries = [l.strip().replace('\\', '/') for l in open(pathsfile, encoding='utf-8') if l.strip() and not l.startswith('#')]
if not entries:
    raise SystemExit('empty path list')
# a line may be  path|override-file : the override file's content is committed for that path (the working-tree file is not touched)
overrides = {}
paths = []
for e in entries:
    if '|' in e:
        p, o = e.split('|', 1)
        overrides[p] = o
        paths.append(p)
    else:
        paths.append(e)
missing = [p for p in paths if not os.path.exists(os.path.join(repo, p))] + [o for o in overrides.values() if not os.path.exists(o)]
if missing:
    raise SystemExit('missing: ' + ', '.join(missing))

head = git('rev-parse', f'refs/heads/{branch}').strip()
idxfile = os.path.join(tempfile.gettempdir(), 'private_index_' + uuid.uuid4().hex)
env = {**os.environ, 'GIT_INDEX_FILE': idxfile}
git('read-tree', head, env=env)

blobs = {}
for p in paths:
    ipath = 'docs/' + p[5:] if p.startswith('Docs/') else p
    blob = git('hash-object', '-w', '--path', ipath, overrides.get(p, p)).strip()
    git('update-index', '--add', '--cacheinfo', f'100644,{blob},{ipath}', env=env)
    blobs[ipath] = blob

tree = git('write-tree', env=env).strip()
changed = git('diff-tree', '--no-commit-id', '--name-status', '-r', head, tree).strip().splitlines()
print(f'{len(changed)} path(s) differ from HEAD in the new tree:')
for line in changed:
    print('  ', line)
if dry:
    os.remove(idxfile)
    raise SystemExit('dry run: nothing committed')

commit = git('commit-tree', tree, '-p', head, '-F', msgfile).strip()
git('update-ref', f'refs/heads/{branch}', commit, head)
for ipath, blob in blobs.items():
    git('update-index', '--add', '--cacheinfo', f'100644,{blob},{ipath}')
os.remove(idxfile)
print('COMMIT', commit)
