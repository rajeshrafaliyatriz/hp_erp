"""End-to-end pass of the Talent step "Start onboarding for the new hire" (Stage B, step S2) through the REAL stack: a real HTTP server (php artisan serve on 8010), real tokens, the
real dev MariaDB, the real clock command in its own process, and the OLDER reactor `onboarding_launcher` dispatched for one sentinel event at a time. Two sentinel organisations
(99201, 99202) from sentinel_seed.php.

    python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_onboarding_step.py <session-file.json>

What it proves, one check per line (exit code 1 when any check failed):
  - the registry offers the step (module talent, a step that changes shared records, nothing to fill in), the shipped template, and keeps the hire's internal facts out of the
    builder's list of facts; a condition on an internal fact and a department-scope workflow using the step are both refused in plain words
  - a workflow made from the template starts exactly ONE journey (seven steps, fifteen tasks, the offer's manager, the accepted employee, the department, nobody's name on it) when a
    person is hired through an accepted offer, and the run says so; the same hire twice makes nothing new
  - the OLD reactor after the step, and the step after the OLD reactor, each find the journey and make nothing: exactly one journey per offer, on the real MariaDB
  - a person added directly (no offer) is a result, not a failure, on both paths; another organisation's offer is never used, on both paths
  - another organisation cannot see the runs
Only the sentinel organisations are touched; e2e_onboarding_db.php clean and then sentinel_cleanup.php remove everything this creates.
"""
import json
import os
import subprocess
import sys
import urllib.error
import urllib.request

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
HERE = os.path.dirname(os.path.abspath(__file__))
PHP = r'C:\xampp\php\php.exe'
BASE = 'http://127.0.0.1:8010/api/platform/automations'

session = json.load(open(sys.argv[1], encoding='utf-8'))
sentinels = json.load(open(os.path.join(HERE, 'sentinel_manifest.json'), encoding='utf-8'))
results = []


def call(who, method, path='', body=None):
    request = urllib.request.Request(BASE + path, method=method, data=None if body is None else json.dumps(body).encode(), headers={'Accept': 'application/json', 'Content-Type': 'application/json'})
    if who:
        request.add_header('Authorization', 'Bearer ' + session[who]['token'])
    try:
        with urllib.request.urlopen(request, timeout=90) as response:
            return response.status, json.loads(response.read().decode() or '{}')
    except urllib.error.HTTPError as e:
        raw = e.read().decode()
        try:
            return e.code, json.loads(raw)
        except ValueError:
            return e.code, {'raw': raw[:200]}


def data(response):
    return response[1].get('data') or {}


def check(name, expected, actual):
    ok = expected == actual
    results.append({'check': name, 'expected': expected, 'actual': actual, 'pass': ok})
    print('%-4s %-110s expected=%r actual=%r' % ('PASS' if ok else 'FAIL', name, expected, actual), flush=True)
    return ok


def php(*args):
    done = subprocess.run([PHP, *args], cwd=ROOT, capture_output=True, text=True, timeout=300)
    return done.returncode, done.stdout, done.stderr


def dbh(*args):
    code, out, err = php(os.path.join(HERE, 'e2e_onboarding_db.php'), *[str(a) for a in args])
    if code != 0:
        print('     db helper failed (%s): %s' % (' '.join(str(a) for a in args), (err or out).strip()[:240]), flush=True)
        return None
    return json.loads(out.strip().splitlines()[-1])


def tick():
    code, out, err = php('artisan', 'automations:tick', '--tenant=99201')
    print('     tick exit=%s %s' % (code, (out or err).strip()[:150]), flush=True)
    return code


def state():
    return dbh('state')


def journeys_of(offer):
    return [j for j in (state() or {}).get('journeys', []) if j['offer'] == offer]


def run_detail(run_id):
    return data(call('a_admin', 'GET', '/runs/%s' % run_id))


def step_of(run, key='start_onboarding'):
    return next((s for s in run.get('steps', []) if s['key'] == key), {})


