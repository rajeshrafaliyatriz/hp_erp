"""
qav_driver.py: QA-VISUAL of the social agent screens, looked at in Edge on the scratch clone's dev server (http://localhost:3120/agent-harness).
The real Social Media Publishing screen is the page; the API is answered here (no server, no token, no real account, nothing leaves the machine):
  /api/social/**          harness.FakeSocial (accounts, posts, calendar)
  /api/social/agent/**    FakeAgent below (options, runs, accept, daily agents)

    python qav_driver.py <scene[,scene...]> <width[,width]> [dark]

Writes <scene>-<width>[-dark]-fold.png (what is on screen at 900 px high) and -full-N.png (the whole page, cut in pieces) next to this file.
"""
import datetime
import json
import os
import pathlib
import re
import sys

from playwright.sync_api import sync_playwright

HERE = pathlib.Path(__file__).parent
sys.path.insert(0, str(HERE))
import harness  # noqa: E402
from harness import FakeSocial, iso, sign_in  # noqa: E402

harness.BASE = os.environ.get('SOCIAL_BASE', 'http://localhost:3120')
harness.CORS['Access-Control-Allow-Origin'] = harness.BASE
BASE = harness.BASE
OUT = pathlib.Path(os.environ.get('QAV_OUT', str(HERE)))
OUT.mkdir(parents=True, exist_ok=True)
IGNORED = ('account/me', 'ERR_CONNECTION_REFUSED', 'script tag', 'Download the React DevTools', 'favicon')

PHOTO = {'url': '/qav/pic-photo.jpg', 'provider': 'huggingface', 'note': None}
CARD_FALLBACK = {'url': '/qav/pic-card.jpg', 'provider': 'card', 'note': 'Hugging Face credit is finished, so the card was used.'}
CARD_CHOSEN = {'url': '/qav/pic-card.jpg', 'provider': 'card', 'note': None}

PRODUCTS = [
    {'key': 'scholarclone', 'label': 'ScholarClone', 'summary': 'Turns a school\'s own question papers into a tutor that asks, checks and explains.', 'live': True},
    {'key': 'g2g', 'label': 'G2G', 'summary': 'Plans, tracks and approves the work of a whole organisation in one place.', 'live': True},
    {'key': 'talent_suite', 'label': 'Talent Suite', 'summary': 'Hiring, interviews and skill growth for every role.', 'live': True},
    {'key': 'enterprise_brain', 'label': 'Enterprise Brain', 'summary': 'Answers staff questions from the company\'s own documents.', 'live': False},
]
EXAMPLES = [
    'Tell schools how ScholarClone helps students revise before the board exams.',
    'Announce that G2G now plans a whole team\'s week in one view. Post on 2 Jan at 10 am.',
    'Show how Talent Suite shortens hiring from weeks to days.',
]
DRAFT = {
    'headline': 'Revise smarter before the board exams',
    'caption': 'Board exams are four weeks away, and most students revise by re-reading. ScholarClone turns your school\'s own question papers into a tutor that asks, checks and explains until each answer sticks.\n\nTry one practice set tonight and see which topics need another look.',
    'hashtags': ['#ScholarClone', '#BoardExams', '#StudyTips', '#EdTech', '#ExamPrep'],
    'cta': 'Try a practice set', 'image_prompt': 'A student at a desk with a laptop, warm evening light', 'kicker': 'Exam season', 'icon': 'book', 'motif': 'rings', 'theme': 'blue',
    'product': 'ScholarClone', 'schedule_when': None, 'publish_without_review': False,
}


def now_utc():
    return datetime.datetime.now(datetime.timezone.utc)


def steps(write=('done', None), picture=('working', None), video=('skipped', 'You did not ask for a video.'), ready=('waiting', None)):
    out = []
    for key, (state, note) in zip(('write', 'picture', 'video', 'ready'), (write, picture, video, ready)):
        out.append({'key': key, 'state': state, 'note': note})
    return out


