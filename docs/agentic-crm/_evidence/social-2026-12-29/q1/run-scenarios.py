"""Q1: the back-end end-to-end rehearsal of Social Media Publishing round 2, scenarios A to J.

    python stack.py start ; python stack.py proof ; python stack.py seed
    python run-scenarios.py [A B C ...]            (no letters = all)       then:   python stack.py cleanup ; python stack.py stop

It drives the REAL Laravel server (127.0.0.1:8100), the REAL scheduler command (`artisan social:publish-due`), the REAL dev database (tenant 99502 only) and the stand-in
platform server (127.0.0.1:8200); it asserts the API answers, the database rows (read through dbh.php) and what the stand-in saw.  One request at a time.
It prints one line per scenario and writes run-output-<time>.txt, stand-in-log-<time>.json, scenario-table-<time>.txt next to itself.  Nothing here prints a token.
"""
import hashlib
import json
import pathlib
import re
import sys
import time
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from datetime import timedelta, timezone

import q1env
import media_fixtures
from q1env import Q1, SCRATCH, TENANT, MEDIA
from q1lib import (Abort, Api, Scn, StandIn, dbh, iso, li_escape, parse, run_due, run_scenario, sel, shape, utcnow)

q1env.utf8_stdout()
STAMP = time.strftime('%Y%m%d-%H%M%S')
OUT = Q1 / f'run-output-{STAMP}.txt'
NONCE = time.strftime('%H%M%S')
API = Api(log_file=str(Q1 / f'api-calls-{STAMP}.log'))
SI = StandIn()
MANIFEST = json.loads((Q1 / 'seed-manifest.json').read_text(encoding='utf-8'))
CON = MANIFEST['connector_ids']                      # key -> connector id
ACC = {'fb': '9990000000001', 'ig': '9990000000002', 'li': '9990000000003', 'off': '9990000000004'}
KEYS = {'fb': 'facebook', 'ig': 'instagram', 'li': 'linkedin', 'off': 'facebook_off'}
FAKE = json.loads((Q1 / 'fake-platform-tokens.secret').read_text(encoding='utf-8'))
FP = {}
for _id, info in FAKE.items():
    short = {v: k for k, v in KEYS.items()}[info['key']]
    FP[short] = {'read': q1env.fingerprint(info['read']), 'publish': q1env.fingerprint(info['publish']) if info['publish'] else None}
MEDIA_DIR = SCRATCH / 'media'
FILES = media_fixtures.make_all(str(MEDIA_DIR))
MIMES = {'.jpg': 'image/jpeg', '.png': 'image/png', '.mp4': 'video/mp4', '.mov': 'video/quicktime', '.gif': 'image/gif'}
SESSION_LINES = []


def say(text=''):
    print(text, flush=True)
    SESSION_LINES.append(text)


# ---------------------------------------------------------------- small helpers
def fileparts(name):
    p = MEDIA_DIR / name
    return (name, p.read_bytes(), MIMES[p.suffix])


def mk(role, message, accounts, image=None, video=None, link=None, planned=None, expect=201, extra_fields=None):
    fields = [('message', message)] + [('connector_ids[]', str(CON[KEYS[a]])) for a in accounts]
    if link:
        fields.append(('link_url', link))
    if planned:
        fields.append(('planned_for', planned))
    fields += (extra_fields or [])
    files = []
    if image:
        files.append(('image', fileparts(image)))
    if video:
        files.append(('video', fileparts(video)))
    r = API.call(role, 'POST', '/api/social/posts', fields=fields, files=files)
    if expect is not None and r.status != expect:
        raise Abort(f'creating the post answered {r.status} (wanted {expect}): {r.body}')
    return r


def post_call(role, pid, action, body=None):
    return API.call(role, 'POST', f'/api/social/posts/{pid}/{action}', json_body=body)


def submit(pid, role='writer'):
    return post_call(role, pid, 'submit')


def approve(pid, content_hash, role='admin'):
    return post_call(role, pid, 'approve', {'content_hash': content_hash})


def release(pid, when, role='admin'):
    return post_call(role, pid, 'release', {'when': when})


def schedule(pid, at, role='admin'):
    return post_call(role, pid, 'schedule', {'scheduled_for': at})


def get(pid, role='admin'):
    return API.call(role, 'GET', f'/api/social/posts/{pid}')


def actions(data):
    return [e['action'] for e in data['events']]


def tgt(data, key):
    for t in data['targets']:
        if t['connector_id'] == CON[KEYS[key]]:
            return t
    raise Abort(f'no target for {key}')


def posts_of(entries, key, tail):
    return sel(entries, 'POST', rf'/{ACC[key]}/{tail}$')


def only_auth_publish(s, entry, key, what):
    s.eq(entry['auth']['fp'], FP[key]['publish'], f'{what}: the call carries the PUBLISH token')
    s.ck(entry['auth']['fp'] != FP[key]['read'], f'{what}: the call must not carry the READ token')


def sha_of(name):
    return FILES[name]['sha256']


def media_url_ok(s, data, name):
    m = data['media']
    s.ck(m is not None and m['url'].startswith(f'{MEDIA}/public/g2g_social/{TENANT}/'), f'media url {m and m["url"]} is under the local media server')
    s.eq(m['size'], FILES[name]['bytes'], 'media size')
    return m


def nothing_sent(s, since, what):
    E = SI.entries(since)
    s.eq(shape(E), [], f'{what}: the stand-in must have seen nothing')


def fb_page_posts(E):
    return posts_of(E, 'fb', 'feed') + posts_of(E, 'fb', 'photos') + posts_of(E, 'fb', 'videos')


# ================================================================ A
def scn_A(s):
    st = SI.last()
    text = f'E2E-A {NONCE} Facebook text: admissions are open for 2027.'
    post = mk('writer', text, ['fb']).data
    pid = post['id']
    s.eq(post['status'], 'draft', 'a new post is a draft')
    s.eq([t['status'] for t in post['targets']], ['pending'], 'one pending target')
    r = submit(pid)
    s.eq((r.status, r.data['status']), (200, 'pending_approval'), 'submit')
    r = release(pid, 'now')
    s.eq(r.status, 200, 'release now')
    d = r.data
    s.eq(d['status'], 'published', 'post published')
    t = tgt(d, 'fb')
    s.eq(t['status'], 'published', 'target published')
    s.ck(str(t['permalink']).startswith('https://www.facebook.com/'), f'permalink saved ({t["permalink"]})')
    s.eq(actions(d), ['created', 'submitted', 'approved', 'publish_now', 'publish_started', 'published'], 'history in the right order')
    s.eq(next(e['detail'] for e in d['events'] if e['action'] == 'approved'), 'Approved while scheduling.', 'approval detail')
    E = SI.entries(st)
    feeds = posts_of(E, 'fb', 'feed')
    s.eq(len(feeds), 1, 'exactly one feed POST reached the stand-in')
    if feeds:
        s.eq(feeds[0]['body'], {'message': text}, 'the feed call carries the words and nothing else')
        only_auth_publish(s, feeds[0], 'fb', 'feed call')
    s.eq([x for x in shape(E)], ['POST /v/#/feed', 'GET /v/#_#?fields=permalink_url'], 'the whole conversation: the visible call, then the permalink read')
    row = dbh('post', pid)
    rt = row['targets'][0]
    s.eq((rt['status'], rt['attempts'], rt['error_code']), ('published', 1, None), 'row: published once, no error word')
    s.ck(rt['publish_started_at'] is not None and re.fullmatch(rf'{ACC["fb"]}_\d+', str(rt['external_post_id'])), f'row: publish started was written, external id {rt["external_post_id"]}')
    s.eq(row['status'], 'published', 'row: post status')
    # no second send, by hand or by the clock
    r = release(pid, 'now')
    s.eq((r.status, r.code), (409, 'wrong_status'), 'a second release is refused')
    r = post_call('admin', pid, 'publish')
    s.eq(r.status, 409, 'publish on a published post is refused')
    p, rec, _ = run_due('A')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'the scheduler did not send it again')


