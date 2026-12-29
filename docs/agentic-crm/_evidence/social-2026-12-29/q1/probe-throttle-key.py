"""Who shares a rate limit?  routes/api.php gives the write routes `throttle:30,1,social-write` (create, duplicate; update and plan allow 60) and the decision routes
`throttle:30,1,social-decide`.  Laravel keys a throttle by the signed-in user when the request has one and by the caller's IP address when it has none; this application authenticates
with its own middleware, so this probe finds out which it is.  The writer makes 26 writes and the ADMINISTRATOR (another user, another token) makes 10 more inside the same minute, then
the administrator creates a post: if that is refused with 429 although the administrator alone made only 11 writes, the limit is shared by everybody who reaches the server from the same
address (every user of an office, or of one proxy).

    python probe-throttle-key.py       (needs the stack up and seeded; makes two drafts that cleanup removes; it first waits 62 s so no earlier call counts)
"""
import json
import time

import requests

import q1env

q1env.utf8_stdout()
tokens = {role: (q1env.Q1 / f'token-{role}.secret').read_text(encoding='utf-8').strip() for role in ('admin', 'writer')}
fb = json.loads((q1env.Q1 / 'seed-manifest.json').read_text())['connector_ids']['facebook']


def call(role, method, path, **kw):
    return requests.request(method, q1env.BASE + path, headers={'Authorization': 'Bearer ' + tokens[role], 'Accept': 'application/json'}, timeout=120, **kw)


def create(role):
    return call(role, 'POST', '/api/social/posts', files=[('message', (None, 'throttle probe')), ('connector_ids[]', (None, str(fb)))])


time.sleep(62)   # a fresh minute: nothing of an earlier scenario may count
started = time.time()
first = create('writer')
pid = first.json()['data']['id']
writer = [first.status_code] + [call('writer', 'POST', f'/api/social/posts/{pid}/plan', json={'planned_for': None}).status_code for _ in range(25)]
admin = [call('admin', 'POST', f'/api/social/posts/{pid}/plan', json={'planned_for': None}).status_code for _ in range(10)]
final = create('admin')
elapsed = time.time() - started
lines = [
    f'inside {elapsed:.0f} s: the writer made {len(writer)} writes (answers {sorted(set(writer))}), the administrator made {len(admin)} plan writes (answers {sorted(set(admin))})',
    f'then the administrator\'s 11th write of the minute (a create; his own count is 11, the whole address has made {len(writer) + len(admin) + 1}) was answered HTTP {final.status_code}'
    + (f' {final.json()}' if final.status_code != 201 else ''),
    'CONCLUSION: ' + ('the limit is SHARED by every user behind one address (keyed by IP, not by user)' if final.status_code == 429 else 'the limit is per user'),
]
print('\n'.join(lines))
(q1env.Q1 / 'probe-throttle-key.txt').write_text('\n'.join(lines) + '\n', encoding='utf-8')
