"""Runs PHPUnit while holding the shared lock (D:/g2g-wpa1-work/phpunit.lock, the same mkdir protocol as phpunit-lock.sh), polling every second so a waiting run is not starved by
faster-polling neighbours. Output goes to the file named first; the exit status is appended as "finished with exit N".

    python -u phpunit_hold.py <output file> <phpunit args...>
"""
import os
import subprocess
import sys
import time

LOCKDIR = r'D:\g2g-wpa1-work\phpunit.lock'
ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
PHP = r'C:\xampp\php\php.exe'

out_path, args = sys.argv[1], sys.argv[2:]
got = False

for _ in range(3600):
    try:
        os.mkdir(LOCKDIR)
        got = True
        break
    except FileExistsError:
        try:
            if time.time() - os.path.getmtime(LOCKDIR) > 20 * 60:
                os.rmdir(LOCKDIR)
        except OSError:
            pass
        time.sleep(1)

if not got:
    open(out_path, 'w').write('could not take the lock in an hour\nfinished with exit 3\n')
    sys.exit(3)

try:
    result = subprocess.run([PHP, 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--no-progress', *args], cwd=ROOT, capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=1500)
    with open(out_path, 'w', encoding='utf-8') as handle:
        handle.write(result.stdout + result.stderr + f'\nfinished with exit {result.returncode}\n')
finally:
    try:
        os.rmdir(LOCKDIR)
    except OSError:
        pass