# ================================================================ B
def scn_B(s):
    # ---- B1 Facebook image (JPEG, then PNG)
    st = SI.last()
    text = f'E2E-B1 {NONCE} Facebook photo'
    d = mk('writer', text, ['fb'], image='pic.jpg').data
    m = media_url_ok(s, d, 'pic.jpg')
    s.eq((m['kind'], m['mime'], m['width'], m['height']), ('image', 'image/jpeg', 1080, 1080), 'image facts read from the file')
    s.eq(d['image_url'], m['url'], 'image_url equals media.url')
    r = release(d['id'], 'now')
    s.eq((r.status, r.data['status']), (200, 'published'), 'B1 facebook image published')
    E = SI.entries(st)
    ph = posts_of(E, 'fb', 'photos')
    s.eq(len(ph), 1, 'B1 one photos POST')
    if ph:
        s.eq((ph[0]['body'].get('url'), ph[0]['body'].get('caption')), (m['url'], text), 'B1 photo call carries the address and the caption')
        s.eq(ph[0]['media_fetch']['sha256'], sha_of('pic.jpg'), 'B1 what the platform fetched is the uploaded file (sha256)')
        s.eq(ph[0]['media_fetch']['ctype'], 'image/jpeg', 'B1 served as image/jpeg')
        only_auth_publish(s, ph[0], 'fb', 'B1')
    s.eq(len(fb_page_posts(E)), 1, 'B1 nothing else was posted')
    t = tgt(r.data, 'fb')
    s.ck(re.fullmatch(rf'{ACC["fb"]}_\d+', str(dbh('post', d['id'])['targets'][0]['external_post_id'])), 'B1 external id is the post_id of the photo')
    st = SI.last()
    d = mk('writer', f'E2E-B1b {NONCE} Facebook PNG', ['fb'], image='pic.png').data
    r = release(d['id'], 'now')
    s.eq((r.status, r.data['status']), (200, 'published'), 'B1b a PNG is accepted by Facebook')
    ph = posts_of(SI.entries(st), 'fb', 'photos')
    s.eq([x['media_fetch']['ctype'] for x in ph], ['image/png'], 'B1b fetched as image/png')

    # ---- B2 Instagram image: PNG refused before anything is sent, JPEG published in two steps
    st = SI.last()
    d = mk('writer', f'E2E-B2 {NONCE} Instagram PNG', ['ig'], image='pic.png').data
    r = submit(d['id'])
    s.eq((r.status, r.code), (422, 'instagram_needs_jpeg'), 'B2 submit refuses a PNG for Instagram')
    s.eq([(v['code'], v['platform']) for v in (r.body.get('violations') or [])], [('instagram_needs_jpeg', 'instagram_business')], 'B2 violations list at submit')
    r = release(d['id'], 'now')
    s.eq((r.status, r.code), (422, 'instagram_needs_jpeg'), 'B2 release refuses it too')
    nothing_sent(s, st, 'B2 PNG')
    s.eq(get(d['id']).data['status'], 'draft', 'B2 the PNG post stays a draft')
    st = SI.last()
    text = f'E2E-B2b {NONCE} Instagram photo'
    d = mk('writer', text, ['ig'], image='pic.jpg').data
    r = release(d['id'], 'now')
    s.eq((r.status, r.data['status']), (200, 'published'), 'B2b instagram image published')
    E = SI.entries(st)
    s.eq(shape(E), ['POST /v/#/media', 'GET /v/#?fields=status_code,status', 'POST /v/#/media_publish', 'GET /v/#?fields=permalink'], 'B2b container, status, publish, permalink: once each')
    c = posts_of(E, 'ig', 'media')
    if c:
        s.eq((c[0]['body'].get('image_url'), c[0]['body'].get('caption')), (d['media']['url'], text), 'B2b container call carries the image address and the caption')
        s.eq(c[0]['media_fetch']['sha256'], sha_of('pic.jpg'), 'B2b the platform fetched the uploaded JPEG')
        only_auth_publish(s, c[0], 'ig', 'B2b container')
    pub = posts_of(E, 'ig', 'media_publish')
    s.eq(len(pub), 1, 'B2b one publish call')
    if pub and c:
        s.ck(pub[0]['body'].get('creation_id') is not None, 'B2b publish names the container')
        only_auth_publish(s, pub[0], 'ig', 'B2b publish')
    pl = tgt(r.data, 'ig')['permalink']
    s.ck(str(pl).startswith('https://www.instagram.com/p/'), f'B2b permalink {pl}')

    # ---- B3 Instagram Reel: the container is still processing for two status reads
    st = SI.last()
    SI.rule(r'^GET /v[\d.]+/\d+$', times=2, query='status_code', mode='processing')
    text = f'E2E-B3 {NONCE} Instagram reel'
    d = mk('writer', text, ['ig'], video='reel.mp4').data
    pid = d['id']
    s.eq((d['media']['kind'], d['media']['duration_ms'], d['media']['width'], d['media']['height']), ('video', 12000, 1080, 1920), 'B3 video facts read from the header')
    r = release(pid, 'now')
    s.eq((r.status, r.data['status']), (200, 'scheduled'), 'B3 a video is not sent inside the request: the clock sends it')
    nothing_sent(s, st, 'B3 before the scheduler minute')
    P, R, txt = run_due('B3-1')
    s.eq(P, 0, 'B3 run 1 publishes nothing yet')
    row = dbh('post', pid)
    t = row['targets'][0]
    s.eq((t['status'], row['status']), ('pending', 'scheduled'), 'B3 the post stays waiting')
    s.ck(t['container_id'] is not None and t['publish_started_at'] is None, 'B3 the container is kept, nothing visible was started')
    s.ck(t['next_attempt_at'] is not None, 'B3 it waits for its next try')
    E = SI.entries(st)
    s.eq(len(posts_of(E, 'ig', 'media')), 1, 'B3 exactly one container so far')
    s.eq(len(posts_of(E, 'ig', 'media_publish')), 0, 'B3 no publish call while it is processing')
    s.eq(len(sel(E, 'GET', r'/v[\d.]+/\d+$')), 2, 'B3 two status reads in run 1')
    reel = posts_of(E, 'ig', 'media')[0]['body']
    s.eq((reel.get('media_type'), reel.get('share_to_feed'), reel.get('caption')), ('REELS', 'true', text), 'B3 a Reel container (REELS, share to feed, the caption)')
    s.eq(reel.get('video_url'), d['media']['url'], 'B3 the video address')
    s.eq(posts_of(E, 'ig', 'media')[0]['media_fetch']['sha256'], sha_of('reel.mp4'), 'B3 the platform fetched the uploaded video')
    dbh('set-target', t['id'], 'next_attempt_at=now-1m')
    P, R, txt = run_due('B3-2')
    s.eq(P, 1, 'B3 run 2 publishes it')
    d2 = get(pid).data
    s.eq(d2['status'], 'published', 'B3 published')
    E = SI.entries(st)
    s.eq(len(posts_of(E, 'ig', 'media')), 1, 'B3 still exactly one container')
    s.eq(len(posts_of(E, 'ig', 'media_publish')), 1, 'B3 exactly one publish call')
    s.ck(str(tgt(d2, 'ig')['permalink']).startswith('https://www.instagram.com/reel/'), f'B3 a reel link {tgt(d2, "ig")["permalink"]}')

    # ---- B4 Facebook video: accepted, then processing for two reads, then ready
    st = SI.last()
    SI.rule(r'^GET /v[\d.]+/\d+$', times=2, query='fields=status', mode='processing')
    text = f'E2E-B4 {NONCE} Facebook video'
    d = mk('writer', text, ['fb'], video='reel.mp4').data
    pid = d['id']
    r = release(pid, 'now')
    s.eq((r.status, r.data['status']), (200, 'scheduled'), 'B4 scheduled for the clock')
    P, R, _ = run_due('B4-1')
    row = dbh('post', pid)
    t = row['targets'][0]
    s.eq((t['status'], row['status']), ('pending', 'publishing'), 'B4 accepted and still processing: the post is "publishing" (locked)')
    s.ck(t['publish_started_at'] is not None and t['container_id'], 'B4 publish started + the video id kept')
    s.eq(get(pid).data['locked'], True, 'B4 locked')
    vids = posts_of(SI.entries(st), 'fb', 'videos')
    s.eq(len(vids), 1, 'B4 one upload call')
    if vids:
        s.eq((vids[0]['body'].get('file_url'), vids[0]['body'].get('description'), vids[0]['body'].get('published')), (d['media']['url'], text, 'true'), 'B4 upload call: file_url, description, published=true')
        s.eq(vids[0]['media_fetch']['sha256'], sha_of('reel.mp4'), 'B4 Facebook fetched the uploaded video')
        only_auth_publish(s, vids[0], 'fb', 'B4')
    # an edit of a post that Facebook is processing must be refused (an edit would upload the video twice)
    r = API.call('writer', 'POST', f'/api/social/posts/{pid}', fields=[('message', text + ' edited'), ('connector_ids[]', str(CON['facebook']))])
    s.eq((r.status, r.code), (409, 'locked'), 'B4 editing a post Facebook is processing is refused')
    dbh('set-target', t['id'], 'next_attempt_at=now-1m')
    P, R, _ = run_due('B4-2')
    s.eq(P, 1, 'B4 run 2 publishes it')
    d2 = get(pid).data
    s.eq(d2['status'], 'published', 'B4 published')
    s.ck(re.fullmatch(rf'https://www\.facebook\.com/{ACC["fb"]}/videos/\d+/', str(tgt(d2, 'fb')['permalink'])), f'B4 the path Facebook answered was completed ({tgt(d2, "fb")["permalink"]})')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'videos')), 1, 'B4 the upload call was made once')

    # ---- B5 a MOV is accepted by Facebook and by Instagram, stored and served as a MOV
    st = SI.last()
    d = mk('writer', f'E2E-B5 {NONCE} mov on facebook and instagram', ['fb', 'ig'], video='clip.mov').data
    s.eq((d['media']['mime'], d['media']['url'].endswith('.mov')), ('video/quicktime', True), 'B5 a MOV is stored as a MOV')
    r = release(d['id'], 'now')
    s.eq((r.status, r.data['status']), (200, 'scheduled'), 'B5 left to the clock')
    run_due('B5')
    E = SI.entries(st)
    v, c = posts_of(E, 'fb', 'videos'), posts_of(E, 'ig', 'media')
    s.eq((len(v), len(c)), (1, 1), 'B5 one Facebook upload and one Instagram container')
    if v:
        s.eq((v[0]['body']['file_url'].endswith('.mov'), v[0]['media_fetch']['ctype'], v[0]['media_fetch']['sha256']), (True, 'video/quicktime', sha_of('clip.mov')), 'B5 Facebook fetched the MOV as video/quicktime')
    if c:
        s.eq((c[0]['body']['video_url'].endswith('.mov'), c[0]['media_fetch']['ctype'], c[0]['media_fetch']['sha256']), (True, 'video/quicktime', sha_of('clip.mov')), 'B5 Instagram fetched the MOV as video/quicktime')
    data = get(d['id']).data
    s.eq((data['status'], sorted(t['status'] for t in data['targets'])), ('published', ['published', 'published']), 'B5 both published')

    # ---- B6 where a link goes: Facebook text = the link field; with a file the link ends the caption; Instagram = the caption
    st = SI.last()
    link = 'https://www.acme.edu/apply?year=2027&ref=social'
    ta, tb, tc = f'E2E-B6a {NONCE} text with a link', f'E2E-B6b {NONCE} photo with a link', f'E2E-B6c {NONCE} instagram with a link'
    for text, acct, img in ((ta, 'fb', None), (tb, 'fb', 'pic.jpg'), (tc, 'ig', 'pic.jpg')):
        r = release(mk('writer', text, [acct], image=img, link=link).data['id'], 'now')
        s.eq((r.status, r.data['status']), (200, 'published'), f'B6 {text[:7]} published')
    E = SI.entries(st)
    f = posts_of(E, 'fb', 'feed')
    s.eq([x['body'] for x in f], [{'message': ta, 'link': link}], 'B6a a Facebook text post sends the link in its own field')
    p = posts_of(E, 'fb', 'photos')
    s.eq([x['body'].get('caption') for x in p], [tb + '\n\n' + link], 'B6b a Facebook photo has no link field: the link ends the caption')
    m = posts_of(E, 'ig', 'media')
    s.eq([x['body'].get('caption') for x in m], [tc + '\n\n' + link], 'B6c an Instagram caption carries the link at the end (links are not clickable there)')


# ================================================================ C
SPECIAL = 'Apply (2027) [now] #admissions @acme * 50% \\ done \U0001F393 -- {a|b} <c> x_y ~z'


def scn_C(s):
    li = f'urn:li:organization:{ACC["li"]}'
    # ---- C1 text with every reserved character and an emoji
    st = SI.last()
    text = f'E2E-C1 {NONCE} ' + SPECIAL + '\nsecond line'
    d = mk('writer', text, ['li']).data
    r = release(d['id'], 'now')
    s.eq((r.status, r.data['status']), (200, 'published'), 'C1 linkedin text published')
    E = SI.entries(st)
    p = sel(E, 'POST', r'^/rest/posts$')
    s.eq(len(p), 1, 'C1 exactly one posts call')
    if p:
        b = p[0]['body']
        s.eq(b['commentary'], li_escape(text), 'C1 the words arrive escaped exactly as LinkedIn documents (15 reserved characters, emoji and line break untouched)')
        s.eq((b['author'], b['visibility'], b['lifecycleState'], b['isReshareDisabledByAuthor']), (li, 'PUBLIC', 'PUBLISHED', False), 'C1 author / visibility / lifecycle / reshare')
        s.eq(b['distribution'], {'feedDistribution': 'MAIN_FEED', 'targetEntities': [], 'thirdPartyDistributionChannels': []}, 'C1 distribution')
        s.ck('content' not in b, 'C1 a text post has no content block')
        s.eq((p[0]['headers']['linkedin-version'], p[0]['headers']['x-restli-protocol-version']), ('202610', '2.0.0'), 'C1 version headers')
        only_auth_publish(s, p[0], 'li', 'C1')
    t = tgt(r.data, 'li')
    s.ck(re.fullmatch(r'urn:li:share:\d+', str(dbh('post', d['id'])['targets'][0]['external_post_id'])), 'C1 the id came from the x-restli-id header')
    s.ck(re.fullmatch(r'https://www\.linkedin\.com/feed/update/urn:li:share:\d+/', str(t['permalink'])), f'C1 permalink {t["permalink"]}')
    s.eq(shape(E), ['POST /rest/posts'], 'C1 a text post is one call (no read-back needed)')

    # ---- C1b the characters one by one, as the documentation lists them
    st = SI.last()
    allchars = 'a|b{c}d@e[f]g(h)i<j>k#l\\m*n_o~p'
    text = f'E2E-C1b {NONCE} ' + allchars
    d = mk('writer', text, ['li']).data
    r = release(d['id'], 'now')
    s.eq(r.status, 200, 'C1b release')
    p = sel(SI.entries(st), 'POST', r'^/rest/posts$')
    if p:
        sent = p[0]['body']['commentary']
        s.eq(sent, li_escape(text), 'C1b all 15 reserved characters escaped')
        s.eq(sorted(set(re.findall(r'\\(.)', sent))), sorted(set('|{}@[]()<>#\\*_~')), 'C1b each of the 15 carries its backslash')

    # ---- C2 a link with no file: a link card, the link stays out of the words
    st = SI.last()
    text = f'E2E-C2 {NONCE} read this'
    d = mk('writer', text, ['li'], link='https://www.acme.edu/admissions?year=2027').data
    r = release(d['id'], 'now')
    s.eq(r.status, 200, 'C2 release')
    p = sel(SI.entries(st), 'POST', r'^/rest/posts$')
    if p:
        s.eq(p[0]['body']['commentary'], li_escape(text), 'C2 the words without the link')
        s.eq(p[0]['body'].get('content'), {'article': {'source': 'https://www.acme.edu/admissions?year=2027', 'title': 'acme.edu'}}, 'C2 the link card (the title is the host: LinkedIn does not read the page)')

    # ---- C3 a picture (with a link in the words)
    st = SI.last()
    text = f'E2E-C3 {NONCE} picture'
    link = 'https://acme.edu/a_b'
    d = mk('writer', text, ['li'], image='pic.jpg', link=link).data
    r = release(d['id'], 'now')
    s.eq((r.status, r.data['status']), (200, 'published'), 'C3 linkedin image published')
    E = SI.entries(st)
    s.eq(shape(E), ['POST /rest/images?action=initializeUpload', 'PUT /dms-uploads/img/#', 'GET /rest/images/urn%3Ali%3Aimage%3AQ1IMG#', 'POST /rest/posts'], 'C3 register, send with the token, check, post')
    put = sel(E, 'PUT', r'/dms-uploads/img/')
    if put:
        s.eq(put[0]['body'], {'bytes': FILES['pic.jpg']['bytes'], 'sha256': sha_of('pic.jpg')}, 'C3 the picture bytes arrived intact')
        s.eq(put[0]['auth']['fp'], FP['li']['publish'], 'C3 the picture upload carries the token (LinkedIn requires it)')
    p = sel(E, 'POST', r'^/rest/posts$')
    if p:
        b = p[0]['body']
        s.ck(b['content']['media']['id'].startswith('urn:li:image:'), 'C3 the post names the picture')
        s.eq(b['commentary'], li_escape(text + '\n\n' + link), 'C3 with a file the link goes into the words, escaped (the underscore too)')

    # ---- C4 a video of about 9 MB: three parts of 4 MiB, no token on the parts, finalise with the ETags, wait, post
    st = SI.last()
    SI.rule(r'^GET /rest/videos/', times=2, mode='processing')
    text = f'E2E-C4 {NONCE} video'
    d = mk('writer', text, ['li'], video='li-video.mp4').data
    pid = d['id']
    r = release(pid, 'now')
    s.eq((r.status, r.data['status']), (200, 'scheduled'), 'C4 a video is left to the clock')
    P, R, _ = run_due('C4-1')
    E = SI.entries(st)
    init = sel(E, 'POST', r'^/rest/videos$')
    s.eq([i['query'].get('action') for i in init], ['initializeUpload', 'finalizeUpload'], 'C4 initialise then finalise')
    if init:
        s.eq(init[0]['body']['initializeUploadRequest'], {'owner': li, 'fileSizeBytes': FILES['li-video.mp4']['bytes'], 'uploadCaptions': False, 'uploadThumbnail': False}, 'C4 initialise request')
    parts = sel(E, 'PUT', r'/dms-uploads/vid/')
    s.eq(len(parts), 3, 'C4 three parts')
    s.eq([x['body']['bytes'] for x in parts], [4194304, 4194304, FILES['li-video.mp4']['bytes'] - 8388608], 'C4 part sizes: 4 MiB, 4 MiB, the rest')
    s.ck(all(x['auth']['present'] is False for x in parts), 'C4 no token on any video part (LinkedIn refuses one)')
    if len(init) == 2:
        s.eq(len(init[1]['body']['finalizeUploadRequest']['uploadedPartIds']), 3, 'C4 finalise lists the three ETags')
    s.eq(len(sel(E, 'POST', r'^/rest/posts$')), 0, 'C4 not posted while LinkedIn is processing')
    row = dbh('post', pid)
    t = row['targets'][0]
    s.eq((t['status'], row['status']), ('pending', 'scheduled'), 'C4 waiting')
    s.ck(str(t['container_id']).startswith('urn:li:video:') and t['publish_started_at'] is None, 'C4 the video id is kept and nothing visible was started')
    dbh('set-target', t['id'], 'next_attempt_at=now-1m')
    P, R, _ = run_due('C4-2')
    s.eq(P, 1, 'C4 run 2 posts it')
    E = SI.entries(st)
    s.eq(len(sel(E, 'POST', r'^/rest/videos$')), 2, 'C4 uploaded and finalised ONCE (no second upload)')
    s.eq(len(parts := sel(E, 'PUT', r'/dms-uploads/vid/')), 3, 'C4 parts sent once')
    p = sel(E, 'POST', r'^/rest/posts$')
    s.eq(len(p), 1, 'C4 one post call')
    if p:
        s.ck(p[0]['body']['content']['media']['id'].startswith('urn:li:video:'), 'C4 the post names the video')
    s.eq(get(pid).data['status'], 'published', 'C4 published')


