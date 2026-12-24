"""Two real PHP processes, one real MariaDB: does a race give exactly one correct result?  (Master Setup proof, 21 Dec 2026)

`artisan serve` is single-threaded, so two calls to ONE server never overlap. This starts a SECOND server on 127.0.0.1:8081 (same code, same database as the one on 8080) and sends one
request to each at the same instant (a barrier releases both threads together). What it proves on the dev database (MariaDB 10.11, real row locks):

  1. two applications for the SAME days by one person           -> exactly one is accepted
  2. two applications that each fit the balance alone, together do not -> exactly one is accepted
  3. two approvals of one pending request                      -> exactly one takes effect
  4. an approval and a rejection of one pending request        -> exactly one takes effect and the final state is that one's

Organisation D (never turned on) is used: the lock, the transaction and the "only a pending request can be decided" guard are fixes for EVERYONE. The same two races for an organisation
that is turned on (the policy balance, A) are run by ms_concurrency_policy.py after the browser pass.

    python ms_concurrency.py            (stops the second server it started, whatever happens)

Nothing is printed except counts and statuses; no token, no URL query.
"""
import os
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from ms_api import call, ms, short  # noqa: E402

REPO = 'C:/Users/MILAN/Downloads/hp_erp'
SECOND = 'http://127.0.0.1:8081'
FIRST = 'http://127.0.0.1:8080'
PHP = 'C:/xampp/php/php.exe'
SERVER = REPO + '/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'

failures = 0


def check(label, ok, detail=''):
    global failures
    print(('PASS ' if ok else 'FAIL ') + label + ('' if ok else '   ' + str(detail)[:300]))
    if not ok:
        failures += 1


