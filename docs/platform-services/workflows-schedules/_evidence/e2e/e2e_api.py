"""End-to-end pass of Workflows and Schedules through the REAL stack: a real HTTP server (php artisan serve on 8010), real tokens, the real dev MariaDB, and the
real clock command run as a separate process. Two sentinel organisations (99201, 99202) created by sentinel_seed.php; nothing else is read for writing.

    python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_api.py <session-file.json> [phase]

phase "build"   creates the workflows, asks the questions of the gate and the isolation, emits an event, ticks the clock once (everything that is due now)
phase "later"   run after the once-only reminder's minute has passed: ticks again and checks the reminder reached its person, then archives
(no phase: both, waiting for the reminder's minute in between)

Every check prints its name, what was expected, what came back, PASS or FAIL. The exit code is 1 when any check failed. Evidence is written beside this file.
"""
import datetime
import json
import os
import subprocess
import sys
import time
import urllib.error
import urllib.request
from zoneinfo import ZoneInfo

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
HERE = os.path.dirname(os.path.abspath(__file__))
PHP = r'C:\xampp\php\php.exe'
BASE = 'http://127.0.0.1:8010/api/platform/automations'
ZONE = 'Asia/Kolkata'

session = json.load(open(sys.argv[1], encoding='utf-8'))
manifest = json.load(open(os.path.join(HERE, 'sentinel_manifest.json'), encoding='utf-8'))
D1 = manifest['departments']['WF Dept A1']
D2 = manifest['departments']['WF Dept A2']
UID = manifest['users']
PHASE = sys.argv[2] if len(sys.argv) > 2 else 'all'
STATE_FILE = os.path.join(HERE, 'e2e_state.json')

results = []


def call(who, method, path='', body=None, headers=None):
    request = urllib.request.Request(BASE + path, method=method, data=None if body is None else json.dumps(body).encode(), headers={'Accept': 'application/json', 'Content-Type': 'application/json', **(headers or {})})
    if who:
        request.add_header('Authorization', 'Bearer ' + session[who]['token'])
    try:
        with urllib.request.urlopen(request, timeout=60) as response:
            return response.status, json.loads(response.read().decode() or '{}')
    except urllib.error.HTTPError as e:
        raw = e.read().decode()
        try:
            return e.code, json.loads(raw)
        except ValueError:
            return e.code, {'raw': raw[:200]}


def check(name, expected, actual):
    ok = expected == actual
    results.append({'check': name, 'expected': expected, 'actual': actual, 'pass': ok})
    print('%-4s %-86s expected=%r actual=%r' % ('PASS' if ok else 'FAIL', name, expected, actual if ok else actual), flush=True)
    return ok


def php(*args):
    done = subprocess.run([PHP, *map(str, args)], cwd=ROOT, capture_output=True, text=True, timeout=300)
    return done.returncode, done.stdout, done.stderr


def read(*args):
    code, out, err = php(os.path.join(HERE, 'e2e_read.php'), *[str(a) for a in args])
    return json.loads(out) if code == 0 and out.strip() else {'error': (err or out)[:300]}


def tick(tenant=99201):
    code, out, err = php('artisan', 'automations:tick', '--tenant=%d' % tenant)
    print('     tick exit=%s %s' % (code, (out or err).strip()[:200]), flush=True)
    return code


def data(response):
    return response[1].get('data') or {}


def template(name):
    for t in data(call('a_admin', 'GET', '/registry'))['templates']:
        if t['key'] == name:
            return t
    raise SystemExit('template missing: ' + name)