# ================================================================ D
def scn_D(s):
    # ---- D1/D2 a post two minutes ahead is not sent by the clock until its time, and then only once
    st = SI.last()
    text = f'E2E-D1 {NONCE} scheduled in two minutes'
    d = mk('writer', text, ['fb']).data
    pid = d['id']
    submit(pid)
    at = utcnow() + timedelta(minutes=2)
    ist = at.astimezone(timezone(timedelta(hours=5, minutes=30))).strftime('%Y-%m-%dT%H:%M:%S+05:30')   # the organisation's zone: the server must store the same instant
    r = release(pid, ist)
    s.eq((r.status, r.data['status']), (200, 'scheduled'), 'D1 release for 2 minutes ahead (time sent with the +05:30 offset)')
    s.ck(abs((parse(r.data['scheduled_for']) - at).total_seconds()) < 2, f'D1 scheduled_for is the asked time ({r.data["scheduled_for"]})')
    s.eq(actions(r.data), ['created', 'submitted', 'approved', 'scheduled'], 'D1 history')
    P, R, _ = run_due('D1-now')
    s.eq(P, 0, 'D1 the clock sends nothing before the time')
    nothing_sent(s, st, 'D1 before the time')
    dbh('set-post', pid, 'scheduled_for=now-1m')
    P, R, _ = run_due('D2-due')
    s.eq(P, 1, 'D2 the clock sends it once the time has come')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'D2 exactly one feed POST')
    P, R, _ = run_due('D2-third')
    s.eq(P, 0, 'D2 the third run publishes nothing')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'D2 still exactly one feed POST: no duplicates')
    d2 = get(pid).data
    s.eq(d2['status'], 'published', 'D2 published')
    s.eq(actions(d2)[-3:], ['scheduled', 'publish_started', 'published'], 'D2 history ends scheduled, publish_started, published')

    # ---- D3 edit a scheduled post: back to draft, the old time kept as the wanted time
    st = SI.last()
    d = mk('writer', f'E2E-D3 {NONCE} original words', ['fb']).data
    pid = d['id']
    submit(pid)
    r = approve(pid, d['content_hash'])
    s.eq((r.status, r.data['status']), (200, 'approved'), 'D3 approved')
    t1 = utcnow() + timedelta(minutes=30)
    r = schedule(pid, iso(t1))
    s.eq((r.status, r.data['status']), (200, 'scheduled'), 'D3 scheduled')
    old = parse(r.data['scheduled_for'])
    r = API.call('writer', 'POST', f'/api/social/posts/{pid}', fields=[('message', f'E2E-D3 {NONCE} edited words'), ('connector_ids[]', str(CON['facebook']))])
    s.eq(r.status, 200, 'D3 the writer may edit a scheduled post')
    e = r.data
    s.eq(e['status'], 'draft', 'D3 an edited scheduled post is a draft again')
    s.ck(parse(e['planned_for']) == old, f'D3 its old time is kept as the wanted time ({e["planned_for"]} vs {old})')
    s.eq((e['scheduled_for'], e['approved_by_name'], e['approved_at']), (None, None, None), 'D3 the schedule and the approval are gone')
    edit = [x for x in e['events'] if x['action'] == 'edited']
    s.eq([x['detail'] for x in edit], ['Edited after approval: it needs approval again.'], 'D3 the history says why')
    P, R, _ = run_due('D3')
    nothing_sent(s, st, 'D3 an edited post is not sent')
    # reschedule: it needs an approval again, then `schedule` twice (the second moves it), then `unschedule`
    submit(pid)
    r = approve(pid, e['content_hash'])
    s.eq(r.status, 200, 'D3 approved again')
    r = schedule(pid, iso(utcnow() + timedelta(minutes=40)))
    s.eq(r.status, 200, 'D3 scheduled again')
    t3 = utcnow() + timedelta(minutes=50)
    r = schedule(pid, iso(t3))
    s.eq((r.status, r.data['status']), (200, 'scheduled'), 'D3 `schedule` on a scheduled post moves it')
    s.ck(abs((parse(r.data['scheduled_for']) - t3).total_seconds()) < 2, 'D3 the new time')
    r = post_call('admin', pid, 'unschedule')
    s.eq((r.status, r.data['status']), (200, 'approved'), 'D3 unschedule')
    s.ck(r.data['scheduled_for'] is None and abs((parse(r.data['planned_for']) - t3).total_seconds()) < 2, 'D3 unschedule keeps the time as the wanted time')
    s.ck('unscheduled' in actions(r.data), 'D3 history says unscheduled')
    r = schedule(pid, iso(utcnow() - timedelta(minutes=5)))
    s.eq((r.status, r.code), (422, 'bad_time'), 'D3 a time in the past is refused')
    r = post_call('admin', pid, 'plan', {'planned_for': iso(utcnow() + timedelta(days=3))})
    s.eq(r.status, 200, 'D3 plan on an approved post')

    # ---- D4 plan on a draft
    d = mk('writer', f'E2E-D4 {NONCE} plan me', ['fb']).data
    pid = d['id']
    want = utcnow() + timedelta(days=3)
    r = API.call('writer', 'POST', f'/api/social/posts/{pid}/plan', json_body={'planned_for': iso(want)})
    s.eq(r.status, 200, 'D4 plan')
    s.ck(r.data['planned_for'] and abs((parse(r.data['planned_for']) - want).total_seconds()) < 2, 'D4 planned_for set')
    s.eq(r.data['status'], 'draft', 'D4 planning does not touch the status')
    r = API.call('writer', 'POST', f'/api/social/posts/{pid}/plan', json_body={'planned_for': None})
    s.eq((r.status, r.data['planned_for']), (200, None), 'D4 plan null clears it')
    s.eq(actions(r.data)[-2:], ['planned', 'planned'], 'D4 two planned events')
    r = API.call('writer', 'POST', f'/api/social/posts/{pid}/plan', json_body={'planned_for': 'not a date'})
    s.eq((r.status, r.code), (422, 'bad_time'), 'D4 nonsense is refused')

    # ---- D5 the separate calls: approve, then "publish now" (release() bundles exactly these steps)
    st = SI.last()
    d = mk('writer', f'E2E-D5 {NONCE} approve, then publish now', ['fb']).data
    submit(d['id'])
    approve(d['id'], d['content_hash'])
    r = post_call('admin', d['id'], 'publish')
    s.eq((r.status, r.data['status']), (200, 'published'), 'D5 publish now on an approved post')
    s.eq(actions(r.data), ['created', 'submitted', 'approved', 'publish_now', 'publish_started', 'published'], 'D5 the same history as release (the approval carries no "while scheduling" note)')
    s.eq(next(e['detail'] for e in r.data['events'] if e['action'] == 'approved'), None, 'D5 a plain approval has no detail')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'D5 one feed call')


# ================================================================ E
def scn_E(s):
    st = SI.last()
    text = f'E2E-E1 {NONCE} one picture, three accounts'
    d = mk('writer', text, ['fb', 'ig', 'li'], image='pic.jpg').data
    s.eq(len(d['targets']), 3, 'E1 three targets')
    r = release(d['id'], 'now')
    s.eq((r.status, r.data['status']), (200, 'published'), 'E1 all three published')
    s.eq(sorted(t['status'] for t in r.data['targets']), ['published'] * 3, 'E1 three published targets')
    E = SI.entries(st)
    s.eq(len(posts_of(E, 'fb', 'photos')), 1, 'E1 one Facebook photo')
    s.eq(len(posts_of(E, 'ig', 'media')), 1, 'E1 one Instagram container')
    s.eq(len(posts_of(E, 'ig', 'media_publish')), 1, 'E1 one Instagram publish')
    s.eq(len(sel(E, 'POST', r'^/rest/posts$')), 1, 'E1 one LinkedIn post')

    # ---- E2 LinkedIn refuses: the other two stay published, the post is failed, retry sends LinkedIn only
    st = SI.last()
    SI.rule(r'^POST /rest/posts$', preset='li_permission')
    text = f'E2 {NONCE} one account will fail'
    d = mk('writer', text, ['fb', 'ig', 'li'], image='pic.jpg').data
    pid = d['id']
    r = release(pid, 'now')
    s.eq(r.status, 200, 'E2 release answers')
    data = r.data
    s.eq(data['status'], 'failed', 'E2 the post is failed')
    s.eq({k: tgt(data, k)['status'] for k in ('fb', 'ig', 'li')}, {'fb': 'published', 'ig': 'published', 'li': 'failed'}, 'E2 per account')
    s.eq(tgt(data, 'li')['error_code'], 'permission', 'E2 the plain word is `permission`')
    s.ck('administrator or content admin' in str(tgt(data, 'li')['error']), f'E2 the reason says what to do ({tgt(data, "li")["error"]})')
    E = SI.entries(st)
    s.eq(len(posts_of(E, 'fb', 'photos')), 1, 'E2 Facebook once')
    s.eq(len(posts_of(E, 'ig', 'media_publish')), 1, 'E2 Instagram once')
    s.eq(len(sel(E, 'POST', r'^/rest/posts$')), 1, 'E2 LinkedIn tried once')
    lt = tgt(data, 'li')
    r = API.call('writer', 'POST', f'/api/social/posts/{pid}/targets/{lt["id"]}/retry')
    s.eq(r.status, 403, 'E2 a writer cannot retry')
    r = post_call('admin', pid, f'targets/{lt["id"]}/retry')
    s.eq(r.status, 200, 'E2 retry the one account')
    data = r.data
    s.eq(data['status'], 'published', 'E2 now the post is published')
    s.eq(sorted(t['status'] for t in data['targets']), ['published'] * 3, 'E2 three published targets')
    E = SI.entries(st)
    s.eq(len(posts_of(E, 'fb', 'photos')), 1, 'E2 the retry did not post to Facebook again')
    s.eq(len(posts_of(E, 'ig', 'media_publish')), 1, 'E2 nor to Instagram')
    s.eq(len(posts_of(E, 'ig', 'media')), 1, 'E2 nor made another container')
    s.eq(len(sel(E, 'POST', r'^/rest/posts$')), 2, 'E2 LinkedIn: the refused call and the retry')
    s.ck({'retry'} <= set(actions(data)), 'E2 history has the retry')


# ================================================================ F
def accounts():
    r = API.call('admin', 'GET', '/api/social/accounts')
    return {a['id']: a for a in r.data}


def fb_text(role_text, accounts_=('fb',), **kw):
    return mk('writer', role_text, list(accounts_), **kw).data


