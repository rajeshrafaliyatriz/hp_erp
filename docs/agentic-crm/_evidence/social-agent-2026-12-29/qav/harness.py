"""
An in-memory stand-in for /api/social/* so the Social Media Publishing screen can be looked at and clicked through in a real browser with NO server, NO token and NO real account.
Nothing here ever leaves the machine: the browser's requests to /api/social/** are answered by FakeSocial.handle, requests for pictures by FakeSocial.media.

    fake = FakeSocial(admin=True)
    fake.install(context)          # a Playwright BrowserContext
    open_harness(context, ...)     # signs in (localStorage) and loads http://localhost:3110/social-harness

The posts come from fixtures.mjs (about 34 posts over two months, all eight statuses, one video, one failed with token_expired, one needs_check).
"""
import datetime
import json
import pathlib
import re
import subprocess
from urllib.parse import parse_qs, urlparse

HERE = pathlib.Path(__file__).parent
import os
BASE = os.environ.get('SOCIAL_BASE', 'http://localhost:3110')
STATUSES = ['draft', 'pending_approval', 'approved', 'scheduled', 'publishing', 'published', 'failed', 'needs_check']
PLANNABLE = ['draft', 'pending_approval', 'approved']
CORS = {
    'Access-Control-Allow-Origin': BASE,
    'Access-Control-Allow-Headers': 'authorization, content-type, accept',
    'Access-Control-Allow-Methods': 'GET, POST, DELETE, OPTIONS',
    'Access-Control-Max-Age': '600',
}


