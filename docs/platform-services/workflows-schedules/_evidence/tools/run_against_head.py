"""Run the characterisation tests of the old onboarding launcher against the ORIGINAL (HEAD) versions of the two files the refactor touched.

Why: the characterisation tests were written against the old code; after the refactor they must pass on the NEW code (they do), and any test added since must also pass on
the OLD code, or it does not pin old behaviour. This puts the HEAD bytes of the launcher and the factory in place for the length of one test run, under the PHPUnit lock,
and puts my bytes back, checking SHA-256, in a `finally` and again at exit.

    python run_against_head.py
"""
import atexit
import hashlib
import os
import re
import subprocess
import sys
import time

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
PHP = r'C:\xampp\php\php.exe'
LOCK = r'D:\g2g-wpa1-work\phpunit.lock'
FILES = ['app/Services/Events/OnboardingLauncher.php', 'app/Services/Talent/OnboardingJourneyFactory.php']
TESTS = ['tests/Feature/Talent/OnboardingLauncherCharacterisationTest.php']

MINE = {}


def sha(b):
    return hashlib.sha256(b).hexdigest()


def read(p):
    with open(os.path.join(ROOT, p), 'rb') as f:
        return f.read()


def write(p, b):
    with open(os.path.join(ROOT, p), 'wb') as f:
        f.write(b)


def restore():
    for p, (data, digest) in MINE.items():
        if sha(read(p)) != digest:
            write(p, data)


atexit.register(restore)


class Lock:
    def __enter__(self):
        for _ in range(720):
            try:
                os.mkdir(LOCK)
                return self
            except FileExistsError:
                try:
                    if time.time() - os.path.getmtime(LOCK) > 1200:
                        os.rmdir(LOCK)
                except OSError:
                    pass
                time.sleep(5)
        raise RuntimeError('could not get the PHPUnit lock')

    def __exit__(self, *exc):
        try:
            os.rmdir(LOCK)
        except OSError:
            pass


for p in FILES:
    data = read(p)
    MINE[p] = (data, sha(data))
head = {p: subprocess.run(['git', 'show', 'HEAD:' + p], cwd=ROOT, capture_output=True, check=True).stdout for p in FILES}
for p in FILES:
    print('%-52s mine %s  head %s  %s' % (p, MINE[p][1][:10], sha(head[p])[:10], 'DIFFERENT (the refactor)' if MINE[p][1] != sha(head[p]) else 'same'))

with Lock():
    try:
        for p in FILES:
            write(p, head[p])
        done = subprocess.run([PHP, 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--no-progress', *TESTS], cwd=ROOT, capture_output=True, text=True, timeout=900)
        out = (done.stdout or '') + (done.stderr or '')
    finally:
        for p in FILES:
            write(p, MINE[p][0])
    back = all(sha(read(p)) == MINE[p][1] for p in FILES)

summary = re.findall(r'^(OK \(.*\)|Tests: .*)$', out, flags=re.M)
failed = re.findall(r'^\d+\) (\S+::\S+)', out, flags=re.M)
print('AGAINST THE ORIGINAL CODE: exit=%s  %s' % (done.returncode, summary[-1] if summary else '(no summary line)'))
if failed:
    print('failing:', failed)
print('my versions restored byte for byte:', back)
sys.exit(0 if done.returncode == 0 and back else 1)