def scn_F(s):
    fbc, lic = CON['facebook'], CON['linkedin']
    # ---- F1 an expired token, in the platform's words
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', preset='fb_token_expired')
    d = fb_text(f'E2E-F1 {NONCE} token expired')
    r = release(d['id'], 'now')
    data = r.data
    s.eq(data['status'], 'failed', 'F1 failed')
    s.eq((tgt(data, 'fb')['error_code']), 'token_expired', 'F1 the plain word is token_expired')
    s.ck('Enable publishing again' in str(tgt(data, 'fb')['error']), f'F1 the sentence tells the next step ({tgt(data, "fb")["error"]})')
    c = dbh('connector', fbc)
    s.eq(c['publish_status'], 'expired', 'F1 the connector became `expired`')
    a = accounts()[fbc]
    s.eq((a['ready'], a['needs_reconnect'], a['publish_status']), (False, True, 'expired'), 'F1 GET accounts says needs_reconnect, not ready')
    r = post_call('admin', d['id'], f'targets/{tgt(data, "fb")["id"]}/retry')
    s.eq((r.status, r.code), (422, 'account_not_ready'), 'F1 retry is refused until publishing is renewed')
    dbh('set-connector', fbc, 'publish_status=granted', 'publish_error=null')   # what "Renew publishing" does
    a = accounts()[fbc]
    s.eq((a['ready'], a['needs_reconnect']), (True, False), 'F1 after renewal the account is ready again')
    r = post_call('admin', d['id'], f'targets/{tgt(data, "fb")["id"]}/retry')
    s.eq((r.status, r.data['status']), (200, 'published'), 'F1 retry after the renewal publishes')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 2, 'F1 two feed calls in all: the refused one and the retry')

    # ---- F2 media rejected
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/photos$', preset='fb_media_rejected')
    d = fb_text(f'E2E-F2 {NONCE} bad picture', image='pic.jpg')
    r = release(d['id'], 'now')
    t = tgt(r.data, 'fb')
    s.eq((r.data['status'], t['error_code']), ('failed', 'media_rejected'), 'F2 facebook image: media_rejected')
    s.ck(str(t['error']).startswith('Meta refused the post:'), f'F2 the platform\'s words are kept ({t["error"]})')
    # an Instagram Reel whose container fails with Instagram's code 2207026
    SI.rule(r'^GET /v[\d.]+/\d+$', query='status_code', mode='error', subcode=2207026)
    d = mk('writer', f'E2E-F2b {NONCE} bad reel', ['ig'], video='reel.mp4').data
    release(d['id'], 'now')
    run_due('F2b')
    data = get(d['id']).data
    t = tgt(data, 'ig')
    s.eq((data['status'], t['error_code']), ('failed', 'media_rejected'), 'F2b instagram reel: media_rejected')
    s.ck('MP4 or MOV' in str(t['error']), f'F2b the sentence names the cause ({t["error"]})')
    row = dbh('post', d['id'])
    s.eq(row['targets'][0]['container_id'], None, 'F2b the failed container is forgotten (a retry makes a new one)')

    # ---- F3 rate limit: waits, then gives up (SOCIAL_MAX_ATTEMPTS=3)
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', times=3, preset='fb_rate_limit')
    d = fb_text(f'E2E-F3 {NONCE} rate limited')
    pid = d['id']
    r = release(pid, 'now')
    s.eq(r.data['status'], 'scheduled', 'F3 attempt 1: waits (scheduled)')
    row = dbh('post', pid)
    t = row['targets'][0]
    s.eq((t['status'], t['attempts'], t['error_code']), ('pending', 1, None), 'F3 pending after attempt 1')
    s.ck(t['next_attempt_at'] is not None and parse(t['next_attempt_at'].replace(' ', 'T') + 'Z') > utcnow() + timedelta(minutes=20), 'F3 it waits about 30 minutes')
    s.ck(t['publish_started_at'] is None, 'F3 nothing was started (a rate limit certainly posted nothing)')
    P, R, _ = run_due('F3-wait')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'F3 the clock does not try before the wait is over')
    dbh('set-target', t['id'], 'next_attempt_at=now-1m')
    run_due('F3-2')
    row = dbh('post', pid)
    s.eq((row['targets'][0]['status'], row['targets'][0]['attempts']), ('pending', 2), 'F3 attempt 2 waits again')
    dbh('set-target', t['id'], 'next_attempt_at=now-1m')
    run_due('F3-3')
    data = get(pid).data
    t = tgt(data, 'fb')
    s.eq((data['status'], t['status'], t['error_code'], t['attempts']), ('failed', 'failed', 'rate_limited', 3), 'F3 attempt 3 gives up as rate_limited')
    s.ck('Gave up after 3 attempts' in str(t['error']), f'F3 {t["error"]}')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 3, 'F3 exactly three calls reached the platform')
    s.eq(actions(data)[-6:], ['publish_started', 'retry_later', 'publish_started', 'retry_later', 'publish_started', 'failed'], 'F3 history: every attempt is written (started, waits, started, waits, started, failed)')

    # ---- F4a an unclear answer (HTTP 500): needs_check, never repeated by the clock, resolved by a person as "published"
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', preset='fb_http500')
    d = fb_text(f'E2E-F4a {NONCE} unclear answer')
    pid = d['id']
    r = release(pid, 'now')
    data = r.data
    t = tgt(data, 'fb')
    s.eq((data['status'], t['status'], t['error_code']), ('needs_check', 'needs_check', 'interrupted'), 'F4a an HTTP 500 is needs_check / interrupted')
    s.ck('Check the account' in str(t['error']), f'F4a {t["error"]}')
    E = SI.entries(st)
    s.eq(shape(E)[0], 'POST /v/#/feed', 'F4a the first call is the visible one')
    s.ck(any(e['method'] == 'GET' and e['path'].endswith('/feed') for e in E), 'F4a the product looked on the page for the post before giving up')
    for i in range(3):
        run_due(f'F4a-{i}')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'F4a three scheduler runs sent nothing more')
    data = get(pid).data
    s.eq(data['status'], 'needs_check', 'F4a still needs a person')
    r = post_call('admin', pid, f'targets/{t["id"]}/retry')
    s.eq((r.status, r.code), (409, 'wrong_status'), 'F4a retry is refused on an unknown outcome')
    r = post_call('admin', pid, f'targets/{t["id"]}/resolve', {'result': 'published', 'permalink': 'https://example.com/not-a-platform'})
    s.eq((r.status, r.code), (422, 'link_required'), 'F4a a link that is not from Facebook / Instagram / LinkedIn is refused')
    r = post_call('writer', pid, f'targets/{t["id"]}/resolve', {'result': 'published', 'permalink': 'https://www.facebook.com/e2e/posts/1'})
    s.eq(r.status, 403, 'F4a a writer cannot resolve')
    link = f'https://www.facebook.com/{ACC["fb"]}/posts/777'
    r = post_call('admin', pid, f'targets/{t["id"]}/resolve', {'result': 'published', 'permalink': link})
    s.eq((r.status, r.data['status']), (200, 'published'), 'F4a resolved as published')
    t = tgt(r.data, 'fb')
    s.eq((t['status'], t['permalink'], t['error_code'], t['error']), ('published', link, None, None), 'F4a the link is kept, the error is cleared')
    s.ck('confirmed_published' in actions(r.data), 'F4a history says confirmed_published')

    # ---- F4b the same, resolved as "not published", then one retry
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', preset='fb_http500')
    d = fb_text(f'E2E-F4b {NONCE} unclear answer, not posted')
    pid = d['id']
    r = release(pid, 'now')
    t = tgt(r.data, 'fb')
    s.eq(t['status'], 'needs_check', 'F4b needs_check')
    r = post_call('admin', pid, f'targets/{t["id"]}/resolve', {'result': 'not_published'})
    s.eq((r.status, r.code), (409, 'confirmation_required'), 'F4b "not published" needs the confirmation')
    r = post_call('admin', pid, f'targets/{t["id"]}/resolve', {'result': 'not_published', 'confirm': True})
    s.eq(r.status, 200, 'F4b confirmed')
    t = tgt(r.data, 'fb')
    s.eq((r.data['status'], t['status'], t['error_code'], t['error']), ('failed', 'failed', 'other', 'Checked: it was not posted.'), 'F4b left as failed with the plain word')
    s.ck('confirmed_not_published' in actions(r.data), 'F4b history')
    r = post_call('admin', pid, f'targets/{t["id"]}/retry')
    s.eq((r.status, r.data['status']), (200, 'published'), 'F4b one retry publishes')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 2, 'F4b two feed calls in all: the unclear one and the retry')

    # ---- F5 the answer is lost but the post exists: found on the page, published once
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', preset='fb_http500', create=True)
    d = fb_text(f'E2E-F5 {NONCE} answer lost, post exists')
    r = release(d['id'], 'now')
    t = tgt(r.data, 'fb')
    s.eq((r.data['status'], t['status']), ('published', 'published'), 'F5 found on the page: published')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'F5 one feed call: never repeated')
    row = dbh('post', d['id'])
    s.ck(re.fullmatch(rf'{ACC["fb"]}_\d+', str(row['targets'][0]['external_post_id'])), 'F5 the id of the post that was found')

    # ---- F6 a dropped connection, a real timeout
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', mode='drop')
    d = fb_text(f'E2E-F6 {NONCE} connection dropped')
    r = release(d['id'], 'now')
    s.eq((r.data['status'], tgt(r.data, 'fb')['error_code']), ('needs_check', 'interrupted'), 'F6 a dropped connection is an unknown outcome')
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', mode='timeout', delay_ms=33000)
    d = fb_text(f'E2E-F6b {NONCE} no answer within 30 seconds')
    t0 = time.time()
    r = release(d['id'], 'now')
    took = time.time() - t0
    s.eq((r.data['status'], tgt(r.data, 'fb')['error_code']), ('needs_check', 'interrupted'), 'F6b a timeout is an unknown outcome')
    s.ck(28 <= took <= 80, f'F6b the call really waited for the timeout ({took:.0f} s)')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 2, 'F6 each unknown call was made once')

    # ---- F7 policy refusals, in the platforms' words
    for preset, key, tail, want in [('fb_policy', 'fb', 'feed', 'content_rejected'), ('fb_duplicate', 'fb', 'feed', 'content_rejected'), ('fb_permission', 'fb', 'feed', 'permission')]:
        SI.rule(rf'^POST /v[\d.]+/{ACC[key]}/{tail}$', preset=preset)
        d = fb_text(f'E2E-F7 {NONCE} {preset}')
        r = release(d['id'], 'now')
        s.eq((r.data['status'], tgt(r.data, key)['error_code']), ('failed', want), f'F7 {preset} -> {want}')
    for preset, want in [('li_duplicate', 'content_rejected'), ('li_media_rejected', 'media_rejected')]:
        SI.rule(r'^POST /rest/posts$', preset=preset)
        d = mk('writer', f'E2E-F7 {NONCE} {preset}', ['li']).data
        r = release(d['id'], 'now')
        s.eq((r.data['status'], tgt(r.data, 'li')['error_code']), ('failed', want), f'F7 {preset} -> {want}')

    # ---- F8 LinkedIn: an unclear answer, found / not found by the author finder (the escaped words round-trip)
    st = SI.last()
    SI.rule(r'^POST /rest/posts$', preset='li_http500', create=True)
    text = f'E2E-F8 {NONCE} ' + SPECIAL
    d = mk('writer', text, ['li']).data
    r = release(d['id'], 'now')
    s.eq((r.data['status'], tgt(r.data, 'li')['status']), ('published', 'published'), 'F8 the answer was a 500 but the post exists: found by the finder, words compared after unescaping')
    s.eq(len(sel(SI.entries(st), 'POST', r'^/rest/posts$')), 1, 'F8 one posts call')
    finder = sel(SI.entries(st), 'GET', r'^/rest/posts$')
    s.eq(len(finder), 1, 'F8 one finder read')
    if finder:
        s.eq((finder[0]['headers']['x-restli-method'], finder[0]['query'].get('q'), finder[0]['query'].get('author')), ('FINDER', 'author', f'urn:li:organization:{ACC["li"]}'), 'F8 finder headers and query')
    st = SI.last()
    SI.rule(r'^POST /rest/posts$', preset='li_conflict')
    d = mk('writer', f'E2E-F8b {NONCE} write conflict', ['li']).data
    r = release(d['id'], 'now')
    s.eq((r.data['status'], tgt(r.data, 'li')['error_code']), ('needs_check', 'interrupted'), 'F8b even a documented "retry" (409) is NOT repeated: a person checks')
    for i in range(2):
        run_due(f'F8b-{i}')
    s.eq(len(sel(SI.entries(st), 'POST', r'^/rest/posts$')), 1, 'F8b the clock never sent it again')

    # ---- F9 LinkedIn: the token no longer accepted
    st = SI.last()
    SI.rule(r'^POST /rest/posts$', preset='li_token_expired')
    d = mk('writer', f'E2E-F9 {NONCE} linkedin token', ['li']).data
    r = release(d['id'], 'now')
    s.eq((r.data['status'], tgt(r.data, 'li')['error_code']), ('failed', 'token_expired'), 'F9 linkedin 401 -> token_expired')
    s.eq(dbh('connector', lic)['publish_status'], 'expired', 'F9 the connector is marked expired')
    dbh('set-connector', lic, 'publish_status=granted', 'publish_error=null')

    # ---- F10 LinkedIn cannot process the video: media_rejected with its reason; a retry uploads again and posts
    st = SI.last()
    SI.rule(r'^GET /rest/videos/', mode='error', message='Unsupported codec')
    d = mk('writer', f'E2E-F10 {NONCE} bad linkedin video', ['li'], video='reel.mp4').data
    pid = d['id']
    release(pid, 'now')
    run_due('F10-1')
    data = get(pid).data
    t = tgt(data, 'li')
    s.eq((data['status'], t['status'], t['error_code']), ('failed', 'failed', 'media_rejected'), 'F10 a video LinkedIn cannot process is media_rejected')
    s.ck('Unsupported codec' in str(t['error']) and 'MP4' in str(t['error']), f'F10 LinkedIn\'s reason and the next step are in the sentence ({t["error"]})')
    s.eq(dbh('post', pid)['targets'][0]['container_id'], None, 'F10 the failed asset is forgotten')
    s.eq(len(sel(SI.entries(st), 'POST', r'^/rest/posts$')), 0, 'F10 nothing was posted')
    r = post_call('admin', pid, f'targets/{t["id"]}/retry')
    s.eq(r.status, 200, 'F10 retry accepted')
    run_due('F10-2')
    E = SI.entries(st)
    s.eq((get(pid).data['status'], len([e for e in sel(E, 'POST', r'^/rest/videos$') if e['query'].get('action') == 'initializeUpload'])), ('published', 2), 'F10 the retry uploaded the video again (2 initialisations) and posted it')
    s.eq(len(sel(E, 'POST', r'^/rest/posts$')), 1, 'F10 one post call')

    # ---- F11 Facebook cannot process the video: its own message is kept; a retry uploads again
    st = SI.last()
    SI.rule(r'^GET /v[\d.]+/\d+$', query='fields=status', mode='error')
    d = mk('writer', f'E2E-F11 {NONCE} bad facebook video', ['fb'], video='reel.mp4').data
    pid = d['id']
    release(pid, 'now')
    run_due('F11-1')
    data = get(pid).data
    t = tgt(data, 'fb')
    s.eq((data['status'], t['error_code']), ('failed', 'media_rejected'), 'F11 a video Facebook rejects while processing: media_rejected')
    s.ck('Resolution too low' in str(t['error']), f'F11 Facebook\'s own message is in the sentence ({t["error"]})')
    r = post_call('admin', pid, f'targets/{t["id"]}/retry')
    s.eq(r.status, 200, 'F11 retry accepted')
    run_due('F11-2')
    s.eq((get(pid).data['status'], len(posts_of(SI.entries(st), 'fb', 'videos'))), ('published', 2), 'F11 the retry sent a fresh upload (2 upload calls in all) and it went live')

    # ---- F12 Instagram's daily limit: waits an hour, keeps the container (never makes a second), publishes later
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["ig"]}/media_publish$', preset='ig_daily_limit')
    d = mk('writer', f'E2E-F12 {NONCE} daily limit', ['ig'], image='pic.jpg').data
    pid = d['id']
    r = release(pid, 'now')
    s.eq(r.data['status'], 'scheduled', 'F12 the daily limit makes it wait')
    row = dbh('post', pid)
    t = row['targets'][0]
    s.ck(t['container_id'] is not None and t['publish_started_at'] is None, 'F12 the container is kept, "publish started" is taken back (a limit certainly posted nothing)')
    wait = parse(t['next_attempt_at'].replace(' ', 'T') + 'Z') - utcnow()
    s.ck(timedelta(minutes=55) < wait <= timedelta(minutes=61), f'F12 it waits about an hour, as Instagram\'s limit rule says ({wait})')
    dbh('set-target', t['id'], 'next_attempt_at=now-1m')
    run_due('F12')
    E = SI.entries(st)
    s.eq((get(pid).data['status'], len(posts_of(E, 'ig', 'media')), len(posts_of(E, 'ig', 'media_publish'))), ('published', 1, 2), 'F12 published later with the SAME container (1 container, 2 publish calls)')

    # ---- F13 a step before the visible call fails unclearly: it is simply tried again (nothing was posted, so nothing is "unknown")
    st = SI.last()
    SI.rule(r'^POST /rest/images$', preset='li_http500', query='action=initializeUpload')
    d = mk('writer', f'E2E-F13 {NONCE} linkedin picture upload hiccup', ['li'], image='pic.jpg').data
    pid = d['id']
    r = release(pid, 'now')
    s.eq(r.data['status'], 'scheduled', 'F13 an unclear answer to the picture registration is a wait, not needs_check')
    row = dbh('post', pid)
    t = row['targets'][0]
    s.eq((t['status'], t['error_code'], t['publish_started_at']), ('pending', None, None), 'F13 pending, no error word, nothing started')
    dbh('set-target', t['id'], 'next_attempt_at=now-1m')
    run_due('F13')
    E = SI.entries(st)
    s.eq(get(pid).data['status'], 'published', 'F13 the next run published it')
    s.eq((len(sel(E, 'POST', r'^/rest/images$')), len(sel(E, 'PUT', r'/dms-uploads/img/')), len(sel(E, 'POST', r'^/rest/posts$'))), (2, 1, 1), 'F13 registered twice (the first failed), the file sent once, posted once')


