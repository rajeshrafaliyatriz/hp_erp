"""BE-T, the real-route check (24 Dec 2026): the REAL backend (php -S, MariaDB clone, real Sanctum tokens, real middleware) against an INDEPENDENT oracle (bet_oracle.json, worked out by
bet_real_world.php with its own fixpoint algorithm). Reads first, then writes, then the activity feed. Never prints a token. The `explain` and `narrative` routes are NOT called here: they may call an
external AI service (the PHPUnit matrix covers them with the service faked).

  python bet_real_routes.py            runs everything, prints PASS/FAIL per check and a summary, writes bet_real_routes_results.json
"""
import json
import sys
import time

import bet_lib as b

S = b.SCRATCH
O = json.load(open(S + '/bet_oracle.json'))
callers = {int(k): v for k, v in O['callers'].items()}
ORG = set(O['orgUsers'])
review_of = {int(k): v for k, v in O['reviewOfUser'].items()}
goal_of = {int(k): v for k, v in O['goalOfUser'].items()}
named = {int(k): v for k, v in O['named'].items()}            # person -> the manager named on their review
mgr_of_review = {rid: named.get(u) for u, rid in review_of.items()}
mgr_of_review[161] = 28
OTHER = O['otherOrgReview']
MISSING = 999999
HR = {'administrator', 'hr_manager', 'hr_executive', 'executive', 'auditor'}
LINE = {'reporting_manager', 'department_head'}
TEAM_SENTENCE = 'You can only open the records of the people in your team.'

results = []


def check(name, ok, detail=''):
    results.append({'ok': bool(ok), 'name': name, 'detail': detail})
    print(('PASS ' if ok else 'FAIL ') + name + (' :: ' + detail if detail and not ok else ''), flush=True)


def reach(c):
    r = callers[c]['reach']
    return set(ORG) if r == 'all' else set(r)


def role(c):
    return callers[c]['role']


def reviews_reachable(c):
    out = set()
    for u, rid in review_of.items():
        if role(c) in HR:
            out.add(rid)
        elif role(c) in LINE:
            if u in reach(c) or mgr_of_review[rid] == c:
                out.add(rid)
        elif u == c:
            out.add(rid)
    return out


def people_of_reviews(c):
    return {u for u, rid in review_of.items() if rid in reviews_reachable(c)}


def get(c, path, **params):
    return b.call(c, 'GET', path, params=params or None)


def ids_from(rows, *keys):
    out = set()
    for r in rows:
        v = r
        for k in keys:
            v = v.get(k) if isinstance(v, dict) else None
        if v is not None:
            out.add(int(v))
    return out


started = time.time()
print('callers:', {c: role(c) for c in callers})

