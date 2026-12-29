"""Minimal reproduction of defect Q1-D1: an ordinary refusal (404 / 409 / 422) is written to the Laravel log as an ERROR with a full stack trace.

Needs the stack up and seeded.  One request, then the bytes the server added to its log.  Prints only counts and the first line of the entry (no token is ever in it).
    python repro-refusal-logged-as-error.py
"""
import pathlib
import re
import time

import requests

import q1env

q1env.utf8_stdout()
token = (q1env.Q1 / 'token-admin.secret').read_text(encoding='utf-8').strip()
log = q1env.LOGS / 'laravel.log'
before = log.stat().st_size
r = requests.post(q1env.BASE + '/api/social/posts/999999/submit', headers={'Authorization': 'Bearer ' + token, 'Accept': 'application/json'}, timeout=120)
time.sleep(1)
with open(log, 'rb') as handle:
    handle.seek(before)
    added = handle.read().decode('utf-8', 'replace')
lines = added.splitlines()
first = next((ln for ln in lines if re.match(r'^\[\d{4}-\d{2}-\d{2} [\d:]{8}\] \w+\.ERROR', ln)), '')
out = [
    'request:  POST /api/social/posts/999999/submit   (a post that does not exist)',
    f'answer:   HTTP {r.status_code} {r.json()}',
    f'the server log grew by {len(added.encode("utf-8"))} bytes, {len(lines)} lines',
    f'first line of the entry: {first[:230]}',
    f'stack frames in the entry: {sum(1 for ln in lines if re.match(r"^#\d+ ", ln))}',
]
print('\n'.join(out))
(q1env.Q1 / 'repro-refusal-logged-as-error.txt').write_text('\n'.join(out) + '\n', encoding='utf-8')
