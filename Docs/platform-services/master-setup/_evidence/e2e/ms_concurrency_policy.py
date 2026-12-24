"""The same races, for organisations whose leave policy is ON (Master Setup proof, 21 Dec 2026). Two real PHP processes (8080 and 8081), one real MariaDB, one barrier.

  5. Org B (policy: block when the days run out). Two requests that each fit alone but together overdraw are approved at the same instant
        -> exactly one takes effect, and the refusal says why (the engine counts a person's earlier-dated leave, pending or approved, when it judges a later one).
  5b. The simultaneous-apply race again on two more people (balance check under the lock): exactly one accepted each time.
  6. Org A (policy: extra days unpaid). A person has two PENDING requests of about 12 days each against 21 days; both are approved at the same instant
        -> the paid days add up to exactly 21 and the rest are unpaid (never 24 paid): the split of the second approval sees the first.

    python ms_concurrency_policy.py          all parts (they use up the sentinel people's days: run each part once per seeding)
    python ms_concurrency_policy.py 6        one part

Run after the browser pass has configured A and B (ms_ui_policy.cjs). Uses ms_concurrency.py's second server and race helper. Prints counts and statuses only.
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ms_concurrency as mc  # noqa: E402
from ms_api import call, ms, short  # noqa: E402

ONLY = sys.argv[1] if len(sys.argv) > 1 else ''
ORG = os.environ.get('MS_ORG', 'a')            # part 6 runs for this organisation ...
PERSON = os.environ.get('MS_PERSON', 'karan')   # ... and this person (one person is used up per run)


def types(who):
    s, r = ms(who, 'GET', '/areas/leave.policy')
    return {t['name']: t['id'] for t in r['data']['pickers']['leave_types']}


def requests_of(who):
    s, r = call(who, 'GET', '/api/leave/requests?per_page=100')
    return r.get('data', []) if isinstance(r, dict) else []


def decide(who, rid, status='approved'):
    return lambda base: call(who, 'POST', f'/api/leave/requests/{rid}/decision', {'status': status, 'comment': 'race'}, base=base)


def part5():
    # The engine judges a request as of its OWN first day, counting the person's earlier-dated leave (approved or pending) and not later-dated leave, so a later-dated request and
    # an earlier-dated one can both be accepted when the later one arrives first. The guarantee is at APPROVAL: the later-dated one cannot be approved while the earlier one holds
    # the days. Two simultaneous approvals must therefore give exactly one approval and one refusal in words.
    cas = types('b_admin')['Casual Leave']
    s, r2 = mc.apply('b_priya', cas, '2027-01-18', '2027-01-30', mc.FIRST)   # the later-dated one first
    s2, r1 = mc.apply('b_priya', cas, '2027-01-04', '2027-01-16', mc.FIRST)
    mc.check('5. set-up (B, block): both ranges accepted, the later-dated one arriving first', mc.ok(s) and mc.ok(s2), f'{s} {short(r2, 120)} | {s2} {short(r1, 120)}')
    id2 = (r2.get('data') or {}).get('id') or r2.get('id')
    id1 = (r1.get('data') or {}).get('id') or r1.get('id')
    a, b = mc.race(decide('b_admin', id1), decide('b_admin', id2))
    mc.check('5. two simultaneous approvals that together overdraw: exactly one takes effect', sum(x[0] == 200 for x in (a, b)) == 1, f'{a[0]} {short(a[1], 150)} | {b[0]} {short(b[1], 150)}')
    refused = [x for x in (a, b) if x[0] == 422]
    mc.check('5. and the refusal says why in words', len(refused) == 1 and 'cannot go below zero' in str(refused[0][1]), short(refused, 200))
    final = sorted((x['status'], str(x['from_date'])) for x in requests_of('b_priya') if str(x['from_date']).startswith('2027-01'))
    mc.check('5. final state: the earlier-dated one approved, the later-dated one still pending', final == [('approved', '2027-01-04'), ('pending', '2027-01-18')], final)


def part5b():
    cas_d = types('d_admin')['Casual Leave']
    for who, (f1, t1), (f2, t2) in (('d_karan', ('2027-02-01', '2027-02-08'), ('2027-03-01', '2027-03-08')), ('d_ravi', ('2027-02-15', '2027-02-22'), ('2027-03-15', '2027-03-22'))):
        a, b = mc.race(lambda base: mc.apply(who, cas_d, f1, t1, base), lambda base: mc.apply(who, cas_d, f2, t2, base))
        mc.check(f'5b. {who}: two ranges that do not both fit: exactly one accepted', sum(mc.ok(x[0]) for x in (a, b)) == 1, f'{a[0]} {short(a[1], 100)} | {b[0]} {short(b[1], 100)}')


def part6():
    cas = types(f'{ORG}_admin')['Casual Leave']
    ids = []
    for frm, to in (('2027-02-08', '2027-02-20'), ('2027-02-22', '2027-03-06')):
        s, r = mc.apply(f'{ORG}_{PERSON}', cas, frm, to, mc.FIRST)
        mc.check(f'6. set-up: {PERSON} applied {frm} to {to}', mc.ok(s), short(r, 150))
        ids.append((r.get('data') or {}).get('id') or r.get('id'))
    a, b = mc.race(decide(f'{ORG}_admin', ids[0]), decide(f'{ORG}_admin', ids[1]))
    mc.check('6. both approvals answered 200', a[0] == 200 and b[0] == 200, f'{a[0]} {short(a[1], 120)} | {b[0]} {short(b[1], 120)}')
    mine = [x for x in requests_of(f'{ORG}_{PERSON}') if str(x['from_date']) >= '2027-02-01']
    paid = sum(float(x['days']) for x in mine if x['status'] == 'approved')
    unpaid = sum(float(x['days']) for x in mine if x['status'] == 'approved_lwp')
    print(f'     {PERSON} (21 days): approved (paid) {paid}, approved as unpaid {unpaid}, rows {[(x["id"], x["status"], x["days"], x["from_date"]) for x in mine]}')
    mc.check('6. the paid days are exactly his 21 and some are unpaid', paid == 21.0 and unpaid > 0, f'paid {paid} unpaid {unpaid}')


def main():
    proc = mc.start_second_server()
    try:
        if ONLY in ('', '5'):
            part5()
        if ONLY in ('', '5b'):
            part5b()
        if ONLY in ('', '6'):
            part6()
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
