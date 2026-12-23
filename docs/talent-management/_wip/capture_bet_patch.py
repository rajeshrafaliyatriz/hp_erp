"""Captures the work of track BE-T (a manager sees only their own team), which is NOT verified and NOT committed, as ONE patch file that can be kept in git without touching `app/` or `tests/`.
It uses a private temporary index, so nothing is staged in the real index. Files = the changed and new files under the folders BE-T works in, nothing else (other sessions' files are not listed).
Run: python capture_bet_patch.py <patch-output-path> <list-output-path>"""
import os
import subprocess
import sys
import tempfile

ROOT = 'C:/Users/MILAN/Downloads/hp_erp'
PATCH, LIST = sys.argv[1], sys.argv[2]
PREFIXES = (
    'app/Http/Controllers/Api/Mobility/',
    'app/Http/Controllers/Api/Performance/',
    'app/Support/Performance/',
    'app/Support/SubjectAuthority.php',
    'tests/Feature/Performance/',
    'tests/Feature/Fields/FieldPerformanceGoalTest.php',
)


def git(*args, env=None):
    r = subprocess.run(['git', *args], cwd=ROOT, env=env, capture_output=True)
    if r.returncode != 0:
        raise SystemExit('git ' + ' '.join(args) + ' failed: ' + r.stderr.decode('utf-8', 'replace')[:300])
    return r.stdout


status = git('status', '--short', '--untracked-files=all').decode('utf-8', 'replace').splitlines()
files = []
for line in status:
    path = line[3:].strip().strip('"').replace('\\', '/')
    if ' -> ' in path:
        path = path.split(' -> ', 1)[1]
    if path.startswith(PREFIXES):
        files.append(path)
files = sorted(set(files))
if not files:
    raise SystemExit('nothing to capture')

index = tempfile.mktemp(prefix='bet_index_')
env = {**os.environ, 'GIT_INDEX_FILE': index}
git('read-tree', 'HEAD', env=env)
git('add', '--', *files, env=env)
patch = git('diff', '--cached', '--binary', 'HEAD', env=env)
os.remove(index)
open(PATCH, 'wb').write(patch)
base = git('rev-parse', 'HEAD').decode().strip()
with open(LIST, 'w', encoding='utf-8') as out:
    out.write('# files of the BE-T patch (base: local Milan-2 ' + base[:9] + ')\n')
    for f in files:
        out.write(f + '\n')
print(len(files), 'files,', len(patch), 'bytes; base', base[:9])