# ------------------------------------------------------------------------------------------------------------------------------------------------ A. the lists
for c in callers:
    exp = people_of_reviews(c)
    st, js, raw = get(c, '/api/performance/reviews', per_page=200)
    obs = ids_from(js['data'], 'employee', 'id') if st == 200 and js else None
    check(f'[{c} {role(c)}] reviews list = {len(exp)} people', st == 200 and obs == exp, f'status {st}; extra {sorted((obs or set()) - exp)}; missing {sorted(exp - (obs or set()))}')

    st, js, raw = get(c, '/api/performance/reviews/board')
    cards = [card for col in (js['data'] if st == 200 and js else []) for card in col['cards']]
    obs = ids_from(cards, 'employee', 'id')
    check(f'[{c} {role(c)}] review board = {len(exp)} people', st == 200 and obs == exp, f'status {st}; extra {sorted(obs - exp)}; missing {sorted(exp - obs)}')

    st, js, raw = get(c, '/api/performance/goals', per_page=200)
    gexp = (ORG if role(c) in HR else (reach(c) if role(c) in LINE else {c}))
    obs = ids_from(js['data'], 'user_id') if st == 200 and js else None
    check(f'[{c} {role(c)}] goals list = {len(gexp)} people', st == 200 and obs == gexp, f'status {st}; extra {sorted((obs or set()) - gexp)}; missing {sorted(gexp - (obs or set()))}')

    st, js, raw = get(c, '/api/performance/filters')
    if role(c) in HR or role(c) in LINE:
        fexp = ORG if role(c) in HR else reach(c)
        obs = {int(e['value']) for e in js['data']['employees']} if st == 200 and js else None
        check(f'[{c} {role(c)}] performance filters: the employee picker = {len(fexp)} people', st == 200 and obs == fexp, f'status {st}; extra {sorted((obs or set()) - fexp)}; missing {sorted(fexp - (obs or set()))}')
    else:
        print(f'INFO [{c} {role(c)}] performance filters: status {st}, picker {len((js or {}).get("data", {}).get("employees", [])) if js else None}')

    st, js, raw = get(c, '/api/mobility/filters')
    if role(c) in HR or role(c) in LINE:
        fexp = ORG if role(c) in HR else reach(c)
        obs = {int(e['value']) for e in js['data']['employees']} if st == 200 and js else None
        check(f'[{c} {role(c)}] mobility filters: the employee picker = {len(fexp)} people', st == 200 and obs == fexp, f'status {st}; extra {sorted((obs or set()) - fexp)}; missing {sorted(fexp - (obs or set()))}')
    else:
        print(f'INFO [{c} {role(c)}] mobility filters: status {st}, picker {len((js or {}).get("data", {}).get("employees", [])) if js else None}')

    st, js, raw = get(c, '/api/performance/overview')
    if role(c) in HR or role(c) in LINE:
        t = js['data']['totals'] if st == 200 and js else {}
        exp_people = ORG if role(c) in HR else (reach(c) | people_of_reviews(c))
        check(f'[{c} {role(c)}] overview: {len(reviews_reachable(c))} reviews, {len(exp_people)} people', st == 200 and t.get('total_reviews') == len(reviews_reachable(c)) and t.get('total_employees') == len(exp_people), f'status {st}; totals {t}')
    else:
        print(f'INFO [{c} {role(c)}] overview totals: {(js or {}).get("data", {}).get("totals") if js else st}')

# ------------------------------------------------------------------------------------------------------------------------------------------------ B. one review by id (status and sentence)
for c in callers:
    wrong = []
    for rid in sorted(set(review_of.values())) + [OTHER, MISSING]:
        if rid in (OTHER, MISSING):
            exp = 404
        elif rid in reviews_reachable(c):
            exp = 200
        else:
            exp = 403
        st, js, raw = get(c, f'/api/performance/reviews/{rid}')
        if st != exp:
            wrong.append(f'review {rid}: answered {st}, expected {exp}')
        elif st == 403 and role(c) in LINE and (js or {}).get('message') != TEAM_SENTENCE:
            wrong.append(f'review {rid}: 403 with the wrong sentence {(js or {}).get("message")!r}')
    check(f'[{c} {role(c)}] GET review by id: {len(set(review_of.values()))} reviews + another organisation + a missing id', not wrong, '; '.join(wrong[:6]))

# ------------------------------------------------------------------------------------------------------------------------------------------------ C. writes
def rating_of(rid):
    st, js, raw = get(28, f'/api/performance/reviews/{rid}')
    return (js or {}).get('data', {}).get('manager_rating') if st == 200 else 'n/a'


def put_rating(c, person, expect, note=''):
    rid = review_of[person]
    before = rating_of(rid)
    st, js, raw = b.call(c, 'PUT', f'/api/performance/reviews/{rid}', body={'manager_rating': 3.5})
    after = rating_of(rid)
    changed = (str(after) != str(before))
    if expect == 200:
        ok = st == 200 and str(after) in ('3.5', '3.50')
    else:
        ok = st == expect and not changed and (expect != 403 or role(c) not in LINE or (js or {}).get('message') == TEAM_SENTENCE)
    check(f'[{c} {role(c)}] PUT rating on the review of {person} {note}: {st}, expected {expect}, stored {before} -> {after}', ok, (raw or '')[:200])
    if expect == 200:   # put it back so the next check starts from the same value
        b.call(28, 'PUT', f'/api/performance/reviews/{rid}', body={'manager_rating': before if before not in (None, 'n/a') else 0})


