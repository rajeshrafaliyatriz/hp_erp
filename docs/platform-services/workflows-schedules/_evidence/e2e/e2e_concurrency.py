"""EXACTLY-ONCE UNDER REAL PARALLEL PROCESSES, on the real dev MariaDB (10.11). Eight clock processes started at the same instant over one queue of runs.

    python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_concurrency.py <session-file.json> [runs=30] [processes=8]

It makes one organisation-wide workflow whose single step tells every active employee of sentinel organisation 99201, queues N runs of it through the real API (each with
its own idempotency key), then starts P `php artisan automations:tick` processes AT ONCE, and repeats rounds until nothing is queued. The verdict is the database's own
final counts, not anyone's reading of the code:
  - every run succeeded and was claimed exactly once (attempt = 1, never reaped);
  - exactly one step row per run (UNIQUE(run, step) held);
  - exactly runs x people notices, and no (event, person) pair twice (UNIQUE(event, person, channel) held and no step ran twice);
  - no process died with a deadlock or a lock-wait error.
The server (php artisan serve --port=8010) must be running. Requests are sent one at a time: that server is single-threaded.
"""
import json
import os
import subprocess
import sys
import time
import urllib.error
import urllib.request

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
HERE = os.path.dirname(os.path.abspath(__file__))
PHP = r'C:\xampp\php\php.exe'
BASE = 'http://127.0.0.1:8010/api/platform/automations'

session = json.load(open(sys.argv[1], encoding='utf-8'))
RUNS = int(sys.argv[2]) if len(sys.argv) > 2 else 30
PROCS = int(sys.argv[3]) if len(sys.argv) > 3 else 8
SUBJECT = 'Concurrency probe ' + str(int(time.time()))   # unique to this run of the script, so the notices of an earlier run are never counted


def call(who, method, path='', body=None):
    request = urllib.request.Request(BASE + path, method=method, data=None if body is None else json.dumps(body).encode(), headers={'Accept': 'application/json', 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + session[who]['token']})
    try:
        with urllib.request.urlopen(request, timeout=60) as r:
            return r.status, json.loads(r.read().decode() or '{}')
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read().decode() or '{}')


def sql(query):
    """One read-only query through the app's own connection (the session is made read-only first)."""
    code = ("require 'vendor/autoload.php'; $app = require_once 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); "
            "Illuminate\\Support\\Facades\\DB::statement('SET SESSION TRANSACTION READ ONLY'); echo json_encode(Illuminate\\Support\\Facades\\DB::select(" + json.dumps(query) + "));")
    done = subprocess.run([PHP, '-r', code], cwd=ROOT, capture_output=True, text=True, timeout=120)
    return json.loads(done.stdout)


status, body = call('a_admin', 'POST', '', {'name': 'E2E concurrency probe', 'scope_type': 'tenant', 'module': 'lms', 'definition': {'trigger': {'kind': 'manual'}, 'steps': [{'key': 'tell', 'type': 'notify', 'params': {'to': 'role:employee', 'title': SUBJECT, 'body': 'Sent once.'}}], 'settings': {'overlap': 'allow'}}})
automation = (body.get('data') or {}).get('id')
assert status == 201, (status, body)
assert call('a_admin', 'POST', '/%s/activate' % automation)[0] == 200
people = int(sql("SELECT COUNT(*) AS n FROM tbluser u JOIN tbluserprofilemaster p ON p.id = u.user_profile_id WHERE u.sub_institute_id = 99201 AND u.status = 1 AND p.role_key = 'employee'")[0]['n'])
print('workflow %s, %d active employees, queuing %d runs' % (automation, people, RUNS), flush=True)

made = 0
for i in range(RUNS):
    s, b = call('a_admin', 'POST', '/%s/run' % automation, {'idempotency_key': 'conc-%d' % i})
    made += 1 if s == 202 and (b.get('data') or {}).get('created') else 0