def main():
    template_def = None

    # ── what the registry says ──────────────────────────────────────────────────────────────────────────────────────────────────────
    status, registry = call('a_admin', 'GET', '/registry')
    reg = data((status, registry))
    check('the registry answers', 200, status)
    action = next((a for a in reg.get('actions', []) if a['key'] == 'talent.start_onboarding'), None)
    check('the step is offered: module talent, changes shared records, nothing to fill in, in plain words', ('talent', 'records', [], 'Start onboarding for the new hire'),
          None if action is None else (action['module'], action['affects'], action['params'], action['label']))
    hire = next((t for t in reg.get('triggers', []) if t['type'] == 'employee.hired'), {})
    check('the builder is offered only the e-mail address of a hire as a fact: the offer and the department stay internal', ['email'], [f['key'] for f in hire.get('fields', [])])
    template = next((t for t in reg.get('templates', []) if t['key'] == 'talent.start_onboarding'), None)
    check('the shipped template is offered', 'Start onboarding when someone is hired', None if template is None else template['title'])
    template_def = (template or {}).get('definition')
    if template_def is None:
        print('STOP: the template is not in the registry', flush=True)
        return

    # ── what the validator refuses, in words ────────────────────────────────────────────────────────────────────────────────────────
    preview = call('a_admin', 'POST', '/preview', {'scope_type': 'tenant', 'module': 'talent', 'definition': template_def})
    check('preview of the template for the whole organisation has no problems', {}, data(preview).get('problems'))
    check('and says what it does in words', True, 'start onboarding for the new hire' in json.dumps(preview[1]).lower())
    department = sentinels['departments']['WF Dept A1']
    narrow = call('a_admin', 'POST', '/preview', {'scope_type': 'department', 'scope_ref': department, 'module': 'talent', 'definition': template_def})
    check('a department workflow may not use it (it changes shared records)', True, 'steps.0.type' in (data(narrow).get('problems') or {}))
    with_condition = json.loads(json.dumps(template_def))
    with_condition['conditions'] = [{'field': 'offer_id', 'op': '>', 'value': 0}]
    refused = call('a_admin', 'POST', '/preview', {'scope_type': 'tenant', 'module': 'talent', 'definition': with_condition})
    check('nobody can write a condition on the offer number (an internal fact)', 'Choose one of the facts this workflow knows about.', (data(refused).get('problems') or {}).get('conditions.0.field'))

    # ── make the workflow from the template and switch it on ─────────────────────────────────────────────────────────────────────────
    created = call('a_admin', 'POST', '', {'name': 'E2E start onboarding', 'scope_type': 'tenant', 'module': 'talent', 'definition': template_def})
    wf = data(created).get('id')
    check('the workflow is saved', 201, created[0])
    check('and switched on', 200, call('a_admin', 'POST', '/%s/activate' % wf)[0])
    seeded = dbh('seed')
    check('fixtures: one posting, three applications, three accepted offers, three acceptances (A1 and A2 in A, B1 in B)', {'postings': 2, 'applications': 3, 'offers': 3, 'acceptances': 3}, (seeded or {}).get('seeded'))
    manifest = json.load(open(os.path.join(HERE, 'e2e_onboarding_manifest.json'), encoding='utf-8'))
    a1, a2, b1 = (manifest['offers'][k] for k in ('A1', 'A2', 'B1'))

    # ── one hire through an offer ───────────────────────────────────────────────────────────────────────────────────────────────────
    e1 = dbh('hire', 99201, 'a_emp2', 'A1', department)
    tick()
    runs = dbh('runs', wf)
    check('the hire started one run and it succeeded', [(e1['event_id'], 'succeeded')], [(r['event_id'], r['status']) for r in runs])
    run1 = run_detail(runs[0]['id'])
    check('the run says a journey was started', 'Onboarding was started for the new hire.', step_of(run1).get('result'))
    js = journeys_of(a1['offer'])
    check('exactly one journey for the offer, in organisation A', 1, len(js))
    j = js[0] if js else {}
    check('it carries the department of the hire, the offer\'s manager and the accepted employee, and nobody\'s name as its maker', (department, a1['manager'], a1['employee'], None, 'A'),
          (j.get('department'), j.get('manager'), j.get('employee'), j.get('created_by'), 'A' if j.get('tenant') == 99201 else '?'))
    check('with its seven steps and fifteen template tasks', (7, 15), (j.get('stages'), j.get('tasks')))
    check('and a journey_started event was recorded once', 1, (state() or {}).get('started_events'))

    # ── the same hire again ─────────────────────────────────────────────────────────────────────────────────────────────────────────
    e2 = dbh('hire', 99201, 'a_emp2', 'A1', department)
    tick()
    runs = dbh('runs', wf)
    check('a second hire event for the same offer is a second run, and succeeded', [(e1['event_id'], 'succeeded'), (e2['event_id'], 'succeeded')], [(r['event_id'], r['status']) for r in runs])
    check('it says nothing new was made', 'Onboarding had already been started for this hire, so nothing new was made.', step_of(run_detail(runs[1]['id'])).get('result'))
    check('still one journey for the offer', 1, len(journeys_of(a1['offer'])))

    # ── the OLD reactor after the step ──────────────────────────────────────────────────────────────────────────────────────────────
    reactor = dbh('reactor', e1['event_id'])
    check('the older reactor, dispatched for the same hire, finds the journey and says so in its own ledger', ('done', 'journey already existed (already_exists)'),
          (reactor['ledger']['status'], reactor['ledger']['last_error']) if reactor and reactor.get('ledger') else None)
    check('and made nothing: still one journey, with its seven steps and fifteen tasks', [(1, 7, 15)], [(len(journeys_of(a1['offer'])), j['stages'], j['tasks']) for j in journeys_of(a1['offer'])[:1]])

    # ── the OLD reactor BEFORE the step ─────────────────────────────────────────────────────────────────────────────────────────────
    e3 = dbh('hire', 99201, 'a_emp3', 'A2', department)
    reactor3 = dbh('reactor', e3['event_id'])
    check('the older reactor, first, makes the journey of the second offer and its ledger is done with no note', ('done', None),
          (reactor3['ledger']['status'], reactor3['ledger']['last_error']) if reactor3 and reactor3.get('ledger') else None)
    tick()
    runs = dbh('runs', wf)
    run3 = next((r for r in runs if r['event_id'] == e3['event_id']), None)
    check('then the step, for that same hire, finds the journey and makes nothing', 'Onboarding had already been started for this hire, so nothing new was made.',
          step_of(run_detail(run3['id'])).get('result') if run3 else None)
    check('exactly one journey for the second offer (made by the reactor, found by the step)', 1, len(journeys_of(a2['offer'])))

    # ── a person added directly: no offer ───────────────────────────────────────────────────────────────────────────────────────────
    e4 = dbh('hire', 99201, 'a_plain', 'none')
    tick()
    run4 = next((r for r in dbh('runs', wf) if r['event_id'] == e4['event_id']), None)
    check('a hire with no offer: the run succeeds (a result, not a failure) and says why there is nothing to start',
          ('succeeded', 'This person was not hired through an accepted job offer (or this workflow did not start from a hire), so there is no onboarding to start.'),
          (run4['status'], step_of(run_detail(run4['id'])).get('result')) if run4 else None)
    reactor4 = dbh('reactor', e4['event_id'])
    check('and the older reactor skips it with its own reason', ('skipped', 'no offer_id on the hire (direct entry, not an offer acceptance)'),
          (reactor4['ledger']['status'], reactor4['ledger']['last_error']) if reactor4 and reactor4.get('ledger') else None)

    # ── another organisation's offer ────────────────────────────────────────────────────────────────────────────────────────────────
    e5 = dbh('hire', 99201, 'a_emp1', 'B1')
    tick()
    run5 = next((r for r in dbh('runs', wf) if r['event_id'] == e5['event_id']), None)
    check('a hire of organisation A that names organisation B\'s offer: the step does not use it',
          ('succeeded', 'The job offer for this hire was not found in this organisation, so no onboarding was started.'),
          (run5['status'], step_of(run_detail(run5['id'])).get('result')) if run5 else None)
    reactor5 = dbh('reactor', e5['event_id'])
    check('the older reactor does not use it either', ('skipped', 'offer %d not found in this tenant' % b1['offer']),
          (reactor5['ledger']['status'], reactor5['ledger']['last_error']) if reactor5 and reactor5.get('ledger') else None)
    check('nothing was made for B\'s offer in either organisation', 0, len(journeys_of(b1['offer'])))

    # ── the totals, and who may see what ────────────────────────────────────────────────────────────────────────────────────────────
    final = state() or {}
    check('in total: exactly two journeys (one per accepted offer that was hired), both in organisation A, 7 steps and 15 tasks each', [(99201, 7, 15), (99201, 7, 15)],
          [(x['tenant'], x['stages'], x['tasks']) for x in final.get('journeys', [])])
    b_runs = data(call('b_admin', 'GET', '/runs'))
    check('another organisation\'s administrator sees none of these runs', 0, len(b_runs.get('rows', b_runs.get('items', []))))
    check('and cannot open one: "not found"', 404, call('b_admin', 'GET', '/runs/%s' % runs[0]['id'])[0])

    print('\n%d checks, %d failed' % (len(results), sum(1 for r in results if not r['pass'])), flush=True)
    with open(os.path.join(HERE, 'e2e_onboarding_step_results.json'), 'w', encoding='utf-8') as f:
        json.dump(results, f, indent=1, default=str)


if __name__ == '__main__':
    main()
    sys.exit(1 if any(not r['pass'] for r in results) else 0)
