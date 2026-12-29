"""QA-STACK scenarios S1..S10 of the social agent against the real stack (Laravel on :8410, stand-in on :8420, dev database, tenant 99502).
    python qas_run.py [S1 S2 ...]      (no letters = all)   writes run-output.txt, stand-in-log.json, scenario-results.json
Nothing here prints a token. A publish is never asked for: the stand-in COUNTS every call to a social platform and S10 asserts the count is 0."""
import json
import re
import subprocess
import sys
import time
import traceback
import urllib.request
from datetime import datetime, timedelta, timezone

import qas_env
import qas_lib
from qas_lib import Api, StandIn, Scn, dbh, artisan

IST = timezone(timedelta(hours=5, minutes=30))
OUT = qas_env.QA / 'run-output.txt'
MANIFEST = json.loads((qas_env.QA / 'seed-manifest.json').read_text(encoding='utf-8'))
CID = MANIFEST['connector_ids']          # facebook, instagram, facebook_off (tenant 99502), foreign (tenant 99512)
api = Api(log_file=str(qas_env.QA / 'api-calls.log'))
si = StandIn()
RESULTS = []
STATE = {}


def out(line=''):
    print(line, flush=True)
    with open(OUT, 'a', encoding='utf-8') as h:
        h.write(line + '\n')


def call(role, method, path, body=None):
    r = api.call(role, method, path, body)
    brief = r.short(200)
    out(f'  > {role} {method} {path}' + (f' {json.dumps(body, ensure_ascii=False)[:150]}' if body else '') + f' -> {r.status} ({r.took:.1f}s) {brief}')
    return r


def now_ist():
    return datetime.now(IST)


def iso(dt):
    return dt.astimezone(IST).strftime('%Y-%m-%dT%H:%M:%S+05:30')


def pick_role(role, force):
    """The throttle is 5 a minute per user: runs whose creator does not matter go to whichever of admin / writer is less used."""
    if force or role not in ('admin', 'writer'):
        return role
    now = time.time()
    use = {r: len([t for t in api.windows[r] if now - t < qas_lib.PACE_WINDOW]) for r in ('admin', 'writer')}
    return min(use, key=lambda r: (use[r], r != role))


def mkrun(role, _force=False, **over):
    role = pick_role(role, _force)
    body = {'product_key': 'qasfeedesk', 'brief': 'Write a short post about fee dues for school owners', 'picture_mode': 'card', 'video': False, 'review': 'review'}
    body.update(over)
    body = {k: v for k, v in body.items() if v is not Ellipsis}
    r = call(role, 'POST', '/api/social/agent/runs', body)
    return r, (r.data or {}).get('id')


def wait(role, rid, want=('ready', 'failed', 'done'), timeout=90):
    end = time.time() + timeout
    last = None
    while time.time() < end:
        g = api.call(role, 'GET', f'/api/social/agent/runs/{rid}')
        last = g.data
        if last and last['status'] in want:
            out(f'  . run {rid} -> {last["status"]} (provider {(last.get("picture") or {}).get("provider")}, note {(last.get("picture") or {}).get("note")!r}, error {last.get("error")})')
            return last
        time.sleep(1.2)
    out(f'  . run {rid} still {last and last["status"]} after {timeout}s')
    return last


def plain(msg):
    """One plain sentence: a string, not empty, no trace, no markup."""
    return isinstance(msg, str) and 3 < len(msg) <= 240 and '\n' not in msg and not re.search(r'Exception|Stack trace|\.php|#\d+ |SQLSTATE|vendor/|\{"|<[a-z]', msg)


def refusal_shape(s, r, status, code=None):
    s.eq(r.status, status, f'HTTP {status}')
    s.ck(isinstance(r.body, dict) and r.body.get('status') == 0 and isinstance(r.body.get('code'), str) and plain(r.body.get('message')), f'refusal shape {{status:0, code, message = one plain sentence}}: {r.short(160)}')
    if code:
        s.eq(r.body.get('code') if isinstance(r.body, dict) else None, code, 'refusal code')


def utc_of(sql):
    return datetime.strptime(str(sql)[:19], '%Y-%m-%d %H:%M:%S').replace(tzinfo=timezone.utc) if sql else None


def tick(extra_env=None, label=''):
    f = dbh('foreign-active')
    if f['foreign_active_runs'] or f['foreign_active_agents']:
        out(f'  ! SKIPPED tick: other organisations have active runs/agents ({f}); a global clock must not touch them')
        return None
    code, text, err = artisan('social:agent-tick', extra_env=extra_env)
    out(f'  $ artisan social:agent-tick {label} -> exit {code}: {text.strip()[:160]}' + (f' ERR {err.strip()[:300]}' if err.strip() else ''))
    return text.strip() if code == 0 else None


def scenario(sid, title, fn):
    s = Scn(sid, title, out)
    out(f'\n=== {sid} {title}')
    si.label(sid)
    t0 = time.time()
    try:
        fn(s)
    except Exception as e:
        s.script_error = f'{type(e).__name__}: {e}'
        out('    SCRIPT ERROR ' + traceback.format_exc(limit=4))
    finally:
        try:
            si.clear()
        except Exception:
            pass
        si.label(None)
    out(f'=== {sid} {s.status}: {s.n - len(s.fails)}/{s.n} checks passed ({time.time() - t0:.0f}s)' + (f'  FAILED: {s.fails}' if s.fails else '') + (f'  ERROR: {s.script_error}' if s.script_error else ''))
    RESULTS.append({'id': sid, 'title': title, 'status': s.status, 'checks': s.n, 'failed': s.fails, 'error': s.script_error, 'notes': s.notes, 'passed_checks': [m for ok, m in s.checks if ok]})
    return s


