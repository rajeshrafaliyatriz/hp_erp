"""End-to-end pass of the APPROVAL STEP and the inbox (Stage B, S1) through the real stack: a real HTTP server (php artisan serve on 8010), real tokens, the real dev MariaDB, the real
clock command in its own process, and the OLD engine's own sweep (`approvals:escalate`) for the reminder. Two sentinel organisations (99201, 99202) from sentinel_seed.php.

    python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_approval.py <session-file.json>

What it proves, one check per line (exit code 1 when any check failed):
  - a workflow that asks an HR manager sleeps (it is NOT done), the person asked is told in the app, and the rest of the workflow does not run
  - the inbox lists the question to the HR manager and to an administrator, to nobody else; no door means 403; another organisation sees nothing and gets "not found"
  - the old sweep stamps the reminder on the late question, the workflow sends ONE reminder notice and the inbox says it was reminded
  - a rejection without the reason that was asked for is refused (422); an approval wakes the run, which finishes, and the step after it runs once
  - a rejection ends the workflow there as "done", sends nothing after it, and does not pause the workflow
  - cancelling a waiting run withdraws its question
Only the sentinel organisations are touched; sentinel_cleanup.php removes everything this creates.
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
    print('%-4s %-100s expected=%r actual=%r' % ('PASS' if ok else 'FAIL', name, expected, actual), flush=True)
    return ok


def data(response):
    return response[1].get('data') or {}


def php(*args):
    done = subprocess.run([PHP, *args], cwd=ROOT, capture_output=True, text=True, timeout=300)
    return done.returncode, done.stdout, done.stderr


def db(*args):
    code, out, err = php(os.path.join(HERE, 'e2e_approval_db.php'), *[str(a) for a in args])
    if code != 0:
        print('     db helper failed:', (err or out).strip()[:200], flush=True)
    return out.strip()


def tick():
    code, out, err = php('artisan', 'automations:tick', '--tenant=99201')
    print('     tick exit=%s %s' % (code, (out or err).strip()[:170]), flush=True)
    return code


def rows():
    return json.loads(db('rows') or '[]')


def notices(user, kind):
    return json.loads(db('notices', user, kind) or '[]')


def run_of(run_id):
    return data(call('a_admin', 'GET', '/runs/%s' % run_id))


def main():
    definition = {'trigger': {'kind': 'manual'}, 'steps': [
        {'key': 'ask', 'type': 'approval', 'params': {'to': 'role:hr_manager', 'title': 'Approve the purchase', 'body': 'Please decide on the request of {{owner_name}}.', 'remind_after_hours': 1, 'require_comment': True}},
        {'key': 'tell', 'type': 'notify', 'params': {'to': 'owner', 'title': 'The purchase was decided', 'body': 'It was approved.'}},
    ]}
    status, preview = call('a_admin', 'POST', '/preview', {'scope_type': 'tenant', 'module': 'platform', 'definition': definition})
    check('preview of a workflow with an approval step has no problems', {}, data((status, preview)).get('problems'))
    check('preview says it in words', True, 'ask an HR manager to approve' in json.dumps(preview))

    status, body = call('a_admin', 'POST', '', {'name': 'E2E purchase approval', 'scope_type': 'tenant', 'module': 'platform', 'definition': definition})
    wf = data((status, body)).get('id')
    check('the workflow is saved', 201, status)
    check('it is switched on', 200, call('a_admin', 'POST', '/%s/activate' % wf)[0])

    # ── asking ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    status, started = call('a_admin', 'POST', '/%s/run' % wf, {'idempotency_key': 'e2e-approval-1'})
    run1 = data((status, started)).get('run_id')
    check('Run now answers 202', 202, status)
    tick()
    run = run_of(run1)
    check('the run is WAITING, not done', 'waiting', run.get('status'))
    check('its story says who it waits for, in words', 'Waiting for an HR manager to decide.', next((s['result'] for s in run.get('steps', []) if s['key'] == 'ask'), None))
    check('and what happens next, without a clock time', 'It is waiting for a decision. It carries on as soon as someone answers.', run.get('next'))
    check('the step after the question has not run', 'pending', next((s['status'] for s in run.get('steps', []) if s['key'] == 'tell'), None))
    asked = rows()
    check('exactly one question was opened, filed as an automation step', [('automation.approval', 'automation_step', 'pending', 'hr_manager')], [(r['flow_key'], r['subject_type'], r['status'], r['approver_role']) for r in asked])
    question = asked[0]['id'] if asked else None
    told = notices('a_hr', 'automation.approval_requested')
    check('the HR manager was told in the app, once, with the link to the inbox', [('Waiting for your decision: Approve the purchase', '/platform-services/my-approvals')], [(n['subject'], n['action_url']) for n in told])

    # ── the door and the lock ─────────────────────────────────────────────────────────────────────────────────────────────────────
    check('an HR manager without the right to open My approvals gets 403', 403, call('a_hr', 'GET', '/inbox')[0])
    print('     ', db('grant_door', 'a_hr', 'a_head'), flush=True)
    status, inbox = call('a_hr', 'GET', '/inbox')
    items = data((status, inbox)).get('items', [])
    check('with the door open, the HR manager sees the question', (200, ['Approve the purchase']), (status, [i['title'] for i in items]))
    check('and its details have the {{word}} filled in', True, bool(items) and 'Please decide on the request of' in items[0]['body'] and '{{' not in items[0]['body'])
    check('a department head with the door open but not asked sees nothing', (200, 0), (lambda r: (r[0], data(r).get('total')))(call('a_head', 'GET', '/inbox')))
    check('an administrator sees every question of the organisation', 1, data(call('a_admin', 'GET', '/inbox')).get('total'))
    check('an employee without the door gets 403', 403, call('a_emp1', 'GET', '/inbox')[0])
    check('another organisation\'s administrator sees none of it', 0, data(call('b_admin', 'GET', '/inbox')).get('total'))
    check('and cannot answer it: "not found"', 404, call('b_admin', 'POST', '/approvals/%s/decide' % question, {'decision': 'approved'})[0])
    check('a person who is not asked cannot answer it: "not found"', 404, call('a_head', 'POST', '/approvals/%s/decide' % question, {'decision': 'approved'})[0])

    # ── the reminder, by the OLD engine's own sweep ─────────────────────────────────────────────────────────────────────────────────
    check('before the old sweep runs, nobody else\'s question is in the table (it sweeps every organisation)', '0', db('foreign_pending'))
    if db('foreign_pending') != '0':
        print('STOP: the old sweep acts on every organisation and there are questions that are not ours in the table: it is not run.', flush=True)
        return 2
    db('age', question, 2)
    code, out, err = php('artisan', 'approvals:escalate', '--dry-run')
    print('     approvals:escalate --dry-run exit=%s %s' % (code, (out or err).strip()[:200].replace('\n', ' | ')), flush=True)
    check('a dry run of the old sweep changes nothing', None, rows()[0]['reminded_at'])
    code, out, err = php('artisan', 'approvals:escalate')
    print('     approvals:escalate exit=%s %s' % (code, (out or err).strip()[:200].replace('\n', ' | ')), flush=True)
    check('the real old sweep stamped the reminder on the late question', True, rows()[0]['reminded_at'] is not None)
    db('wake', run1)
    tick()
    check('the workflow looked again, still waits, and sent ONE reminder notice', ('waiting', 1), (run_of(run1).get('status'), len(notices('a_hr', 'automation.approval_reminder'))))
    db('wake', run1)
    tick()
    check('looking again does not send it a second time', 1, len(notices('a_hr', 'automation.approval_reminder')))
    check('the inbox says the person was reminded', True, data(call('a_hr', 'GET', '/inbox'))['items'][0]['reminded'])

    # ── answering ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    status, body = call('a_hr', 'POST', '/approvals/%s/decide' % question, {'decision': 'rejected'})
    check('a rejection without the reason that was asked for is refused', (422, 'Say why, so the person who started this knows.'), (status, (body.get('errors') or {}).get('comment')))
    check('a made-up answer is refused', 422, call('a_hr', 'POST', '/approvals/%s/decide' % question, {'decision': 'maybe'})[0])
    status, body = call('a_hr', 'POST', '/approvals/%s/decide' % question, {'decision': 'approved', 'comment': 'Fine, go ahead.'})
    check('an approval is recorded', (200, 'Approved. The workflow carries on.'), (status, data((status, body)).get('message')))
    check('a second answer is a conflict', 409, call('a_hr', 'POST', '/approvals/%s/decide' % question, {'decision': 'rejected', 'comment': 'No.'})[0])
    tick()
    run = run_of(run1)
    check('the workflow carried on and finished', 'succeeded', run.get('status'))
    check('the step says who approved and why', 'Approved by AdminA WFTest: "Fine, go ahead."'.replace('AdminA WFTest', rows()[0]['approver_name'] or '?'), next((s['result'] for s in run.get('steps', []) if s['key'] == 'ask'), None))
    check('the step after it ran, exactly once', 1, len(notices('a_admin', 'automation.notice')))
    check('the inbox is empty again', 0, data(call('a_hr', 'GET', '/inbox')).get('total'))

    # ── a rejection ────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    status, started = call('a_admin', 'POST', '/%s/run' % wf, {'idempotency_key': 'e2e-approval-2'})
    run2 = data((status, started)).get('run_id')
    tick()
    second = [r for r in rows() if r['status'] == 'pending']
    check('a second run opens a second question', 1, len(second))
    status, body = call('a_hr', 'POST', '/approvals/%s/decide' % second[0]['id'], {'decision': 'rejected', 'comment': 'Not this quarter.'})
    check('the rejection is recorded', 200, status)
    tick()
    run = run_of(run2)
    check('a rejection ends the workflow there, as done (an answer, not an error)', 'succeeded', run.get('status'))
    check('and says who said no and why', 'Rejected by' in (run.get('summary') or '') and 'Not this quarter.' in (run.get('summary') or ''), True)
    check('nothing after the rejected question ran', 1, len(notices('a_admin', 'automation.notice')))
    check('the workflow is still switched on: a "no" is not a failure', 'active', data(call('a_admin', 'GET', '/%s' % wf)).get('status'))

    # ── cancelling ────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    status, started = call('a_admin', 'POST', '/%s/run' % wf, {'idempotency_key': 'e2e-approval-3'})
    run3 = data((status, started)).get('run_id')
    tick()
    check('a third run waits', 'waiting', run_of(run3).get('status'))
    check('cancelling it works', 200, call('a_admin', 'POST', '/runs/%s/cancel' % run3)[0])
    open_rows = [r for r in rows() if r['status'] in ('pending', 'waiting')]
    check('its question was withdrawn', [], [(r['id'], r['status']) for r in open_rows])
    check('and it is gone from the inbox', 0, data(call('a_hr', 'GET', '/inbox')).get('total'))

    failed = [r for r in results if not r['pass']]
    json.dump({'workflow_id': wf, 'runs': [run1, run2, run3], 'checks': results, 'failed': len(failed)}, open(os.path.join(HERE, 'e2e_approval_results.json'), 'w', encoding='utf-8'), indent=2, ensure_ascii=False, default=str)
    print('\n%d checks, %d failed' % (len(results), len(failed)), flush=True)
    return 1 if failed else 0


sys.exit(main())