def build():
    # ── the registry and the catalogue ───────────────────────────────────────────────────────────────────────────────────────────────────
    status, body = call('a_admin', 'GET', '/registry')
    reg = body.get('data') or {}
    check('registry answers an administrator', 200, status)
    check('registry: the five module events are offered', ['assessment.completed', 'capability.course_gap_flagged', 'certification.expiring', 'employee.hired', 'learning.assignment_due_soon'], sorted(t['type'] for t in reg['triggers']))
    check('registry: the Learning step is offered', True, 'lms.enrol' in [a['key'] for a in reg['actions']])
    check('registry: six ready-made workflows', 6, len(reg['templates']))
    check('registry: the organisation\'s own zone comes first', [reg['timezone']], reg['zones'][:1])

    # ── the gate: who may even ask ───────────────────────────────────────────────────────────────────────────────────────────────────────
    check('no token is 401', 401, call(None, 'GET')[0])
    check('a person with no right at all is 403', 403, call('a_plain', 'GET')[0])
    check('the personal right alone may read the list', 200, call('a_emp1', 'GET')[0])
    check('the personal right alone may NOT make an organisation-wide workflow', 403, call('a_emp1', 'POST', '', {'name': 'x', 'scope_type': 'tenant', 'module': 'lms', 'definition': {'trigger': {'kind': 'manual'}, 'steps': [{'type': 'notify', 'params': {'to': 'owner', 'title': 'x'}}]}})[0])
    check('a person with no right cannot make even a personal one', 403, call('a_plain', 'POST', '', {'name': 'x', 'scope_type': 'personal', 'definition': {'trigger': {'kind': 'manual'}, 'steps': [{'type': 'notify', 'params': {'to': 'owner', 'title': 'x'}}]}})[0])

    # ── a personal reminder that fires on the real clock (once, a few minutes from now) ──────────────────────────────────────────────────────
    due = (datetime.datetime.now(ZoneInfo(ZONE)) + datetime.timedelta(minutes=3)).replace(second=0, microsecond=0)
    reminder = {'name': 'E2E reminder', 'scope_type': 'personal', 'definition': {
        'trigger': {'kind': 'schedule', 'rule': {'freq': 'once', 'time': due.strftime('%H:%M'), 'tz': ZONE, 'start': due.strftime('%Y-%m-%d')}},
        'steps': [{'key': 'tell', 'type': 'notify', 'params': {'to': 'owner', 'title': 'E2E reminder', 'body': 'It is time.'}}]}}
    status, preview = call('a_emp1', 'POST', '/preview', {k: reminder[k] for k in ('scope_type', 'definition')})
    check('preview of the reminder has no problems', {}, data((status, preview)).get('problems'))
    check('preview names the one time it will run, in the organisation\'s zone', 1, len(data((status, preview)).get('next_runs', [])))
    check('preview says the step reaches one person', 1, (data((status, preview)).get('steps') or [{}])[0].get('reaches'))
    status, body = call('a_emp1', 'POST', '', reminder)
    personal = (body.get('data') or {}).get('id')
    check('the reminder is saved as a draft', (201, {}), (status, (body.get('data') or {}).get('problems')))
    check('the reminder is switched on', 200, call('a_emp1', 'POST', '/%s/activate' % personal)[0])
    status, detail = call('a_emp1', 'GET', '/%s' % personal)
    check('its next run is the minute chosen', due.astimezone(ZoneInfo('UTC')).strftime('%Y-%m-%dT%H:%M:00Z'), (data((status, detail)).get('schedule') or {}).get('next_fire_at'))
    check('a colleague cannot see it: not found, not forbidden', 404, call('a_emp2', 'GET', '/%s' % personal)[0])
    check('an administrator can see it', 200, call('a_admin', 'GET', '/%s' % personal)[0])
    check('but an administrator may not run someone else\'s personal workflow', 403, call('a_admin', 'POST', '/%s/run' % personal)[0])

    # ── a department head's weekly review ────────────────────────────────────────────────────────────────────────────────────────────────
    t = template('department.weekly_review')
    status, body = call('a_head', 'POST', '', {'name': t['name'], 'scope_type': 'department', 'scope_ref': D1, 'module': t['module'], 'template_key': t['key'], 'definition': t['definition']})
    review = (body.get('data') or {}).get('id')
    check('the head saves the weekly review for their own department', 201, status)
    check('and switches it on', 200, call('a_head', 'POST', '/%s/activate' % review)[0])
    check('the head may not make one for another department', 403, call('a_head', 'POST', '', {'name': t['name'], 'scope_type': 'department', 'scope_ref': D2, 'module': t['module'], 'definition': t['definition']})[0])
    check('an employee of the department cannot see the head\'s workflow', 404, call('a_emp1', 'GET', '/%s' % review)[0])
    check('HR can see every department\'s workflow', 200, call('a_hr', 'GET', '/%s' % review)[0])
    key = 'e2e-double-click-1'
    first = call('a_head', 'POST', '/%s/run' % review, {'idempotency_key': key})
    second = call('a_head', 'POST', '/%s/run' % review, {'idempotency_key': key})
    check('Run now answers 202 (queued, not done)', (202, 202), (first[0], second[0]))
    check('a double click on Run now makes ONE run', (data(first).get('run_id'), True, False), (data(second).get('run_id'), data(first).get('created'), data(second).get('created')))

    # ── an event workflow: a person is hired ─────────────────────────────────────────────────────────────────────────────────────────────
    t = template('hr.new_hire_welcome')
    status, body = call('a_admin', 'POST', '', {'name': t['name'], 'scope_type': 'tenant', 'module': t['module'], 'template_key': t['key'], 'definition': t['definition']})
    welcome = (body.get('data') or {}).get('id')
    check('the administrator saves "Welcome a new joiner"', 201, status)
    check('and switches it on', 200, call('a_admin', 'POST', '/%s/activate' % welcome)[0])
    time.sleep(2)   # the event must happen AFTER the workflow was switched on: switching on never replays history
    code, out, err = php(os.path.join(HERE, 'e2e_emit_event.php'), 'employee.hired', '99201', UID['a_emp1'])
    check('a real "employee.hired" event is recorded', 0, code)

    # ── the other organisation sees none of it ───────────────────────────────────────────────────────────────────────────────────────────
    check('another organisation\'s administrator sees none of these workflows', 0, data(call('b_admin', 'GET'))['total'])
    check('...cannot open one by its number', 404, call('b_admin', 'GET', '/%s' % review)[0])
    check('...cannot pause it', 404, call('b_admin', 'POST', '/%s/pause' % review)[0])
    check('...sees none of its runs', [], data(call('b_admin', 'GET', '/runs')).get('rows'))

    # ── the clock, started by a separate process exactly as the server's cron would ──────────────────────────────────────────────────────
    check('the clock command exits cleanly', 0, tick())
    runs = read('runs', review)
    check('the weekly review ran once and succeeded', ['succeeded'], [r['status'] for r in runs])
    tasks = read('tasks', 99201)
    who = sorted(int(t['task_allocated_to']) for t in tasks if t['task_title'] == 'Update your weekly status')
    check('it gave a task to the department\'s people and nobody else (head, two employees; not the other department, not the disabled one)', sorted([UID['a_head'], UID['a_emp1'], UID['a_emp2']]), who)
    check('and told the head it was done', ['Weekly review tasks created'], [n['subject'] for n in read('notices', UID['a_head']) if n['subject'] == 'Weekly review tasks created'])
    welcome_runs = read('runs', welcome)
    check('the hire event started one run and it succeeded', ['succeeded'], [r['status'] for r in welcome_runs])
    check('...which gave HR a task naming the new person', ['Prepare the first week for Emp1A WFTest'], [t['task_title'] for t in tasks if int(t['task_allocated_to']) == UID['a_hr']])
    check('...and told the new person\'s manager', ['Emp1A WFTest is joining your team'], [n['subject'] for n in read('notices', UID['a_head']) if 'joining your team' in n['subject']])
    check('a second tick does the same work zero times', 0, tick() + (len(read('runs', review)) - 1) + (len(read('runs', welcome)) - 1))
    check('the personal reminder has NOT run yet (its minute has not come)', 0, len(read('runs', personal)))
    status, health = call('a_admin', 'GET', '/health')
    check('the clock says it is running, because it just ticked', 'running', data((status, health)).get('status'))

    # ── pause, resume, archive ───────────────────────────────────────────────────────────────────────────────────────────────────────────
    check('the head pauses the review', 'paused', data(call('a_head', 'POST', '/%s/pause' % review)).get('status'))
    check('a paused workflow cannot be run', 409, call('a_head', 'POST', '/%s/run' % review)[0])
    check('the head starts it again', 'active', data(call('a_head', 'POST', '/%s/resume' % review)).get('status'))

    json.dump({'personal': personal, 'review': review, 'welcome': welcome, 'due_utc': due.astimezone(ZoneInfo('UTC')).isoformat()}, open(STATE_FILE, 'w'))