# ======================================================================================== S1
def s1(s):
    r = call('admin', 'GET', '/api/social/agent/options')
    d = r.data or {}
    s.eq(r.status, 200, 'admin GET agent/options is 200')
    s.eq(d.get('enabled'), True, 'enabled')
    keys = {p['key']: p for p in d.get('products', [])}
    s.eq(sorted(keys), ['qasfeedesk', 'qasreports', 'qastimetable'], 'products are exactly the tenant portfolio (3 custom products)')
    s.eq((keys.get('qasfeedesk') or {}).get('live'), True, 'the Live product has live=true')
    s.eq((keys.get('qastimetable') or {}).get('live'), False, 'an in-development product has live=false')
    s.ck(all(p.get('summary') and len(p['summary']) <= 200 for p in keys.values()), 'every product has one plain summary line')
    s.ck(isinstance(d.get('video'), dict) and 'available' in d['video'] and 'reason' in d['video'], f'video availability reported: {d.get("video")}')
    s.eq([p['key'] for p in d.get('picture', {}).get('providers', [])], ['huggingface', 'cloudflare', 'pollinations'], 'picture providers listed')
    s.ck(all(p['configured'] for p in d.get('picture', {}).get('providers', [])), 'all three providers configured (dummy keys)')
    s.eq(d.get('can_publish_without_review'), True, 'administrator: can_publish_without_review true')
    s.eq(d.get('timezone'), 'Asia/Kolkata', 'timezone')
    s.ck(isinstance(d.get('runs_left_today'), int) and d['runs_left_today'] > 0, f'runs_left_today = {d.get("runs_left_today")}')
    ex = d.get('examples', [])
    s.eq(len(ex), 3, 'three examples')
    s.ck(all(any(p['label'] in e for p in keys.values()) for e in ex), 'every example is built from a real product name')
    s.ck(not any('without review' in e for e in ex[:2]) and ('without review' in ex[2]), 'admin example 3 offers "publish it without review"')
    w = call('writer', 'GET', '/api/social/agent/options')
    s.eq((w.data or {}).get('can_publish_without_review'), False, 'Employee-profile user: can_publish_without_review false')
    s.ck(not any('without review' in e for e in (w.data or {}).get('examples', [])), 'the employee is not offered "publish without review" in the examples')
    o = call('outsider', 'GET', '/api/social/agent/options')
    s.eq((o.data or {}).get('products'), [], "another organisation sees none of this tenant's products")
    s.eq((o.data or {}).get('examples'), [], "another organisation's examples are empty")


# ======================================================================================== S2
def s2(s):
    dbh('unpark')
    si.clear()
    c0 = si.counts()
    r, rid = mkrun('writer', picture_mode='auto', brief='Write a short post about fee dues for school owners')
    STATE['s2_run'] = rid
    d = r.data or {}
    s.eq(r.status, 201, 'POST agent/runs is 201')
    s.eq(d.get('status'), 'picture', 'phase A ends in status picture')
    dr = d.get('draft') or {}
    s.ck(dr.get('headline') and dr.get('caption') and len(dr.get('hashtags', [])) >= 3 and dr.get('cta') and dr.get('image_prompt'), 'draft saved: headline, caption, 3+ hashtags, cta, image_prompt')
    s.eq(d.get('llm'), 'deepseek', 'written by DeepSeek')
    s.eq([x['state'] for x in d.get('steps', [])], ['done', 'waiting', 'skipped', 'waiting'], 'steps after phase A (write done, picture waiting, video skipped, ready waiting)')
    s.eq((d.get('review') or {}).get('effective'), 'review', 'review effective = review')
    s.eq((d.get('schedule') or {}), {'when': None, 'from': None}, 'no words about a time -> schedule null')
    s.eq((d.get('product') or {}).get('key'), 'qasfeedesk', 'product key')
    row = dbh('run', rid)['run']
    s.ck(row and row['status'] in ('picture', 'ready') and row['draft'] and row['options'].get('want_video') is False, 'database row: draft + options saved in phase A')
    last = wait('writer', rid, timeout=60)
    s.eq(last and last['status'], 'ready', 'THE DETACHED WORKER really started: the run reached `ready` on its own (no tick, no manual start)')
    if last and last['status'] == 'ready':
        pic = last['picture'] or {}
        s.eq(pic.get('provider'), 'huggingface', 'picture from Hugging Face (first source)')
        s.eq([x['state'] for x in last['steps']], ['done', 'done', 'skipped', 'done'], 'steps when ready')
        raw = urllib.request.urlopen(pic['url'], timeout=20).read()
        s.ck(raw[:3] == b'\xff\xd8\xff' and len(raw) > 20000, f'the preview url serves a JPEG ({len(raw)} bytes) from the local media disk')
        m = dbh('media')['files']
        s.ck(any(f['type'] == 'image/jpeg 1080x1080' for f in m), 'stored picture is a 1080x1080 JPEG')
        row = dbh('run', rid)['run']
        s.ck(row['claim_token'] == 'set' and row['image_provider'] == 'huggingface' and row['finished_at'], 'run row: claimed by a worker, image_provider set, finished_at set')
    c1 = si.counts()
    s.eq(c1.get('hf', 0) - c0.get('hf', 0), 1, 'exactly one Hugging Face request')
    s.eq(c1.get('deepseek_balance', 0) - c0.get('deepseek_balance', 0), 1, 'DeepSeek balance guard called once (GET /user/balance)')
    s.eq(c1.get('deepseek', 0) - c0.get('deepseek', 0), 1, 'exactly one DeepSeek chat call')
    s.ck(not dbh('tmp')['files'], 'no temp picture left in the agent temp folder')
    log = [e for e in si.log(scenario='S2') if e['service'] in ('deepseek', 'hf', 'deepseek_balance')]
    s.ck(all(e['auth']['present'] and e['auth']['is_dummy'] for e in log if e.get('auth')), 'every key the app sent to the stand-in is the DUMMY key (no real key left the app)')

    # ---- the clock: a run whose worker never came is picked up by the tick; one that never finished is ended
    out('  -- tick: resume')
    r2, rid2 = mkrun('writer', picture_mode='card')
    time.sleep(0.5)
    last2 = wait('writer', rid2, timeout=60)
    s.eq(last2 and last2['status'], 'ready', 'second run ready by its own worker')
    dbh('patch-run', rid2, json.dumps({'status': 'picture', 'claim_token': None, 'updated_at': '-3 minutes', 'options_remove': ['media_picture'], 'image_provider': None, 'finished_at': None}))
    t = tick(extra_env={'APP_ENV': 'testing'}, label='(APP_ENV=testing: spawn disabled, the tick works in its own process)')
    if t is not None:
        s.ck('resumed 1' in t or 'resumed 2' in t or 'resumed 3' in t, f'tick output says it resumed the stalled run: {t!r}')
        row = dbh('run', rid2)['run']
        s.eq(row['status'], 'ready', 'with the spawn disabled the TICK completed the stalled run (status ready)')
        s.ck(not dbh('tmp')['files'], 'no temp file left after the tick-made picture')
    # runs 4 and 7 of my earlier spawn experiments (status picture, unclaimed) are picked up here too
    out('  -- tick: end an interrupted run')
    r3, rid3 = mkrun('writer', picture_mode='card')
    wait('writer', rid3, timeout=60)
    dbh('patch-run', rid3, json.dumps({'status': 'picture', 'claim_token': 'dead', 'updated_at': '-20 minutes', 'finished_at': None}))
    t = tick(extra_env={'APP_ENV': 'testing'}, label='(a run last touched 20 minutes ago)')
    if t is not None:
        row = dbh('run', rid3)['run']
        s.eq(row['status'], 'failed', 'a run that never finished is ended by the tick (failed)')
        s.eq(row['error_code'], 'interrupted', 'error_code interrupted')
        s.ck(plain(row['error']), f'one plain sentence: {row["error"]!r}')
        g = call('writer', 'GET', f'/api/social/agent/runs/{rid3}')
        s.ck((g.data or {}).get('error', {}).get('code') == 'interrupted', 'the API shows the same error')
    # a video run: started now, checked in S10
    rv, ridv = mkrun('writer', picture_mode='card', video=True)
    STATE['video_run'] = ridv
    s.eq((rv.data or {}).get('want_video'), True, 'a run with video=true is accepted')


