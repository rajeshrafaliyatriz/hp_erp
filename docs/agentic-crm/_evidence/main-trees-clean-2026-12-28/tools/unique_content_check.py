"""READ-ONLY. Is there ANY content in a MAIN tree (its local-only commits and its uncommitted files) that origin/main has NEVER had?
For every path touched by (a) the commits reachable from local HEAD but not from origin/main and (b) the uncommitted working files, take the local version's blob id and look for it among the blob ids the same path has had anywhere in origin/main's history.
  SAME_AS_MAIN_NOW   equals origin/main's current file
  OLDER_IN_MAIN      equals a version main HAD in its history (a stale copy: main has since moved on)
  UNIQUE             main has never had this content: look at it by hand
  ABSENT_IN_MAIN     the path does not exist in main at all (new here)  [only content that is UNIQUE or ABSENT needs a decision]
usage: python unique_content_check.py <repo> <out-file>"""
import collections
import os
import subprocess
import sys

repo, out = sys.argv[1], sys.argv[2]


def git(*args, binary=False, check=False):
    r = subprocess.run(['git', *args], cwd=repo, capture_output=True)
    if check and r.returncode != 0:
        raise SystemExit('git ' + ' '.join(args) + ' failed: ' + r.stderr.decode('utf-8', 'replace')[:300])
    if r.returncode != 0:
        return None
    return r.stdout if binary else r.stdout.decode('utf-8', 'replace')


base = git('merge-base', 'origin/main', 'HEAD', check=True).strip()
local_commits = git('rev-list', 'origin/main..HEAD').split()
committed_paths = set(git('diff', '--name-only', '--no-renames', base, 'HEAD', check=True).splitlines())

status = git('status', '--short', '-uall', '-z', binary=True).decode('utf-8', 'replace').split('\0')
work = {}
i = 0
while i < len(status):
    e = status[i]
    if e:
        code, path = e[:2], e[3:]
        if code[0] in 'RC':
            i += 1
        work[path] = code
    i += 1

history_cache = {}


def main_blobs(path):
    if path not in history_cache:
        blobs = set()
        for c in (git('log', '--format=%H', 'origin/main', '--', path) or '').split():
            b = (git('rev-parse', c + ':' + path) or '').strip()
            if b:
                blobs.add(b)
        history_cache[path] = blobs
    return history_cache[path]


rows = []
# (a) committed locally: the blob at local HEAD
for path in sorted(committed_paths):
    local = (git('rev-parse', 'HEAD:' + path) or '').strip()
    if not local:                       # deleted by a local commit
        rows.append(('committed', 'DELETED_LOCALLY', path))
        continue
    now = (git('rev-parse', 'origin/main:' + path) or '').strip()
    if not now:
        cls = 'ABSENT_IN_MAIN' if not main_blobs(path) else ('OLDER_IN_MAIN' if local in main_blobs(path) else 'UNIQUE')
    elif local == now:
        cls = 'SAME_AS_MAIN_NOW'
    else:
        cls = 'OLDER_IN_MAIN' if local in main_blobs(path) else 'UNIQUE'
    rows.append(('committed', cls, path))

# (b) uncommitted: the blob git WOULD make from the working file (clean filters applied)
for path, code in sorted(work.items()):
    full = os.path.join(repo, path)
    if not os.path.exists(full):
        rows.append(('uncommitted', 'DELETED_LOCALLY', path))
        continue
    local = (git('hash-object', '--path=' + path, full) or '').strip()
    now = (git('rev-parse', 'origin/main:' + path) or '').strip()
    if not now:
        cls = 'ABSENT_IN_MAIN' if not main_blobs(path) else ('OLDER_IN_MAIN' if local in main_blobs(path) else 'UNIQUE')
    elif local == now:
        cls = 'SAME_AS_MAIN_NOW'
    else:
        cls = 'OLDER_IN_MAIN' if local in main_blobs(path) else 'UNIQUE'
    rows.append(('uncommitted', cls, path))

counts = collections.Counter((w, c) for w, c, _ in rows)
with open(out, 'w', encoding='utf-8') as f:
    f.write('repo: %s\nmerge-base with origin/main: %s\nlocal-only commits (reachable from HEAD, not from origin/main): %d\npaths touched by them: %d   uncommitted paths: %d\n\n' % (repo, base[:10], len(local_commits), len(committed_paths), len(work)))
    for (w, c), n in sorted(counts.items()):
        f.write('%6d  %-12s %s\n' % (n, w, c))
    for cls in ('UNIQUE', 'ABSENT_IN_MAIN', 'DELETED_LOCALLY'):
        f.write('\n===== %s\n' % cls)
        for w, c, p in rows:
            if c == cls:
                f.write('%-12s %s\n' % (w, p))
print(open(out, encoding='utf-8').read().split('\n=====')[0])