put_rating(49, 43, 200, '(in the team, 2 levels... direct report)')
put_rating(49, 1319, 200, '(in the team, 3 levels down)')
put_rating(49, 30, 403, '(outside the team)')
put_rating(49, 28, 403, '(the administrator, outside the team)')
put_rating(63, 1318, 200, '(direct report)')
put_rating(63, 29, 403, '(a peer, outside the team)')
put_rating(29, 33, 200, '(direct report)')
put_rating(29, 43, 200, '(OUTSIDE his team but HE IS THE MANAGER NAMED on that review)')
put_rating(29, 42, 403, '(his own manager line, outside the team)')
put_rating(61, 1321, 200, '(a team of one, but the manager NAMED on that review)')
put_rating(61, 1320, 403, '(outside a team of one)')
put_rating(43, 49, 403, '(a department head of a department of one: somebody else)')
put_rating(42, 30, 200, '(in department 117 he heads)')
put_rating(42, 43, 403, '(department 123, not his)')
put_rating(1318, 1319, 403, '(an ordinary employee on a colleague)')
put_rating(34, 33, 403, '(an executive: reads everybody, writes nobody)')
put_rating(35, 33, 403, '(an auditor: reads everybody, writes nobody)')
put_rating(33, 1319, 200, '(an HR executive keeps every key)')
put_rating(384, 30, 200, '(an administrator keeps every key)')
st, js, raw = b.call(49, 'PUT', f'/api/performance/reviews/{OTHER}', body={'manager_rating': 3.5})
check('[49 reporting_manager] PUT a review of ANOTHER organisation = 404 (not 403)', st == 404, f'{st}')

# reminder, notes, advance
for c, person, exp in [(49, 43, 200), (49, 30, 403), (63, 1318, 200), (63, 29, 403), (29, 43, 200), (61, 1320, 403), (43, 49, 403), (42, 30, 200), (1318, 1319, 403)]:
    st, js, raw = b.call(c, 'POST', f'/api/performance/reviews/{review_of[person]}/reminder')
    check(f'[{c} {role(c)}] POST reminder on the review of {person}: {st}, expected {exp}', st == exp, (raw or '')[:160])

note_ids = {}
for c, person, exp in [(49, 1319, 201), (49, 30, 403), (63, 1318, 201), (63, 29, 403), (29, 43, 201), (61, 1320, 403), (1318, 1319, 403)]:
    st, js, raw = b.call(c, 'POST', f'/api/performance/reviews/{review_of[person]}/notes', body={'body': f'e2e note by {c} on {person}'})
    ok = (st in (200, 201)) if exp == 201 else (st == exp)
    check(f'[{c} {role(c)}] POST note on the review of {person}: {st}, expected {"201" if exp == 201 else exp}', ok, (raw or '')[:160])
    if st in (200, 201) and js:
        note_ids[(c, person)] = js['data'].get('id')
    st, js, raw = get(c, f'/api/performance/reviews/{review_of[person]}/notes')
    check(f'[{c} {role(c)}] GET notes of the review of {person}: {st}, expected {200 if exp == 201 else 403}', st == (200 if exp == 201 else 403), (raw or '')[:120])

# a note written by 49 on 1319's review, then somebody OUTSIDE the team tries to change / delete it
nid = note_ids.get((49, 1319))
if nid:
    st, js, raw = b.call(29, 'PUT', f'/api/performance/notes/{nid}', body={'body': 'tampered by 29'})
    check('[29 reporting_manager] PUT a note on the review of 1319 (outside his team) = 403', st == 403, f'{st} {(raw or "")[:120]}')
    st, js, raw = b.call(29, 'DELETE', f'/api/performance/notes/{nid}')
    check('[29 reporting_manager] DELETE that note = 403', st == 403, f'{st} {(raw or "")[:120]}')
    st, js, raw = b.call(63, 'DELETE', f'/api/performance/notes/{nid}')
    check('[63 reporting_manager] DELETE that note (1319 is in his team) = 200', st == 200, f'{st} {(raw or "")[:120]}')

# goals
for c, target, exp in [(49, 1318, 201), (49, 30, 403), (63, 35, 201), (63, 29, 403), (29, 33, 201), (61, 1320, 403), (42, 30, 201), (43, 49, 403), (1318, 1319, 403)]:
    st, js, raw = b.call(c, 'POST', '/api/performance/goals', body={'user_id_target': target, 'title': f'e2e goal by {c}', 'category': 'kpi', 'weightage': 5})
    ok = (st in (200, 201)) if exp == 201 else (st == exp)
    check(f'[{c} {role(c)}] POST goal for {target}: {st}, expected {"201" if exp == 201 else exp}', ok, (raw or '')[:160])