# ======================================================================================== S3
def s3(s):
    dbh('unpark')
    si.clear()

    def counts():
        return si.counts()

    base = counts()
    # (b) Hugging Face credit finished, Cloudflare answers
    si.mode('hf', '402')
    r, rid = mkrun('writer', picture_mode='auto', brief='Fee dues post, HF out of credit')
    last = wait('writer', rid, timeout=60)
    s.eq((last or {}).get('status'), 'ready', 'HF 402 -> run still reaches ready')
    s.eq(((last or {}).get('picture') or {}).get('provider'), 'cloudflare', 'HF 402 then Cloudflare ok: picture from cloudflare')
    c = counts()
    s.eq(c.get('hf', 0) - base.get('hf', 0), 1, 'one HF request (the 402)')
    s.eq(c.get('cf', 0) - base.get('cf', 0), 1, 'one Cloudflare request')
    cf = [e for e in si.log(scenario='S3') if e['service'] == 'cf']
    s.eq(cf[0].get('body_keys') if cf else None, ['prompt', 'steps'], 'Cloudflare body is only {prompt, steps} (a `seed` is refused by the real service)')
    s.eq(cf[0].get('model') if cf else None, '@cf/black-forest-labs/flux-1-schnell', 'Cloudflare model in the path')
    parked = dbh('parked')['parked']
    s.ck(parked['huggingface'] is not None, f'Hugging Face is parked after the credit message ({parked["huggingface"]!r})')
    # (c) not contacted again
    base2 = counts()
    r, rid = mkrun('writer', picture_mode='auto', brief='Fee dues post, second run while HF is resting')
    last = wait('writer', rid, timeout=60)
    s.eq(((last or {}).get('picture') or {}).get('provider'), 'cloudflare', 'second run: cloudflare again')
    c = counts()
    s.eq(c.get('hf', 0) - base2.get('hf', 0), 0, 'THE CREDIT-FINISHED SOURCE IS NOT CONTACTED AGAIN (0 new HF requests)')
    s.eq(c.get('cf', 0) - base2.get('cf', 0), 1, 'Cloudflare asked once')
    # (d) everything fails in auto mode -> the card, with a plain note
    si.mode('cf', '429')
    si.mode('pol', 'fail')
    base3 = counts()
    r, rid = mkrun('writer', picture_mode='auto', brief='Fee dues post, every picture service down')
    last = wait('writer', rid, timeout=60)
    s.eq((last or {}).get('status'), 'ready', 'all AI sources fail in auto mode -> run is still ready')
    pic = (last or {}).get('picture') or {}
    s.eq(pic.get('provider'), 'card', 'the designed card was used')
    s.ck(plain(pic.get('note')) and 'card' in (pic.get('note') or ''), f'plain note says why: {pic.get("note")!r}')
    c = counts()
    s.eq(c.get('hf', 0) - base3.get('hf', 0), 0, 'HF still resting (0 requests)')
    s.eq(c.get('cf', 0) - base3.get('cf', 0), 1, 'Cloudflare asked once (429, then parked until UTC midnight)')
    s.eq(c.get('pol', 0) - base3.get('pol', 0), 1, 'Pollinations asked once (failed)')
    # (e) photo mode, everything fails -> failed with picture_failed; then a new picture as a card works
    base4 = counts()
    r, rid = mkrun('writer', picture_mode='photo', brief='Fee dues post, photo only')
    last = wait('writer', rid, timeout=60)
    s.eq((last or {}).get('status'), 'failed', 'photo mode with every source down -> failed')
    err = (last or {}).get('error') or {}
    s.eq(err.get('code'), 'picture_failed', 'error code picture_failed')
    s.ck(plain(err.get('message')), f'plain sentence: {err.get("message")!r}')
    s.ck(any(x['key'] == 'picture' and x['state'] == 'failed' for x in (last or {}).get('steps', [])), 'the picture step shows failed')
    s.ck(((last or {}).get('draft') or {}).get('headline'), 'the draft survives the failure (so a new picture can be tried)')
    r2 = call('writer', 'POST', f'/api/social/agent/runs/{rid}/picture', {'mode': 'card'})
    s.eq(r2.status, 200, 'POST runs/{id}/picture {mode: card} is 200')
    s.eq((r2.data or {}).get('status'), 'picture', 'back to picture')
    last = wait('writer', rid, timeout=60)
    s.eq((last or {}).get('status'), 'ready', 'newPicture as a card works: ready')
    s.eq(((last or {}).get('picture') or {}).get('provider'), 'card', 'provider card')
    s.eq((last or {}).get('error'), None, 'error cleared')
    dbh('unpark')