print('queued %d runs' % made, flush=True)

rounds, problems = 0, []
claimed_by_each = []   # how many runs each process claimed: if one process did everything, the race was not a race
while int(sql("SELECT COUNT(*) AS n FROM g2g_automation_run WHERE automation_id = %d AND status IN ('queued','running','waiting')" % automation)[0]['n']) > 0 and rounds < 10:
    rounds += 1
    started = [subprocess.Popen([PHP, 'artisan', 'automations:tick', '--tenant=99201', '--batch=25'], cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True) for _ in range(PROCS)]
    for p in started:
        out, err = p.communicate(timeout=300)
        text = (out or '') + (err or '')
        found = [line for line in (out or '').splitlines() if line.startswith('tick: ')]
        if found:
            claimed_by_each.append(int(json.loads(found[0][6:])['runs']['claimed']))
        if p.returncode != 0 or any(w in text for w in ('Deadlock', 'deadlock', '1213', '1205', 'Lock wait')):
            problems.append({'exit': p.returncode, 'text': text.strip()[:300]})
    print('round %d: %d processes done' % (rounds, PROCS), flush=True)

runs = sql('SELECT status, attempt, reaped, COUNT(*) AS n FROM g2g_automation_run WHERE automation_id = %d GROUP BY status, attempt, reaped' % automation)
steps = int(sql('SELECT COUNT(*) AS n FROM g2g_automation_run_step s JOIN g2g_automation_run r ON r.id = s.run_id WHERE r.automation_id = %d' % automation)[0]['n'])
notices = int(sql("SELECT COUNT(*) AS n FROM g2g_notification WHERE sub_institute_id = 99201 AND subject = '" + SUBJECT + "'")[0]['n'])
doubles = int(sql("SELECT COUNT(*) AS n FROM (SELECT event_id, user_id FROM g2g_notification WHERE sub_institute_id = 99201 AND subject = '" + SUBJECT + "' GROUP BY event_id, user_id HAVING COUNT(*) > 1) d")[0]['n'])
heartbeat = sql('SELECT host, ticks FROM g2g_automation_heartbeat')

checks = [
    ('every run exists once', made, int(sql('SELECT COUNT(*) AS n FROM g2g_automation_run WHERE automation_id = %d' % automation)[0]['n'])),
    ('every run succeeded, claimed exactly once, never reaped', [{'status': 'succeeded', 'attempt': 1, 'reaped': 0, 'n': made}], [{'status': r['status'], 'attempt': int(r['attempt']), 'reaped': int(r['reaped']), 'n': int(r['n'])} for r in runs]),
    ('exactly one step row per run', made, steps),
    ('exactly runs x people notices', made * people, notices),
    ('no person was told twice by the same step', 0, doubles),
    ('no process died, deadlocked or waited out a lock', [], problems),
    ('the runs the processes CLAIMED add up to the runs, no more: nothing was claimed twice', made, sum(claimed_by_each)),
    ('the work was really shared: more than one process claimed something', True, sum(1 for n in claimed_by_each if n > 0) > 1),
]
ok = True
for name, expected, actual in checks:
    good = expected == actual
    ok &= good
    print('%-4s %-62s expected=%r actual=%r' % ('PASS' if good else 'FAIL', name, expected, actual), flush=True)
print('\n%d runs, %d processes per round, %d rounds; runs claimed by each process: %s; heartbeat ticks %s' % (made, PROCS, rounds, claimed_by_each, heartbeat))
json.dump({'runs': made, 'processes': PROCS, 'rounds': rounds, 'people': people, 'claimed_by_each_process': claimed_by_each, 'checks': [{'check': n, 'expected': e, 'actual': a, 'pass': e == a} for n, e, a in checks]}, open(os.path.join(HERE, 'e2e_concurrency_results.json'), 'w'), indent=2, default=str)
sys.exit(0 if ok else 1)
