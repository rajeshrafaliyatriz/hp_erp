"""Helpers of the Q1 scenario driver: the API client (one request at a time, paced under the server's throttles), the stand-in client, the database helper, the assertion collector.
Nothing here prints a token."""
import json
import re
import time
import traceback
from collections import deque
from datetime import datetime, timedelta, timezone

import requests

import q1env
from q1env import BASE, STAND_IN, Q1

TOKEN_FILES = {'admin': 'token-admin.secret', 'writer': 'token-writer.secret', 'outsider': 'token-outsider.secret'}
DECIDE_PATH = re.compile(r'^/api/social/posts/\d+/(approve|reject|schedule|unschedule|publish|release)$|^/api/social/posts/\d+/targets/\d+/(retry|resolve)$')
WRITE_PATH = re.compile(r'^/api/social/posts$|^/api/social/posts/\d+$|^/api/social/posts/\d+/(plan|duplicate)$')
PACE_LIMIT = 24          # the server allows 30 a minute per group; stay clear of it
PACE_WINDOW = 61.0


def utcnow():
    return datetime.now(timezone.utc)


def iso(dt):
    return dt.astimezone(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')


def parse(ts):
    if ts is None:
        return None
    return datetime.fromisoformat(str(ts).replace('Z', '+00:00')).astimezone(timezone.utc)


def li_escape(text):
    """LinkedIn's "little" text: each of the 15 reserved characters gets a backslash (learn.microsoft.com .../little-text-format). Written here from the documented list, NOT from the product."""
    return ''.join('\\' + c if c in '|{}@[]()<>#\\*_~' else c for c in text)


class Resp:
    def __init__(self, status, body, headers):
        self.status, self.body, self.headers = status, body, headers

    @property
    def data(self):
        return self.body.get('data') if isinstance(self.body, dict) else None

    @property
    def code(self):
        return self.body.get('code') if isinstance(self.body, dict) else None

    def __repr__(self):
        return f'<Resp {self.status} {json.dumps(self.body)[:240]}>'


class Api:
    def __init__(self, log_file=None):
        self.tokens = {role: (Q1 / name).read_text(encoding='utf-8').strip() for role, name in TOKEN_FILES.items()}
        self.windows = {'decide': deque(), 'write': deque()}
        self.calls = []
        self.throttled = 0
        self.log_file = log_file

    def _pace(self, group):
        w = self.windows[group]
        while True:
            now = time.time()
            while w and now - w[0] > PACE_WINDOW:
                w.popleft()
            if len(w) < PACE_LIMIT:
                w.append(now)
                return
            time.sleep(max(0.2, PACE_WINDOW - (now - w[0])))

    def call(self, role, method, path, json_body=None, fields=None, files=None, timeout=420):
        headers = {'Authorization': 'Bearer ' + self.tokens[role], 'Accept': 'application/json'}
        group = 'decide' if (DECIDE_PATH.match(path) and method == 'POST' and role != 'writer') else ('write' if (WRITE_PATH.match(path) and method == 'POST') else None)
        for attempt in (1, 2):
            if group:
                self._pace(group)
            started = time.time()
            if fields is not None or files is not None:
                parts = [(k, (None, v)) for k, v in (fields or [])] + list(files or [])
                response = requests.request(method, BASE + path, headers=headers, files=parts, timeout=timeout)
            else:
                response = requests.request(method, BASE + path, headers=headers, json=json_body, timeout=timeout)
            took = time.time() - started
            if response.status_code == 429 and attempt == 1:
                self.throttled += 1
                time.sleep(float(response.headers.get('Retry-After', '30')) + 1)
                continue
            break
        try:
            body = response.json()
        except ValueError:
            body = {'_text': response.text[:400]}
        self.calls.append((role, method, path, response.status_code, round(took, 2)))
        if self.log_file:
            with open(self.log_file, 'a', encoding='utf-8') as handle:
                handle.write(f'{time.strftime("%H:%M:%S")} {role:8s} {method:6s} {path} -> {response.status_code} ({took:.2f}s)\n')
        return Resp(response.status_code, body, response.headers)


class StandIn:
    def __init__(self):
        self.base = STAND_IN

    def _get(self, path):
        return requests.get(self.base + path, timeout=60).json()

    def _post(self, path, body=None):
        return requests.post(self.base + path, json=body or {}, timeout=60).json()

    def reset(self):
        return self._post('/__reset')

    def label(self, name):
        return self._post('/__scenario', {'name': name})

    def last(self):
        return self._get('/__stats')['last']

    def stats(self):
        return self._get('/__stats')

    def entries(self, since=0, scenario=None):
        q = f'?since={since}' + (f'&scenario={scenario}' if scenario is not None else '')
        return self._get('/__log' + q)['entries']

    def rule(self, match, times=1, **kw):
        return self._post('/__fail', {'match': match, 'times': times, **kw})

    def clear_rules(self):
        return self._post('/__clear_rules')

    def rules_left(self):
        return self.stats()['rules_left']

    def seed_post(self, **kw):
        return self._post('/__seed_post', kw)


def sel(entries, method, regex):
    """The log entries whose 'METHOD path' matches."""
    pattern = re.compile(regex)
    return [e for e in entries if not e.get('refused') and e['method'] == method and pattern.search(e['path'])]


def shape(entries):
    """The calls as a short readable list: METHOD /path-with-ids-as-#."""
    out = []
    for e in entries:
        if e.get('refused'):
            out.append('REFUSED ' + e.get('path', ''))
            continue
        p = re.sub(r'\d{4,}', '#', e['path'])
        p = re.sub(r'v\d+\.\d+', 'v', p)
        q = e.get('query') or {}
        tail = f"?{'&'.join(f'{k}={v}' for k, v in q.items() if k in ('action', 'fields', 'part'))}" if any(k in q for k in ('action', 'fields', 'part')) else ''
        out.append(f"{e['method']} {p}{tail}")
    return out


def dbh(*args, timeout=300):
    return q1env.php_json('dbh.php', *[str(a) for a in args], timeout=timeout)


def run_due(label=''):
    """One scheduler minute: php artisan social:publish-due with the child environment. Returns (published, recovered, text)."""
    code, out, err = q1env.run_php(q1env.HP / 'artisan', 'social:publish-due', timeout=900)
    logfile = q1env.LOGS / 'laravel-cli.log'
    with open(logfile, 'ab') as handle:
        handle.write(f'\n===== social:publish-due {label} {time.strftime("%H:%M:%S")} exit={code} =====\n'.encode())
        handle.write(q1env.scrub(err).encode('utf-8', 'replace'))
    m = re.search(r'Published (\d+), recovered (\d+)', out)
    return (int(m.group(1)), int(m.group(2)), out.strip()) if m else (None, None, (out + err).strip()[:300])


class Abort(Exception):
    """The scenario cannot go on (the flow it needs did not work); the reason is the message."""


class Scn:
    """The assertions of one scenario. A failed assertion is recorded and the scenario goes on, so one failure does not hide the rest."""

    def __init__(self, sid, title):
        self.sid, self.title = sid, title
        self.n = 0
        self.fails = []
        self.notes = []
        self.script_error = None

    def ck(self, cond, message):
        self.n += 1
        if not cond:
            self.fails.append(message)
        return bool(cond)

    def eq(self, got, want, message):
        return self.ck(got == want, f'{message}: got {got!r}, expected {want!r}')

    def note(self, text):
        self.notes.append(text)

    @property
    def status(self):
        if self.script_error:
            return 'ERROR'
        return 'FAIL' if self.fails else 'PASS'


def run_scenario(scn, fn, standin):
    standin.clear_rules()
    standin.label(scn.sid)
    try:
        fn(scn)
    except Abort as e:
        scn.fails.append(f'aborted: {e}')
    except Exception as e:   # a bug in this script (or a crash): never reported as a product defect without a look
        scn.script_error = f'{type(e).__name__}: {e}'
        scn.notes.append(traceback.format_exc(limit=4))
    finally:
        try:
            left = standin.rules_left()
            if left:
                scn.fails.append(f'{left} stand-in failure rule(s) were never used (the call they were waiting for did not happen)')
            standin.clear_rules()
        finally:
            standin.label(None)
    return scn