# ======================================================================================== S4
def s4(s):
    dbh('unpark')
    si.clear()
    tomorrow = now_ist().replace(hour=11, minute=0, second=0, microsecond=0) + timedelta(days=1)
    meta0 = si.counts().get('meta', 0)
    # (a) draft
    r, ra = mkrun('writer', brief='Write a post about fee dues. Accept as a draft.')
    wait('writer', ra, timeout=60)
    acc = call('admin', 'POST', f'/api/social/agent/runs/{ra}/accept', {'action': 'draft'})
    s.eq(acc.status, 200, 'accept as draft is 200')
    post = ((acc.data or {}).get('post') or {})
    s.eq(post.get('status'), 'draft', 'post status draft')
    s.eq((acc.data or {}).get('downgraded'), None, 'no downgrade')
    p = dbh('post', post.get('id'))
    row = p['post']
    s.eq(int(row['agent_run_id']), ra, 'post.agent_run_id = the run id')
    s.eq(row['created_by'], None, 'post.created_by is NULL (the agent wrote it)')
    s.ck(row['media_path'] and row['media_kind'] == 'image' and row['media_url'], 'post carries the stored picture (media_path / kind / url)')
    s.eq(p['events'][0]['action'] if p['events'] else None, 'agent_created', 'first event is agent_created')
    s.ck(row['message'].startswith('QAS Fee Desk keeps fee dues') or 'QAS Fee Desk' in row['message'], 'the message is the agent\'s words')
    s.ck('#QASFeeDesk' in row['message'], 'hashtags are part of the message')
    dup = call('admin', 'POST', f'/api/social/agent/runs/{ra}/accept', {'action': 'draft'})
    refusal_shape(s, dup, 409, 'already_accepted')
    run = dbh('run', ra)['run']
    s.ck(run['status'] == 'done' and int(run['post_id']) == post.get('id'), 'run is done and points at the post')
    # (b) submit
    r, rb = mkrun('writer', brief='Accept as submit')
    wait('writer', rb, timeout=60)
    x = call('writer', 'POST', f'/api/social/agent/runs/{rb}/accept', {'action': 'submit', 'connector_ids': []})
    refusal_shape(s, x, 422, 'no_account')
    x = call('writer', 'POST', f'/api/social/agent/runs/{rb}/accept', {'action': 'submit', 'caption': 'Hi', 'connector_ids': [CID['facebook']]})
    refusal_shape(s, x, 422, 'caption_empty')
    x = call('writer', 'POST', f'/api/social/agent/runs/{rb}/accept', {'action': 'submit', 'connector_ids': [CID['foreign']]})
    s.ck(x.status == 422 and plain(x.message), f'a connector of another organisation is refused in words: {x.short(140)}')
    x = call('writer', 'POST', f'/api/social/agent/runs/{rb}/accept', {'action': 'submit', 'connector_ids': [CID['facebook']], 'caption': 'QAS Fee Desk keeps every unpaid fee invoice in one list, so the office sees dues at a glance.', 'hashtags': ['#QASFeeDesk', '#FeeManagement', '#SchoolOffice']})
    s.eq(x.status, 200, 'accept as submit with an account is 200')
    s.eq(((x.data or {}).get('post') or {}).get('status'), 'pending_approval', 'submit -> waiting for approval')
    s.eq((x.data or {}).get('downgraded'), None, 'no downgrade for a submit')
    pb = dbh('post', ((x.data or {}).get('post') or {}).get('id'))
    s.ck('QAS Fee Desk keeps every unpaid fee invoice' in pb['post']['message'], 'the person\'s edited caption is used')
    s.eq(len(pb['targets']), 1, 'one target for the one account')
    # (c) release by an Employee-profile user -> downgraded to submit
    r, rc = mkrun('writer', brief='Accept as release by an employee')
    wait('writer', rc, timeout=60)
    x = call('writer', 'POST', f'/api/social/agent/runs/{rc}/accept', {'action': 'release', 'when': iso(tomorrow), 'connector_ids': [CID['facebook']]})
    s.eq(x.status, 200, 'release by the employee is answered 200')
    dg = (x.data or {}).get('downgraded') or {}
    s.eq(dg.get('to'), 'submit', 'downgraded to submit')
    s.ck(plain(dg.get('reason')) and 'administrator' in dg.get('reason', ''), f'plain reason names the administrator: {dg.get("reason")!r}')
    s.eq(((x.data or {}).get('post') or {}).get('status'), 'pending_approval', 'the post waits for approval')
    pc = dbh('post', ((x.data or {}).get('post') or {}).get('id'))['post']
    pl = utc_of(pc['planned_for'])
    s.ck(pl is not None and abs((pl - tomorrow.astimezone(timezone.utc)).total_seconds()) < 90, f'planned_for = the chosen time ({pc["planned_for"]} UTC)')
    # (d) release by the administrator, granted account, future time -> scheduled
    r, rd = mkrun('admin', brief='Accept as release by the administrator')
    wait('admin', rd, timeout=60)
    x = call('admin', 'POST', f'/api/social/agent/runs/{rd}/accept', {'action': 'release', 'when': iso(tomorrow), 'connector_ids': [CID['facebook'], CID['instagram']]})
    s.eq(x.status, 200, 'release by the administrator is 200')
    s.eq((x.data or {}).get('downgraded'), None, 'no downgrade')
    s.eq(((x.data or {}).get('post') or {}).get('status'), 'scheduled', 'a future release is SCHEDULED (not published)')
    pd = dbh('post', ((x.data or {}).get('post') or {}).get('id'))
    sf = utc_of(pd['post']['scheduled_for'])
    s.ck(sf is not None and abs((sf - tomorrow.astimezone(timezone.utc)).total_seconds()) < 90, f'scheduled_for = tomorrow 11:00 IST ({pd["post"]["scheduled_for"]} UTC)')
    s.eq(len(pd['targets']), 2, 'two targets (facebook, instagram)')
    s.ck(all(t['status'] in ('pending', 'scheduled', 'queued', 'waiting') or t['status'] != 'published' for t in pd['targets']), f'no target is published: {[t["status"] for t in pd["targets"]]}')
    # (e) account without publishing switched on -> downgraded
    r, re_ = mkrun('admin', brief='Accept as release to an account that cannot publish')
    wait('admin', re_, timeout=60)
    x = call('admin', 'POST', f'/api/social/agent/runs/{re_}/accept', {'action': 'release', 'when': iso(tomorrow), 'connector_ids': [CID['facebook_off']]})
    dg = (x.data or {}).get('downgraded') or {}
    s.eq(dg.get('to'), 'submit', 'an account without publishing switched on: downgraded to submit')
    s.ck(plain(dg.get('reason')) and 'not switched on' in dg.get('reason', ''), f'reason: {dg.get("reason")!r}')
    s.eq(si.counts().get('meta', 0) - meta0, 0, 'NOTHING WAS PUBLISHED: 0 calls to any social platform')


