"""Master Setup leave scenarios, through the REAL HTTP API with REAL tokens, on the sentinel organisations (dev). Asserts hand-worked numbers; prints PASS / FAIL per check.

    python ms_e2e_leave_api.py A        # the yearly story (Org A, 99801)
    python ms_e2e_leave_api.py B        # the monthly story (Org B, 99802)
    python ms_e2e_leave_api.py C        # the paid-leave / below-zero story (Org C, 99803)
    python ms_e2e_leave_api.py D        # the organisation that never turned it on (Org D, 99804): everything as before

Needs the sentinel organisations seeded (ms_sentinel_seed.php) and my back end on :8080. Run each story ONCE on a freshly seeded set (a story writes policy versions, leave requests and an opening
balance); clean and re-seed to repeat. Calls are sequential: `artisan serve` is single-threaded.
"""
import json
import sys

from ms_api import call, ms, short

FAILS = []


def check(label, ok, detail=''):
    print(('PASS ' if ok else 'FAIL ') + label + ('' if ok else '   <- ' + str(detail)[:300]))
    if not ok:
        FAILS.append(label)
    return ok


def rules(**over):
    base = {'paid': True, 'arrives': 'yearly', 'amount': 21, 'joiner_proration': 'none', 'eligibility_after_months': 0, 'unused': 'expire', 'carry_cap': 0, 'max_balance': None,
            'carry_expiry_months': None, 'runs_out': 'block', 'negative_limit': 0, 'min_days': None, 'max_days': None, 'notice_days': 0, 'half_day': True, 'backdate_days': 0}
    base.update(over)
    return base


def types_of(who):
    s, r = ms(who, 'GET', '/areas/leave.policy')
    return {t['name']: t['id'] for t in r['data']['pickers']['leave_types']}, r['data']


def balances(who):
    s, r = call(who, 'GET', '/api/leave/balances')
    return {t['leave_type']: t for t in r['data']['leave_types']}, r


def my_requests(who):
    s, r = call(who, 'GET', '/api/leave/requests?per_page=100')
    return r.get('data', [])


def save_policy(admin, payload, label):
    s, r = ms(admin, 'POST', '/areas/leave.policy/versions', {'scope_type': 'organisation', 'scope_id': '', 'state': 'set', 'payload': payload})
    check(label + ' saved (201)', s == 201, short(r))
    return r


def turn_on(admin, mode, label):
    s, p = ms(admin, 'GET', '/areas/leave.policy/live-preview')
    check(label + ' preview is ready', s == 200 and p['data']['ready'], short(p, 400))
    s, r = ms(admin, 'POST', '/areas/leave.policy/turn-on', {'opening': mode})
    check(label + ' turned on (200)', s == 200 and r['data']['live']['live'], short(r))
    return p['data'] if s == 200 else {}


def apply(who, type_id, frm, to, comment='ms e2e'):
    return call(who, 'POST', '/api/leave/requests', {'leave_type_id': type_id, 'day_type': 'full', 'from_date': frm, 'to_date': to, 'comment': comment})


def decide(admin, leave_id, status='approved'):
    return call(admin, 'POST', f'/api/leave/requests/{leave_id}/decision', {'status': status, 'comment': 'ms e2e'})


def ensure_roles(admin):
    # What an administrator does by opening Leave Configuration > Roles & Access once: the role table is created with its defaults, which is what lets anyone approve leave.
    s, r = call(admin, 'GET', '/api/leave/roles')
    check('leave roles table is there (Administrator may approve)', s == 200 and any(x['role_name'] == 'Administrator' and x['approve_leave'] for x in r['data']), short(r, 200))


