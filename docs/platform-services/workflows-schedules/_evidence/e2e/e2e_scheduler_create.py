"""Creates ONE controlled workflow for the scheduler proof (e2e_scheduler_loop.php): a personal once-only reminder for the sentinel employee a_emp1 that is due a few
minutes from now, in the organisation's zone. Prints the workflow id and the exact minute it is due, and saves both beside this file.

    python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_scheduler_create.py <session-file.json> <minutes-ahead>
"""
import datetime, json, os, sys, urllib.request, urllib.error
from zoneinfo import ZoneInfo

HERE = os.path.dirname(os.path.abspath(__file__))
session = json.load(open(sys.argv[1], encoding='utf-8'))
ahead = int(sys.argv[2])
ZONE = 'Asia/Kolkata'
due = (datetime.datetime.now(ZoneInfo(ZONE)) + datetime.timedelta(minutes=ahead)).replace(second=0, microsecond=0)


def call(method, path, body=None):
    req = urllib.request.Request('http://127.0.0.1:8010/api/platform/automations' + path, method=method, data=None if body is None else json.dumps(body).encode(),
                                 headers={'Accept': 'application/json', 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + session['a_emp1']['token']})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return r.status, json.loads(r.read().decode() or '{}')
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read().decode() or '{}')


definition = {'trigger': {'kind': 'schedule', 'rule': {'freq': 'once', 'time': due.strftime('%H:%M'), 'tz': ZONE, 'start': due.strftime('%Y-%m-%d')}},
              'steps': [{'key': 'tell', 'type': 'notify', 'params': {'to': 'owner', 'title': 'Scheduler proof reminder', 'body': 'Fired by the scheduler loop, no browser, no web server.'}}]}
status, body = call('POST', '', {'name': 'Scheduler proof reminder', 'scope_type': 'personal', 'definition': definition})
wf = (body.get('data') or {}).get('id')
print('create', status, wf)
print('activate', call('POST', '/%s/activate' % wf)[0])
status, detail = call('GET', '/%s' % wf)
nxt = ((detail.get('data') or {}).get('schedule') or {}).get('next_fire_at')
print('next_fire_at', nxt)
json.dump({'workflow_id': wf, 'due_local': due.isoformat(), 'next_fire_at_utc': nxt}, open(os.path.join(HERE, 'e2e_scheduler_state.json'), 'w'), indent=2)