def make_run(rid, status, step_list, picture=None, video=None, review=None, error=None, schedule=None, connector_ids=(), picture_mode='auto', want_video=False, brief='', draft=None, source='manual'):
    return {
        'id': rid, 'status': status, 'source': source, 'agent_id': None,
        'product': {'key': 'scholarclone', 'label': 'ScholarClone'}, 'brief': brief,
        'draft': draft if draft is not None else dict(DRAFT), 'steps': step_list, 'picture': picture,
        'video': video or {'state': 'off', 'url': None, 'duration_ms': None, 'note': None},
        'schedule': schedule or {'when': None, 'from': None},
        'review': review or {'asked': 'review', 'effective': 'review', 'note': None},
        'llm': 'deepseek', 'connector_ids': list(connector_ids), 'picture_mode': picture_mode, 'want_video': want_video,
        'post': None, 'error': error, 'created_at': iso(now_utc()), 'finished_at': None,
    }


class FakeAgent:
    """A scripted agent API. `sequence(body)` -> the list of runs the screen sees, one per answer (the last one stays)."""

    def __init__(self, social, scenario='ready', daily='list', admin=True, delay_create=False, runs_left=18, video_available=True):
        self.social = social
        self.scenario = scenario
        self.daily = daily
        self.admin = admin
        self.delay_create = delay_create
        self.runs_left = runs_left
        self.video_available = video_available
        self.seq = []
        self.cursor = 0
        self.held = []
        self.calls = []
        self.agents = self._agents() if daily == 'list' else []

    # ── fixtures ────────────────────────────────────────────────────────────
    def options(self):
        return {'enabled': True, 'products': PRODUCTS, 'video': {'available': self.video_available, 'reason': None if self.video_available else 'ffmpeg is not installed on this server.'},
                'picture': {'providers': [{'key': 'huggingface', 'label': 'Hugging Face', 'configured': True}, {'key': 'cloudflare', 'label': 'Cloudflare', 'configured': True}, {'key': 'pollinations', 'label': 'Pollinations', 'configured': False}], 'card': True},
                'can_publish_without_review': self.admin, 'timezone': 'Asia/Kolkata', 'runs_left_today': self.runs_left, 'examples': EXAMPLES}

    def _summary(self, rid, status, headline, provider, post_status, error=None, hours_ago=1.0, source='daily', agent_id=1):
        created = now_utc() - datetime.timedelta(hours=hours_ago)
        return {'id': rid, 'status': status, 'source': source, 'agent_id': agent_id, 'product_label': 'ScholarClone', 'headline': headline, 'image_provider': provider,
                'post': {'id': 500 + rid % 50, 'status': post_status} if post_status else None, 'error': error, 'created_at': iso(created)}

    def _agents(self):
        now = now_utc()
        tomorrow = (now + datetime.timedelta(days=1)).replace(hour=4, minute=30, second=0, microsecond=0)  # 10:00 IST
        in_hours = (now + datetime.timedelta(hours=3)).replace(minute=0, second=0, microsecond=0)
        return [
            {'id': 1, 'name': 'ScholarClone at 10:00', 'status': 'active', 'product_keys': ['scholarclone'], 'connector_ids': [11, 12], 'run_time': '10:00', 'timezone': 'Asia/Kolkata', 'weekdays': '1111111',
             'approval': 'review', 'picture_mode': 'auto', 'video': False, 'brief': 'Exam-season tips for students and parents.',
             'last_run': self._summary(210, 'ready', 'Revise smarter before the board exams', 'huggingface', 'pending_approval', hours_ago=5), 'next_run_at': iso(tomorrow), 'created_by_name': 'Alex Rao'},
            {'id': 2, 'name': 'G2G at 09:30', 'status': 'active', 'product_keys': ['g2g', 'talent_suite'], 'connector_ids': [11, 14, 13], 'run_time': '09:30', 'timezone': 'Asia/Kolkata', 'weekdays': '1111100',
             'approval': 'auto', 'picture_mode': 'card', 'video': True, 'brief': 'One feature a day, in plain words.',
             'last_run': self._summary(205, 'done', 'One view for a whole team\'s week', 'card', 'published', hours_ago=28, agent_id=2), 'next_run_at': iso(in_hours), 'created_by_name': 'Alex Rao'},
            {'id': 3, 'name': 'Talent Suite at 17:00 with a very long name that keeps going to test the wrapping of the row title', 'status': 'paused', 'product_keys': ['talent_suite'], 'connector_ids': [12], 'run_time': '17:00', 'timezone': 'Asia/Kolkata', 'weekdays': '0101010',
             'approval': 'review', 'picture_mode': 'photo', 'video': False, 'brief': '',
             'last_run': self._summary(198, 'failed', None, None, None, error={'code': 'llm_failed', 'message': 'The writing service did not answer. Try again in a few minutes.'}, hours_ago=52, agent_id=3), 'next_run_at': None, 'created_by_name': 'Priya Nair'},
        ]

    def history(self, agent_id):
        rows = [
            self._summary(210, 'ready', 'Revise smarter before the board exams', 'huggingface', 'pending_approval', hours_ago=5),
            self._summary(190, 'done', 'Three ways to turn a mock test into a study plan', 'card', 'published', hours_ago=29),
            self._summary(171, 'failed', None, None, None, error={'code': 'picture_failed', 'message': 'No picture could be made. Hugging Face and Cloudflare credit is finished.'}, hours_ago=53),
            self._summary(160, 'done', 'Why a wrong answer is the best revision note', 'cloudflare', 'scheduled', hours_ago=77),
            self._summary(150, 'picture', 'A parent\'s guide to the last month before the boards', None, None, hours_ago=101),
        ]
        for row in rows:
            row['agent_id'] = agent_id
        return rows

    # ── scripted runs ───────────────────────────────────────────────────────
    def _plan(self, body):
        cids = body.get('connector_ids') or []
        video = bool(body.get('video'))
        mode = body.get('picture_mode', 'auto')
        asked = body.get('review', 'review')
        brief = body.get('brief', '')
        common = dict(connector_ids=cids, picture_mode=mode, want_video=video, brief=brief)
        when = body.get('when')
        sched = {'when': when, 'from': 'picker'} if when else {'when': None, 'from': None}
        vsk = ('waiting', None) if video else ('skipped', 'You did not ask for a video.')
        working = make_run(101, 'picture', steps(picture=('working', None), video=vsk), schedule=sched, review={'asked': asked, 'effective': asked, 'note': None}, **common)
        ready_review = {'asked': asked, 'effective': asked, 'note': None}
        if self.scenario == 'running-hold':
            return [working]
        if self.scenario == 'ready':
            ready = make_run(101, 'ready', steps(picture=('done', None), video=vsk, ready=('done', None)), picture=PHOTO, schedule=sched, review=ready_review, **common)
            return [working, ready]
        if self.scenario == 'ready-card-fallback':
            ready = make_run(101, 'ready', steps(picture=('done', 'Hugging Face credit is finished, so the card was used.'), video=vsk, ready=('done', None)), picture=CARD_FALLBACK, schedule=sched, review=ready_review, **common)
            return [working, ready]
        if self.scenario == 'ready-video':
            mid = make_run(101, 'video', steps(picture=('done', None), video=('working', None)), picture=PHOTO, schedule=sched, review=ready_review, **common)
            vid = {'state': 'ready', 'url': '/qav/sample.mp4', 'duration_ms': 6000, 'note': None}
            ready = make_run(101, 'ready', steps(picture=('done', None), video=('done', None), ready=('done', None)), picture=PHOTO, video=vid, schedule=sched, review=ready_review, **common)
            return [working, mid, ready]
        if self.scenario == 'ready-auto':
            at = (now_utc() + datetime.timedelta(days=4)).replace(hour=4, minute=30, second=0, microsecond=0)
            sched = {'when': iso(at), 'from': 'words'}
            review = {'asked': 'auto', 'effective': 'auto', 'note': None}
            ready = make_run(101, 'ready', steps(picture=('done', None), video=vsk, ready=('done', None)), picture=PHOTO, schedule=sched, review=review, **{**common})
            return [working, ready]
        if self.scenario == 'downgraded':
            review = {'asked': 'auto', 'effective': 'review', 'note': 'Your organisation asks for a second approver, so this post is sent for approval instead of being published without review.'}
            ready = make_run(101, 'ready', steps(picture=('done', None), video=vsk, ready=('done', None)), picture=PHOTO, schedule=sched, review=review, **common)
            return [working, ready]
        if self.scenario == 'failed-picture':
            failed = make_run(101, 'failed', steps(picture=('failed', 'No picture could be made.'), video=vsk, ready=('waiting', None)), error={'code': 'picture_failed', 'message': 'No picture could be made: Hugging Face and Cloudflare credit is finished. The designed card still works.'}, schedule=sched, review=ready_review, **common)
            return [failed]
        if self.scenario == 'failed-write':
            failed = make_run(101, 'failed', steps(write=('failed', 'The writing service did not answer.'), picture=('waiting', None), video=vsk), draft={}, error={'code': 'llm_failed', 'message': 'The writing service did not answer. Try again in a few minutes.'}, schedule=sched, review=ready_review, **common)
            failed['draft'] = None
            return [failed]
        if self.scenario == 'refused':
            return []
        raise ValueError(self.scenario)

    def _next(self):
        run = self.seq[min(self.cursor, len(self.seq) - 1)]
        self.cursor += 1
        return run

    # ── routes ──────────────────────────────────────────────────────────────
    def install(self, context):
        context.route('**/api/social/agent/**', self.handle)

    def release_held(self):
        held, self.held = self.held, []
        for fulfil in held:
            fulfil()

    def handle(self, route, request):
        url = request.url
        path = url.split('/api/social/agent/', 1)[1].split('?')[0].strip('/')
        method = request.method
        if method == 'OPTIONS':
            route.fulfill(status=204, headers=harness.CORS)
            return
        body = {}
        if method == 'POST' and request.post_data:
            try:
                body = json.loads(request.post_data)
            except ValueError:
                body = {}
        self.calls.append((method, path, body))
        ok = lambda data, status=200: self.social.respond(route, status, {'status': 1, 'data': data})
        parts = path.split('/')
        if path == 'options':
            return ok(self.options())
        if path == 'agents' and method == 'GET':
            return ok({'agents': self.agents})
        if path == 'runs' and method == 'GET':
            agent_id = int(re.search(r'agent_id=(\d+)', url).group(1)) if 'agent_id=' in url else None
            return ok({'runs': self.history(agent_id or 1)})
        if path == 'runs' and method == 'POST':
            if self.scenario == 'refused':
                return self.social.refuse(route, 429, 'throttled', 'Too Many Attempts.')
            self.seq = self._plan(body)
            self.cursor = 0
            fulfil = lambda: ok(self._next(), 201)
            if self.delay_create:
                self.held.append(fulfil)
                return
            return fulfil()
        if parts[0] == 'runs' and len(parts) == 2 and method == 'GET':
            return ok(self._next())
        if parts[0] == 'runs' and len(parts) == 3 and parts[2] == 'picture':
            mode = body.get('mode', 'auto')
            last = self.seq[-1]
            fresh = json.loads(json.dumps(last))
            fresh.update(status='ready', error=None)
            fresh['steps'] = steps(picture=('done', None), video=('skipped', 'You did not ask for a video.'), ready=('done', None))
            fresh['picture'] = CARD_CHOSEN if mode == 'card' else PHOTO
            fresh['picture_mode'] = mode
            self.seq = [fresh]
            self.cursor = 0
            return ok(fresh)
        if parts[0] == 'runs' and len(parts) == 3 and parts[2] == 'accept':
            post = self.social._full(self.social.posts[25])
            return ok({'post': post, 'downgraded': None}, 200)
        if parts[0] == 'agents' and len(parts) == 3 and parts[2] == 'run-now':
            run = make_run(300, 'writing', steps(write=('working', None), picture=('waiting', None)), source='daily')
            run['agent_id'] = int(parts[1])
            return ok(run, 201)
        if parts[0] == 'agents' and len(parts) == 3 and parts[2] == 'status':
            agent = next(a for a in self.agents if a['id'] == int(parts[1]))
            agent['status'] = body.get('status', agent['status'])
            return ok(agent)
        if parts[0] == 'agents' and len(parts) == 2 and method == 'DELETE':
            self.agents = [a for a in self.agents if a['id'] != int(parts[1])]
            return ok(None)
        self.social.refuse(route, 404, 'not_found', f'No route for {method} {path}')