st, js, raw = b.call(49, 'POST', '/api/performance/goals', body={'user_id_target': 6, 'title': 'e2e cross-organisation', 'category': 'kpi', 'weightage': 5})
check('[49 reporting_manager] POST goal for a person of ANOTHER organisation (user 6 of organisation 3) = 404', st == 404, f'{st} {(raw or "")[:120]}')
st, js, raw = b.call(28, 'POST', '/api/performance/goals', body={'user_id_target': 6, 'title': 'e2e cross-organisation by HR', 'category': 'kpi', 'weightage': 5})
check('[28 administrator] POST goal for a person of ANOTHER organisation = 404 (the old code answered 201)', st == 404, f'{st} {(raw or "")[:120]}')
for c, target, exp in [(63, 29, 403), (29, 42, 403), (49, 30, 403)]:
    gid = goal_of[target]
    st, js, raw = b.call(c, 'PUT', f'/api/performance/goals/{gid}', body={'title': 'tampered'})
    check(f'[{c} {role(c)}] PUT the goal of {target}: {st}, expected {exp}', st == exp, (raw or '')[:120])
    st, js, raw = b.call(c, 'DELETE', f'/api/performance/goals/{gid}')
    check(f'[{c} {role(c)}] DELETE the goal of {target}: {st}, expected {exp}', st == exp, (raw or '')[:120])
st, js, raw = get(28, '/api/performance/goals', per_page=200)
check('the goals of 29, 42 and 30 are all still there after the refused PUT / DELETE', {goal_of[29], goal_of[42], goal_of[30]} <= {g['id'] for g in js['data']}, '')

# advance: on the tier of the reminder since 24 Dec 2026 (administrator, HR manager, HR executive, reporting manager, department head): the team rule decides, an executive, an auditor and an employee are refused at the gate
for c, person, exp, sentence in [(49, 43, 200, None), (49, 30, 403, TEAM_SENTENCE), (29, 43, 200, None), (43, 49, 403, TEAM_SENTENCE), (42, 30, 200, None), (42, 43, 403, TEAM_SENTENCE), (63, 29, 403, TEAM_SENTENCE),
                                 (34, 33, 403, 'You do not have permission to perform this action.'), (35, 33, 403, 'You do not have permission to perform this action.'), (1318, 1319, 403, 'You do not have permission to perform this action.')]:
    st, js, raw = b.call(c, 'POST', f'/api/performance/reviews/{review_of[person]}/advance', body={})
    check(f'[{c} {role(c)}] POST advance on the review of {person}: {st}, expected {exp}', st == exp and (sentence is None or (js or {}).get('message') == sentence), (raw or '')[:160])

# an executive and an auditor read a review and write none of it (a person's self-review, the manager, the due date)
for c in (34, 35):
    st, js, raw = b.call(c, 'PUT', f'/api/performance/reviews/{review_of[33]}', body={'self_comments': 'typed by ' + str(c), 'manager_id': c, 'due_date': '2027-03-03'})
    check(f'[{c} {role(c)}] PUT self-comments, manager and due date on the review of 33: {st}, expected 403', st == 403, (raw or '')[:160])
    st, js, raw = get(c, f'/api/performance/reviews/{review_of[33]}')
    check(f'[{c} {role(c)}] GET the review of 33 (reads everything): {st}', st == 200, (raw or '')[:120])
st, js, raw = get(28, f'/api/performance/reviews/{review_of[33]}')
check('the review of 33 was not changed by them (no manager named, no due date, no comment)', st == 200 and (js or {}).get('data', {}).get('self_comments') in (None, '') and (js or {}).get('data', {}).get('manager_id') is None, str((js or {}).get('data', {}).get('manager_id')))

# ------------------------------------------------------------------------------------------------------------------------------------------------ D. the activity feed and the audit trail
ent = {}
for c in [49, 63, 29, 61, 43, 42]:
    allowed = reviews_reachable(c)
    leaks = []
    for tab in ('feed', 'audit'):
        st, js, raw = get(c, '/api/performance/activity', tab=tab, per_page=200)
        rows = (js or {}).get('data') or [] if st == 200 else []
        ent[(c, tab)] = rows
        for e in rows:
            if e['review_id'] is not None and e['review_id'] not in allowed and e['actor_id'] != c:
                leaks.append(f'{tab}: entry {e["id"]} about review {e["review_id"]} ({e["action"]})')
            if e['review_id'] is None and e['actor_id'] != c and e['subject_type'] not in ('goal', 'appraisal', 'compensation', 'bonus'):
                leaks.append(f'{tab}: entry {e["id"]} about nobody ({e["subject_type"]}/{e["action"]}) by {e["actor_id"]}')
        if st != 200:
            leaks.append(f'{tab}: status {st}')
    check(f'[{c} {role(c)}] activity feed and audit trail: no entry about a review or a person outside the reach', not leaks, '; '.join(leaks[:5]))