def later():
    state = json.load(open(STATE_FILE))
    due = datetime.datetime.fromisoformat(state['due_utc'])
    wait = (due + datetime.timedelta(seconds=45) - datetime.datetime.now(datetime.timezone.utc)).total_seconds()
    if wait > 0:
        print('     waiting %d s for the reminder\'s minute and the clock\'s next beat' % wait, flush=True)
        time.sleep(wait)
    check('the clock command exits cleanly', 0, tick())
    runs = read('runs', state['personal'])
    check('the reminder ran once, on its own, and succeeded', ['succeeded'], [r['status'] for r in runs])
    check('...and says why it ran', True, 'due' in (data(call('a_emp1', 'GET', '/runs')) .get('rows') or [{}])[0].get('why', ''))
    check('the person holds the notice', ['E2E reminder'], [n['subject'] for n in read('notices', UID['a_emp1']) if n['subject'] == 'E2E reminder'])
    sched = read('schedule', state['personal'])
    check('a once-only schedule is finished and off the due list', (0, None), (int(sched['active']), sched['next_fire_at']))
    check('the head archives the review', 200, call('a_head', 'DELETE', '/%s' % state['review'])[0])
    check('an archived workflow is gone from view', 404, call('a_head', 'GET', '/%s' % state['review'])[0])


if PHASE in ('all', 'build'):
    build()
if PHASE in ('all', 'later'):
    later()

failed = [r for r in results if not r['pass']]
print('\n%d checks, %d passed, %d FAILED' % (len(results), len(results) - len(failed), len(failed)))
json.dump({'phase': PHASE, 'at': datetime.datetime.now().isoformat(), 'checks': results}, open(os.path.join(HERE, 'e2e_results_%s_%s.json' % (PHASE, datetime.date.today().strftime('%Y%m%d'))), 'w'), indent=2, default=str)
sys.exit(1 if failed else 0)