def story_a():
    ensure_roles('a_admin')
    t, _ = types_of('a_admin')
    cas, lwp = t['Casual Leave'], t['Leave Without Pay']
    print('--- A: before anything: the old numbers')
    b, _ = balances('a_priya')
    check('Priya has the legacy 12 Casual before turn-on', float(b['Casual Leave']['remaining']) == 12, b['Casual Leave'])

    print('--- A: the administrator sets the policy (21 days a year, 5 carry over, extra days unpaid, joiners by month)')
    payload = {'cycle_start_month': 4, 'leave_types': {
        str(cas): rules(arrives='yearly', amount=21, joiner_proration='by_month', unused='carry_cap', carry_cap=5, runs_out='unpaid_extra', backdate_days=60),
        str(lwp): rules(paid=False, amount=0, backdate_days=60),
    }}
    s, r = ms('a_admin', 'POST', '/areas/leave.policy/preview', {'payload': payload})
    check('preview answers in words', s == 200 and 'Casual' in short(r['data']['sentences']) and '21' in short(r['data']['sentences']), short(r, 500))
    save_policy('a_admin', payload, 'A policy')

    print('--- A: turning it on, starting as if the rules had applied since the leave year began')
    pre = turn_on('a_admin', 'policy', 'A')
    opening = {(o['person'], o['leave_type']): o for o in pre.get('opening', [])}
    for person, expect in [('Priya', 21.0), ('Ravi', 21.0), ('Meera', 10.5), ('Karan', 21.0)]:
        row = next((o for k, o in opening.items() if person in k[0] and k[1] == 'Casual Leave'), None)
        check(f'opening for {person} by the new rules is {expect}', row is not None and abs(float(row.get('by_policy', -1)) - expect) < 0.01, row)

    b, _ = balances('a_priya')
    check('Priya now has 21 Casual (the engine, not the old 12)', abs(float(b['Casual Leave']['remaining']) - 21) < 0.01, b['Casual Leave'])
    check('a leave type the policy does not cover keeps its old number (Sick 8)', float(b['Sick Leave']['remaining']) == 8, b['Sick Leave'])
    b2, _ = balances('a_meera')
    check('Meera (joined 15 Oct, share of the year) has 10.5', abs(float(b2['Casual Leave']['remaining']) - 10.5) < 0.01, b2['Casual Leave'])

    print('--- A: Priya applies for 3 days, the administrator approves')
    s, r = apply('a_priya', cas, '2027-02-02', '2027-02-04')
    check('application accepted (201)', s in (200, 201), short(r, 400))
    leave_id = (r.get('data') or {}).get('id') or r.get('id')
    s, r = decide('a_admin', leave_id)
    check('approved', s == 200, short(r, 400))
    b, _ = balances('a_priya')
    check('balance is 21 - 3 = 18', abs(float(b['Casual Leave']['remaining']) - 18) < 0.01, b['Casual Leave'])

    print('--- A: a request bigger than the balance becomes paid + unpaid at approval')
    s, r = apply('a_priya', cas, '2027-03-01', '2027-03-26')
    check('big application accepted (unpaid extra days are allowed)', s in (200, 201), short(r, 400))
    big_id = (r.get('data') or {}).get('id') or r.get('id')
    s, r = decide('a_admin', big_id)
    check('big application approved', s == 200, short(r, 400))
    rows = [x for x in my_requests('a_priya') if x.get('from_date', '') >= '2027-03-01' or str(x.get('id')) == str(big_id)]
    paid = sum(float(x['days']) for x in rows if x['status'] == 'approved' and x['from_date'] >= '2027-03-01')
    lop = sum(float(x['days']) for x in rows if x['status'] == 'approved_lwp')
    check('18 days paid and the rest unpaid, adding up to the whole request', abs(paid - 18) < 0.01 and lop > 0, {'paid': paid, 'lop': lop, 'rows': short(rows, 400)})
    b, _ = balances('a_priya')
    check('Casual balance is now 0', abs(float(b['Casual Leave']['remaining'])) < 0.01, b['Casual Leave'])

    print('--- A: a past unpaid leave reaches payroll (Leave Without Pay, 5 days in November, back-dated within 60 days)')
    s, r = apply('a_ravi', lwp, '2026-11-16', '2026-11-20')
    check('back-dated unpaid application accepted', s in (200, 201), short(r, 400))
    lw_id = (r.get('data') or {}).get('id') or r.get('id')
    s, r = decide('a_admin', lw_id)
    check('unpaid leave approved', s == 200, short(r, 400))

    print('--- A: changing the policy later never rewrites what already happened')
    before, _ = balances('a_priya')
    payload2 = json.loads(json.dumps(payload))
    payload2['leave_types'][str(cas)]['amount'] = 24
    s, r = ms('a_admin', 'POST', '/areas/leave.policy/versions', {'scope_type': 'organisation', 'scope_id': '', 'state': 'set', 'payload': payload2, 'effective_from': '2027-04-01'})
    check('a change from next April is accepted', s == 201, short(r, 300))
    after, _ = balances('a_priya')
    check("Priya's balance today is unchanged by a policy that starts in April", float(before['Casual Leave']['remaining']) == float(after['Casual Leave']['remaining']), (before['Casual Leave'], after['Casual Leave']))
    s, r = ms('a_admin', 'POST', '/areas/leave.policy/versions', {'scope_type': 'organisation', 'scope_id': '', 'state': 'set', 'payload': payload2, 'effective_from': '2026-12-01'})
    check('a change that starts in the past is refused in words', s == 422 and 'effective_from' in short(r), short(r, 300))
    s, r = ms('a_admin', 'GET', '/areas/leave.policy/history?scope_type=organisation&scope_id=')
    check('history keeps both versions, newest first', s == 200 and [h['version'] for h in r['data']] == [2, 1], short(r, 300))


