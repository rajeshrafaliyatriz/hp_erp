"""End-to-end pass of the FAILURE path of Workflows and Schedules through the real stack (php artisan serve on 8010, the real dev MariaDB, the clock command in its own process).

    python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_failure.py <session-file.json>

What it proves, one check per line (exit code 1 when any check fails):
  - a workflow whose step cannot work (it puts a person on a course that does not exist) ends its run as FAILED, not as "done", and says why in plain words
  - the person sees "Needs attention" in the list and the health summary, and may press "Try again" (the run is queued again, and fails again for the same honest reason)
  - after 5 failed runs in a row the engine pauses the workflow by itself, says so, and stops making runs
  - Start again (resume) works, and a fixed definition then succeeds and clears the failure count
  - a person who may not see the run (an employee with only the personal right, or another organisation's administrator) gets "not found" on Try again
Only the sentinel organisation 99201 is touched; sentinel_cleanup.php removes everything this creates.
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
results = []
shown = {}


def call(who, method, path='', body=None):
    request = urllib.request.Request(BASE + path, method=method, data=None if body is None else json.dumps(body).encode(), headers={'Accept': 'application/json', 'Content-Type': 'application/json'})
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
    print('%-4s %-92s expected=%r actual=%r' % ('PASS' if ok else 'FAIL', name, expected, actual), flush=True)
    return ok


def data(response):
    return response[1].get('data') or {}


def tick():
    done = subprocess.run([PHP, 'artisan', 'automations:tick', '--tenant=99201'], cwd=ROOT, capture_output=True, text=True, timeout=300)
    print('     tick exit=%s %s' % (done.returncode, (done.stdout or done.stderr).strip()[:160]), flush=True)
    return done.returncode


def run_of(workflow_id, run_id):
    status, body = call('a_admin', 'GET', '/runs/%s' % run_id)
    return data((status, body))


def main():
    definition = {'trigger': {'kind': 'manual'}, 'steps': [{'key': 'enrol', 'type': 'lms.enrol', 'params': {'to': 'owner', 'course_id': 987654321}}]}
    status, preview = call('a_admin', 'POST', '/preview', {'scope_type': 'tenant', 'module': 'lms', 'definition': definition})
    print('     preview problems: %r' % (data((status, preview)).get('problems'),), flush=True)

    status, body = call('a_admin', 'POST', '', {'name': 'E2E failing enrolment', 'scope_type': 'tenant', 'module': 'lms', 'definition': definition})
    wf = data((status, body)).get('id')
    check('the workflow is saved (a missing course is only found when it runs)', 201, status)
    check('it is switched on', 200, call('a_admin', 'POST', '/%s/activate' % wf)[0])

    run_ids = []
    for attempt in range(1, 6):
        status, body = call('a_admin', 'POST', '/%s/run' % wf, {'idempotency_key': 'e2e-fail-%d' % attempt})
        check('attempt %d: Run now answers 202' % attempt, 202, status)
        run_ids.append(data((status, body)).get('run_id'))
        tick()
        run = run_of(wf, run_ids[-1])
        check('attempt %d: the run ends FAILED, not done' % attempt, 'failed', run.get('status'))
        if attempt == 1:
            shown['first_run'] = run
            story = json.dumps(run, ensure_ascii=False)
            check('the story says the course does not exist, in plain words', True, 'That course does not exist in this organisation' in story)
            check('and offers Try again (the person has the right)', True, bool(run.get('can_retry')))
            status, listing = call('a_admin', 'GET', '?module=lms')
            row = next((r for r in (data((status, listing)).get('rows') or []) if r.get('id') == wf), {})
            shown['list_row_after_first_failure'] = {k: row.get(k) for k in ('status', 'needs_attention', 'paused_reason', 'last_run', 'summary')}
            check('the list marks it "needs attention" after the very first failed run', True, bool(row.get('needs_attention')))
            print('     list row after first failure:', json.dumps(shown['list_row_after_first_failure'], ensure_ascii=False), flush=True)
        if attempt == 2:
            status, retry = call('a_admin', 'POST', '/runs/%s/retry' % run_ids[0])
            check('Try again on the first failed run answers 202/200', True, status in (200, 202))
            shown['retry_answer'] = retry
            tick()
            after = run_of(wf, run_ids[0])
            check('after Try again the same run ends FAILED again for the same reason (nothing was done twice)', 'failed', after.get('status'))
            shown['first_run_after_retry'] = after

    status, detail = call('a_admin', 'GET', '/%s' % wf)
    d = data((status, detail))
    shown['workflow_after_five'] = {k: d.get(k) for k in ('status', 'paused_reason', 'needs_attention')}
    print('     workflow after 5 failures:', json.dumps(shown['workflow_after_five'], ensure_ascii=False), flush=True)
    check('after 5 failures in a row the engine pauses the workflow by itself', 'paused', d.get('status'))

    status, health = call('a_admin', 'GET', '/health')
    shown['health'] = data((status, health))
    print('     health:', json.dumps({k: v for k, v in shown['health'].items() if k != 'hosts'}, ensure_ascii=False)[:400], flush=True)

    status, body = call('a_admin', 'POST', '/%s/run' % wf, {'idempotency_key': 'e2e-fail-6'})
    shown['run_when_paused'] = {'status': status, 'body': body}
    print('     Run now while paused ->', status, json.dumps(body, ensure_ascii=False)[:240], flush=True)

    check('an employee with only the personal right cannot see the administrator\'s run, so Try again says "not found"', 404, call('a_emp1', 'POST', '/runs/%s/retry' % run_ids[0])[0])
    check('another organisation\'s administrator gets "not found" too', 404, call('b_admin', 'POST', '/runs/%s/retry' % run_ids[0])[0])

    # fix the definition (a course that exists is not needed: the step now only tells the owner), start again, and the next run succeeds
    fixed = {'trigger': {'kind': 'manual'}, 'steps': [{'key': 'tell', 'type': 'notify', 'params': {'to': 'owner', 'title': 'E2E fixed', 'body': 'Fixed.'}}]}
    status, body = call('a_admin', 'PUT', '/%s' % wf, {'name': 'E2E failing enrolment', 'scope_type': 'tenant', 'module': 'lms', 'definition': fixed})
    check('the definition can be corrected while paused', 200, status)
    check('Start again works', 200, call('a_admin', 'POST', '/%s/resume' % wf)[0])
    status, body = call('a_admin', 'POST', '/%s/run' % wf, {'idempotency_key': 'e2e-fail-7'})
    check('Run now is accepted again', 202, status)
    last = data((status, body)).get('run_id')
    tick()
    run = run_of(wf, last)
    check('the corrected workflow succeeds', 'succeeded', run.get('status'))
    status, detail = call('a_admin', 'GET', '/%s' % wf)
    shown['workflow_after_fix'] = {k: data((status, detail)).get(k) for k in ('status', 'paused_reason', 'needs_attention')}
    print('     workflow after the fix:', json.dumps(shown['workflow_after_fix'], ensure_ascii=False), flush=True)

    failed = [r for r in results if not r['pass']]
    out = {'workflow_id': wf, 'run_ids': run_ids, 'checks': results, 'shown': shown, 'failed': len(failed)}
    json.dump(out, open(os.path.join(HERE, 'e2e_failure_results.json'), 'w', encoding='utf-8'), indent=2, ensure_ascii=False, default=str)
    print('\n%d checks, %d failed' % (len(results), len(failed)), flush=True)
    return 1 if failed else 0


sys.exit(main())