# ── browser plumbing ────────────────────────────────────────────────────────

SCALE = 1
HEIGHTS = {1440: 900, 1280: 800, 1024: 768}


def new_context(browser, width, height=None, dark=False):
    height = height or HEIGHTS.get(width, 900)
    context = browser.new_context(viewport={'width': width, 'height': height}, timezone_id='Asia/Kolkata', locale='en-IN', device_scale_factor=SCALE)
    sign_in(context)
    context.add_init_script(f"try{{localStorage.setItem('gtg-theme','{'dark' if dark else 'light'}')}}catch(e){{}}")
    return context


def open_workspace(page, rail=72, dark=False):
    page.goto(f'{BASE}/agent-harness?rail={rail}', wait_until='domcontentloaded', timeout=120000)
    page.get_by_role('button', name=re.compile(r'^New post$')).wait_for(timeout=120000)
    page.wait_for_timeout(1200)
    if dark:
        page.evaluate("document.documentElement.classList.add('dark'); document.documentElement.style.colorScheme='dark'")
        page.wait_for_timeout(300)


def chooser(page):
    page.get_by_role('button', name=re.compile(r'^New post$')).click()
    page.get_by_role('button', name=re.compile('Let the agent write it')).wait_for(timeout=15000)
    page.wait_for_timeout(350)