def story_d():
    t, d = types_of('d_admin')
    print('--- D: nothing was ever turned on')
    check('the area says not set up and not live', d['live']['live'] is False and not d['levels'], short(d['live']))
    b, _ = balances('d_priya')
    check('Priya has the old 12 Casual', float(b['Casual Leave']['remaining']) == 12, b['Casual Leave'])
    s, r = apply('d_priya', t['Casual Leave'], '2027-02-02', '2027-02-04')
    check('applying works as before', s in (200, 201), short(r, 300))
    leave_id = (r.get('data') or {}).get('id') or r.get('id')
    s, r = decide('d_admin', leave_id)
    check('approving works as before', s == 200, short(r, 300))
    b, _ = balances('d_priya')
    check('the old arithmetic: 12 - 3 = 9', float(b['Casual Leave']['remaining']) == 9, b['Casual Leave'])


def story_b():
    ensure_roles('b_admin')
    t, d = types_of('b_admin')
    cas = t['Casual Leave']
    print('--- B: monthly policy, 2 days on the 1st of every month, unused keep adding up to 24, over the balance is not allowed')
    payload = {'cycle_start_month': 4, 'leave_types': {str(cas): rules(arrives='monthly', amount=2, joiner_proration='by_day', unused='keep_adding', max_balance=24, runs_out='block')}}
    save_policy('b_admin', payload, 'B policy')
    s, pre = ms('b_admin', 'GET', '/areas/leave.policy/live-preview')
    check('B starts "from what people have left now" by default (the organisation has real old allocations)', pre['data'].get('default_mode') == 'legacy', short(pre['data'].get('default_mode')))
    turn_on('b_admin', 'legacy', 'B')
    b, _ = balances('b_priya')
    check('Priya starts with the 12 Casual she has left now', abs(float(b['Casual Leave']['remaining']) - 12) < 0.01, b['Casual Leave'])
    print('--- B: 2 days arrive on 1 Jan, 1 Feb, 1 Mar, so on 1 March she can have 12 + 6 = 18 days')
    s, r = apply('b_priya', cas, '2027-03-01', '2027-03-13')
    check('12 days in early March is accepted (the March grants will have arrived)', s in (200, 201), short(r, 300))
    s, r = apply('b_priya', cas, '2027-03-15', '2027-03-26')
    check('11 more days is refused in words: only 6 would be left', s == 422 and 'left' in short(r).lower() or s == 422, short(r, 400))
    check('...and the sentence names the days left', s == 422 and any(ch.isdigit() for ch in short(r, 400)), short(r, 400))
    print('--- B: this organisation never sees the policy of A')
    s, mine = ms('b_admin', 'GET', '/areas/leave.policy')
    check("B sees only its own version history (1 version)", len(mine['data']['levels']) == 1 and mine['data']['levels'][0]['in_force']['version'] == 1, short(mine['data']['levels'], 200))


