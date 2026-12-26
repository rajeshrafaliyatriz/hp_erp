"""Commit ONLY the listed paths to a branch through a PRIVATE index (the shared index may hold another session's staged work). Version 3: also deletions.
usage: python commit_private3.py <repo> <branch> <message-file> <paths-file> [--dry]
 paths-file lines (UTF-8, '#' starts a comment):
   path                  commit the working-tree file as it is now
   path|override-file    commit the content of override-file for that path (the working-tree file is not touched)
   -path                 delete that path in the commit (it must be absent from the working tree, or the line is refused)
 - the case of every path follows what git already tracks for that file or folder (the repo mixes Docs/ and docs/)
 - then the SAME blobs are written into the shared index for those paths (deletions: removed from it), so a later plain `git commit` by anybody neither reverts nor re-commits them
 - the executable bit of an existing path is kept (mode read from HEAD); new files are 100644
Prints the new commit id and the list of files. Refuses an empty list, a missing file, a deletion of a file that still exists, or a non-fast-forward ref update."""
import os, subprocess, sys, tempfile, uuid

repo, branch, msgfile, pathsfile = sys.argv[1:5]
dry = '--dry' in sys.argv


def git(*args, env=None, check=True, text=True):
    r = subprocess.run(['git', *args], cwd=repo, env=env, capture_output=True, text=text)
    if check and r.returncode != 0:
        raise SystemExit(f"git {' '.join(args)} failed: {r.stderr.strip()[:400]}")
    return r.stdout


_case = {'files': None, 'dirs': None}


def build_case_maps(head):
    files, dirs = {}, {}
    for path in git('ls-tree', '-r', '--name-only', head).splitlines():
        files[path.lower()] = path
        parts = path.split('/')
        for i in range(1, len(parts)):
            d = '/'.join(parts[:i])
            dirs.setdefault(d.lower(), d)
    _case['files'], _case['dirs'] = files, dirs


def tracked(p):
    """The spelling git already tracks (the repo mixes Docs/ and docs/ by folder): an existing path keeps its case; a NEW file takes the case of its nearest tracked folder."""
    p = p.replace(chr(92), '/')
    if p.lower() in _case['files']:
        return _case['files'][p.lower()]
    parts = p.split('/')
    for i in range(len(parts) - 1, 0, -1):
        d = '/'.join(parts[:i]).lower()
        if d in _case['dirs']:
            return _case['dirs'][d] + '/' + '/'.join(parts[i:])
    return p


entries = [l.strip().replace('\\', '/') for l in open(pathsfile, encoding='utf-8') if l.strip() and not l.lstrip().startswith('#')]
if not entries:
    raise SystemExit('empty path list')

overrides, paths, deletions = {}, [], []
for e in entries:
    if e.startswith('-'):
        deletions.append(e[1:])
    elif '|' in e:
        p, o = e.split('|', 1)
        overrides[p] = o
        paths.append(p)
    else:
        paths.append(e)

missing = [p for p in paths if not os.path.exists(os.path.join(repo, p))] + [o for o in overrides.values() if not os.path.exists(o)]
still_there = [p for p in deletions if os.path.exists(os.path.join(repo, p))]
if missing:
    raise SystemExit('missing: ' + ', '.join(missing))
if still_there:
    raise SystemExit('deletion refused, the file still exists: ' + ', '.join(still_there))

head = git('rev-parse', f'refs/heads/{branch}').strip()
build_case_maps(head)
idxfile = os.path.join(tempfile.gettempdir(), 'private_index_' + uuid.uuid4().hex)
env = {**os.environ, 'GIT_INDEX_FILE': idxfile}
git('read-tree', head, env=env)

# existing modes, so an executable script stays executable
modes = {}
for line in git('ls-tree', '-r', head).splitlines():
    meta, name = line.split('\t', 1)
    modes[name] = meta.split()[0]

blobs = {}
for p in paths:
    ipath = tracked(p)
    blob = git('hash-object', '-w', '--path', ipath, overrides.get(p, p)).strip()
    git('update-index', '--add', '--cacheinfo', f'{modes.get(ipath, "100644")},{blob},{ipath}', env=env)
    blobs[ipath] = blob
removed = []
for p in deletions:
    ipath = tracked(p)
    git('update-index', '--force-remove', '--', ipath, env=env)
    removed.append(ipath)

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
    git('update-index', '--add', '--cacheinfo', f'{modes.get(ipath, "100644")},{blob},{ipath}')
for ipath in removed:
    git('update-index', '--force-remove', '--', ipath)
os.remove(idxfile)
print('COMMIT', commit)