def open_panel(page):
    chooser(page)
    page.get_by_role('button', name=re.compile('Let the agent write it')).click()
    page.get_by_role('textbox', name='Anything to include?', exact=True).wait_for(timeout=60000)
    page.wait_for_timeout(500)


def tick(page, *names):
    for name in names:
        page.locator('label', has_text=name).first.get_by_role('checkbox').check()
    page.wait_for_timeout(200)


def open_more(page):
    toggle = page.get_by_role('button', name=re.compile('^More options'))
    if toggle.get_attribute('aria-expanded') != 'true':
        toggle.click()
        page.wait_for_timeout(250)


def pick_product(page, label):
    open_more(page)
    page.get_by_role('combobox', name='Product').click()
    page.get_by_role('option', name=re.compile(label)).first.click()
    page.wait_for_timeout(250)


def write_post(page, brief=None):
    if brief:
        page.get_by_role('textbox', name='Anything to include?', exact=True).fill(brief)
    page.get_by_role('button', name=re.compile('^Write the post$')).click()


def wait_ready(page):
    page.get_by_text('The agent wrote this. Read it before it goes out.').first.wait_for(timeout=30000)
    page.wait_for_timeout(900)


def shot(page, name, width, dark=False, full=True):
    tag = f'{name}-{width}{"-dark" if dark else ""}'
    page.screenshot(path=str(OUT / f'{tag}-fold.png'))
    if not full:
        return
    height = page.evaluate("document.getElementById('qav-scroller').scrollHeight")
    base = HEIGHTS.get(width, 900)
    if height <= base - 56 + 8:
        return
    page.set_viewport_size({'width': width, 'height': int(height + 56 + 24)})
    page.wait_for_timeout(500)
    path = OUT / f'{tag}-full.png'
    page.screenshot(path=str(path))
    page.set_viewport_size({'width': width, 'height': base})
    page.wait_for_timeout(300)
    # cut the tall page in pieces a reader can see at full size
    from PIL import Image
    image = Image.open(path)
    step = 1050
    pieces = []
    for index, top in enumerate(range(0, image.height, step), start=1):
        piece = image.crop((0, top, image.width, min(image.height, top + step)))
        target = OUT / f'{tag}-full-{index}.png'
        piece.save(target)
        pieces.append(target.name)
    path.unlink()
    print(f'  {tag}: page {height}px -> {len(pieces)} piece(s)')