def s4b(s):
    si.clear()
    tomorrow = now_ist().replace(hour=11, minute=0, second=0, microsecond=0) + timedelta(days=1)
    meta0 = si.counts().get('meta', 0)
    # (i) second approver required
    out('  -- restart the app with SOCIAL_REQUIRE_SECOND_APPROVER=true')
    subprocess.run([sys.executable, str(qas_env.QA / 'qas_stack.py'), 'restart-laravel', 'SOCIAL_REQUIRE_SECOND_APPROVER=true'], capture_output=True, cwd=str(qas_env.QA))
    try:
        o = call('admin', 'GET', '/api/social/agent/options')
        s.eq((o.data or {}).get('can_publish_without_review'), False, 'second approver required: can_publish_without_review false even for the administrator')
        r, ri = mkrun('admin', brief='Accept as release when a second approver is required')
        wait('admin', ri, timeout=60)
        x = call('admin', 'POST', f'/api/social/agent/runs/{ri}/accept', {'action': 'release', 'when': iso(tomorrow), 'connector_ids': [CID['facebook']]})
        dg = (x.data or {}).get('downgraded') or {}
        s.eq(dg.get('to'), 'submit', 'second approver required: release is downgraded to submit')
        s.ck('second approver' in dg.get('reason', ''), f'reason: {dg.get("reason")!r}')
        a = call('admin', 'POST', '/api/social/agent/agents', {'name': 'QAS second approver agent', 'run_time': '09:30', 'approval': 'auto', 'picture_mode': 'card'})
        refusal_shape(s, a, 422, 'auto_needs_admin')
    finally:
        subprocess.run([sys.executable, str(qas_env.QA / 'qas_stack.py'), 'restart-laravel'], capture_output=True, cwd=str(qas_env.QA))
        out('  -- app restarted with the normal settings')
    s.eq(si.counts().get('meta', 0) - meta0, 0, 'NOTHING WAS PUBLISHED: 0 calls to any social platform')


# ======================================================================================== S5
def s5(s):
    si.clear()
    # a date in the words
    r, r1 = mkrun('admin', brief='Write a post about QAS Fee Desk for school owners and post it on 2 Jan at 10 am')
    d = r.data or {}
    s.eq((d.get('schedule') or {}).get('when'), '2027-01-02T10:00:00+05:30', 'the brief names 2 Jan 10 am -> schedule.when resolved')
    s.eq((d.get('schedule') or {}).get('from'), 'words', 'schedule.from = words')
    s.eq((d.get('draft') or {}).get('schedule_when'), '2027-01-02T10:00:00+05:30', 'draft.schedule_when matches')
    # "tomorrow at 9 am"
    r, r2 = mkrun('writer', brief='Write a post about QAS Fee Desk and post it tomorrow at 9 am')
    want = (now_ist() + timedelta(days=1)).strftime('%Y-%m-%d') + 'T09:00:00+05:30'
    s.eq(((r.data or {}).get('schedule') or {}).get('when'), want, 'tomorrow at 9 am resolves against the current time')
    s.eq(((r.data or {}).get('schedule') or {}).get('from'), 'words', 'from = words')
    # the picker wins over the words
    pick = (now_ist() + timedelta(days=3)).replace(hour=15, minute=30, second=0, microsecond=0)
    r, r3 = mkrun('writer', brief='Write a post and post it on 2 Jan at 10 am', when=iso(pick))
    s.eq(((r.data or {}).get('schedule') or {}).get('from'), 'picker', 'a time chosen in the picker wins: from = picker')
    s.ck(((r.data or {}).get('schedule') or {}).get('when', '').startswith(pick.astimezone(timezone.utc).strftime('%Y-%m-%dT%H:%M') ) or ((r.data or {}).get('schedule') or {}).get('when', '').startswith(pick.strftime('%Y-%m-%dT%H:%M')), f'picker time kept: {((r.data or {}).get("schedule") or {}).get("when")}')
    # no date words -> nothing is invented
    r, r4 = mkrun('writer', brief='Write a short post about fee dues for school owners')
    s.eq((r.data or {}).get('schedule'), {'when': None, 'from': None}, 'no time words -> no time invented')
    # publish without review: honoured only for the administrator
    r, r5 = mkrun('admin', brief='Write a post about QAS Fee Desk and publish it without review')
    d = r.data or {}
    s.eq(d.get('review'), {'asked': 'auto', 'effective': 'auto', 'note': None}, 'administrator: "publish without review" is honoured (asked auto, effective auto)')
    r, r6 = mkrun('writer', _force=True, brief='Write a post about QAS Fee Desk and publish it without review')
    d = r.data or {}
    s.eq((d.get('review') or {}).get('asked'), 'auto', 'employee: asked auto')
    s.eq((d.get('review') or {}).get('effective'), 'review', 'employee: effective review (NOT honoured)')
    s.ck(plain((d.get('review') or {}).get('note')) and 'administrator' in ((d.get('review') or {}).get('note') or ''), f'plain note: {(d.get("review") or {}).get("note")!r}')
    for rid in (r1, r2, r3, r4, r5, r6):
        STATE.setdefault('s5_runs', []).append(rid)


