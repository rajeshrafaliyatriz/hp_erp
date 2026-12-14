"""A worker process KILLED mid-step (taskkill /F), then the clock's next beats: does the work finish exactly once?  DEV MariaDB, sentinel organisation 99201.

    python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_crash.py

1. e2e_crash_probe.php prepare   one workflow with one slow step, one queued run, a scratch table
2. start `slow` as its own process; the step writes its side effect (a row keyed by the step's idempotency key) and sleeps
3. the moment that row exists, kill the process with taskkill /F /T: no chance to close the step or hand the run back
4. wait out the 5-second lease; run the clock's beat twice (the first beat's reaper requeues the dead run, the second runs it)
5. the verdict is in the database: the run succeeded, was reaped once and claimed twice, the step ran twice BUT the side effect exists ONCE (same key, so the second
   run of the step found it already done)
6. drop the scratch table
"""
import json
import os
import subprocess
import sys
import time

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
HERE = os.path.dirname(os.path.abspath(__file__))
PHP = r'C:\xampp\php\php.exe'
PROBE = os.path.join(HERE, 'e2e_crash_probe.php')


def probe(*args):
    done = subprocess.run([PHP, PROBE, *map(str, args)], cwd=ROOT, capture_output=True, text=True, timeout=300)
    return done.returncode, done.stdout.strip(), done.stderr.strip()


checks = []


def check(name, expected, actual):
    ok = expected == actual
    checks.append({'check': name, 'expected': expected, 'actual': actual, 'pass': ok})
    print('%-4s %-70s expected=%r actual=%r' % ('PASS' if ok else 'FAIL', name, expected, actual), flush=True)


code, out, err = probe('prepare')
assert code == 0, (out, err)
run = json.loads(out)['run']
print('prepared run', run, flush=True)

worker = subprocess.Popen([PHP, PROBE, 'slow', str(run)], cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, bufsize=1)
seen = []
deadline = time.time() + 90
while time.time() < deadline:
    line = worker.stdout.readline()
    if not line:
        break
    seen.append(line.strip())
    if 'side effect written' in line:
        break
check('the worker wrote its side effect and went to sleep', True, any('side effect written' in s for s in seen))
subprocess.run(['taskkill', '/F', '/T', '/PID', str(worker.pid)], capture_output=True)
worker.wait(timeout=30)
print('worker killed (exit code %s)' % worker.returncode, flush=True)

after_kill = json.loads(probe('show', run)[1])
check('after the kill the run is still "running", claimed once', ('running', 1, 0), (after_kill['run']['status'], int(after_kill['run']['attempt']), int(after_kill['run']['reaped'])))
check('...its step is stuck "running" (nobody closed it)', ['running'], [s['status'] for s in after_kill['steps']])
check('...and the side effect exists once', 1, after_kill['side_effect_rows'])

time.sleep(7)   # the lease is 5 seconds
first = probe('recover')
second = probe('recover')
print('beat 1:', first[1], '\nbeat 2:', second[1], flush=True)
final = json.loads(probe('show', run)[1])
check('the next beat\'s reaper found the dead run and put it back', 1, int(final['run']['reaped']))
check('the run finished and succeeded', 'succeeded', final['run']['status'])
check('it was claimed twice (the dead worker, then the recovery)', 2, int(final['run']['attempt']))
check('its step finished', ['succeeded'], [s['status'] for s in final['steps']])
check('THE SIDE EFFECT EXISTS EXACTLY ONCE: the same key, found already done', 1, final['side_effect_rows'])

print(probe('cleanup')[1])
failed = [c for c in checks if not c['pass']]
print('\n%d checks, %d passed, %d FAILED' % (len(checks), len(checks) - len(failed), len(failed)))
json.dump({'run': run, 'before_recovery': after_kill, 'after_recovery': final, 'checks': checks}, open(os.path.join(HERE, 'e2e_crash_results.json'), 'w'), indent=2, default=str)
sys.exit(1 if failed else 0)