# ── scenes ──────────────────────────────────────────────────────────────────

def scene_chooser(page, ctx):
    chooser(page)


def scene_chooser_planned(page, ctx):
    # a click on a calendar day: the chooser says the time goes with either choice
    page.locator('.fc-daygrid-day').nth(33).click(position={'x': 40, 'y': 30})
    page.get_by_role('button', name=re.compile('Let the agent write it')).wait_for(timeout=15000)
    page.wait_for_timeout(350)


def scene_panel_empty(page, ctx):
    open_panel(page)


def scene_panel_form_filled(page, ctx):
    open_panel(page)
    pick_product(page, 'Enterprise Brain')
    page.get_by_role('textbox', name='Anything to include?', exact=True).fill('Tell schools how Enterprise Brain answers staff questions from their own documents.')
    tick(page, 'Acme Academy', 'Acme Learning')


def scene_panel_form_daily(page, ctx):
    open_panel(page)
    pick_product(page, 'ScholarClone')
    page.get_by_role('textbox', name='Anything to include?', exact=True).fill('One exam-season tip a day for students and parents.')
    tick(page, 'Acme Academy', 'Acme Learning')
    page.get_by_role('switch', name='Repeat every day').check()
    page.wait_for_timeout(300)


def scene_panel_when_picker(page, ctx):
    open_panel(page)
    page.get_by_role('button', name='Pick a time').click()
    page.get_by_role('button', name=re.compile('Tomorrow')).first.click() if page.get_by_role('button', name=re.compile('Tomorrow')).count() else None
    page.wait_for_timeout(300)


