"""Helpers of the QA-STACK scenario driver: the API client (paced under the agent's throttle), the stand-in client, the DB helper, the assertion collector. Nothing here prints a token."""
import json
import re
import subprocess
import time
import traceback
from collections import defaultdict, deque
from datetime import datetime, timedelta, timezone

import requests

import qas_env
from qas_env import BASE, STAND_IN, QA, WORK

TOKEN_FILES = {'admin': 'token-admin.secret', 'writer': 'token-writer.secret', 'outsider': 'token-outsider.secret'}
# 5 a minute per token owner on these (ThrottleByTokenOwner 'social-agent-run,5,1'): stay at 4
RUN_PATH = re.compile(r'^/api/social/agent/runs$|^/api/social/agent/runs/\d+/picture$|^/api/social/agent/agents/\d+/run-now$')
PACE_LIMIT, PACE_WINDOW = 4, 61.0


def utcnow():
    return datetime.now(timezone.utc)


def parse(ts):
    return None if ts is None else datetime.fromisoformat(str(ts).replace('Z', '+00:00')).astimezone(timezone.utc)


class Resp:
    def __init__(self, status, body, headers, took):
        self.status, self.body, self.headers, self.took = status, body, headers, took

    @property
    def data(self):
        return self.body.get('data') if isinstance(self.body, dict) else None

    @property
    def message(self):
        return self.body.get('message') if isinstance(self.body, dict) else None

    @property
    def reason(self):
        return self.body.get('reason') if isinstance(self.body, dict) else None

    def short(self, n=260):
        return json.dumps(self.body, ensure_ascii=False)[:n]


class Api:
    def __init__(self, log_file=None):
        self.tokens = {role: (WORK / name).read_text(encoding='utf-8').strip() for role, name in TOKEN_FILES.items()}
        self.windows = defaultdict(deque)
        self.calls = []
        self.log_file = log_file
        self.waited = 0.0

    def _pace(self, role):
        w = self.windows[role]
        while True:
            now = time.time()
            while w and now - w[0] > PACE_WINDOW:
                w.popleft()
            if len(w) < PACE_LIMIT:
                w.append(now)
                return
            pause = max(0.5, PACE_WINDOW - (now - w[0]))
            self.waited += pause
            time.sleep(pause)

    def call(self, role, method, path, body=None, timeout=300):
        headers = {'Authorization': 'Bearer ' + self.tokens[role], 'Accept': 'application/json'}
        clean = path.split('?')[0]
        if method == 'POST' and RUN_PATH.match(clean):
            self._pace(role)
        started = time.time()
        r = requests.request(method, BASE + path, headers=headers, json=body, timeout=timeout)
        took = time.time() - started
        if r.status_code == 429 and 'Retry-After' in r.headers:   # a throttle we did not predict: wait it out once
            time.sleep(float(r.headers.get('Retry-After', '30')) + 1)
            started = time.time()
            r = requests.request(method, BASE + path, headers=headers, json=body, timeout=timeout)
            took = time.time() - started
        try:
            parsed = r.json()
        except ValueError:
            parsed = {'_text': r.text[:400]}
        self.calls.append((role, method, clean, r.status_code, round(took, 2)))
        if self.log_file:
            with open(self.log_file, 'a', encoding='utf-8') as h:
                h.write(f'{time.strftime("%H:%M:%S")} {role:8s} {method:6s} {path} -> {r.status_code} ({took:.2f}s)\n')
        return Resp(r.status_code, parsed, r.headers, took)


class StandIn:
    base = STAND_IN

    def _get(self, path):
        return requests.get(self.base + path, timeout=60).json()

    def _post(self, path, body=None):
        return requests.post(self.base + path, json=body or {}, timeout=60).json()

    def reset(self):
        return self._post('/__reset')

    def label(self, name):
        return self._post('/__scenario', {'name': name})

    def stats(self):
        return self._get('/__stats')

    def counts(self):
        return self.stats()['counts']

    def log(self, since=0, scenario=None):
        q = f'?since={since}' + (f'&scenario={scenario}' if scenario is not None else '')
        return self._get('/__log' + q)['entries']

    def last_n(self):
        return self.stats()['total']

    def mode(self, service, mode, times=None, model=None, delay_ms=0):
        return self._post('/__mode', {'service': service, 'mode': mode, 'times': times, 'model': model, 'delay_ms': delay_ms})

    def clear(self):
        return self._post('/__clear_modes')


def dbh(*args, timeout=300):
    return qas_env.php_json('qas_dbh.php', *[str(a) for a in args], timeout=timeout)


def artisan(*args, extra_env=None, timeout=600):
    code, out, err = qas_env.run_php(qas_env.HP / 'artisan', *args, extra_env=extra_env, timeout=timeout)
    return code, out, err


class Abort(Exception):
    pass


class Scn:
    """The assertions of one scenario: a failed assertion is recorded and the scenario goes on."""

    def __init__(self, sid, title, out):
        self.sid, self.title, self.out = sid, title, out
        self.n, self.fails, self.notes, self.script_error = 0, [], [], None
        self.checks = []

    def say(self, text):
        self.out(f'    {text}')

    def ck(self, cond, message):
        self.n += 1
        self.checks.append((bool(cond), message))
        self.out(f'    [{"PASS" if cond else "FAIL"}] {message}')
        if not cond:
            self.fails.append(message)
        return bool(cond)

    def eq(self, got, want, message):
        ok = got == want
        self.n += 1
        self.checks.append((ok, f'{message} (got {got!r}, want {want!r})'))
        self.out(f'    [{"PASS" if ok else "FAIL"}] {message} (got {got!r}' + ('' if ok else f', want {want!r}') + ')')
        if not ok:
            self.fails.append(f'{message}: got {got!r}, want {want!r}')
        return ok

    def note(self, text):
        self.notes.append(text)
        self.out(f'    NOTE {text}')

    @property
    def status(self):
        return 'ERROR' if self.script_error else ('FAIL' if self.fails else 'PASS')
