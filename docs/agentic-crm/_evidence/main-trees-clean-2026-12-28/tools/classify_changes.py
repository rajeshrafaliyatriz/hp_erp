"""READ-ONLY: for every uncommitted path of a MAIN working tree (git status -uall), compare the working copy with the same path in origin/main and say whether main already has it.
Classes:
  SAME_AS_MAIN       the working file equals origin/main's file (after CRLF -> LF): the change is already merged, the tree is just behind
  ONLY_LOCAL_NEW     untracked / added here and absent from origin/main: unmerged new work
  DIFFERENT_FROM_MAIN present in both with different content: unmerged edit OR an older copy of something main has since changed (look at it)
  DELETED_AND_GONE   deleted here and absent from origin/main: the deletion is already merged
  DELETED_BUT_IN_MAIN deleted here but origin/main still has the file: an unmerged deletion
usage: python classify_changes.py <repo> <out-file>"""
import collections
import os
import subprocess
import sys

repo, out = sys.argv[1], sys.argv[2]


def git(*args, binary=False):
    r = subprocess.run(['git', *args], cwd=repo, capture_output=True)
    if r.returncode != 0:
        return None
    return r.stdout if binary else r.stdout.decode('utf-8', 'replace')


status = git('status', '--short', '-uall', '-z', binary=True).decode('utf-8', 'replace').split('\0')
entries = []
i = 0
while i < len(status):
    e = status[i]
    if not e:
        i += 1
        continue
    code, path = e[:2], e[3:]
    if code[0] in 'RC':          # a rename carries the old path in the next field
        i += 1
    entries.append((code, path))
    i += 1

main_files = set(git('ls-tree', '-r', '--name-only', 'origin/main').splitlines())
lower_main = {p.lower(): p for p in main_files}

rows = []
for code, path in entries:
    on_disk = os.path.exists(os.path.join(repo, path))
    in_main = path in main_files or path.lower() in lower_main
    main_path = path if path in main_files else lower_main.get(path.lower())
    if not on_disk:
        cls = 'DELETED_BUT_IN_MAIN' if in_main else 'DELETED_AND_GONE'
    elif not in_main:
        cls = 'ONLY_LOCAL_NEW'
    else:
        w = open(os.path.join(repo, path), 'rb').read().replace(b'\r\n', b'\n')
        m = (git('show', 'origin/main:' + main_path, binary=True) or b'').replace(b'\r\n', b'\n')
        cls = 'SAME_AS_MAIN' if w == m else 'DIFFERENT_FROM_MAIN'
    rows.append((cls, code, path))

counts = collections.Counter(c for c, _, _ in rows)
with open(out, 'w', encoding='utf-8') as f:
    f.write('repo: %s   uncommitted paths: %d\n' % (repo, len(rows)))
    for k, v in counts.most_common():
        f.write('%6d  %s\n' % (v, k))
    f.write('\n')
    for cls in ('ONLY_LOCAL_NEW', 'DIFFERENT_FROM_MAIN', 'DELETED_BUT_IN_MAIN', 'DELETED_AND_GONE', 'SAME_AS_MAIN'):
        f.write('===== %s\n' % cls)
        for c, code, path in sorted(rows):
            if c == cls:
                f.write('%s  %s\n' % (code, path))
print(open(out, encoding='utf-8').read().split('\n=====')[0])
