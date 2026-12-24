"""Encashment races on one real MariaDB with two real PHP processes (Master Setup proof, 22 Dec 2026). Run after Org C has the policy on with cashing in allowed (keep 5, most 10).

  7. Two approvals of ONE request at the same instant            -> exactly one takes effect: one ledger row, one pay amount (not twice)
  8. Two requests of one person approved at the same instant      -> both take effect and the pay row is the SUM of both (no lost update)

    python ms_concurrency_encash.py [ravi|karan]      (default ravi; one person is used up per run: once per person per seeding)
"""
import os
import subprocess
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ms_concurrency as mc  # noqa: E402
from ms_api import call, ms, short  # noqa: E402

PHP_DIR = os.path.dirname(os.path.abspath(__file__))
PERSON = sys.argv[1] if len(sys.argv) > 1 else 'ravi'
BASIC = {'ravi': 31200, 'karan': 39000, 'priya': 52000}[PERSON]


def worth(days):
    return (BASIC * days * 100 + 31 * 50) // 3100   # BASIC over the 31 days of December, rounded half up (LeaveEncashment::amount)


def post(who, path, body, base):
    return call(who, 'POST', '/api/leave/encashments' + path, body, base=base)


def rows(who):
    s, r = call(who, 'GET', '/api/leave/encashments?per_page=50')
    return r.get('data', []) if isinstance(r, dict) else []


def db_check():
    out = subprocess.run(['php', os.path.join(PHP_DIR, 'ms_encash_check.php'), 'C', PERSON, 'Dec', '2026', '2026', '26'], capture_output=True, cwd=PHP_DIR).stdout.decode('utf-8', 'replace')
    return out


def main():
    proc = mc.start_second_server()
    try:
        s, d = ms('c_admin', 'GET', '/areas/leave.policy')
        cas = {t['name']: t['id'] for t in d['data']['pickers']['leave_types']}['Casual Leave']

        # 7. one request, two approvals
        s, r = post('c_' + PERSON, '', {'leave_type_id': cas, 'days': 3, 'reason': 'race one'}, mc.FIRST)
        mc.check(f'7. set-up: {PERSON} asked to cash in 3 days', s == 201, short(r, 160))
        rid = (r.get('data') or {}).get('id')
        a, b = mc.race(lambda base: post('c_admin', f'/{rid}/decision', {'status': 'approved', 'comment': 'race'}, base), lambda base: post('c_admin', f'/{rid}/decision', {'status': 'approved', 'comment': 'race'}, base))
        mc.check('7. two approvals of one request at once: exactly one takes effect', sum(x[0] == 200 for x in (a, b)) == 1, f'{a[0]} {short(a[1], 140)} | {b[0]} {short(b[1], 140)}')
        out = db_check()
        ledger = out.count('"kind":"encash"') and out.split('ledger encash rows:')[1].split('\n')[0]
        print('     ' + ledger.strip()[:200])
        mc.check('7. and exactly one ledger row was written', ledger.count('enc-') == 1, ledger[:200])
        mc.check(f'7. and the pay row is {worth(3):,}, not {2 * worth(3):,}', f'"deduction_amount":{worth(3)}' in out.split('pay rows:')[1].split('\n')[0], out.split('pay rows:')[1].split('\n')[0][:200])

        # 8. two requests, approved together
        s1, r1 = post('c_' + PERSON, '', {'leave_type_id': cas, 'days': 4, 'reason': 'race two a'}, mc.FIRST)
        s2, r2 = post('c_' + PERSON, '', {'leave_type_id': cas, 'days': 2, 'reason': 'race two b'}, mc.FIRST)
        mc.check('8. set-up: two more requests (4 and 2 days)', s1 == 201 and s2 == 201, f'{s1} {short(r1, 120)} | {s2} {short(r2, 120)}')
        id1, id2 = (r1.get('data') or {}).get('id'), (r2.get('data') or {}).get('id')
        a, b = mc.race(lambda base: post('c_admin', f'/{id1}/decision', {'status': 'approved', 'comment': 'race'}, base), lambda base: post('c_admin', f'/{id2}/decision', {'status': 'approved', 'comment': 'race'}, base))
        mc.check('8. both approvals answered 200', a[0] == 200 and b[0] == 200, f'{a[0]} {short(a[1], 140)} | {b[0]} {short(b[1], 140)}')
        out = db_check()
        ledger = out.split('ledger encash rows:')[1].split('\n')[0]
        pay = out.split('pay rows:')[1].split('\n')[0]
        print('     ledger:', ledger.strip()[:260])
        print('     pay rows:', pay.strip()[:200])
        total = worth(3) + worth(4) + worth(2)   # each request rounded on its own: the pay row is the SUM of the requests
        mc.check(f'8. three ledger rows, and the pay row is the sum of all three requests ({total:,})', ledger.count('enc-') == 3 and f'"deduction_amount":{total}' in pay, f'{ledger[:160]} | {pay[:160]}')
    finally:
        proc.terminate()
        try:
            proc.wait(timeout=10)
        except Exception:
            proc.kill()
    print('ALL PASSED' if mc.failures == 0 else f'{mc.failures} FAILED')
    return 0 if mc.failures == 0 else 1


if __name__ == '__main__':
    sys.exit(main())