# ======================================================================================== S6
def s6(s):
    si.clear()
    # create: employee may not make an auto agent; admin may
    a = call('writer', 'POST', '/api/social/agent/agents', {'name': 'QAS writer agent', 'run_time': '09:30', 'approval': 'auto', 'picture_mode': 'card'})
    refusal_shape(s, a, 422, 'auto_needs_admin')
    a = call('writer', 'POST', '/api/social/agent/agents', {'name': 'QAS writer review agent', 'product_keys': ['qasfeedesk'], 'connector_ids': [CID['facebook']], 'run_time': '09:30', 'approval': 'review', 'picture_mode': 'card', 'video': False, 'brief': 'Daily fee reminder'})
    s.eq(a.status, 201, 'an employee may create a review agent (201)')
    wag = (a.data or {}).get('id')
    s.ck(a.data and a.data['status'] == 'active' and a.data['run_time'] == '09:30' and a.data['weekdays'] == '1111111' and a.data['timezone'] == 'Asia/Kolkata' and a.data['created_by_name'], f'Agent shape: {json.dumps(a.data)[:260]}')
    a = call('admin', 'POST', '/api/social/agent/agents', {'name': 'QAS admin auto agent', 'product_keys': ['qasfeedesk', 'qastimetable'], 'connector_ids': [CID['facebook']], 'run_time': '10:00', 'approval': 'auto', 'picture_mode': 'card', 'brief': 'Daily post'})
    s.eq(a.status, 201, 'the administrator may create an auto agent (201)')
    aag = (a.data or {}).get('id')
    s.eq((a.data or {}).get('approval'), 'auto', 'approval auto stored')
    STATE['agents'] = [wag, aag]
    for bad, why in (({'run_time': '25:99'}, 'bad run_time'), ({'weekdays': '0000000'}, 'no weekday'), ({'timezone': 'Mars/Base'}, 'bad timezone'), ({'product_keys': ['nope']}, 'unknown product'), ({'connector_ids': [CID['foreign']]}, 'foreign connector')):
        body = {'name': 'QAS bad agent', 'run_time': '09:30', 'approval': 'review'}
        body.update(bad)
        x = call('writer', 'POST', '/api/social/agent/agents', body)
        s.ck(x.status == 422 and plain(x.message), f'{why}: 422 with one plain sentence ({x.short(120)})')
    lst = call('writer', 'GET', '/api/social/agent/agents')
    s.eq(len((lst.data or {}).get('agents', [])), 2, 'GET agents lists the two agents')
    # run now
    base = si.counts()
    rn = call('writer', 'POST', f'/api/social/agent/agents/{wag}/run-now')
    s.eq(rn.status, 201, 'run-now is 201')
    s.eq((rn.data or {}).get('source'), 'daily', 'the run is a daily run')
    s.eq((rn.data or {}).get('agent_id'), wag, 'agent_id set')
    last = wait('writer', (rn.data or {}).get('id'), want=('done', 'failed'), timeout=70)
    s.ck(last and last['status'] in ('done', 'ready'), f'run-now reaches ready/done on its own: {last and last["status"]}')
    if last and last.get('post'):
        s.eq(last['post']['status'], 'pending_approval', 'run-now of a review agent: the post waits for approval')
    else:
        s.ck(False, f'run-now left a post waiting for approval (run: {last and last["status"]}, post {last and last.get("post")}, note {(last or {}).get("review")})')
    rn2 = call('admin', 'POST', f'/api/social/agent/agents/{aag}/run-now')
    last2 = wait('admin', (rn2.data or {}).get('id'), want=('done', 'failed'), timeout=70)
    s.ck(last2 and last2['status'] in ('done', 'ready'), f'run-now of the auto agent: {last2 and last2["status"]} (a run-now has no time, so a release is downgraded to approval: {(last2 or {}).get("review")})')
    # the clock: one run per agent per local day
    out('  -- clock')
    now = now_ist()
    weekday_idx = now.isoweekday() - 1
    dbh('delete-runs-of-agent', wag)
    dbh('delete-runs-of-agent', aag)
    dbh('patch-agent', aag, json.dumps({'status': 'paused'}))   # only the review agent is under test in the clock steps
    dbh('patch-agent', wag, json.dumps({'last_run_on': None, 'run_time_in_minutes': 10, 'status': 'active', 'weekdays': '1111111'}))
    ag = dbh('agent', wag)['agent']
    out(f'  agent {wag}: run_time {ag["run_time"]} (IST), now {now.strftime("%H:%M")} IST, lead 30 min')
    # (kill switches first: nothing may start)
    t = tick(extra_env={'SOCIAL_AGENT_ENABLED': 'false'}, label='(SOCIAL_AGENT_ENABLED=false)')
    s.ck(t is not None and 'started 0 daily' in t, f'SOCIAL_AGENT_ENABLED=false: no daily run starts ({t!r})')
    t = tick(extra_env={'SOCIAL_AGENT_DAILY': 'false'}, label='(SOCIAL_AGENT_DAILY=false)')
    s.ck(t is not None and 'started 0 daily' in t, f'SOCIAL_AGENT_DAILY=false: no daily run starts ({t!r})')
    s.eq(len([x for x in dbh('runs')['runs'] if x['agent_id'] == wag]), 0, 'no run exists for the agent after the kill-switch ticks')
    dbh('patch-agent', wag, json.dumps({'status': 'paused'}))
    t = tick(label='(agent paused)')
    s.ck(t is not None and 'started 0 daily' in t, f'a paused agent does not run ({t!r})')
    dbh('patch-agent', wag, json.dumps({'status': 'active', 'weekdays': ''.join('0' if i == weekday_idx else '1' for i in range(7))}))
    t = tick(label='(today is not a run day)')
    s.ck(t is not None and 'started 0 daily' in t, f'weekdays: today excluded -> no run ({t!r})')
    dbh('patch-agent', wag, json.dumps({'weekdays': '1111111', 'run_time_in_minutes': 180}))
    t = tick(label='(post time is 3 hours away; the agent starts 30 minutes before)')
    s.ck(t is not None and 'started 0 daily' in t, f'before the lead window: no run ({t!r})')
    dbh('patch-agent', wag, json.dumps({'run_time_in_minutes': 10}))
    ag = dbh('agent', wag)['agent']
    t1 = tick(label='(first tick inside the window)')
    s.ck(t1 is not None and 'started 1 daily' in t1, f'first tick starts ONE daily run ({t1!r})')
    t2 = tick(label='(second tick, same minute)')
    s.ck(t2 is not None and 'started 0 daily' in t2, f'second tick starts none ({t2!r})')
    runs = [x for x in dbh('runs')['runs'] if x['agent_id'] == wag]
    s.eq(len(runs), 1, 'exactly ONE run for the agent for the local day')
    if runs:
        s.eq(str(runs[0]['run_date'])[:10], now.strftime('%Y-%m-%d'), 'run_date = the local day')
        s.ck(runs[0]['status'] in ('done', 'ready'), f'the tick ran the run through: {runs[0]["status"]}')
        pid = runs[0]['post_id']
        s.ck(pid, 'the daily run produced a post')
        if pid:
            p = dbh('post', pid)
            s.eq(p['post']['status'], 'pending_approval', 'the daily post WAITS FOR APPROVAL (a review agent never releases)')
            hh, mm = [int(x) for x in ag['run_time'].split(':')]
            planned = now.replace(hour=hh, minute=mm, second=0, microsecond=0)
            pf = utc_of(p['post']['planned_for'])
            s.ck(pf is not None and abs((pf - planned.astimezone(timezone.utc)).total_seconds()) < 90, f'planned_for = the agent\'s run_time today ({ag["run_time"]} IST -> {p["post"]["planned_for"]} UTC)')
            s.eq(p['post']['created_by'], None, 'a daily post has no human author')
    s.eq(str(dbh('agent', wag)['agent']['last_run_on'])[:10], now.strftime('%Y-%m-%d'), 'agent.last_run_on = today')
    # delete
    d = call('writer', 'DELETE', f'/api/social/agent/agents/{wag}')
    s.eq(d.status, 200, 'DELETE agent is 200')
    d = call('writer', 'POST', f'/api/social/agent/agents/{wag}/status', {'status': 'paused'})
    refusal_shape(s, d, 404, 'not_found')
    st = call('admin', 'POST', f'/api/social/agent/agents/{aag}/status', {'status': 'banana'})
    refusal_shape(s, st, 422, 'bad_status')
    call('admin', 'DELETE', f'/api/social/agent/agents/{aag}')