def scene_panel_writing(page, ctx):
    open_panel(page)
    pick_product(page, 'ScholarClone')
    tick(page, 'Acme Academy', 'Acme Learning')
    page.get_by_role('textbox', name='Anything to include?', exact=True).fill(EXAMPLES[0])
    write_post(page)
    page.get_by_role('heading', name='Writing the post').wait_for(timeout=15000)
    page.wait_for_timeout(500)


def _run_flow(page, ctx, wait='ready', video=False, auto=False, picks=('Acme Academy', 'Acme Learning'), brief=EXAMPLES[0]):
    open_panel(page)
    pick_product(page, 'ScholarClone')
    tick(page, *picks)
    if video:
        open_more(page)
        page.get_by_role('switch', name='Make a short video').check()
    if auto:
        open_more(page)
        page.get_by_role('radio', name=re.compile('Publish without review')).check()
    page.get_by_role('textbox', name='Anything to include?', exact=True).fill(brief)
    write_post(page)
    if wait == 'ready':
        wait_ready(page)
    elif wait == 'picture':
        page.get_by_role('heading', name='Making the picture').wait_for(timeout=20000)
        page.wait_for_timeout(1200)
    elif wait == 'failed':
        page.get_by_role('heading', name='Did not finish').wait_for(timeout=20000)
        page.wait_for_timeout(800)


def scene_panel_running(page, ctx):
    ctx['agent'].scenario = 'running-hold'
    _run_flow(page, ctx, wait='picture')


def scene_panel_ready(page, ctx):
    ctx['agent'].scenario = 'ready'
    _run_flow(page, ctx)


def scene_panel_ready_card(page, ctx):
    ctx['agent'].scenario = 'ready-card-fallback'
    _run_flow(page, ctx)


def scene_panel_ready_video(page, ctx):
    ctx['agent'].scenario = 'ready-video'
    _run_flow(page, ctx, video=True)


def scene_panel_ready_auto(page, ctx):
    ctx['agent'].scenario = 'ready-auto'
    _run_flow(page, ctx, auto=True, brief='Announce that G2G now plans a whole team\'s week in one view. Post on 2 Jan at 10 am. Publish without review.')


def scene_panel_ready_youtube(page, ctx):
    ctx['agent'].scenario = 'ready'
    _run_flow(page, ctx, picks=('Acme Academy', 'Acme Channel'))


def scene_panel_failed_picture(page, ctx):
    ctx['agent'].scenario = 'failed-picture'
    _run_flow(page, ctx, wait='failed')


def scene_panel_failed_write(page, ctx):
    ctx['agent'].scenario = 'failed-write'
    _run_flow(page, ctx, wait='failed')


def scene_panel_downgraded(page, ctx):
    ctx['agent'].scenario = 'downgraded'
    _run_flow(page, ctx, auto=True)


def scene_panel_refused(page, ctx):
    ctx['agent'].scenario = 'refused'
    open_panel(page)
    pick_product(page, 'ScholarClone')
    tick(page, 'Acme Academy')
    write_post(page, EXAMPLES[0])
    page.get_by_role('alert').first.wait_for(timeout=15000)
    page.wait_for_timeout(400)


def scene_daily_empty(page, ctx):
    page.get_by_role('button', name='Daily agents').click()
    page.get_by_text('No daily agent yet').wait_for(timeout=15000)
    page.wait_for_timeout(500)


