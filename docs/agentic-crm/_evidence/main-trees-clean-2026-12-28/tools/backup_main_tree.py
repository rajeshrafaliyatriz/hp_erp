"""Back up EVERYTHING of a MAIN working tree before it is cleaned (28 Dec 2026): the local-only commits, every uncommitted file (tracked changes and untracked files) and the list of deletions.
It writes nothing into the working tree and nothing into the shared index (a temporary index is used). Result:
  - a DANGLING snapshot commit (HEAD + the whole working state), kept alive by the local ref refs/wip/main-tree-before-clean-2026-12-28 (never push it),
  - a bundle of that ref (only what origin/main does not have) and a plain copy of every uncommitted file under <dest>/files/, with the status lists.
usage: python backup_main_tree.py <repo> <dest-dir>"""
import os
import shutil
import subprocess
import sys

repo, dest = sys.argv[1], sys.argv[2]
REF = 'refs/wip/main-tree-before-clean-2026-12-28'
os.makedirs(dest, exist_ok=True)


def git(*args, env=None, binary=False):
    r = subprocess.run(['git', *args], cwd=repo, env=env, capture_output=True)
    if r.returncode != 0:
        raise SystemExit('git ' + ' '.join(args) + ' failed: ' + r.stderr.decode('utf-8', 'replace')[:400])
    return r.stdout if binary else r.stdout.decode('utf-8', 'replace')


tmp_index = os.path.join(dest, 'tmp-index')
if os.path.exists(tmp_index):
    os.remove(tmp_index)
env = dict(os.environ, GIT_INDEX_FILE=tmp_index)
git('read-tree', 'HEAD', env=env)
git('add', '-A', '--', '.', env=env)
tree = git('write-tree', env=env).strip()
os.remove(tmp_index)
head = git('rev-parse', 'HEAD').strip()
snap = git('commit-tree', tree, '-p', head, '-m', 'Snapshot of the main working tree before it was cleaned (28 Dec 2026): HEAD plus every uncommitted and untracked file. Local backup, never push.').strip()
git('update-ref', REF, snap)

open(os.path.join(dest, 'head-before.txt'), 'w', encoding='utf-8').write('branch: ' + git('branch', '--show-current').strip() + chr(10) + 'HEAD: ' + head + chr(10) + 'snapshot commit: ' + snap + chr(10) + 'ref: ' + REF + chr(10))
open(os.path.join(dest, 'status-before.txt'), 'w', encoding='utf-8').write(git('status', '--short', '-uall'))
open(os.path.join(dest, 'local-only-commits.txt'), 'w', encoding='utf-8').write(git('log', '--oneline', 'origin/main..HEAD'))

status = git('status', '--short', '-uall', '-z', binary=True).decode('utf-8', 'replace').split(chr(0))
copied = 0
missing = []
i = 0
while i < len(status):
    e = status[i]
    if e:
        code, path = e[:2], e[3:]
        if code[0] in 'RC':
            i += 1
        src = os.path.join(repo, path)
        if os.path.isfile(src):
            dst = os.path.join(dest, 'files', path)
            os.makedirs(os.path.dirname(dst), exist_ok=True)
            shutil.copyfile(src, dst)
            copied += 1
        else:
            missing.append(path)
    i += 1
open(os.path.join(dest, 'deleted-paths.txt'), 'w', encoding='utf-8').write(chr(10).join(missing) + chr(10))

bundle = os.path.join(dest, 'snapshot-and-local-commits.bundle')
git('bundle', 'create', bundle, REF, '^origin/main')
verify = subprocess.run(['git', 'bundle', 'verify', bundle], cwd=repo, capture_output=True, text=True)
print('repo:', repo)
print('snapshot:', snap, 'kept by', REF)
print('uncommitted files copied:', copied, '| deleted paths listed:', len(missing))
print('local-only commits:', len(git('rev-list', 'origin/main..HEAD').split()))
print('bundle:', bundle, '->', (verify.stdout + verify.stderr).strip().splitlines()[0])
