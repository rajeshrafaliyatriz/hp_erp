"""Runs the whole back-end suite in chunks, because the single-process run dies at a 300 second execution limit on this machine ("Maximum execution time of 300 seconds
exceeded", with no summary), whatever -d max_execution_time says. Each chunk is a handful of test files; a chunk that still times out is split in half until it fits.

    python Docs/platform-services/roles-permissions/_evidence/run_suite_in_chunks.py <results.json> [chunk-size]

Result: per chunk the counts and the names of failing tests, and a total. Read the failures against `git status`: a failure in a file somebody else has modified is theirs.
"""
import glob
import json
import os
import re
import subprocess
import sys
import time

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
OUT = sys.argv[1]
SIZE = int(sys.argv[2]) if len(sys.argv) > 2 else 25
LIMIT = 280

files = sorted(
    f.replace('\\', '/').replace(ROOT.replace('\\', '/') + '/', '')
    for pattern in ('tests/Unit/**/*Test.php', 'tests/Feature/**/*Test.php', 'tests/Security/**/*Test.php', 'tests/Integration/**/*Test.php', 'tests/Intelligence/**/*Test.php')
    for f in glob.glob(os.path.join(ROOT, pattern), recursive=True)
)
files = sorted(set(files))
if len(sys.argv) > 3:
    # a narrower run: only the files named in this list (one path per line, relative to the repository)
    files = [line.strip() for line in open(sys.argv[3], encoding='utf-8') if line.strip()]
results = {'chunks': [], 'files': len(files)}
ansi = re.compile(r'\x1b\[[0-9;]*m')


def run(chunk):
    started = time.time()
    try:
        p = subprocess.run(['php', '-d', 'max_execution_time=0', 'vendor/phpunit/phpunit/phpunit', '--no-progress', *chunk], cwd=ROOT, capture_output=True, text=True, timeout=LIMIT)
    except subprocess.TimeoutExpired:
        return None, time.time() - started
    return ansi.sub('', p.stdout + p.stderr), time.time() - started


def parse(out):
    ok = re.search(r'OK \((\d+) tests?, (\d+) assertions?', out)
    if ok:
        return {'tests': int(ok.group(1)), 'failed': 0, 'errors': 0, 'names': []}
    m = re.search(r'Tests: (\d+), Assertions: (\d+)(.*)', out)
    failed = re.search(r'Failures: (\d+)', m.group(3)) if m else None
    errors = re.search(r'Errors: (\d+)', m.group(3)) if m else None
    names = re.findall(r'^\d+\) ([\w\\]+::\w+)', out, re.M)
    fatal = 'Fatal error' in out or 'FATAL' in out
    return {'tests': int(m.group(1)) if m else None, 'failed': int(failed.group(1)) if failed else 0, 'errors': int(errors.group(1)) if errors else 0, 'names': names, 'fatal': fatal, 'no_summary': m is None}


def process(chunk, depth=0):
    out, seconds = run(chunk)
    if out is None:
        if len(chunk) == 1:
            results['chunks'].append({'files': chunk, 'timeout': True, 'seconds': round(seconds)})
            return
        mid = len(chunk) // 2
        process(chunk[:mid], depth + 1)
        process(chunk[mid:], depth + 1)
        return
    entry = {'files': chunk, 'seconds': round(seconds)} | parse(out)
    if entry.get('no_summary') and len(chunk) > 1:
        mid = len(chunk) // 2
        process(chunk[:mid], depth + 1)
        process(chunk[mid:], depth + 1)
        return
    results['chunks'].append(entry)


for i in range(0, len(files), SIZE):
    process(files[i:i + SIZE])
    done = sum(c.get('tests') or 0 for c in results['chunks'])
    results['tests_so_far'] = done
    json.dump(results, open(OUT, 'w'), indent=1)
    print(f'{min(i + SIZE, len(files))}/{len(files)} files, {done} tests', flush=True)

bad = [c for c in results['chunks'] if c.get('failed') or c.get('errors') or c.get('timeout') or c.get('no_summary')]
results['total_tests'] = sum(c.get('tests') or 0 for c in results['chunks'])
results['chunks_with_problems'] = len(bad)
json.dump(results, open(OUT, 'w'), indent=1)
print('DONE', results['total_tests'], 'tests;', len(bad), 'chunks with failures/errors/timeouts')
