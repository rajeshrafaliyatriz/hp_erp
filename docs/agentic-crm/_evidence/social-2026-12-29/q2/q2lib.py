"""Track Q2 helpers: a real Edge browser signed in with the injected session, console / network logging that never prints a token, screenshots, and the Q1 stack helpers.

Everything runs ONE browser at a time against http://localhost:3110 (my Next dev server) -> http://127.0.0.1:8100 (Q1's Laravel) -> http://127.0.0.1:8200 (stand-in platforms).
Nothing here prints or stores a token: the session files are Q1's *.secret files (deleted by `python stack.py cleanup`).
"""
import json
import os
import pathlib
import re
import sys
import time
from datetime import datetime, timedelta, timezone

Q1 = pathlib.Path(r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\q1')
Q2 = pathlib.Path(r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\q2')
SCRATCH = pathlib.Path(r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\q2')
sys.path.insert(0, str(Q1))

import q1env  # noqa: E402
import q1lib  # noqa: E402

PAGE = 'http://localhost:3110'
SOCIAL = PAGE + '/module/crm/marketing/social-posts'
API = 'http://127.0.0.1:8100'
STAND_IN = 'http://127.0.0.1:8200'

LOG_FILE = Q2 / 'browser-log.jsonl'      # console + network problems, one JSON per line (URLs without their query string)
TIMING_FILE = Q2 / 'api-timings.jsonl'   # every /api/social call the browser made: method, path, status, ms
STEP = {'now': 'start'}


def step(label):
    STEP['now'] = label
    print(f'  [{label}]', flush=True)


def strip_query(url):
    return str(url).split('?')[0].split('#')[0]


def scrub(text):
    return q1env.scrub(str(text))


def load_session(persona):
    f = Q1 / f'session-{persona}.secret'
    return json.loads(f.read_text(encoding='utf-8'))


def utcnow():
    return datetime.now(timezone.utc)


class Browser:
    """One signed-in Edge page. `persona` is 'admin' or 'writer'."""

    def __init__(self, pw, persona='admin', width=1440, height=900, reduced_motion=False, dark=False, log=True):
        self.persona = persona
        self.width, self.height = width, height
        self.browser = pw.chromium.launch(channel='msedge', headless=True)
        sess = load_session(persona)
        kwargs = dict(viewport={'width': width, 'height': height}, locale='en-GB', timezone_id='Asia/Kolkata')
        if reduced_motion:
            kwargs['reduced_motion'] = 'reduce'
        if dark:
            kwargs['color_scheme'] = 'dark'
        self.context = self.browser.new_context(**kwargs)
        self.context.add_cookies([{'name': 'gtg-session', 'value': '1', 'url': PAGE}])
        init = ('(() => { try { localStorage.setItem("userData", %s); localStorage.setItem("gtg-session", %s); } catch (e) {} })();'
                % (json.dumps(json.dumps(sess['userData'])), json.dumps(json.dumps(sess['gtgSession']))))
        self.context.add_init_script(init)
        self.page = self.context.new_page()
        self.loads = 0
        self.pending = {}
        self.problems = []
        self.page.on('load', lambda *_: setattr(self, 'loads', self.loads + 1))
        if log:
            self._wire()

    # ------------------------------------------------------------------ logging
    def _write(self, kind, **kw):
        row = {'t': time.strftime('%H:%M:%S'), 'persona': self.persona, 'width': self.width, 'step': STEP['now'], 'kind': kind, **kw}
        self.problems.append(row)
        with open(LOG_FILE, 'a', encoding='utf-8') as handle:
            handle.write(json.dumps(row, ensure_ascii=False) + '\n')

    def _wire(self):
        p = self.page
        p.on('console', lambda m: self._console(m))
        p.on('pageerror', lambda e: self._write('pageerror', text=scrub(e)[:500]))
        p.on('requestfailed', lambda r: self._write('requestfailed', method=r.method, url=strip_query(r.url), failure=str(r.failure)[:120]))
        p.on('response', lambda r: self._response(r))
        p.on('request', lambda r: self.pending.__setitem__(id(r), time.time()))
        p.on('requestfinished', lambda r: self._finished(r))

    def _console(self, m):
        if m.type in ('error', 'warning'):
            loc = m.location or {}
            self._write('console.' + m.type, text=scrub(m.text)[:400], url=strip_query(loc.get('url', '')))

    def _response(self, r):
        try:
            if r.status >= 400:
                self._write('http', status=r.status, method=r.request.method, url=strip_query(r.url))
        except Exception:
            pass

    def _finished(self, r):
        started = self.pending.pop(id(r), None)
        try:
            if '/api/' in r.url and started:
                resp = r.response()
                row = {'t': time.strftime('%H:%M:%S'), 'persona': self.persona, 'step': STEP['now'], 'method': r.method, 'path': strip_query(r.url).replace(API, ''),
                       'status': resp.status if resp else None, 'ms': int((time.time() - started) * 1000)}
                with open(TIMING_FILE, 'a', encoding='utf-8') as handle:
                    handle.write(json.dumps(row) + '\n')
        except Exception:
            pass

    # ------------------------------------------------------------------ navigation
    def open_social(self, wait_ready=True, timeout=120000):
        self.page.goto(SOCIAL, wait_until='domcontentloaded', timeout=timeout)
        if wait_ready:
            self.wait_workspace(timeout)

    def wait_workspace(self, timeout=120000):
        """The workspace is ready when its heading and the toolbar exist (the shell draws before the data)."""
        self.page.wait_for_selector('h1:has-text("Social Media Publishing")', timeout=timeout)
        self.page.wait_for_selector('button:has-text("New post")', timeout=timeout)
        self.settle()

    def settle(self, quiet_ms=900, timeout=60000):
        """No /api request in flight and no skeleton for a short while."""
        end = time.time() + timeout / 1000
        calm_since = None
        while time.time() < end:
            busy = self.page.evaluate("""() => {
                const sk = document.querySelectorAll('main [class*="animate-pulse"], [data-slot="skeleton"]').length;
                return sk;
            }""")
            if not busy and not self.pending:
                calm_since = calm_since or time.time()
                if (time.time() - calm_since) * 1000 >= quiet_ms:
                    return True
            else:
                calm_since = None
            self.page.wait_for_timeout(150)
        return False

    def shot(self, name, full=False):
        """Screenshot named NN-short-name-<width>.png (the caller supplies NN-short-name)."""
        path = Q2 / f'{name}-{self.width}.png'
        try:
            self.page.screenshot(path=str(path), full_page=False, timeout=15000)
        except Exception as e:
            print(f'    page.screenshot failed ({str(e)[:60]}); using the DevTools capture', flush=True)
            import base64
            cdp = self.context.new_cdp_session(self.page)
            data = cdp.send('Page.captureScreenshot', {'format': 'png', 'fromSurface': True})
            path.write_bytes(base64.b64decode(data['data']))
            cdp.detach()
        print(f'    shot {path.name}', flush=True)
        return path

    def shot_tall(self, name, max_height=3000):
        """The app shell scrolls inside an inner container: grow the viewport to the tallest scrollable element, shoot, restore."""
        h = self.page.evaluate("""() => { let best = document.documentElement.scrollHeight; document.querySelectorAll('main, [class*="overflow-y-auto"], [class*="overflow-auto"]').forEach(e => { best = Math.max(best, e.scrollHeight + e.getBoundingClientRect().top); }); return Math.ceil(best); }""")
        h = max(self.height, min(h + 20, max_height))
        self.page.set_viewport_size({'width': self.width, 'height': h})
        self.page.wait_for_timeout(300)
        path = self.shot(name)
        self.page.set_viewport_size({'width': self.width, 'height': self.height})
        self.page.wait_for_timeout(200)
        return path

    def close(self):
        try:
            self.context.close()
            self.browser.close()
        except Exception:
            pass


# ------------------------------------------------------------------ Q1 helpers
def api():
    return q1lib.Api(log_file=str(SCRATCH / 'api-calls.log'))


def dbh(*args):
    return q1lib.dbh(*args)


def standin():
    return q1lib.StandIn()


def run_due(label=''):
    return q1lib.run_due(label)


def manifest():
    return json.loads((Q1 / 'seed-manifest.json').read_text(encoding='utf-8'))


def connector_ids():
    return manifest()['connector_ids']


def entries_since(si, since):
    return si.entries(since=since)


def post_summary(pid):
    p = dbh('post', pid)
    return {'id': p['id'], 'status': p['status'], 'scheduled_for': p.get('scheduled_for'), 'planned_for': p.get('planned_for'),
            'targets': [(t['platform'], t['status'], t.get('error_code'), t.get('attempts')) for t in p['targets']],
            'events': [e['action'] for e in p.get('events', [])]}


def results_append(row):
    f = Q2 / 'scenario-results.jsonl'
    with open(f, 'a', encoding='utf-8') as handle:
        handle.write(json.dumps(row, ensure_ascii=False) + '\n')


class Checks:
    """Assertions for one scenario: a failed check is recorded and the scenario goes on."""

    def __init__(self, sid, title):
        self.sid, self.title = sid, title
        self.rows = []

    def ck(self, cond, what, detail=''):
        self.rows.append({'ok': bool(cond), 'what': what, 'detail': str(detail)[:300]})
        print(f'    {"ok  " if cond else "FAIL"} {what}' + (f'  [{detail}]' if (detail and not cond) else ''), flush=True)
        return bool(cond)

    def note(self, text):
        self.rows.append({'ok': None, 'what': 'NOTE: ' + text, 'detail': ''})
        print(f'    note {text}', flush=True)

    def done(self):
        fails = [r for r in self.rows if r['ok'] is False]
        status = 'FAIL' if fails else 'PASS'
        results_append({'scenario': self.sid, 'title': self.title, 'status': status, 'checks': len([r for r in self.rows if r['ok'] is not None]), 'fails': fails, 'rows': self.rows,
                        'at': time.strftime('%H:%M:%S')})
        print(f'== {self.sid} {self.title}: {status} ({len(fails)} failed of {len([r for r in self.rows if r["ok"] is not None])})', flush=True)
        return status