# ======================================================================================== S7
def s7(s):
    rid = STATE.get('s2_run')
    r, orid = mkrun('writer', brief='Isolation run')
    wait('writer', orid, timeout=60)
    ag = call('admin', 'POST', '/api/social/agent/agents', {'name': 'QAS isolation agent', 'run_time': '09:45', 'approval': 'review', 'picture_mode': 'card'})
    agid = (ag.data or {}).get('id')
    for label, method, path, body in (
        ('GET run', 'GET', f'/api/social/agent/runs/{orid}', None),
        ('accept run', 'POST', f'/api/social/agent/runs/{orid}/accept', {'action': 'draft'}),
        ('new picture', 'POST', f'/api/social/agent/runs/{orid}/picture', {'mode': 'card'}),
        ('run-now', 'POST', f'/api/social/agent/agents/{agid}/run-now', None),
        ('pause', 'POST', f'/api/social/agent/agents/{agid}/status', {'status': 'paused'}),
        ('delete', 'DELETE', f'/api/social/agent/agents/{agid}', None),
    ):
        x = call('outsider', method, path, body)
        s.ck(x.status in (403, 404), f"another organisation's user cannot {label}: HTTP {x.status}")
        if x.status == 404:
            refusal_shape(s, x, 404, 'not_found')
    lst = call('outsider', 'GET', '/api/social/agent/runs')
    s.eq((lst.data or {}).get('runs'), [], "the other organisation's run list is empty")
    lst = call('outsider', 'GET', '/api/social/agent/agents')
    s.eq((lst.data or {}).get('agents'), [], "the other organisation's agent list is empty")
    x = call('outsider', 'POST', '/api/social/agent/runs', {'product_key': 'qasfeedesk', 'brief': 'x', 'connector_ids': [CID['facebook']]})
    s.ck(x.status == 422 and plain(x.message), f"another organisation cannot use this organisation's connector in a run: {x.short(140)}")
    row = dbh('run', orid)['run']
    s.eq(row['status'], 'ready', "the run was not changed by the outsider's attempts")
    s.eq(dbh('agent', agid)['agent']['status'], 'active', "the agent was not paused by the outsider")
    s.ck(dbh('agent', agid)['agent'] is not None, "the agent still exists after the outsider's delete")
    call('admin', 'DELETE', f'/api/social/agent/agents/{agid}')


# ======================================================================================== S8
def s8(s):
    cases = [
        ('bad picture_mode', {'picture_mode': 'neon'}, 422),
        ('bad review', {'review': 'maybe'}, 422),
        ('1001-character brief', {'brief': 'x' * 1001}, 422),
        ('connector ids not numbers', {'connector_ids': ['abc']}, 422),
        ("a connector id of another organisation (asked by the outsider)", {'connector_ids': [CID['facebook']]}, 422),
    ]
    for label, over, want in cases:
        r, _ = mkrun('outsider', _force=True, **over)
        out(f'  case: {label}')
        refusal_shape(s, r, want)
    # empty brief and no product: the contract lets the agent pick the product
    r, rid = mkrun('writer', product_key=None, brief='')
    s.eq(r.status, 201, 'empty brief and no product is VALID (the agent picks product and angle): 201')
    s.eq((r.data or {}).get('status'), 'picture', 'a normal run: draft written, status picture')
    s.ck(((r.data or {}).get('product') or {}).get('key') in ('qasfeedesk', 'qastimetable', 'qasreports'), f'it picked a real product: {(r.data or {}).get("product")}')
    s.ck(((r.data or {}).get('draft') or {}).get('caption'), 'the draft has a caption')
    last = wait('writer', rid, timeout=60)
    s.eq((last or {}).get('status'), 'ready', 'and it reaches ready like any other run')
    # an unknown product fails the run in words
    r, rid = mkrun('writer', product_key='nope')
    s.eq((r.data or {}).get('status'), 'failed', 'unknown product key: the run is failed (201 + status failed)')
    e = (r.data or {}).get('error') or {}
    s.eq(e.get('code'), 'no_product', 'error code no_product')
    s.ck(plain(e.get('message')), f'plain sentence: {e.get("message")!r}')
    # a run that does not exist / another id type
    x = call('writer', 'GET', '/api/social/agent/runs/99999999')
    refusal_shape(s, x, 404, 'not_found')


