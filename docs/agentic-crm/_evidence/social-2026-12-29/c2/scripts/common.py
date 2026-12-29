"""Shared helpers for the C2 composer browser checks: Edge via Playwright, the composer harness page, and an answering API (page.route) that never reaches a real backend."""
import base64
import json
import os
import re
from urllib.parse import urlparse

from playwright.sync_api import sync_playwright

BASE = 'http://localhost:3110/social-harness/composer'
EVIDENCE = r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\c2'
SCRATCH = r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2'

CORS = {
    'access-control-allow-origin': 'http://localhost:3110',
    'access-control-allow-headers': '*',
    'access-control-allow-methods': 'GET, POST, DELETE, OPTIONS',
    'access-control-allow-credentials': 'true',
}

ACCOUNTS = {
    1: ('facebook_page', 'Triz Academy'),
    2: ('instagram_business', 'trizacademy'),
    3: ('linkedin', 'Triz Academy Ltd'),
}

TINY_PNG = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==')


def parse_multipart(request):
    """Fields and files of a multipart request, as {'fields': {name: [values]}, 'files': {name: (filename, content_type, bytes)}, 'raw_message': bytes}."""
    content_type = request.headers.get('content-type', '')
    match = re.search(r'boundary=([^;]+)', content_type)
    out = {'fields': {}, 'files': {}, 'raw_message': b''}
    body = request.post_data_buffer
    if not match or body is None:
        return out
    boundary = ('--' + match.group(1).strip('"')).encode()
    for part in body.split(boundary):
        if b'\r\n\r\n' not in part:
            continue
        header, _, content = part.partition(b'\r\n\r\n')
        if content.endswith(b'\r\n'):
            content = content[:-2]
        name = re.search(rb'name="([^"]+)"', header)
        if not name:
            continue
        key = name.group(1).decode()
        filename = re.search(rb'filename="([^"]*)"', header)
        if filename:
            ctype = re.search(rb'Content-Type:\s*([^\r\n]+)', header, re.I)
            out['files'][key] = (filename.group(1).decode(), ctype.group(1).decode() if ctype else '', content)
        else:
            out['fields'].setdefault(key, []).append(content.decode('utf-8', 'replace'))
            if key == 'message':
                out['raw_message'] = content
    return out