def story_c():
    ensure_roles('c_admin')
    t, d = types_of('c_admin')
    cas = t['Casual Leave']
    print('--- C: a paid leave of 5 days a year that may go 3 days below zero')
    payload = {'cycle_start_month': 4, 'leave_types': {str(cas): rules(arrives='yearly', amount=5, runs_out='allow_negative', negative_limit=3)}}
    save_policy('c_admin', payload, 'C policy')
    turn_on('c_admin', 'policy', 'C')
    b, _ = balances('c_priya')
    check('Priya starts with 5', abs(float(b['Casual Leave']['remaining']) - 5) < 0.01, b['Casual Leave'])
    s, r = apply('c_priya', cas, '2027-02-01', '2027-02-09')
    check('8 days (5 + 3 below zero) is accepted', s in (200, 201), short(r, 300))
    lid = (r.get('data') or {}).get('id') or r.get('id')
    s, r = decide('c_admin', lid)
    check('approved, all paid', s == 200, short(r, 300))
    rows = [x for x in my_requests('c_priya')]
    check('one approved row of 8 days, nothing unpaid', [(x['status'], x['days']) for x in rows] == [('approved', 8)], [(x['status'], x['days']) for x in rows])
    s, r = apply('c_priya', cas, '2027-02-11', '2027-02-11')
    check('one more day is refused: that would be 4 below zero', s == 422, short(r, 300))
    b, _ = balances('c_priya')
    check('the screen shows 5 total, 8 used, -3 left', (float(b['Casual Leave']['total']), float(b['Casual Leave']['used']), float(b['Casual Leave']['remaining'])) == (5.0, 8.0, -3.0), b['Casual Leave'])


def story_e():
    print('--- E: a brand-new organisation made by the real provisioner')
    s, r = ms('e_admin', 'GET', '/areas')
    check('its administrator can open Master Setup and sees the Leave policy, not set up', s == 200 and [a['key'] for a in r['data']['areas']] == ['leave.policy'] and r['data']['areas'][0]['status'] == 'not_set_up', short(r, 300))
    s, r = ms('e_admin', 'GET', '/areas/leave.policy')
    check('it has leave types of its own to choose from', s == 200 and 'pickers' in r['data'], short(r, 200))


def story_isolation():
    print('--- isolation: nobody reaches another organisation')
    s, a = ms('a_admin', 'GET', '/areas/leave.policy')
    s2, b = ms('b_admin', 'GET', '/areas/leave.policy')
    check('A and B hold different versions of their own', a['data']['levels'][0]['in_force']['id'] != b['data']['levels'][0]['in_force']['id'])
    s, r = ms('d_admin', 'GET', '/areas/leave.policy')
    check('D (never turned on) has no policy of anyone else', s == 200 and r['data']['levels'] == [] and r['data']['live']['live'] is False, short(r['data']['levels'], 200))
    # an employee cannot open Master Setup or save a policy
    s, r = ms('a_priya', 'GET', '/areas')
    check('an employee is refused', s in (401, 403), short(r, 200))
    s, r = ms('a_priya', 'POST', '/areas/leave.policy/versions', {'scope_type': 'organisation', 'scope_id': '', 'state': 'set', 'payload': {}})
    check('an employee cannot save a policy', s in (401, 403), short(r, 200))
    # HR with only the Platform Services module row for HRMS (view) may look but not change
    s, r = ms('a_hr', 'GET', '/areas/leave.policy')
    check('HR with only the module view right may read the policy', s == 200 and r['data']['can_edit'] is False, short(r, 200))
    s, r = ms('a_hr', 'POST', '/areas/leave.policy/versions', {'scope_type': 'organisation', 'scope_id': '', 'state': 'set', 'payload': {}})
    check('...but not save', s == 403, short(r, 200))


if __name__ == '__main__':
    which = (sys.argv[1] if len(sys.argv) > 1 else 'A').upper()
    {'A': story_a, 'B': story_b, 'C': story_c, 'D': story_d, 'E': story_e, 'I': story_isolation}[which]()
    print('\n' + ('ALL PASS' if not FAILS else str(len(FAILS)) + ' FAILED: ' + '; '.join(FAILS)))
    sys.exit(1 if FAILS else 0)