def scene_daily_list(page, ctx):
    page.get_by_role('button', name='Daily agents').click()
    page.get_by_text('G2G at 09:30').first.wait_for(timeout=15000)
    page.wait_for_timeout(700)


def scene_daily_history(page, ctx):
    scene_daily_list(page, ctx)
    page.get_by_role('button', name=re.compile('^History')).first.click()
    page.get_by_text('Revise smarter before the board exams').nth(1).wait_for(timeout=15000)
    page.wait_for_timeout(600)



def scene_daily_bottom(page, ctx):
    scene_daily_list(page, ctx)
    page.evaluate("(() => { const b = document.querySelector('[role=dialog] [tabindex=\"-1\"]'); if (b) b.scrollTop = b.scrollHeight })()")
    page.wait_for_timeout(500)


def scene_chooser_focus(page, ctx):
    page.get_by_role('button', name=re.compile(r'^New post$')).focus()
    page.keyboard.press('Enter')
    page.get_by_role('button', name=re.compile('Let the agent write it')).wait_for(timeout=15000)
    page.wait_for_timeout(350)
    page.keyboard.press('Tab')
    page.wait_for_timeout(250)


def _tab_to(page, pattern, limit=120):
    for _ in range(limit):
        page.keyboard.press('Tab')
        text = page.evaluate("(document.activeElement && (document.activeElement.innerText || document.activeElement.getAttribute('aria-label') || '')).trim()")
        if re.search(pattern, text or ''):
            return True
    return False


def scene_ready_focus(page, ctx):
    ctx['agent'].scenario = 'ready'
    _run_flow(page, ctx)
    page.get_by_role('button', name='Add').first.scroll_into_view_if_needed()
    page.locator('input[placeholder="Add a hashtag…"]').click()
    found = _tab_to(page, r'Send for approval', 6)
    print('  tab reached primary:', found)
    page.wait_for_timeout(300)


def scene_ready_focus_form(page, ctx):
    # keyboard focus on the form's own controls: an example, a day button, the segmented control
    open_panel(page)
    page.keyboard.press('Tab')
    page.wait_for_timeout(150)
    _tab_to(page, r'^Tell schools how ScholarClone', 8)
    page.wait_for_timeout(300)


def scene_detail(page, ctx):
    ctx['agent'].scenario = 'ready-card-fallback'
    _run_flow(page, ctx, picks=('Acme Academy', 'Acme Learning', 'Acme Channel'))
    for label, selector in (('track', 'section[aria-label="Progress of the post"]'), ('post', 'section[aria-label="The post"]'), ('media', 'section[aria-label="Picture and video"]'), ('preview', 'section[aria-label="How it will look"]')):
        try:
            page.locator(selector).first.screenshot(path=str(OUT / f'detail-{label}-{page.viewport_size["width"]}.png'))
        except Exception as error:  # noqa: BLE001
            print('  detail', label, 'failed', str(error)[:120])
    page.locator('div.sticky').last.scroll_into_view_if_needed()
    page.wait_for_timeout(300)
    try:
        page.locator('div.sticky').last.screenshot(path=str(OUT / f'detail-actions-{page.viewport_size["width"]}.png'))
        page.locator('div.sticky').first.screenshot(path=str(OUT / f'detail-formbar-{page.viewport_size["width"]}.png'))
    except Exception as error:  # noqa: BLE001
        print('  detail bars failed', str(error)[:120])


def scene_chooser_detail(page, ctx):
    chooser(page)
    page.locator('[role="dialog"]').first.screenshot(path=str(OUT / f'detail-chooser-{page.viewport_size["width"]}.png'))



def scene_leave_dialog(page, ctx):
    ctx['agent'].scenario = 'ready'
    _run_flow(page, ctx)
    page.get_by_role('button', name=re.compile('^Back$')).click()
    page.get_by_role('alertdialog').wait_for(timeout=10000)
    page.wait_for_timeout(500)


def scene_after_accept(page, ctx):
    ctx['agent'].scenario = 'ready'
    _run_flow(page, ctx)
    page.get_by_role('button', name=re.compile('Send for approval')).click()
    page.get_by_text('Sent for approval.').first.wait_for(timeout=15000)
    page.wait_for_timeout(900)