# ======================================================================================== S9
def s9(s):
    si.clear()
    dbh('unpark')
    # DeepSeek 500, Gemini answers
    si.mode('deepseek', 'http500', times=1)
    r, rid = mkrun('writer', brief='Failure test: DeepSeek is down once')
    s.eq(r.status, 201, 'DeepSeek 500: still 201')
    s.eq((r.data or {}).get('status'), 'picture', 'the draft is written by the backup (status picture)')
    s.eq((r.data or {}).get('llm'), 'gemini', 'llm = gemini')
    s.ck(((r.data or {}).get('draft') or {}).get('caption'), 'draft present')
    c = si.counts()
    s.eq(c.get('gemini', 0), 1, 'exactly one Gemini call')
    wait('writer', rid, timeout=60)
    # both down
    si.clear()
    si.mode('deepseek', 'http500')
    si.mode('gemini', 'http500')
    r, rid = mkrun('writer', brief='Failure test: both services are down')
    s.eq(r.status, 201, 'both down: still an answer (201 with status failed)')
    d = r.data or {}
    s.eq(d.get('status'), 'failed', 'run failed')
    e = d.get('error') or {}
    s.eq(e.get('code'), 'llm_unavailable', 'error code llm_unavailable')
    s.ck(plain(e.get('message')), f'one plain sentence, no stack trace: {e.get("message")!r}')
    s.eq(d.get('draft'), None, 'no draft')
    row = dbh('run', rid)['run']
    s.ck(row['status'] == 'failed' and row['finished_at'] and 'Exception' not in (row['error'] or ''), 'database row: failed, finished_at set, no exception text')
    s.ck(any(x['key'] == 'write' and x['state'] == 'failed' for x in d.get('steps', [])), 'the write step shows failed')
    s.eq(d.get('post'), None, 'no post')
    # not JSON, twice: one repair attempt, then a plain failure, no fallback
    si.clear()
    si.mode('deepseek', 'badjson')
    r, rid = mkrun('writer', brief='Failure test: the model writes no JSON')
    d = r.data or {}
    s.eq(d.get('status'), 'failed', 'not JSON: failed')
    s.eq((d.get('error') or {}).get('code'), 'llm_bad_json', 'error code llm_bad_json')
    s.ck(plain((d.get('error') or {}).get('message')), f'plain: {(d.get("error") or {}).get("message")!r}')
    s.eq(si.counts().get('deepseek', 0), 2, 'one repair attempt (2 DeepSeek chat calls)')
    si.clear()


# ======================================================================================== S10
def s10(s):
    si.clear()
    # the video run of S2
    rv = STATE.get('video_run')
    if rv:
        last = wait('writer', rv, want=('ready', 'failed', 'done'), timeout=240)
        s.eq((last or {}).get('status'), 'ready', 'the video run finished (ready)')
        v = (last or {}).get('video') or {}
        out(f'  video: {v}')
        s.ck(v.get('state') in ('ready', 'unavailable', 'failed'), f'video state is final: {v.get("state")}')
        if v.get('state') == 'ready':
            head = urllib.request.urlopen(urllib.request.Request(v['url'], method='HEAD'), timeout=20)
            s.ck(head.status == 200 and head.headers.get('content-type') == 'video/mp4', f'the stored video is served as video/mp4 ({head.headers.get("content-length")} bytes)')
            s.ck(v.get('duration_ms') and 3000 <= v['duration_ms'] <= 60000, f'duration_ms = {v.get("duration_ms")}')
        else:
            s.note(f'video state {v.get("state")}: {v.get("note")}')
    time.sleep(2)
    tmp = dbh('tmp')['files']
    s.eq(tmp, [], 'no picture / card / video temp file is left in the agent temp folder')
    runs = dbh('runs')['runs']
    pending = [r for r in runs if r['status'] in ('writing', 'picture', 'video')]
    out(f'  runs: {len(runs)}; non-terminal: {[(r["id"], r["status"]) for r in pending]}')
    # earlier spawn experiments of this session (runs 4 and 7) are legitimately stuck: the tick takes them
    t = tick(extra_env={'APP_ENV': 'testing'}, label='(final tick: nothing may stay in picture)')
    runs = dbh('runs')['runs']
    pending = [r for r in runs if r['status'] in ('writing', 'picture', 'video')]
    s.eq(pending, [], 'no run is stuck in writing / picture / video after the clock ran')
    refs = dbh('media-refs')['refs']
    files = dbh('media')['files']
    orphans = [f['name'] for f in files if f['name'] not in refs]
    s.eq(orphans, [], f'no orphan media file (every one of the {len(files)} stored files is referenced by a run or a post)')
    posts = dbh('posts')['posts']
    s.ck(all(p['created_by'] is None and p['agent_run_id'] for p in posts), f'every post made from a run has agent_run_id and no author ({len(posts)} posts)')
    cnt = si.counts()
    stats = si.stats()
    s.eq(cnt.get('meta', 0), 0, 'NOTHING reached a social platform (0 calls to /meta)')
    allbad = [e for e in si.log() if e.get('auth') and (not e['auth']['is_dummy'])]
    s.eq(allbad, [], 'every credential the app sent to the stand-in is the dummy key (no real key left the app)')
    s.eq(cnt.get('unknown', 0), 0, 'no request to an unknown path (every base URL is right)')
    usage = dbh('usage')['usage']
    out(f'  ai_usage_events written for the tenant: {len(usage)} (modules {sorted(set(u["ai_module"] for u in usage))})')


ALL = [('S1', 'options', s1), ('S2', 'run, phase A, detached worker, the clock', s2), ('S3', 'picture chain', s3), ('S4', 'accept: draft, submit, release, downgrades', s4), ('S4B', 'accept: second approver required', s4b),
       ('S5', 'schedule words and publish-without-review words', s5), ('S6', 'daily agents and the clock', s6), ('S7', 'isolation between organisations', s7),
       ('S8', 'validation', s8), ('S9', 'failures', s9), ('S10', 'temp files, orphans, nothing published', s10)]
ORDER_DEFAULT = ['S1', 'S2', 'S3', 'S4', 'S5', 'S6', 'S7', 'S8', 'S9', 'S4B', 'S10']


def main(argv):
    qas_env.utf8_stdout()
    want = [a.upper() for a in argv[1:] if not a.startswith('--')] or [a[0] for a in ALL]
    with open(OUT, 'a', encoding='utf-8') as h:
        h.write(f'\n##### QA-STACK run {time.strftime("%Y-%m-%d %H:%M:%S")}  scenarios {want}\n')
    if '--no-reset' not in argv and not [a for a in argv[1:] if not a.startswith('--')]:
        si.reset()
    table = {a[0]: a for a in ALL}
    for sid in [x for x in ORDER_DEFAULT if x in want]:
        scenario(sid, table[sid][1], table[sid][2])
    out('\n##### SUMMARY')
    for r in RESULTS:
        out(f'{r["id"]:4s} {r["status"]:5s} {r["checks"] - len(r["failed"])}/{r["checks"]}  {r["title"]}')
    (qas_env.QA / 'scenario-results.json').write_text(json.dumps(RESULTS, indent=1, ensure_ascii=False), encoding='utf-8')
    (qas_env.QA / 'stand-in-log.json').write_text(json.dumps({'stats': si.stats(), 'entries': si.log()}, indent=1), encoding='utf-8')
    out(f'API calls: {len(api.calls)}; throttle waits {api.waited:.0f}s')


if __name__ == '__main__':
    main(sys.argv)