class Api:
    """The server, played by the test. `release_mode`: scheduled | publish_ok | publish_partial | publish_fail | refuse. `create_mode`: ok | refuse | too_large."""

    def __init__(self):
        self.calls = []
        self.posts = {}
        self.next_id = 100
        self.release_mode = 'scheduled'
        self.create_mode = 'ok'
        self.refuse_text = 'The image must be a file of type: jpg, jpeg, png.'
        self.hold = None  # a route kept open on purpose
        self.hold_next = False

    def reset_calls(self):
        self.calls = []

    def post_json(self, post_id, fields, files, status='draft'):
        connector_ids = [int(v) for v in fields.get('connector_ids[]', [])]
        media = None
        for kind in ('image', 'video'):
            if kind in files:
                filename, ctype, data = files[kind]
                url = 'data:%s;base64,%s' % (ctype or 'application/octet-stream', base64.b64encode(data[:200000]).decode()) if kind == 'image' else 'data:video/mp4;base64,'
                media = {'kind': kind, 'url': url, 'mime': ctype, 'size': len(data), 'width': 1080, 'height': 1080, 'duration_ms': None}
        old = self.posts.get(post_id)
        if media is None and old and old.get('media') and not fields.get('remove_media'):
            media = old['media']
        targets = []
        for index, cid in enumerate(connector_ids):
            platform, name = ACCOUNTS[cid]
            targets.append({'id': post_id * 10 + index, 'connector_id': cid, 'platform': platform, 'account_name': name, 'status': 'pending', 'permalink': None,
                            'published_at': None, 'error': None, 'error_code': None, 'attempts': 0, 'next_attempt_at': None})
        planned = (fields.get('planned_for') or [''])[0] or None
        post = {
            'id': post_id, 'message': (fields.get('message') or [''])[0].replace('\r\n', '\n').strip(), 'link_url': (fields.get('link_url') or [''])[0] or None, 'image_url': media['url'] if media and media['kind'] == 'image' else None,
            'media': media, 'status': status, 'content_hash': 'hash-%d' % post_id, 'decision_note': None, 'created_by': 7, 'created_by_name': 'Raj Shah', 'approved_by_name': None, 'approved_at': None,
            'scheduled_for': None, 'planned_for': planned, 'created_at': '2026-12-29T10:00:00+05:30', 'updated_at': '2026-12-29T10:00:00+05:30', 'targets': targets, 'events': [], 'deletable': True, 'locked': False,
        }
        self.posts[post_id] = post
        return post

    def handle(self, route, request):
        url = urlparse(request.url)
        method = request.method
        if method == 'OPTIONS':
            route.fulfill(status=204, headers=CORS)
            return
        path = url.path.split('/api/social/', 1)[-1]
        headers = dict(CORS, **{'content-type': 'application/json'})
        entry = {'method': method, 'path': path}
        parts = path.split('/')
        try:
            if method == 'POST' and parts[0] == 'posts' and len(parts) <= 2:
                body = parse_multipart(request)
                entry.update(fields=body['fields'], files={k: (v[0], v[1], len(v[2])) for k, v in body['files'].items()}, raw_message=body['raw_message'].decode('utf-8', 'replace'))
                self.calls.append(entry)
                if self.hold_next:
                    self.hold_next = False
                    self.hold = (route, body, parts)
                    return
                if self.create_mode == 'too_large':
                    route.fulfill(status=413, headers=CORS, body='')
                    return
                if self.create_mode == 'refuse':
                    route.fulfill(status=422, headers=headers, body=json.dumps({'status': 0, 'code': 'invalid', 'message': self.refuse_text}))
                    return
                post_id = int(parts[1]) if len(parts) == 2 else self.next_id
                if len(parts) == 1:
                    self.next_id += 1
                post = self.post_json(post_id, body['fields'], body['files'], status=(self.posts.get(post_id) or {}).get('status', 'draft') if len(parts) == 2 else 'draft')
                if len(parts) == 2 and post['status'] in ('scheduled', 'approved', 'pending_approval', 'failed'):
                    post['status'] = 'draft'
                route.fulfill(status=201 if len(parts) == 1 else 200, headers=headers, body=json.dumps({'status': 1, 'data': post}))
                return
            if method == 'POST' and len(parts) == 3 and parts[0] == 'posts':
                payload = {}
                try:
                    payload = json.loads(request.post_data or '{}')
                except Exception:
                    payload = {}
                entry['body'] = payload
                self.calls.append(entry)
                post = self.posts.get(int(parts[1]))
                if post is None:
                    route.fulfill(status=404, headers=headers, body=json.dumps({'status': 0, 'code': 'not_found', 'message': 'Post not found.'}))
                    return
                if parts[2] == 'submit':
                    post['status'] = 'pending_approval'
                elif parts[2] == 'release':
                    if self.release_mode == 'refuse':
                        route.fulfill(status=422, headers=headers, body=json.dumps({'status': 0, 'code': 'account_not_ready', 'message': 'Triz Academy Ltd cannot publish right now. Renew publishing on the Connectors screen.'}))
                        return
                    if self.release_mode in ('refuse_many', 'refuse_one'):
                        # the server lists EVERY rule the post breaks (`violations`); `message` and `code` are the first one
                        broken = [('facebook_video_long', 'facebook_page', 'Facebook takes videos up to 40 minutes. This one is 40 minutes 30 seconds.'),
                                  ('instagram_video_long', 'instagram_business', 'Instagram takes videos up to 15 minutes. This one is 40 minutes 30 seconds.'),
                                  ('linkedin_video_long', 'linkedin', 'LinkedIn takes videos up to 30 minutes. This one is 40 minutes 30 seconds.')]
                        if self.release_mode == 'refuse_one':
                            broken = broken[:1]
                        route.fulfill(status=422, headers=headers, body=json.dumps({'status': 0, 'code': broken[0][0], 'message': broken[0][2],
                                                                                   'violations': [{'code': c, 'platform': p, 'message': m} for c, p, m in broken]}))
                        return
                    when = payload.get('when')
                    if when == 'now' and self.release_mode == 'queued':
                        # a video: the server never sends it inside the request; it answers "scheduled" for this moment and its clock sends it within a minute
                        post['status'] = 'scheduled'
                        post['scheduled_for'] = '2026-12-29T11:00:00+05:30'
                    elif when == 'now':
                        results = {'publish_ok': ['published'] * len(post['targets']), 'publish_partial': ['published'] + ['failed'] * (len(post['targets']) - 1), 'publish_fail': ['failed'] * len(post['targets'])}.get(self.release_mode, ['published'] * len(post['targets']))
                        for i, state in enumerate(results):
                            t = post['targets'][i]
                            t['status'] = state
                            if state == 'published':
                                t['permalink'] = 'https://www.facebook.com/trizacademy/posts/%d' % (1000 + i)
                                t['published_at'] = '2026-12-29T11:00:00+05:30'
                            else:
                                t['error'] = 'The network was busy and did not take the post.'
                                t['error_code'] = 'rate_limited' if self.release_mode == 'publish_fail' else 'token_expired'
                        post['status'] = 'published' if all(s == 'published' for s in results) else 'failed'
                    else:
                        post['status'] = 'scheduled'
                        post['scheduled_for'] = when
                route.fulfill(status=200, headers=headers, body=json.dumps({'status': 1, 'data': post}))
                return
            if method == 'GET' and len(parts) == 2 and parts[0] == 'posts':
                self.calls.append(entry)
                post = self.posts.get(int(parts[1]))
                route.fulfill(status=200 if post else 404, headers=headers, body=json.dumps({'status': 1, 'data': post} if post else {'status': 0, 'message': 'Post not found.'}))
                return
            if method == 'DELETE' and len(parts) == 2:
                self.calls.append(entry)
                self.posts.pop(int(parts[1]), None)
                route.fulfill(status=200, headers=headers, body=json.dumps({'status': 1, 'message': 'Post deleted.'}))
                return
        except Exception as error:  # a broken fixture must be loud, not silent
            route.fulfill(status=500, headers=headers, body=json.dumps({'status': 0, 'message': 'fixture error: %s' % error}))
            return
        self.calls.append(entry)
        route.fulfill(status=404, headers=headers, body=json.dumps({'status': 0, 'message': 'no fixture for %s %s' % (method, path)}))