# ================================================================ G
def stale_setup(pid, key_started=True):
    row = dbh('post', pid)
    t = row['targets'][0]
    dbh('set-post', pid, 'status=publishing', 'scheduled_for=now-3h')
    sets = ['status=publishing', 'claimed_at=now-2h', 'claim_token=old', 'attempts=1']
    sets.append('publish_started_at=now-2h' if key_started else 'publish_started_at=null')
    dbh('set-target', t['id'], *sets)
    return t['id']


def scn_G(s):
    # ---- G1 a worker died after "publish started" and the post IS on the page: found, published, nothing re-sent
    st = SI.last()
    text = f'E2E-G1 {NONCE} worker died, post exists'
    d = mk('writer', text, ['fb']).data
    pid = d['id']
    r = release(pid, iso(utcnow() + timedelta(minutes=30)))
    s.eq(r.status, 200, 'G1 scheduled')
    stale_setup(pid)
    planted = SI.seed_post(platform='facebook', page=ACC['fb'], message=text, created_minutes_ago=100)
    P, R, _ = run_due('G1')
    s.eq(R, 1, 'G1 one stale target recovered')
    data = get(pid).data
    t = tgt(data, 'fb')
    s.eq((data['status'], t['status']), ('published', 'published'), 'G1 found on the page = published')
    s.eq(t['permalink'], f'https://www.facebook.com/{ACC["fb"]}/posts/{planted["id"].split("_")[1]}', 'G1 the permalink of the post that was found')
    s.eq(len(fb_page_posts(SI.entries(st))), 0, 'G1 nothing was sent again')
    s.ck(any(e['method'] == 'GET' and e['path'].endswith(f'/{ACC["fb"]}/feed') for e in SI.entries(st)), 'G1 it was looked up on the stand-in')

    # ---- G2 the same, but the post is NOT on the page: a person decides, never re-sent
    st = SI.last()
    d = mk('writer', f'E2E-G2 {NONCE} worker died, post missing', ['fb']).data
    pid = d['id']
    release(pid, iso(utcnow() + timedelta(minutes=30)))
    stale_setup(pid)
    P, R, _ = run_due('G2')
    s.eq(R, 1, 'G2 recovered')
    data = get(pid).data
    t = tgt(data, 'fb')
    s.eq((data['status'], t['status'], t['error_code']), ('needs_check', 'needs_check', 'interrupted'), 'G2 not found = needs_check')
    s.eq(len(fb_page_posts(SI.entries(st))), 0, 'G2 nothing was sent')
    run_due('G2-again')
    s.eq(len(fb_page_posts(SI.entries(st))), 0, 'G2 and the next run sends nothing either')

    # ---- G3 LinkedIn, post exists
    st = SI.last()
    text = f'E2E-G3 {NONCE} ' + SPECIAL
    d = mk('writer', text, ['li']).data
    pid = d['id']
    release(pid, iso(utcnow() + timedelta(minutes=30)))
    stale_setup(pid)
    planted = SI.seed_post(platform='linkedin', author=f'urn:li:organization:{ACC["li"]}', commentary=li_escape(text), created_minutes_ago=100)
    P, R, _ = run_due('G3')
    data = get(pid).data
    t = tgt(data, 'li')
    s.eq((data['status'], t['status']), ('published', 'published'), 'G3 linkedin found = published')
    s.eq(t['permalink'], f'https://www.linkedin.com/feed/update/{planted["id"]}/', 'G3 permalink')
    s.eq(len(sel(SI.entries(st), 'POST', r'^/rest/posts$')), 0, 'G3 nothing was posted again')

    # ---- G4 a worker died BEFORE "publish started": nothing was posted, so it is queued again and sent once
    st = SI.last()
    d = mk('writer', f'E2E-G4 {NONCE} worker died before the call', ['fb']).data
    pid = d['id']
    release(pid, iso(utcnow() + timedelta(minutes=30)))
    stale_setup(pid, key_started=False)
    P, R, _ = run_due('G4-1')
    s.eq((R, P), (1, 1), 'G4 the run recovers it (nothing had started, so it is queued again for NOW) and sends it in the same run')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'G4 exactly one feed call')
    P, R, _ = run_due('G4-2')
    s.eq((P, R), (0, 0), 'G4 the next run has nothing to do')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'G4 still exactly one feed call')
    s.eq(get(pid).data['status'], 'published', 'G4 published')

    # ---- G5 a worker died while only WATCHING a Facebook video that was accepted: the next run looks again and never uploads again
    st = SI.last()
    SI.rule(r'^GET /v[\d.]+/\d+$', times=2, query='fields=status', mode='processing')
    d = mk('writer', f'E2E-G5 {NONCE} accepted video', ['fb'], video='reel.mp4').data
    pid = d['id']
    release(pid, 'now')
    run_due('G5-1')
    row = dbh('post', pid)
    t = row['targets'][0]
    s.eq((t['status'], row['status']), ('pending', 'publishing'), 'G5 accepted and still processing')
    dbh('set-target', t['id'], 'status=publishing', 'claimed_at=now-2h', 'claim_token=old')
    P, R, _ = run_due('G5-2')
    s.eq(R, 1, 'G5 the stale claim was recovered')
    data = get(pid).data
    s.eq((data['status'], len(posts_of(SI.entries(st), 'fb', 'videos'))), ('published', 1), 'G5 only looked at again: published, and the video was uploaded once')

    # ---- G6 the edge of "stale": a claim 10 minutes old may still belong to a live worker (left alone); one 31 minutes old does not (taken over)
    st = SI.last()
    d = mk('writer', f'E2E-G6 {NONCE} claim of a worker that may be alive', ['fb']).data
    pid = d['id']
    release(pid, iso(utcnow() + timedelta(minutes=30)))
    tid = dbh('post', pid)['targets'][0]['id']
    dbh('set-post', pid, 'status=publishing', 'scheduled_for=now-3h')
    dbh('set-target', tid, 'status=publishing', 'claimed_at=now-10m', 'publish_started_at=now-10m', 'claim_token=old', 'attempts=1')
    P, R, _ = run_due('G6-1')
    s.eq((P, R), (0, 0), 'G6 a claim 10 minutes old is left alone')
    s.eq(dbh('post', pid)['targets'][0]['status'], 'publishing', 'G6 still held by its worker')
    dbh('set-target', tid, 'claimed_at=now-31m')
    P, R, _ = run_due('G6-2')
    s.eq(R, 1, 'G6 at 31 minutes it is taken over')
    s.eq(get(pid).data['status'], 'needs_check', 'G6 started but not on the page: a person decides')
    s.eq(len(fb_page_posts(SI.entries(st))), 0, 'G6 nothing was sent')