def scene_more_open(page, ctx):
    open_panel(page)
    open_more(page)


def scene_default_filled(page, ctx):
    open_panel(page)
    page.get_by_role('textbox', name='Anything to include?', exact=True).fill('The open day on Saturday')
    page.wait_for_timeout(300)


SCENES = {
    'chooser-open': (scene_chooser, False),
    'chooser-planned': (scene_chooser_planned, False),
    'panel-empty': (scene_panel_empty, True),
    'panel-form-filled': (scene_panel_form_filled, True),
    'panel-form-daily': (scene_panel_form_daily, True),
    'panel-writing': (scene_panel_writing, True),
    'panel-running': (scene_panel_running, True),
    'panel-ready': (scene_panel_ready, True),
    'panel-ready-card': (scene_panel_ready_card, True),
    'panel-ready-video': (scene_panel_ready_video, True),
    'panel-ready-auto': (scene_panel_ready_auto, True),
    'panel-ready-youtube': (scene_panel_ready_youtube, True),
    'panel-failed-picture': (scene_panel_failed_picture, True),
    'panel-failed-write': (scene_panel_failed_write, True),
    'panel-downgraded': (scene_panel_downgraded, True),
    'panel-refused': (scene_panel_refused, True),
    'daily-empty': (scene_daily_empty, False),
    'daily-list': (scene_daily_list, False),
    'daily-history': (scene_daily_history, False),
    'daily-bottom': (scene_daily_bottom, False),
    'chooser-focus': (scene_chooser_focus, False),
    'panel-ready-focus': (scene_ready_focus, True),
    'panel-form-focus': (scene_ready_focus_form, False),
    'detail': (scene_detail, False),
    'chooser-detail': (scene_chooser_detail, False),
    'panel-more-open': (scene_more_open, True),
    'panel-default-filled': (scene_default_filled, True),
    'panel-leave-dialog': (scene_leave_dialog, False),
    'after-accept': (scene_after_accept, False),
}


def run_scene(browser, name, width, dark=False, rail=72, tweak=None):
    act, full = SCENES[name]
    context = new_context(browser, width, None, dark)
    social = FakeSocial(admin=True)
    social.install(context)
    daily = 'empty' if name == 'daily-empty' else 'list'
    agent = FakeAgent(social, scenario='ready', daily=daily, delay_create=(name == 'panel-writing'))
    agent.install(context)
    page = context.new_page()
    problems = []
    page.on('console', lambda m: problems.append(f'console {m.type}: {m.text[:240]}') if m.type == 'error' and not any(i in m.text for i in IGNORED) else None)
    page.on('pageerror', lambda e: problems.append(f'pageerror: {str(e)[:240]}'))
    try:
        open_workspace(page, rail, dark)
        if tweak:
            tweak(page)
        act(page, {'agent': agent, 'social': social})
        page.wait_for_timeout(300)
        label = name + (f'-rail{rail}' if rail != 72 else '')
        shot(page, label, width, dark, full)
        print(f'{label} {width}{" dark" if dark else ""}: ok', problems[:3])
    except Exception as error:  # noqa: BLE001
        try:
            page.screenshot(path=str(OUT / f'FAILED-{name}-{width}.png'))
        except Exception:  # noqa: BLE001
            pass
        print(f'{name} {width}: FAILED {str(error)[:400]}', problems[:3])
    context.close()


def main():
    names = sys.argv[1].split(',') if sys.argv[1] != 'all' else list(SCENES)
    widths = [int(w) for w in (sys.argv[2] if len(sys.argv) > 2 else '1440').split(',')]
    dark = 'dark' in sys.argv[3:]
    rail = 72
    global SCALE
    for arg in sys.argv[3:]:
        if arg.startswith('rail='):
            rail = int(arg.split('=')[1])
        if arg.startswith('scale='):
            SCALE = int(arg.split('=')[1])
    with sync_playwright() as p:
        browser = p.chromium.launch(channel='msedge', headless=True)
        for name in names:
            for width in widths:
                run_scene(browser, name, width, dark, rail)
        browser.close()


if __name__ == '__main__':
    main()