def new_page(p, width=1440, height=900, scheme='light', api=None):
    browser = p.chromium.launch(channel='msedge', headless=True)
    context = browser.new_context(viewport={'width': width, 'height': height}, timezone_id='Asia/Kolkata', locale='en-IN', color_scheme=scheme, device_scale_factor=1)
    page = context.new_page()
    api = api or Api()
    page.route('**/api/social/**', api.handle)
    errors = []
    page.on('console', lambda m: errors.append('%s: %s' % (m.type, m.text)) if m.type in ('error',) else None)
    page.on('pageerror', lambda e: errors.append('pageerror: %s' % e))
    page.errors = errors
    return browser, context, page, api


def open_harness(page, query='', width=None, wait='h2:has-text("New post"), h2:has-text("Edit post")'):
    page.goto(BASE + ('?' + query if query else ''), wait_until='domcontentloaded', timeout=90000)
    page.wait_for_selector(wait, timeout=90000)
    page.wait_for_timeout(600)


def shot_element(page, selector, name):
    path = os.path.join(EVIDENCE, name)
    os.makedirs(EVIDENCE, exist_ok=True)
    page.locator(selector).first.screenshot(path=path)
    return path


def shot(page, name, full=True):
    """full=True makes the window as tall as the page first, so a sticky bar sits at the true bottom instead of floating over the middle of a tall capture."""
    path = os.path.join(EVIDENCE, name)
    os.makedirs(EVIDENCE, exist_ok=True)
    if full:
        size = page.viewport_size
        height = page.evaluate('Math.max(document.documentElement.scrollHeight, document.body.scrollHeight)')
        page.set_viewport_size({'width': size['width'], 'height': min(int(height) + 8, 4000)})
        page.wait_for_timeout(250)
        page.evaluate('window.scrollTo(0, 0)')
        page.screenshot(path=path)
        page.set_viewport_size(size)
        page.wait_for_timeout(150)
    else:
        page.screenshot(path=path)
    return path