# F1 / CR-2: the pay of a team member is NOT in a line manager's feed or audit trail (the lists give them their own rows only); HR reads it
st, js, raw = b.call(28, 'POST', '/api/performance/compensation', body={'user_id_target': 35, 'currency': 'INR', 'current_ctc': 1000000, 'proposed_ctc': 1200000, 'revision_type': 'merit', 'status': 'draft'})
comp = (js or {}).get('data', {}).get('id') if st in (200, 201) else None
check('[28 administrator] creates a pay revision for 35 (201)', comp is not None, f'{st} {(raw or "")[:120]}')
if comp:
    st, js, raw = b.call(28, 'PUT', f'/api/performance/compensation/{comp}', body={'proposed_ctc': 1500000})
    check('[28 administrator] changes its proposed CTC (200)', st == 200, f'{st}')
    for c in [49, 63, 29, 61, 42, 43]:
        seen = []
        for tab in ('feed', 'audit'):
            st, js, raw = get(c, '/api/performance/activity', tab=tab, per_page=200)
            for e in (js or {}).get('data') or []:
                if e['subject_type'] in ('compensation', 'bonus', 'appraisal'):
                    seen.append((tab, e['subject_type'], e['subject_id']))
        check(f'[{c} {role(c)}] feed and audit trail: no pay, bonus or appraisal entry (35 is in the team of 49, 63 and 42)', not seen, str(seen[:3]))
    for c in [28, 384, 34, 35, 33]:
        seen = []
        for tab in ('feed', 'audit'):
            st, js, raw = get(c, '/api/performance/activity', tab=tab, per_page=200)
            for e in (js or {}).get('data') or []:
                if e['subject_type'] == 'compensation' and e['subject_id'] == comp:
                    seen.append((tab, [ch['field'] for ch in (e['changes'] or [])]))
        check(f'[{c} {role(c)}] reads the pay-revision entries of 35 with their amounts', any('proposed_ctc' in f for _, f in seen), str(seen))
    st, js, raw = get(49, '/api/performance/compensation', per_page=50)
    check('[49 reporting_manager] the pay-revision LIST is still their own rows only (none)', st == 200 and len((js or {}).get('data') or []) == 0, f'{st}')

# CR-1: the manager NAMED on a review of somebody outside their team (29 on the review of 43) gets that review, not how many pay revisions the person has
st, js, raw = b.call(28, 'POST', '/api/performance/compensation', body={'user_id_target': 43, 'currency': 'INR', 'current_ctc': 500000, 'proposed_ctc': 600000, 'revision_type': 'merit', 'status': 'approved'})
st1, js1, raw1 = get(29, f'/api/performance/reviews/{review_of[43]}')
st2, js2, raw2 = get(28, f'/api/performance/reviews/{review_of[43]}')
c1 = ((js1 or {}).get('data') or {}).get('counts') or {}
c2 = ((js2 or {}).get('data') or {}).get('counts') or {}
check('[29 reporting_manager] the review that NAMES him (person 43 is outside his team): 200, and 0 pay revisions counted', st1 == 200 and c1.get('compensation') == 0 and c1.get('bonus') == 0 and c1.get('goals') == 0, f'{st1} {c1}')
check('[28 administrator] the same review: the pay revision of 43 is counted', st2 == 200 and (c2.get('compensation') or 0) >= 1, f'{st2} {c2}')

# ------------------------------------------------------------------------------------------------------------------------------------------------ summary
bad = [r for r in results if not r['ok']]
print(f'\n{len(results) - len(bad)} passed, {len(bad)} failed, {len(results)} checks in {time.time() - started:.0f} s')
for r in bad:
    print('FAILED:', r['name'], '::', r['detail'][:240])
json.dump(results, open(S + '/bet_real_routes_results.json', 'w'), indent=1)
sys.exit(1 if bad else 0)