# ================================================================ H
def scn_H(s):
    fb, ig, li = CON['facebook'], CON['instagram'], CON['linkedin']
    st = SI.last()
    # ---- H1 rules, refused before anything is sent
    d = mk('writer', f'E2E-H1 {NONCE} instagram needs media', ['ig']).data
    r = submit(d['id'])
    s.eq((r.status, r.code), (422, 'instagram_needs_media'), 'H1 instagram without media is refused at submit')
    s.eq([(v['code'], v['platform']) for v in (r.body.get('violations') or [])], [('instagram_needs_media', 'instagram_business')], 'H1 the violations list')
    s.ck('needs an image or a video' in str(r.body.get('message')), f'H1 plain words ({r.body.get("message")})')
    r = release(d['id'], 'now')
    s.eq((r.status, r.code), (422, 'instagram_needs_media'), 'H1 and at release')
    d2 = mk('writer', f'E2E-H1b {NONCE} several reasons', ['ig', 'li'], video='clip.mov').data
    r = submit(d2['id'])
    s.eq(r.status, 422, 'H1 a MOV on LinkedIn (MP4 only) is refused at submit')
    s.eq(sorted((v['code'], v['platform']) for v in (r.body.get('violations') or [])), [('linkedin_video_type', 'linkedin')], 'H1 only LinkedIn objects to a MOV (Instagram takes it)')
    d3 = mk('writer', f'E2E-H1c {NONCE} short and long', ['ig', 'li'], video='short.mp4').data
    r = submit(d3['id'])
    s.eq(sorted((v['code']) for v in (r.body.get('violations') or [])), ['instagram_video_short', 'linkedin_video_short'], 'H1 a 1-second video: both objections listed')
    d4 = mk('writer', f'E2E-H1d {NONCE} twenty minutes', ['ig', 'li', 'fb'], video='long.mp4').data
    r = submit(d4['id'])
    s.eq(sorted((v['code']) for v in (r.body.get('violations') or [])), ['instagram_video_long'], 'H1 a 20-minute video: only Instagram objects')
    d5 = mk('writer', f'E2E-H1e {NONCE} caption' + ' x' * 1100, ['fb', 'ig'], image='pic.jpg').data
    r = submit(d5['id'])
    s.eq((r.status, r.code), (422, 'caption_too_long'), 'H1 an Instagram caption over 2,200 characters is refused')
    s.eq(len(r.body.get('violations') or []), 1, 'H1 and Facebook has no objection')
    r = mk('writer', 'x' * 3001, ['fb'], expect=None)
    s.eq((r.status, r.code), (422, 'invalid'), 'H1 3,001 characters are refused at creation')
    r = mk('writer', 'x' * 3000, ['fb'], expect=None)
    s.eq(r.status, 201, 'H1 3,000 characters are accepted')
    r = mk('writer', f'E2E-H1f {NONCE} too big', ['fb'], image='big.jpg', expect=None)
    s.eq((r.status, r.code), (422, 'file_too_large'), 'H1 an image over the 8 MB limit is refused')
    r = mk('writer', f'E2E-H1g {NONCE} not a jpeg', ['fb'], image='fake.jpg', expect=None)
    s.eq((r.status, r.code), (422, 'file_type'), 'H1 a PNG renamed .jpg is refused (the type comes from the bytes)')
    r = mk('writer', f'E2E-H1h {NONCE} gif', ['fb'], image='note.gif', expect=None)
    s.eq((r.status, r.code), (422, 'file_type'), 'H1 a GIF is refused')
    r = mk('writer', f'E2E-H1i {NONCE} huge video', ['fb'], video='huge.mp4', expect=None)
    s.eq((r.status, r.code), (422, 'file_too_large'), 'H1 a video over the 30 MB limit of this rehearsal is refused')
    r = mk('writer', f'E2E-H1j {NONCE} both', ['fb'], image='pic.jpg', video='reel.mp4', expect=None)
    s.eq((r.status, r.code), (422, 'one_file'), 'H1 an image AND a video are refused')
    r = mk('writer', f'E2E-H1k {NONCE} no account', [], expect=None)
    s.eq(r.status, 201, 'H1 a draft without an account may be saved')
    r2 = submit(r.data['id'])
    s.eq((r2.status, r2.code), (422, 'no_account'), 'H1 ...but not submitted')
    r = API.call('writer', 'POST', '/api/social/posts', fields=[('message', 'x'), ('connector_ids[]', '99999')])
    s.eq((r.status, r.code), (422, 'bad_account'), 'H1 an account that does not exist is refused')
    s.eq(len(SI.entries(st)), 0, 'H1 none of that reached the platform')

    # ---- H2 the writer's rights
    d = mk('writer', f'E2E-H2 {NONCE} writer rights', ['fb']).data
    pid = d['id']
    submit(pid)
    forbidden = [('approve', {'content_hash': d['content_hash']}), ('reject', {'note': 'no thanks'}), ('schedule', {'scheduled_for': iso(utcnow() + timedelta(hours=1))}), ('unschedule', None), ('publish', None), ('release', {'when': 'now'}),
                 ('targets/1/retry', None), ('targets/1/resolve', {'result': 'not_published', 'confirm': True})]
    got = {a: post_call('writer', pid, a, b).status for a, b in forbidden}
    s.eq(got, {a: 403 for a, _ in forbidden}, 'H2 the writer cannot approve, reject, schedule, unschedule, publish, release, retry or resolve (403)')
    s.eq(get(pid, 'writer').status, 200, 'H2 the writer can read')
    s.eq(get(pid).data['status'], 'pending_approval', 'H2 nothing changed')

    # ---- H3 another organisation's token
    out = {}
    out['show'] = API.call('outsider', 'GET', f'/api/social/posts/{pid}').status
    out['submit'] = API.call('outsider', 'POST', f'/api/social/posts/{pid}/submit').status
    out['approve'] = API.call('outsider', 'POST', f'/api/social/posts/{pid}/approve', json_body={'content_hash': d['content_hash']}).status
    out['release'] = API.call('outsider', 'POST', f'/api/social/posts/{pid}/release', json_body={'when': 'now'}).status
    out['delete'] = API.call('outsider', 'DELETE', f'/api/social/posts/{pid}').status
    out['duplicate'] = API.call('outsider', 'POST', f'/api/social/posts/{pid}/duplicate').status
    out['plan'] = API.call('outsider', 'POST', f'/api/social/posts/{pid}/plan', json_body={'planned_for': None}).status
    s.eq(out, {k: 404 for k in out}, 'H3 another organisation gets 404 on every call about this post')
    r = API.call('outsider', 'GET', '/api/social/posts')
    s.eq((r.status, r.data['total'], r.data['counts']['all']), (200, 0, 0), 'H3 and its own list is empty')
    r = API.call('outsider', 'GET', '/api/social/accounts')
    s.eq((r.status, r.data), (200, []), 'H3 it sees none of this organisation\'s accounts')
    r = API.call('outsider', 'POST', '/api/social/posts', fields=[('message', 'x'), ('connector_ids[]', str(fb))])
    s.eq((r.status, r.code), (422, 'bad_account'), 'H3 it cannot post to this organisation\'s account')
    s.eq(get(pid).data['status'], 'pending_approval', 'H3 the post was not touched')
    r = API.call('admin', 'POST', f'/api/social/posts/{pid}/reject', json_body={'note': 'rejecting for the test'})
    s.eq((r.status, r.data['status']), (200, 'draft'), 'H3b an administrator can reject (back to draft)')

    # ---- H4 the calendar
    base = utcnow().replace(hour=0, minute=0, second=0, microsecond=0)
    jan = parse('2027-01-01T00:00:00Z')
    mk_at = lambda day, hour: iso(jan.replace(day=day, hour=hour))
    p1 = mk('writer', f'E2E-H4 {NONCE} planned draft', ['fb'], planned=mk_at(5, 10)).data
    p2 = mk('writer', f'E2E-H4 {NONCE} approved + planned', ['li'], planned=mk_at(12, 8)).data
    submit(p2['id'])
    approve(p2['id'], p2['content_hash'])
    p3 = mk('writer', f'E2E-H4 {NONCE} scheduled', ['fb', 'li']).data
    r = release(p3['id'], mk_at(10, 9))
    s.eq(r.status, 200, 'H4 scheduled post made')
    p4 = mk('writer', f'E2E-H4 {NONCE} no date', ['ig'], image='pic.jpg').data
    r = API.call('admin', 'GET', f'/api/social/calendar?from={mk_at(1, 0)}&to=2027-02-01T00:00:00Z')
    s.eq(r.status, 200, 'H4 calendar answers')
    items = {i['id']: i for i in r.data['items']}
    s.eq(sorted(i for i in items if i in (p1['id'], p2['id'], p3['id'], p4['id'])), sorted([p1['id'], p2['id'], p3['id']]), 'H4 the three dated posts are in January and the undated one is not')
    for p, want_kind, want_at in [(p1, 'planned', mk_at(5, 10)), (p2, 'planned', mk_at(12, 8)), (p3, 'scheduled', mk_at(10, 9))]:
        i = items.get(p['id'])
        if i:
            s.eq((i['at_kind'], iso(parse(i['at']))), (want_kind, want_at), f'H4 post {p["id"]} sits at its time with the right kind')
    rows = dbh('posts')['posts']
    unplanned = sum(1 for x in rows if x['status'] in ('draft', 'pending_approval', 'approved') and x['scheduled_for'] is None and x['planned_for'] is None)
    s.eq(r.data['unplanned_count'], unplanned, 'H4 unplanned_count equals the rows without a date (from the database)')
    s.eq(r.data['truncated'], False, 'H4 not truncated')
    r = API.call('admin', 'GET', '/api/social/calendar?from=2026-12-01T00:00:00Z&to=2027-01-15T00:00:00Z&statuses=published')
    pub = [i for i in r.data['items']]
    s.ck(len(pub) > 0 and all(i['at_kind'] == 'published' and i['status'] == 'published' for i in pub), f'H4 published posts sit at the time they went out ({len(pub)} of them)')
    for i in pub[:3]:
        latest = max(parse(t['published_at']) for t in i['targets'] if t['published_at'])
        s.eq(parse(i['at']), latest, f'H4 post {i["id"]} at = its latest published_at')
    r = API.call('admin', 'GET', f'/api/social/calendar?from={mk_at(1, 0)}&to=2027-02-01T00:00:00Z&platforms=linkedin')
    s.eq(sorted(i['id'] for i in r.data['items'] if i['id'] in (p1['id'], p2['id'], p3['id'])), sorted([p2['id'], p3['id']]), 'H4 the platform filter')
    r = API.call('admin', 'GET', f'/api/social/calendar?from={mk_at(1, 0)}&to=2027-02-01T00:00:00Z&connector_ids={fb}')
    s.eq(sorted(i['id'] for i in r.data['items'] if i['id'] in (p1['id'], p2['id'], p3['id'])), sorted([p1['id'], p3['id']]), 'H4 the account filter')
    r = API.call('admin', 'GET', f'/api/social/calendar?from={mk_at(1, 0)}&to=2027-02-01T00:00:00Z&statuses=scheduled')
    s.eq(sorted(i['id'] for i in r.data['items'] if i['id'] in (p1['id'], p2['id'], p3['id'])), [p3['id']], 'H4 the status filter')
    r = API.call('admin', 'GET', '/api/social/calendar?from=2027-01-01T00:00:00Z&to=2027-04-01T00:00:00Z')
    s.eq((r.status, r.code), (422, 'range_too_long'), 'H4 more than 70 days is refused')
    r = API.call('admin', 'GET', '/api/social/calendar?from=2027-02-01T00:00:00Z&to=2027-01-01T00:00:00Z')
    s.eq((r.status, r.code), (422, 'bad_range'), 'H4 a reversed range is refused')

    # ---- H5 lists, filters and counts
    rows = dbh('posts')['posts']
    by_status = {}
    for x in rows:
        by_status[x['status']] = by_status.get(x['status'], 0) + 1
    r = API.call('admin', 'GET', '/api/social/posts?per_page=100')
    c = r.data['counts']
    s.eq(c['all'], len(rows), 'H5 counts.all equals the rows in the database')
    s.eq({k: v for k, v in c.items() if k != 'all' and v}, by_status, 'H5 every status count equals the database')
    s.eq((r.data['total'], len(r.data['items'])), (len(rows), len(rows)), 'H5 total and items')
    s.ck(all(i['content_hash'] is None and i['deletable'] is not None for i in r.data['items']), 'H5 list items carry no content_hash and a deletable flag (never null for a list)')
    s.eq([i['id'] for i in r.data['items']], sorted((x['id'] for x in rows), reverse=True), 'H5 newest first')
    r = API.call('admin', 'GET', '/api/social/posts?per_page=100&sort=oldest')
    s.eq([i['id'] for i in r.data['items']], sorted(x['id'] for x in rows), 'H5 oldest first')
    r = API.call('admin', 'GET', '/api/social/posts?status=published&per_page=100')
    s.eq((r.data['total'], {i['status'] for i in r.data['items']}), (by_status.get('published', 0), {'published'}), 'H5 the status filter')
    s.eq(r.data['counts']['all'], len(rows), 'H5 counts ignore the status filter')
    r = API.call('admin', 'GET', f'/api/social/posts?platforms=linkedin&per_page=100')
    want = sorted(x['id'] for x in rows if any(t['platform'] == 'linkedin' for t in x['targets']))
    s.eq(sorted(i['id'] for i in r.data['items']), want, 'H5 the platform filter')
    r = API.call('admin', 'GET', f'/api/social/posts?connector_ids={ig}&per_page=100')
    want = sorted(x['id'] for x in rows if any(t['connector_id'] == ig for t in x['targets']))
    s.eq(sorted(i['id'] for i in r.data['items']), want, 'H5 the account filter')
    r = API.call('admin', 'GET', '/api/social/posts?per_page=3&page=2')
    s.eq((len(r.data['items']), r.data['page'], r.data['last_page']), (3, 2, -(-len(rows) // 3)), 'H5 paging')
    pct = mk('writer', f'E2E-H5 {NONCE} 100%_done literal', ['fb']).data
    r = API.call('admin', 'GET', '/api/social/posts?q=100%25_done')
    s.eq([i['id'] for i in r.data['items']], [pct['id']], 'H5 the search finds the literal text')
    r = API.call('admin', 'GET', '/api/social/posts?q=%25')
    s.ck(r.data['total'] < len(rows) + 1 and all('%' in (i['message'] or '') for i in r.data['items']), 'H5 a lone % is searched as a character, not as a wildcard')
    lo, hi = parse('2027-01-04T00:00:00Z'), parse('2027-01-20T00:00:00Z')
    r = API.call('admin', 'GET', f'/api/social/posts?from={iso(lo)}&to={iso(hi)}&per_page=100')
    sits = lambda x: parse((x['scheduled_for'] or x['planned_for']).replace(' ', 'T') + 'Z') if (x['scheduled_for'] or x['planned_for']) else None
    want = sorted(x['id'] for x in dbh('posts')['posts'] if sits(x) is not None and lo <= sits(x) < hi)
    s.ck(set([p1['id'], p2['id'], p3['id']]) <= set(want), 'H5 (the three January posts are in the expected set, computed from the database rows)')
    s.eq(sorted(i['id'] for i in r.data['items']), want, 'H5 the date range uses the time a post sits at (scheduled, else planned): the list equals the rows whose time is in the range')
    r = API.call('admin', 'GET', '/api/social/posts?sort=schedule&per_page=100')
    allrows = dbh('posts')['posts']
    dated = sorted((x for x in allrows if sits(x) is not None), key=lambda x: (sits(x), -x['id']))
    undated = sorted((x for x in allrows if sits(x) is None), key=lambda x: -x['id'])
    s.eq([i['id'] for i in r.data['items']], [x['id'] for x in dated + undated], 'H5 sort=schedule: dated posts by their time, then the undated ones newest first')
    # `locked` and `deletable` of every post in the list, against what the rows and the history say (an oracle that does not use the module's own code)
    rows_now = dbh('posts')['posts']
    ever_approved = {e['post_id'] for e in dbh('events-all')['events'] if e['action'] == 'approved'}
    listed = API.call('admin', 'GET', '/api/social/posts?per_page=100').data['items']
    s.eq(len(listed), len(rows_now), 'H5 the list has every post')
    wrong_locked = [i['id'] for i in listed if i['locked'] != any(x['status'] == 'publishing' or any(t['status'] in ('publishing', 'published', 'needs_check') for t in x['targets']) for x in rows_now if x['id'] == i['id'])]
    wrong_deletable = [i['id'] for i in listed if i['deletable'] != (i['id'] not in ever_approved)]
    s.eq((wrong_locked, wrong_deletable), ([], []), 'H5 `locked` and `deletable` of every listed post agree with the rows and the history')

    # ---- H6 duplicate
    src = mk('writer', f'E2E-H6 {NONCE} duplicate me', ['fb', 'li'], image='pic.jpg', link='https://www.acme.edu/x').data
    r = API.call('writer', 'POST', f'/api/social/posts/{src["id"]}/duplicate')
    s.eq(r.status, 201, 'H6 duplicate answers 201')
    cp = r.data
    s.eq((cp['status'], cp['message'], cp['link_url'], cp['media']['url'], sorted(t['connector_id'] for t in cp['targets'])), ('draft', src['message'], src['link_url'], src['media']['url'], sorted(t['connector_id'] for t in src['targets'])), 'H6 same words, link, file and accounts, as a draft')
    s.ck(cp['id'] != src['id'], 'H6 a new post')
    s.eq(actions(cp), ['created', 'duplicated'], 'H6 history')
    s.eq(next(e['detail'] for e in cp['events'] if e['action'] == 'duplicated'), f'Copied from post #{src["id"]}.', 'H6 detail')
    s.eq(get(src['id']).data['status'], 'draft', 'H6 the original is untouched')

    # ---- H7 delete
    gone = mk('writer', f'E2E-H7 {NONCE} delete me', ['fb']).data
    r = API.call('writer', 'DELETE', f'/api/social/posts/{gone["id"]}')
    s.eq((r.status, r.body.get('message')), (200, 'Post deleted.'), 'H7 a never-approved draft can be deleted')
    s.eq(get(gone['id']).status, 404, 'H7 and it is gone')
    s.eq(dbh('counts')['events'] >= 0, True, 'H7 (counts read)')
    appr = mk('writer', f'E2E-H7b {NONCE} approved, not deletable', ['fb']).data
    submit(appr['id'])
    approve(appr['id'], appr['content_hash'])
    r = API.call('writer', 'DELETE', f'/api/social/posts/{appr["id"]}')
    s.eq((r.status, r.code), (409, 'has_history'), 'H7 an approved post is kept for the record (409)')
    pubd = [x for x in rows if x['status'] == 'published']
    if pubd:
        r = API.call('admin', 'DELETE', f'/api/social/posts/{pubd[0]["id"]}')
        s.eq((r.status, r.code), (409, 'locked'), 'H7 a published post cannot be deleted (409 locked)')
    r = get(appr['id']).data
    s.eq(r['deletable'], False, 'H7 the detail says deletable=false once approved')

    # ---- H10 the exact form the screens send: an empty link and an empty wanted date; H11 replace and remove the file
    r = mk('writer', f'E2E-H10 {NONCE} the form as the screen sends it', ['fb'], image='pic.jpg', extra_fields=[('link_url', ''), ('planned_for', '')], expect=None)
    s.eq(r.status, 201, 'H10 empty link_url and planned_for are accepted on create')
    form_post = r.data
    s.eq((form_post['link_url'], form_post['planned_for']), (None, None), 'H10 and stored as "none"')
    r = API.call('writer', 'POST', f'/api/social/posts/{form_post["id"]}', fields=[('message', form_post['message']), ('link_url', ''), ('connector_ids[]', str(CON['facebook'])), ('planned_for', '')])
    s.eq((r.status, r.data['status']), (200, 'draft'), 'H10 and on update')
    old_url = form_post['media']['url']
    r = API.call('writer', 'POST', f'/api/social/posts/{form_post["id"]}', fields=[('message', form_post['message']), ('connector_ids[]', str(CON['facebook'])), ('remove_media', '1')])
    s.eq((r.status, r.data['media'], r.data['image_url']), (200, None, None), 'H11 remove_media takes the picture off the post')
    r = API.call('writer', 'POST', f'/api/social/posts/{form_post["id"]}', fields=[('message', form_post['message']), ('connector_ids[]', str(CON['facebook']))], files=[('image', fileparts('pic2.jpg'))])
    s.eq(r.status, 200, 'H11 a new picture can be added')
    s.ck(r.data['media'] and r.data['media']['url'] != old_url and r.data['media']['size'] == FILES['pic2.jpg']['bytes'], 'H11 it is a new file (a new address: an earlier approval can never point at a replaced file)')
    r = API.call('admin', 'GET', '/api/social/accounts')
    s.eq(sorted(a['platform'] for a in r.data), ['facebook_page', 'facebook_page', 'instagram_business', 'linkedin'], 'H8 accounts lists the four connectors')
    caps = {a['platform']: a['capabilities'] for a in r.data}
    s.eq((caps['instagram_business']['text'], caps['instagram_business']['image_types'], caps['linkedin']['video_types'], caps['linkedin']['max_chars'], caps['instagram_business']['max_chars']),
         (False, ['image/jpeg'], ['video/mp4'], 3000, 2200), 'H8 the capabilities the screens read')
    s.eq(r.body['limits'], {'max_image_mb': 8, 'max_video_mb': 30, 'max_accounts': 10, 'max_chars': 3000}, 'H8 limits')
    r2 = API.call('writer', 'GET', '/api/social/accounts')
    s.eq((r2.status, r2.body['can_decide']), (200, False), 'H8 the writer is told it cannot decide')
    s.eq(r.body['can_decide'], True, 'H8 the administrator can')

    # ---- H9 the shapes the screens read (SOCIAL-CONTRACT section 4 and services/social/index.ts): every key present, nothing secret
    POST_KEYS = {'id', 'message', 'link_url', 'image_url', 'media', 'status', 'content_hash', 'decision_note', 'created_by', 'created_by_name', 'approved_by_name', 'approved_at', 'deletable',
                 'scheduled_for', 'planned_for', 'created_at', 'updated_at', 'locked', 'targets'}
    TARGET_KEYS = {'id', 'connector_id', 'platform', 'account_name', 'status', 'permalink', 'published_at', 'error', 'error_code', 'attempts', 'next_attempt_at'}
    ACCOUNT_KEYS = {'id', 'platform', 'name', 'account_name', 'ready', 'publish_status', 'publish_error', 'publish_expires_at', 'needs_reconnect', 'capabilities'}
    CAP_KEYS = {'text', 'image', 'video', 'link', 'max_chars', 'image_types', 'video_types', 'min_video_seconds', 'max_video_seconds', 'max_video_mb'}
    shown = get(src['id']).data
    s.eq(set(shown) - POST_KEYS, {'events'}, 'H9 the post carries exactly the contract keys plus events')
    s.eq(POST_KEYS - set(shown), set(), 'H9 no contract key missing from a post')
    s.eq(set(shown['targets'][0]) ^ TARGET_KEYS, set(), 'H9 target keys')
    s.eq(set(shown['media']) ^ {'kind', 'url', 'mime', 'size', 'width', 'height', 'duration_ms'}, set(), 'H9 media keys')
    s.ck(all(set(e) == {'action', 'detail', 'by', 'at', 'target_id'} for e in shown['events']), 'H9 event keys')
    s.ck(all(set(a) == ACCOUNT_KEYS and set(a['capabilities']) == CAP_KEYS for a in r.data), 'H9 account keys and capability keys')
    s.eq(set(r.body) - {'data'}, {'status', 'user_id', 'can_decide', 'require_second_approver', 'limits', 'timezone', 'server_time'}, 'H9 accounts answer keys')
    text_all = json.dumps(shown) + json.dumps(r.body)
    s.ck('q1fake-' not in text_all and 'access_token' not in text_all and 'claim_token' not in text_all and 'publish_credentials' not in text_all, 'H9 no credential, token or claim token in any answer')
    lst = API.call('admin', 'GET', '/api/social/posts?per_page=5').data
    s.eq(set(lst), {'items', 'total', 'page', 'last_page', 'counts'}, 'H9 list answer keys')
    s.ck(all(set(i) == POST_KEYS for i in lst['items']), 'H9 list items carry the post keys and no events')
    cal = API.call('admin', 'GET', '/api/social/calendar?from=2026-12-01T00:00:00Z&to=2027-02-01T00:00:00Z').data
    s.eq(set(cal), {'items', 'unplanned_count', 'from', 'to', 'truncated'}, 'H9 calendar answer keys')
    s.ck(all(set(i) == POST_KEYS | {'at', 'at_kind'} for i in cal['items']), 'H9 calendar items are posts plus at and at_kind')
    s.ck(all(i['at_kind'] in ('scheduled', 'planned', 'published') and i['at'] for i in cal['items']), 'H9 at_kind is one of the three')


# ================================================================ I
def scn_I(s):
    fb, off, li = CON['facebook'], CON['facebook_off'], CON['linkedin']
    st = SI.last()
    # ---- I1 an account where publishing was never enabled
    a = accounts()[off]
    s.eq((a['ready'], a['needs_reconnect'], a['publish_status']), (False, False, None), 'I1 the "not enabled" account: not ready, and no renewal to do (a first-time enable)')
    d = mk('writer', f'E2E-I1 {NONCE} not enabled', ['off']).data
    r = release(d['id'], 'now')
    s.eq((r.status, r.code), (422, 'account_not_ready'), 'I1 release is refused')
    s.ck('Connectors screen' in str(r.body.get('message')), f'I1 and says where to go ({r.body.get("message")})')
    s.eq(r.body.get('accounts'), [off], 'I1 the refusal names the account')
    submit(d['id'])
    approve(d['id'], d['content_hash'])
    r = schedule(d['id'], iso(utcnow() + timedelta(hours=2)))
    s.eq((r.status, r.code), (422, 'account_not_ready'), 'I1 schedule is refused')
    r = post_call('admin', d['id'], 'publish')
    s.eq((r.status, r.code), (422, 'account_not_ready'), 'I1 publish now is refused')
    nothing_sent(s, st, 'I1')

    # ---- I2 LinkedIn: the permission ended by date
    dbh('set-connector', li, 'publish_expires_at=now-1h')
    a = accounts()[li]
    s.eq((a['ready'], a['needs_reconnect']), (False, True), 'I2 expired by date: ready false, needs_reconnect true')
    d = mk('writer', f'E2E-I2 {NONCE} linkedin expired', ['li']).data
    r = release(d['id'], 'now')
    s.eq((r.status, r.code), (422, 'account_not_ready'), 'I2 release is refused at the door')
    # the same account, but the permission ends AFTER the post was scheduled: the publisher refuses before any call
    dbh('set-connector', li, 'publish_expires_at=now+2d')
    d = mk('writer', f'E2E-I2b {NONCE} expires after scheduling', ['li']).data
    pid = d['id']
    r = release(pid, iso(utcnow() + timedelta(hours=1)))
    s.eq(r.status, 200, 'I2b scheduled while the account was ready')
    dbh('set-connector', li, 'publish_expires_at=now-1h')
    dbh('set-post', pid, 'scheduled_for=now-1m')
    P, R, _ = run_due('I2b')
    data = get(pid).data
    t = tgt(data, 'li')
    s.eq((data['status'], t['status'], t['error_code']), ('failed', 'failed', 'token_expired'), 'I2b the clock refuses it as token_expired')
    s.eq(dbh('connector', li)['publish_status'], 'expired', 'I2b the connector is marked expired')
    nothing_sent(s, st, 'I2b no call was made with an expired permission')
    dbh('set-connector', li, 'publish_status=granted', 'publish_error=null', 'publish_expires_at=now+5d')
    a = accounts()[li]
    s.eq((a['ready'], a['needs_reconnect']), (True, True), 'I2 restored: ready, and (5 days) still due a renewal')


# ================================================================ K  (beyond the brief)
def scn_K(s):
    # ---- K1 what was approved is not what is there any more (changed behind the server's back): the clock must not send it
    st = SI.last()
    d = mk('writer', f'E2E-K1 {NONCE} approved words', ['fb']).data
    pid = d['id']
    r = release(pid, iso(utcnow() + timedelta(minutes=30)))
    s.eq((r.status, r.data['status']), (200, 'scheduled'), 'K1 scheduled')
    dbh('set-post', pid, f'message=E2E-K1 {NONCE} CHANGED AFTER APPROVAL', 'scheduled_for=now-1m')
    P, R, _ = run_due('K1')
    s.eq(P, 0, 'K1 nothing published')
    data = get(pid).data
    s.eq(data['status'], 'draft', 'K1 the post went back to draft')
    s.eq((data['approved_by_name'], data['scheduled_for']), (None, None), 'K1 the approval and the schedule are gone')
    s.ck('approval_invalidated' in actions(data), f'K1 the history says so ({actions(data)})')
    s.ck('Nothing was published.' in str(next((e['detail'] for e in data['events'] if e['action'] == 'approval_invalidated'), '')), 'K1 in plain words')
    nothing_sent(s, st, 'K1')
    run_due('K1-again')
    nothing_sent(s, st, 'K1 second run')

    # ---- K2 three workers start at the same moment on one due post: one visible call, one "publish started"
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', mode='slow', delay_ms=7000)
    d = mk('writer', f'E2E-K2 {NONCE} three workers', ['fb']).data
    pid = d['id']
    release(pid, iso(utcnow() + timedelta(minutes=30)))
    dbh('set-post', pid, 'scheduled_for=now-1m')
    with ThreadPoolExecutor(3) as pool:
        futures = [pool.submit(run_due, f'K2-{i}') for i in range(3)]
        done = [f.result() for f in futures]
    s.eq(sum((x[0] or 0) for x in done), 1, f'K2 exactly one of the three workers published it ({[x[:2] for x in done]})')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'K2 exactly one feed call reached the platform')
    data = get(pid).data
    s.eq(data['status'], 'published', 'K2 published')
    s.eq((actions(data).count('publish_started'), actions(data).count('published')), (1, 1), 'K2 one "publish started" and one "published" in the history')
    s.eq(dbh('post', pid)['targets'][0]['attempts'], 1, 'K2 the target was claimed once')

    # ---- K3 a retry is refused while the account is busy being published (publishing = locked)
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', mode='slow', delay_ms=14000)
    d = mk('writer', f'E2E-K3 {NONCE} edit while publishing', ['fb']).data
    pid = d['id']
    release(pid, iso(utcnow() + timedelta(minutes=30)))
    dbh('set-post', pid, 'scheduled_for=now-1m')
    with ThreadPoolExecutor(1) as pool:
        worker = pool.submit(run_due, 'K3')
        for _ in range(60):   # wait until the worker holds the post (the screens call that "locked")
            if get(pid).data['locked']:
                break
            time.sleep(0.5)
        s.eq(get(pid).data['status'], 'publishing', 'K3 the post is "publishing" while the platform is slow to answer')
        r = API.call('writer', 'POST', f'/api/social/posts/{pid}', fields=[('message', f'E2E-K3 {NONCE} edited meanwhile'), ('connector_ids[]', str(CON['facebook']))])
        s.eq((r.status, r.code), (409, 'locked'), 'K3 an edit while the post is being published is refused')
        r = API.call('writer', 'DELETE', f'/api/social/posts/{pid}')
        s.eq((r.status, r.code), (409, 'locked'), 'K3 so is a delete')
        r = post_call('admin', pid, 'unschedule')
        s.eq((r.status, r.code), (409, 'wrong_status'), 'K3 and an unschedule')
        worker.result()
    s.eq(get(pid).data['status'], 'published', 'K3 it was published as approved')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'K3 one feed call')

    # ---- K4 "Publish now" in the browser and the clock at the same moment: one send, whoever is first
    st = SI.last()
    SI.rule(rf'^POST /v[\d.]+/{ACC["fb"]}/feed$', mode='slow', delay_ms=6000)
    d = mk('writer', f'E2E-K4 {NONCE} publish now against the clock', ['fb']).data
    pid = d['id']
    release(pid, iso(utcnow() + timedelta(minutes=30)))
    dbh('set-post', pid, 'scheduled_for=now-1m')
    with ThreadPoolExecutor(1) as pool:
        clock = pool.submit(run_due, 'K4')
        r = post_call('admin', pid, 'publish')
        clock.result()
    s.ck(r.status in (200, 409), f'K4 the request is answered cleanly whoever got there first ({r.status})')
    s.eq(len(posts_of(SI.entries(st), 'fb', 'feed')), 1, 'K4 exactly one feed call')
    data = get(pid).data
    s.eq((data['status'], actions(data).count('publish_started')), ('published', 1), 'K4 published, one "publish started"')


# ================================================================ J
def scn_J(s):
    stats = SI.stats()
    s.eq(stats['host_refusals'], 0, 'J the stand-in refused no request addressed to another host (counter 0)')
    s.eq(stats['media_refusals'], 0, 'J the stand-in refused no media address outside the local media server')
    s.eq(stats['unhandled'], 0, 'J no call the stand-in did not know')
    s.eq(stats['token_in_url_or_body'], 0, 'J no token travelled in a URL or a body')
    s.eq(stats['outside_scenario'], 0, 'J every call it saw was made inside a scenario')
    allE = SI.entries(0)
    s.ck(all(e.get('scenario') for e in allE if not e.get('refused')), 'J every logged call carries a scenario letter')
    s.ck(not any(e.get('refused') for e in allE), 'J no refused entry in the log')
    bad = [e for e in allE if e.get('status') == 404]
    s.eq(len(bad), 0, 'J no call to an address the stand-in does not serve')
    s.note(f'J the stand-in logged {len(allE)} platform calls in all')
    # no token value in any file of this run
    secrets = [t.strip() for t in (Q1 / 'token-admin.secret', Q1 / 'token-writer.secret', Q1 / 'token-outsider.secret') for t in [t.read_text(encoding='utf-8')]]
    for info in FAKE.values():
        secrets += [x for x in (info['read'], info['publish']) if x]
    secrets = [t for t in secrets if t]
    needles = secrets + [t.split('|', 1)[-1] for t in secrets[:3]]
    logs = {'laravel server': q1env.LOGS / 'laravel.log', 'laravel cli': q1env.LOGS / 'laravel-cli.log', 'stand-in': q1env.LOGS / 'standin.log', 'media server': q1env.LOGS / 'media.log'}
    marks_logs = json.loads((Q1 / 'logs-start.json').read_text()) if (Q1 / 'logs-start.json').exists() else {}

    def since_start(path):
        # only what this run wrote: from the size the file had when the run began
        if not path.exists():
            return ''
        with open(path, 'rb') as handle:
            handle.seek(marks_logs.get(path.name, 0))
            return handle.read().decode('utf-8', 'replace')

    for name, path in logs.items():
        text = since_start(path)
        hits = sum(text.count(n) for n in needles)
        generic = len(re.findall(r'access_token|Bearer\s+[A-Za-z0-9]', text))
        fakes = len(re.findall(r'q1fake-', text))
        s.eq((hits, fakes), (0, 0), f'J no token value in the {name} log ({len(text)} bytes, {generic} mention(s) of access_token / Bearer)')
    dump = json.dumps(allE)
    s.eq(sum(dump.count(n) for n in needles) + dump.count('q1fake-'), 0, 'J no token value in the stand-in log (only the 10-character fingerprint)')
    api_log = (Q1 / f'api-calls-{STAMP}.log').read_text(encoding='utf-8')
    s.eq(sum(api_log.count(n) for n in needles), 0, 'J no token value in the driver\'s own call log')
    # storage/logs of the product: only what this run could have added
    marks = json.loads((Q1 / 'storage-logs-start.json').read_text()) if (Q1 / 'storage-logs-start.json').exists() else None
    if marks is not None:
        added = 0
        leaks = 0
        for f in (q1env.HP / 'storage' / 'logs').glob('*.log'):
            start = marks.get(f.name, 0)
            size = f.stat().st_size
            if size > start:
                with open(f, 'rb') as handle:
                    handle.seek(start)
                    chunk = handle.read(min(size - start, 200_000_000))
                added += size - start
                text = chunk.decode('utf-8', 'replace')
                leaks += sum(text.count(n) for n in needles) + text.count('q1fake-')
        s.eq(leaks, 0, f'J no token value in the {added} bytes added to storage/logs/*.log during the run (other sessions\' test runs write there too)')
    # the Laravel logs: every error entry, classified by the exception that was logged
    entry_re = re.compile(r'^\[\d{4}-\d{2}-\d{2} [\d:]{8}\] \w+\.(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$')
    refusal_class = 'App\\Domain\\Social\\SocialPostRefused'
    by_class, others, warnings = {}, [], []
    for name in ('laravel server', 'laravel cli'):
        for line in since_start(logs[name]).splitlines():
            m = entry_re.match(line)
            if m and m.group(1) in ('ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'):
                c = re.search(r'"exception":"\[object\] \(([\w\\]+)\(code', m.group(2))
                cls = c.group(1).replace('\\\\', '\\') if c else 'a log line without an exception'   # the log escapes each backslash of the class name
                by_class[cls] = by_class.get(cls, 0) + 1
                if cls != refusal_class:
                    others.append(f'{name}: {m.group(2)[:200]}')
            elif m and m.group(1) == 'WARNING':
                warnings.append(f'{name}: {m.group(2)[:200]}')
            elif re.search(r'Fatal error|Parse error|Warning: |Notice: |Deprecated: ', line):
                others.append(f'{name}: {line.strip()[:200]}')
    by_status = {}
    for _role, _method, _path, code, _took in API.calls:
        by_status[code] = by_status.get(code, 0) + 1
    s.note(f'J the driver made {len(API.calls)} API calls; the Laravel server answered: ' + ', '.join(f'{k} x{v}' for k, v in sorted(by_status.items())))
    s.eq([c for c in API.calls if c[3] >= 500], [], 'J the Laravel server answered no HTTP 5xx to any call of this run')
    seen_uris = len(re.findall(r'\[(?:GET|POST|PUT|DELETE)\] URI: (/\S*)', since_start(logs['laravel server'])))
    s.note(f'J the server log shows {seen_uris} request lines (path only: the router never writes a query string, so a token in a URL cannot reach this file)')
    s.note('J error entries in the Laravel logs by exception class: ' + (json.dumps(by_class) if by_class else 'none'))
    s.note('J WARNING entries: ' + ('; '.join(warnings[:8]) if warnings else 'none'))
    s.eq(others, [], 'J no exception in the Laravel logs other than the refusals the module throws on purpose')
    s.eq(warnings, [], 'J no warning in the Laravel logs')
    s.note(f'J OBSERVATION: {by_class.get(refusal_class, 0)} ordinary refusals (404 / 409 / 422 / 403 answers) were each written to the log as an ERROR with a full stack trace (SocialPostRefused is reported like a crash)')


SCENARIOS = [
    ('A', 'Facebook text: one post, one call, history, second release refused', scn_A),
    ('B', 'Facebook image, Instagram image (+PNG refused), Instagram Reel, Facebook video', scn_B),
    ('C', 'LinkedIn text (escaping), link, image, video (parts, finalise, wait, post)', scn_C),
    ('D', 'Scheduling: not before the time, once after, no duplicates; edit, reschedule, unschedule, plan', scn_D),
    ('E', 'Several accounts in one post; one fails; retry sends only that one', scn_E),
    ('F', 'Failure words: token, media, rate limit, unclear answers, resolve, retry', scn_F),
    ('G', 'Interrupted worker: looked up, never re-sent', scn_G),
    ('H', 'Rules and rights, other organisation, calendar, lists and counts, duplicate, delete', scn_H),
    ('I', 'Not enabled and expired connectors', scn_I),
    ('K', 'Beyond the brief: an approval that no longer matches is never sent; three workers at once send once; no edit while publishing', scn_K),
    ('J', 'Safety net: no stray call, no wrong host, no token in a log, no error line', scn_J),
]


def snapshot_storage_logs():
    marks = {f.name: f.stat().st_size for f in (q1env.HP / 'storage' / 'logs').glob('*.log')}
    (Q1 / 'storage-logs-start.json').write_text(json.dumps(marks))
    (Q1 / 'logs-start.json').write_text(json.dumps({f.name: f.stat().st_size for f in q1env.LOGS.glob('*.log')}))


def main(argv):
    wanted = [a.upper() for a in argv[1:]] or [sid for sid, _, _ in SCENARIOS]
    say(f'Q1 scenarios {STAMP}  tenant {TENANT}  server {q1env.BASE}  stand-in {q1env.STAND_IN}  nonce {NONCE}')
    say('connectors: ' + json.dumps(CON) + '   media: ' + ', '.join(f'{k} {v["bytes"]}B' for k, v in FILES.items() if k in ('pic.jpg', 'reel.mp4', 'li-video.mp4')))
    if not (Q1 / 'storage-logs-start.json').exists() or wanted[0] == 'A':
        snapshot_storage_logs()
    # the stand-in starts every full run from nothing
    if wanted[0] == 'A':
        SI.reset()
    results = []
    for sid, title, fn in SCENARIOS:
        if sid not in wanted:
            continue
        scn = Scn(sid, title)
        started = time.time()
        run_scenario(scn, fn, SI)
        took = time.time() - started
        reason = '' if scn.status == 'PASS' else ' | ' + ' | '.join((scn.fails[:6] + ([scn.script_error] if scn.script_error else [])))
        say(f'[{sid}] {scn.status:5s} {title}  ({scn.n} checks, {took:.0f}s){reason}')
        for note in scn.notes:
            say('      note: ' + note)
        results.append(scn)
    say('')
    say('SCENARIO TABLE')
    for scn in results:
        say(f'  {scn.sid}  {scn.status:5s}  {scn.n:3d} checks  {len(scn.fails)} failed   {scn.title}')
    fails = [f for scn in results for f in scn.fails]
    say(f'\nchecks: {sum(x.n for x in results)}   failed checks: {len(fails)}   API calls: {len(API.calls)}   throttled (429): {API.throttled}   stand-in calls: {SI.stats()["entries"]}')
    for scn in results:
        for f in scn.fails:
            say(f'  FAIL {scn.sid}: {f}')
        if scn.script_error:
            say(f'  SCRIPT ERROR {scn.sid}: {scn.script_error}')
    OUT.write_text('\n'.join(SESSION_LINES) + '\n', encoding='utf-8')
    (Q1 / f'stand-in-log-{STAMP}.json').write_text(json.dumps({'stats': SI.stats(), 'entries': SI.entries(0)}, indent=1), encoding='utf-8')
    (Q1 / f'api-timings-{STAMP}.json').write_text(json.dumps(API.calls), encoding='utf-8')
    return 1 if fails or any(x.script_error for x in results) else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