def start_second_server():
    # opcache on, like the first server: without it every request recompiles the framework (7 to 15 s on a busy machine)
    proc = subprocess.Popen([PHP, '-d', 'zend_extension=php_opcache.dll', '-d', 'opcache.enable_cli=1', '-d', 'opcache.memory_consumption=256', '-d', 'opcache.max_accelerated_files=30000', '-S', '127.0.0.1:8081', SERVER],
                            cwd=REPO + '/public', stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(60):
        try:
            urllib.request.urlopen(SECOND + '/up', timeout=5)
            break
        except urllib.error.HTTPError:
            break  # any answer at all means the server is listening
        except Exception:
            time.sleep(1)
    return proc


def race(first, second):
    """Run first() against 8080 and second() against 8081 at the same instant; return (result1, result2)."""
    barrier = threading.Barrier(2)
    out = [None, None]

    def runner(i, fn, base):
        barrier.wait()
        out[i] = fn(base)

    threads = [threading.Thread(target=runner, args=(0, first, FIRST)), threading.Thread(target=runner, args=(1, second, SECOND))]
    for t in threads:
        t.start()
    for t in threads:
        t.join()
    return out


def types():
    s, r = ms('d_admin', 'GET', '/areas/leave.policy')
    return {t['name']: t['id'] for t in r['data']['pickers']['leave_types']}


def requests_of(who):
    s, r = call(who, 'GET', '/api/leave/requests?per_page=100')
    return r.get('data', []) if isinstance(r, dict) else []


def apply(who, type_id, frm, to, base):
    return call(who, 'POST', '/api/leave/requests', {'leave_type_id': type_id, 'day_type': 'full', 'from_date': frm, 'to_date': to, 'comment': 'ms race'}, base=base)


def ok(status):
    return status in (200, 201)


def main():
    proc = start_second_server()
    try:
        s, r = call('d_admin', 'GET', '/api/leave/roles')
        check('the leave roles table is there', s == 200, short(r, 150))
        t = types()
        cas = t['Casual Leave']
        before = len(requests_of('d_priya'))

        # 1. the same days twice
        a, b = race(lambda base: apply('d_priya', cas, '2027-01-11', '2027-01-13', base), lambda base: apply('d_priya', cas, '2027-01-11', '2027-01-13', base))
        # The leave screen treats a second application for exactly the same days as a re-submission of the first one ("Leave request updated successfully", same id), so BOTH calls may
        # answer 2xx. What must hold is that no second request exists: one row, and both answers name that row (or one was refused).
        mine = [x for x in requests_of('d_priya') if str(x['from_date']).startswith('2027-01-11')]
        ids = {(x[1].get('data') or {}).get('id') for x in (a, b) if ok(x[0]) and isinstance(x[1], dict)}
        check('1. the same days applied for twice at once: one request exists, and every accepted answer names it', len(mine) == 1 and ids <= {mine[0]['id']}, f'{a[0]} {short(a[1], 100)} | {b[0]} {short(b[1], 100)} | rows {len(mine)}')

        # 2. two requests that each fit but together do not (Priya has 12 Casual days; 9 weekdays + the days she already holds)
        s, bal = call('d_priya', 'GET', '/api/leave/balances')
        left = {x['leave_type']: float(x['remaining']) for x in bal['data']['leave_types']}['Casual Leave']
        print(f'     Priya has {left} Casual days left before the second race')
        # two ranges of about seven days each: together more than what is left (12 - 3 held = 9), each alone within it
        a, b = race(lambda base: apply('d_priya', cas, '2027-02-01', '2027-02-08', base), lambda base: apply('d_priya', cas, '2027-03-01', '2027-03-08', base))
        check('2. two requests that do not both fit: exactly one accepted', sum(ok(x[0]) for x in (a, b)) == 1, f'{a[0]} {short(a[1], 140)} | {b[0]} {short(b[1], 140)}')

        # 3. two approvals of one request
        s, r = apply('d_ravi', cas, '2027-01-18', '2027-01-19', FIRST)
        check('3. set-up: Ravi applied (pending)', ok(s), short(r, 200))
        rid = (r.get('data') or {}).get('id') or r.get('id')
        a, b = race(lambda base: call('d_admin', 'POST', f'/api/leave/requests/{rid}/decision', {'status': 'approved', 'comment': 'race'}, base=base),
                    lambda base: call('d_admin', 'POST', f'/api/leave/requests/{rid}/decision', {'status': 'approved', 'comment': 'race'}, base=base))
        check('3. two approvals at once: exactly one takes effect', sum(x[0] == 200 for x in (a, b)) == 1, f'{a[0]} {short(a[1], 140)} | {b[0]} {short(b[1], 140)}')
        rows = [x for x in requests_of('d_ravi') if x['id'] == rid]
        check('3. and the request is approved once', len(rows) == 1 and rows[0]['status'] == 'approved', short(rows, 200))

        # 4. an approval and a rejection
        s, r = apply('d_meera', cas, '2027-01-25', '2027-01-26', FIRST)
        check('4. set-up: Meera applied (pending)', ok(s), short(r, 200))
        rid2 = (r.get('data') or {}).get('id') or r.get('id')
        a, b = race(lambda base: call('d_admin', 'POST', f'/api/leave/requests/{rid2}/decision', {'status': 'approved', 'comment': 'race'}, base=base),
                    lambda base: call('d_admin', 'POST', f'/api/leave/requests/{rid2}/decision', {'status': 'rejected', 'comment': 'race'}, base=base))
        winners = [x for x in (a, b) if x[0] == 200]
        check('4. an approval and a rejection at once: exactly one takes effect', len(winners) == 1, f'{a[0]} {short(a[1], 120)} | {b[0]} {short(b[1], 120)}')
        final = [x['status'] for x in requests_of('d_meera') if x['id'] == rid2]
        won = 'approved' if a[0] == 200 else 'rejected'
        check('4. and the final state is the winner\'s', final == [won], f'{final} vs {won}')
    finally:
        proc.terminate()
        try:
            proc.wait(timeout=10)
        except Exception:
            proc.kill()
    print('ALL PASSED' if failures == 0 else f'{failures} FAILED')
    return 0 if failures == 0 else 1


if __name__ == '__main__':
    sys.exit(main())
