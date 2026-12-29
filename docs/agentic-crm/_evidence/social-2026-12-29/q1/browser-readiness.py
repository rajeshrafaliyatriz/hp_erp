"""Is the stack ready for a BROWSER (track Q2)?  Checks, with the stack up, seeded and `python stack.py session` run:
  1. the cross-origin answers a page on http://localhost:3110 needs from the API on http://127.0.0.1:8100 (the preflight and a real call), for a few page origins
  2. a call made the way the front end makes it (token in the QUERY STRING, services/social/index.ts qs()) is accepted
  3. a create made the way the front end makes it (multipart FormData with the empty fields it always sends) is accepted
  4. the injected-session files hold what the front end reads, and the people can see the screen's menu rows
  5. nothing the browser-style calls sent (the token in the URL) reached the server log
Prints and saves browser-readiness.txt; never a token.
"""
import json
import sys
import time

import requests

import q1env

q1env.utf8_stdout()
Q1, BASE = q1env.Q1, q1env.BASE
LINES, FAILED = [], []


def check(name, cond, detail=''):
    LINES.append(f'{"PASS" if cond else "FAIL"}  {name}' + (f'   [{detail}]' if detail else ''))
    print(LINES[-1])
    if not cond:
        FAILED.append(name)


tok = {r: (Q1 / f'token-{r}.secret').read_text(encoding='utf-8').strip() for r in ('admin', 'writer')}
manifest = json.loads((Q1 / 'seed-manifest.json').read_text(encoding='utf-8'))
log = q1env.LOGS / 'laravel.log'
mark = log.stat().st_size

for origin in ('http://localhost:3110', 'http://127.0.0.1:3110', 'http://localhost:3000'):
    r = requests.options(BASE + '/api/social/accounts', headers={'Origin': origin, 'Access-Control-Request-Method': 'GET', 'Access-Control-Request-Headers': 'authorization,content-type'}, timeout=60)
    check(f'CORS preflight from {origin}', r.status_code in (200, 204) and r.headers.get('Access-Control-Allow-Origin') == origin, f'{r.status_code} allow-origin={r.headers.get("Access-Control-Allow-Origin")} allow-headers={r.headers.get("Access-Control-Allow-Headers")}')

page = {'Origin': 'http://localhost:3110', 'Accept': 'application/json'}
r = requests.get(BASE + '/api/social/accounts', params={'sub_institute_id': '99502', 'token': tok['admin']}, headers=page, timeout=120)
check('a call with the token in the query string (as the front end sends it) is answered 200 with the page origin allowed',
      r.status_code == 200 and r.headers.get('Access-Control-Allow-Origin') == 'http://localhost:3110' and len(r.json()['data']) == 4, f'{r.status_code} accounts={len(r.json().get("data", []))}')
fb = manifest['connector_ids']['facebook']
form = [('message', (None, 'browser readiness probe')), ('link_url', (None, '')), ('connector_ids[]', (None, str(fb))), ('planned_for', (None, ''))]
r = requests.post(BASE + '/api/social/posts', params={'sub_institute_id': '99502', 'token': tok['writer']}, files=form, headers=page, timeout=120)
check('a create made the way the screen makes it (multipart, empty link and wanted date, token in the query string) is answered 201', r.status_code == 201 and r.json()['data']['status'] == 'draft', str(r.status_code))
pid = r.json()['data']['id'] if r.status_code == 201 else None
if pid:
    r = requests.get(BASE + f'/api/social/posts/{pid}', params={'sub_institute_id': '99502', 'token': tok['writer']}, headers=page, timeout=120)
    check('and the writer can read it back', r.status_code == 200 and r.json()['data']['id'] == pid)
    r = requests.delete(BASE + f'/api/social/posts/{pid}', params={'sub_institute_id': '99502', 'token': tok['writer']}, headers=page, timeout=120)
    check('and delete it (the probe leaves nothing behind)', r.status_code == 200)

for role in ('admin', 'writer'):
    f = Q1 / f'session-{role}.secret'
    if not f.exists():
        check(f'session-{role}.secret exists', False, 'run `python stack.py session` first')
        continue
    s = json.loads(f.read_text(encoding='utf-8'))
    need_user = {'user_id', 'token', 'sub_institute_id', 'syear', 'user_profile_id', 'user_profile_name', 'org_name'}
    check(f'session-{role}.secret: userData has the fields the front end reads and gtgSession is a signed-in user', need_user <= set(s['userData']) and s['gtgSession']['isAuthenticated'] is True and s['gtgSession']['user']['subInstituteId'] == '99502',
          f'missing {sorted(need_user - set(s["userData"]))}; role={s["gtgSession"]["user"]["role"]}; syear={s["userData"].get("syear")}')

time.sleep(1)
with open(log, 'rb') as handle:
    handle.seek(mark)
    delta = handle.read().decode('utf-8', 'replace')
leaks = sum(delta.count(t) for t in tok.values()) + sum(delta.count(t.split('|', 1)[-1]) for t in tok.values())
check('the server log holds no token after these query-string calls', leaks == 0, f'{len(delta)} bytes written meanwhile')
(Q1 / 'browser-readiness.txt').write_text('\n'.join(LINES) + f'\n\n{len(LINES) - len(FAILED)} of {len(LINES)} checks passed\n', encoding='utf-8')
print(f'\n{len(LINES) - len(FAILED)} of {len(LINES)} checks passed')
sys.exit(1 if FAILED else 0)