def iso(value):
    return value.astimezone(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%S+00:00')


def parse(value):
    return datetime.datetime.fromisoformat(value.replace('Z', '+00:00')) if value else None


class FakeSocial:
    def __init__(self, admin=True, second_approver=False, now=None, fail_accounts=False, forbidden=False, empty=False, no_ready_account=False, hold_accounts=False, fail_calendar=False, truncated=False):
        self.now = now or datetime.datetime.now(datetime.timezone.utc)
        out = subprocess.run(['node', str(HERE / 'fixtures.mjs'), iso(self.now)], capture_output=True, text=True, check=True).stdout
        data = json.loads(out)
        self.accounts = data['accounts']
        if no_ready_account:
            for account in self.accounts:
                account['ready'] = False
        self.people = data['people']
        self.posts = {} if empty else {post['id']: post for post in data['posts']}
        self.events = {}
        self.admin = admin
        self.second = second_approver
        self.fail_accounts = fail_accounts
        self.hold_accounts = hold_accounts
        self.fail_calendar = fail_calendar
        self.truncated = truncated
        self.forbidden = forbidden
        self.refuse_moves = set()   # post ids whose plan / schedule is refused by the "server"
        self.hold_moves = False     # keep a plan / schedule request pending until release_held()
        self.held = []
        self.calls = []             # (method, path, body) of every request the screen made
        self.next_id = max(self.posts, default=0) + 1
        self.next_target = 1000
        self.publishing_since = {}
        self.queued_since = {}   # post id -> when the (fake) clock was handed a video
        for post in self.posts.values():
            self.events[post['id']] = self._seed_events(post)

    # ── events ──────────────────────────────────────────────────────────────
    def _event(self, action, by, at, detail=None, target_id=None):
        return {'action': action, 'detail': detail, 'by': by, 'at': at, 'target_id': target_id}

    def _seed_events(self, post):
        by = post['created_by_name']
        created = post['created_at']
        out = [self._event('created', by, created)]
        if post['status'] != 'draft':
            out.append(self._event('submitted', by, iso(parse(created) + datetime.timedelta(hours=2))))
        if post['approved_at']:
            out.append(self._event('approved', post['approved_by_name'], post['approved_at'], 'Approved while scheduling' if post['id'] % 3 == 0 else None))
        if post['scheduled_for'] and post['status'] != 'approved':
            out.append(self._event('scheduled', post['approved_by_name'], iso(parse(post['approved_at']) + datetime.timedelta(minutes=2)), post['scheduled_for']))
        for target in post['targets']:
            if target['status'] in ('publishing', 'published', 'failed', 'needs_check'):
                start = parse(post['scheduled_for'] or created)
                out.append(self._event('publish_started', None, iso(start), None, target['id']))
                if target['status'] == 'published':
                    out.append(self._event('published', None, target['published_at'], None, target['id']))
                if target['status'] == 'failed':
                    out.append(self._event('failed', None, iso(start + datetime.timedelta(seconds=4)), target['error'], target['id']))
                if target['status'] == 'needs_check':
                    out.append(self._event('needs_check', None, iso(start + datetime.timedelta(seconds=9)), None, target['id']))
        return out

    def _log(self, post_id, action, detail=None, by='Alex Rao', target_id=None):
        self.events[post_id].append(self._event(action, by, iso(self.now), detail, target_id))

    # ── shapes ──────────────────────────────────────────────────────────────
    def _at(self, post):
        if post['status'] == 'published':
            times = [t['published_at'] for t in post['targets'] if t['published_at']]
            return (max(times), 'published') if times else (None, 'planned')
        if post['scheduled_for']:
            return post['scheduled_for'], 'scheduled'
        return post['planned_for'], 'planned'

    def _list_item(self, post):
        item = {k: v for k, v in post.items()}
        item['content_hash'] = None
        return item

    def _full(self, post):
        self._tick(post)
        return {**post, 'events': self.events[post['id']]}

    def _is_video(self, post):
        return bool(post.get('media') and post['media'].get('kind') == 'video')

    def _tick(self, post):
        """A post that is being published finishes a few seconds later, so the drawer can be watched changing by itself. A queued video is sent by the (fake) clock after ~6 seconds."""
        queued = self.queued_since.get(post['id'])
        if queued and (datetime.datetime.now() - queued).total_seconds() > 6:
            done = iso(self.now)
            for target in post['targets']:
                target.update(status='published', published_at=done, permalink=f"https://example.test/{target['platform']}/post-{post['id']}", error=None, error_code=None)
                self._log(post['id'], 'published', None, None, target['id'])
            post.update(status='published', locked=True)
            self.queued_since.pop(post['id'], None)
            return
        since = self.publishing_since.get(post['id'])
        if since and (datetime.datetime.now() - since).total_seconds() > 3:
            done = iso(self.now)
            for target in post['targets']:
                if target['status'] in ('publishing', 'pending'):
                    target.update(status='published', published_at=done, permalink=f"https://example.test/{target['platform']}/post-{post['id']}", error=None, error_code=None)
                    self._log(post['id'], 'published', None, None, target['id'])
            post['status'] = 'published'
            post['locked'] = True
            self.publishing_since.pop(post['id'], None)
        elif post['status'] == 'publishing' and post['id'] not in self.publishing_since:
            self.publishing_since[post['id']] = datetime.datetime.now()

    def _filter(self, query, ignore_status=True):
        platforms = [v for v in query.get('platforms', [''])[0].split(',') if v]
        connectors = [int(v) for v in query.get('connector_ids', [''])[0].split(',') if v]
        text = query.get('q', [''])[0].strip().lower()
        out = []
        for post in self.posts.values():
            if platforms and not any(t['platform'] in platforms for t in post['targets']):
                continue
            if connectors and not any(t['connector_id'] in connectors for t in post['targets']):
                continue
            if text and text not in post['message'].lower():
                continue
            out.append(post)
        return out

    # ── the routes ──────────────────────────────────────────────────────────
    def install(self, context):
        context.route('**/api/social/**', self.handle)
        context.route('https://media.fixtures.test/**', self.media)

    def release_held(self):
        held, self.held = self.held, []
        for fulfil in held:
            fulfil()

    def respond(self, route, status, body):
        route.fulfill(status=status, headers={**CORS, 'content-type': 'application/json'}, body=json.dumps(body))

    def refuse(self, route, status, code, message, **extra):
        self.respond(route, status, {'status': 0, 'code': code, 'message': message, **extra})

    def media(self, route, request):
        name = request.url.rsplit('/', 1)[-1]
        if name.endswith('.mp4'):
            data = (HERE / 'sample.mp4').read_bytes() if (HERE / 'sample.mp4').exists() else b''
            route.fulfill(status=200, headers={'content-type': 'video/mp4', 'Access-Control-Allow-Origin': '*'}, body=data)
            return
        number = int(re.sub(r'\D', '', name) or 0)
        hue = (number * 47) % 360
        svg = (f'<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360" viewBox="0 0 640 360"><rect width="640" height="360" fill="hsl({hue} 55% 88%)"/>'
               f'<circle cx="{120 + number * 11 % 300}" cy="150" r="90" fill="hsl({hue} 60% 62%)"/><rect x="330" y="120" width="240" height="140" rx="16" fill="hsl({(hue + 40) % 360} 55% 72%)"/></svg>')
        route.fulfill(status=200, headers={'content-type': 'image/svg+xml', 'Access-Control-Allow-Origin': '*'}, body=svg)

    def handle(self, route, request):
        url = urlparse(request.url)
        path = url.path.split('/api/social/', 1)[1].strip('/')
        query = parse_qs(url.query)
        method = request.method
        if method == 'OPTIONS':
            route.fulfill(status=204, headers=CORS)
            return
        body = {}
        if method == 'POST' and request.post_data:
            try:
                body = json.loads(request.post_data)
            except ValueError:
                body = {}
        self.calls.append((method, path, body))
        if self.forbidden:
            return self.refuse(route, 403, 'forbidden', 'This action is unauthorized.')
        try:
            self._dispatch(route, method, path, query, body)
        except KeyError:
            self.refuse(route, 404, 'not_found', 'Post not found.')

    def _dispatch(self, route, method, path, query, body):
        parts = path.split('/')
        if path == 'accounts':
            if self.hold_accounts:
                self.hold_accounts = False
                self.held.append(lambda: self._dispatch(route, method, path, query, body))
                return
            if self.fail_accounts:
                return self.refuse(route, 500, 'server', 'API Error: 500 Internal Server Error')
            return self.respond(route, 200, {'status': 1, 'data': self.accounts, 'user_id': 1, 'can_decide': self.admin, 'require_second_approver': self.second,
                                             'limits': {'max_image_mb': 8, 'max_video_mb': 200, 'max_accounts': 10, 'max_chars': 3000}, 'timezone': 'Asia/Kolkata', 'server_time': iso(self.now)})
        if path == 'posts' and method == 'GET':
            return self._list(route, query)
        if path == 'calendar':
            return self._calendar(route, query)
        if parts[0] == 'posts' and len(parts) == 2 and method == 'GET':
            return self.respond(route, 200, {'status': 1, 'data': self._full(self.posts[int(parts[1])])})
        if parts[0] == 'posts' and len(parts) == 2 and method == 'DELETE':
            post = self.posts[int(parts[1])]
            if post['locked'] or not post['deletable']:
                return self.refuse(route, 409, 'has_history', 'This post was approved at some point, so it is kept for the record.')
            del self.posts[post['id']]
            return self.respond(route, 200, {'status': 1, 'message': 'Post deleted.'})
        if parts[0] == 'posts' and len(parts) >= 3 and method == 'POST':
            return self._act(route, self.posts[int(parts[1])], parts[2:], body)
        self.refuse(route, 404, 'not_found', f'No route for {method} {path}')

    def _list(self, route, query):
        found = self._filter(query)
        counts = {s: sum(1 for p in found if p['status'] == s) for s in STATUSES}
        counts['all'] = len(found)
        status = query.get('status', [''])[0]
        rows = [p for p in found if not status or p['status'] == status]
        sort = query.get('sort', ['newest'])[0]
        rows.sort(key=lambda p: p['id'], reverse=(sort != 'oldest'))
        if sort == 'schedule':
            rows.sort(key=lambda p: (self._at(p)[0] is None, self._at(p)[0] or ''))
        per_page = min(100, int(query.get('per_page', ['20'])[0]))
        page = int(query.get('page', ['1'])[0])
        last = max(1, -(-len(rows) // per_page))
        chunk = rows[(page - 1) * per_page: page * per_page]
        self.respond(route, 200, {'status': 1, 'data': {'items': [self._list_item(p) for p in chunk], 'total': len(rows), 'page': page, 'last_page': last, 'counts': counts}})

    def _calendar(self, route, query):
        if self.fail_calendar:
            return self.refuse(route, 500, 'server', 'API Error: 500 Internal Server Error')
        start, end = parse(query['from'][0]), parse(query['to'][0])
        statuses = [v for v in query.get('statuses', [''])[0].split(',') if v]
        items, unplanned = [], 0
        for post in self._filter(query):
            at, kind = self._at(post)
            if at is None:
                if post['status'] in PLANNABLE:
                    unplanned += 1
                continue
            if statuses and post['status'] not in statuses:
                continue
            if start <= parse(at) < end:
                items.append({**self._list_item(post), 'at': at, 'at_kind': kind})
        items.sort(key=lambda i: (i['at'], i['id']))
        self.respond(route, 200, {'status': 1, 'data': {'items': items, 'unplanned_count': unplanned, 'from': query['from'][0], 'to': query['to'][0], 'truncated': self.truncated}})

    def _act(self, route, post, rest, body):
        action = rest[0]
        pid = post['id']
        if action in ('plan', 'schedule') and (self.hold_moves or pid in self.refuse_moves):
            if pid in self.refuse_moves:
                if self.hold_moves:
                    self.held.append(lambda: self.refuse(route, 422, 'bad_time', 'Choose a time in the future.'))
                    return
                return self.refuse(route, 422, 'bad_time', 'Choose a time in the future.')
            self.held.append(lambda: self._apply(route, post, rest, body))
            return
        self._apply(route, post, rest, body)

    def _apply(self, route, post, rest, body):
        action, pid = rest[0], post['id']
        now = self.now
        ok = lambda: self.respond(route, 200, {'status': 1, 'data': self._full(post)})
        wrong = lambda message: self.refuse(route, 409, 'wrong_status', message)
        if action == 'plan':
            if post['status'] not in PLANNABLE:
                return wrong('Only a post nobody has scheduled yet can be planned.')
            when = body.get('planned_for')
            post['planned_for'] = when
            self._log(pid, 'planned', when)
            return ok()
        if action == 'schedule':
            if post['status'] not in ('approved', 'scheduled'):
                return wrong('Only an approved post can be scheduled.')
            when = parse(body.get('scheduled_for'))
            if not when or when <= now:
                return self.refuse(route, 422, 'bad_time', 'Choose a time in the future.')
            post.update(status='scheduled', scheduled_for=iso(when), planned_for=None)
            self._log(pid, 'scheduled', iso(when))
            return ok()
        if action == 'unschedule':
            if post['status'] != 'scheduled':
                return wrong('Only a scheduled post can be unscheduled.')
            post.update(status='approved', scheduled_for=None)
            self._log(pid, 'unscheduled')
            return ok()
        if action == 'submit':
            if post['status'] != 'draft':
                return wrong('Only a draft can be submitted for approval.')
            if not post['targets']:
                return self.refuse(route, 422, 'no_account', 'Choose at least one account.')
            post['status'] = 'pending_approval'
            self._log(pid, 'submitted', None, post['created_by_name'])
            return ok()
        if action == 'approve':
            if post['status'] != 'pending_approval':
                return wrong('Only a post waiting for approval can be approved.')
            if self.second and post['created_by'] == 1:
                return self.refuse(route, 403, 'second_approver_required', 'A different administrator must approve a post you wrote.')
            if body.get('content_hash') != post['content_hash']:
                return self.refuse(route, 409, 'content_changed', 'This post changed since you opened it. Read it again before approving.')
            post.update(status='approved', approved_by_name='Alex Rao', approved_at=iso(now))
            self._log(pid, 'approved')
            return ok()
        if action == 'reject':
            note = (body.get('note') or '').strip()
            if len(note) < 3:
                return self.refuse(route, 422, 'note_required', 'Say why the post is rejected.')
            post.update(status='draft', decision_note=note)
            self._log(pid, 'rejected', note)
            return ok()
        if action == 'release':
            if post['status'] == 'pending_approval':
                if not body.get('content_hash'):
                    return self.refuse(route, 422, 'hash_required', 'Read the post again before approving it.')
                if body.get('content_hash') != post['content_hash']:
                    return self.refuse(route, 409, 'content_changed', 'This post changed since you opened it. Read it again before approving.')
            if self.second and post['created_by'] == 1:
                return self.refuse(route, 403, 'second_approver_required', 'A different administrator must approve a post you wrote.')
            if post['status'] not in ('draft', 'pending_approval', 'approved', 'scheduled'):
                return wrong('This post cannot be released.')
            when = body.get('when')
            post.update(approved_by_name='Alex Rao', approved_at=iso(now))
            if post['status'] in ('draft', 'pending_approval'):
                self._log(pid, 'approved', 'Approved while scheduling')
            if when == 'now':
                if self._is_video(post):
                    post.update(status='scheduled', scheduled_for=iso(now), planned_for=None)
                    self.queued_since[pid] = datetime.datetime.now()
                else:
                    post.update(status='publishing', scheduled_for=iso(now), planned_for=None)
                    for target in post['targets']:
                        target['status'] = 'publishing'
                self._log(pid, 'publish_now')
            else:
                at = parse(when)
                if at <= now:
                    return self.refuse(route, 422, 'bad_time', 'Choose a time in the future.')
                post.update(status='scheduled', scheduled_for=iso(at), planned_for=None)
                self._log(pid, 'scheduled', iso(at))
            return ok()
        if action == 'publish':
            if post['status'] not in ('approved', 'scheduled'):
                return wrong('Only an approved post can be published.')
            if self._is_video(post):
                post.update(status='scheduled', scheduled_for=iso(now))
                self.queued_since[pid] = datetime.datetime.now()
            else:
                post.update(status='publishing', scheduled_for=iso(now))
                for target in post['targets']:
                    target['status'] = 'publishing'
            self._log(pid, 'publish_now')
            return ok()
        if action == 'duplicate':
            copy = json.loads(json.dumps(post))
            copy.update(id=self.next_id, status='draft', scheduled_for=None, planned_for=None, approved_by_name=None, approved_at=None, locked=False, deletable=True, content_hash=f'hash-{self.next_id}')
            for target in copy['targets']:
                self.next_target += 1
                target.update(id=self.next_target, status='pending', permalink=None, published_at=None, error=None, error_code=None, attempts=0)
            self.posts[copy['id']] = copy
            self.events[copy['id']] = [self._event('created', 'Alex Rao', iso(now)), self._event('duplicated', 'Alex Rao', iso(now), f'Copied from post #{pid}')]
            self.next_id += 1
            return self.respond(route, 201, {'status': 1, 'data': self._full(copy)})
        if action == 'targets':
            target = next(t for t in post['targets'] if t['id'] == int(rest[1]))
            what = rest[2]
            if what == 'retry':
                if target['status'] != 'failed':
                    return wrong('Only a failed account can be retried.')
                target.update(status='publishing', error=None, error_code=None)
                post['status'] = 'publishing'
                self._log(pid, 'retry', None, 'Alex Rao', target['id'])
                return ok()
            if what == 'resolve':
                if target['status'] != 'needs_check':
                    return wrong('This account is not waiting to be checked.')
                if body.get('result') == 'published':
                    if not re.match(r'^https://([a-z0-9-]+\.)*(facebook\.com|instagram\.com|fb\.watch|linkedin\.com)/', body.get('permalink', ''), re.I):
                        return self.refuse(route, 422, 'link_required', 'Paste the link of the post from Facebook, Instagram or LinkedIn.')
                    target.update(status='published', permalink=body['permalink'], published_at=iso(now), error=None)
                    self._log(pid, 'confirmed_published', body['permalink'], 'Alex Rao', target['id'])
                else:
                    if not body.get('confirm'):
                        return self.refuse(route, 409, 'confirmation_required', 'If the post is in fact on the account, this will post it a second time. Confirm that you have checked.')
                    target.update(status='failed', error='Checked: it was not posted.', error_code='other')
                    self._log(pid, 'confirmed_not_published', None, 'Alex Rao', target['id'])
                statuses = {t['status'] for t in post['targets']}
                post['status'] = 'published' if statuses == {'published'} else 'failed' if 'failed' in statuses else 'needs_check'
                post['locked'] = any(t['status'] in ('publishing', 'published', 'needs_check') for t in post['targets'])
                return ok()
        self.refuse(route, 404, 'not_found', f'No such action: {action}')


SESSION = {'user_id': 1, 'token': 'fixture-token-not-real', 'sub_institute_id': 1, 'syear': '2026', 'user_name': 'alex', 'first_name': 'Alex', 'last_name': 'Rao',
           'org_id': 1, 'org_type': 'school', 'user_profile_id': 1}


def sign_in(context):
    context.add_init_script('window.localStorage.setItem("userData", ' + json.dumps(json.dumps(SESSION)) + ');')


def new_context(browser, width=1440, height=900, **extra):
    return browser.new_context(viewport={'width': width, 'height': height}, timezone_id='Asia/Kolkata', locale='en-IN', device_scale_factor=1, **extra)


def open_harness(page, query=''):
    page.goto(f'{BASE}/social-harness{query}', wait_until='domcontentloaded', timeout=90000)
    page.wait_for_selector('main > *', timeout=90000)
