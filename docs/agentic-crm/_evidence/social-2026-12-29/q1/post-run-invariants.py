"""Whole-run invariants, checked AFTER the scenarios and BEFORE cleanup, from two independent records: what the stand-in's log says the platforms received, and what the database says.
(The scenarios assert one flow at a time; these must hold over everything that happened.)

  I1  every call that can make a post visible was preceded by a "publish started" record, and every record was followed by a call:
      the number of visible calls at the stand-in  ==  the number of `publish_started` events in the database
  I2  no platform post was created twice for one target: the ids the stand-in handed out for visible calls are all different, and every published target's external id is unique
  I3  every published target of a platform call has an external id and an address; every target resolved by a person has an address
  I4  nothing is stuck: no target is `publishing` with an old claim, no post `publishing` / `scheduled` with a due time in the past and a pending target that is ready now
  I5  the stand-in saw no call outside a scenario, no refused host, no unknown address (its counters)

    python post-run-invariants.py [stand-in-log-<stamp>.json]      (default: the newest) ; writes post-run-invariants.txt
"""
import json
import pathlib
import re
import sys
from datetime import datetime, timezone

import q1env
from q1lib import dbh

q1env.utf8_stdout()
log_path = pathlib.Path(sys.argv[1]) if len(sys.argv) > 1 else max(q1env.Q1.glob('stand-in-log-*.json'), key=lambda p: p.stat().st_mtime)
data = json.loads(log_path.read_text(encoding='utf-8'))
entries = [e for e in data['entries'] if not e.get('refused')]
db = dbh('events-all')
posts = dbh('posts')['posts']
LINES, FAILED = [], []


def check(name, ok, detail=''):
    LINES.append(f'{"PASS" if ok else "FAIL"}  {name}' + (f'   [{detail}]' if detail else ''))
    print(LINES[-1])
    if not ok:
        FAILED.append(name)


visible = [e for e in entries if e['method'] == 'POST' and (re.fullmatch(r'/v[\d.]+/\d+/(feed|photos|videos|media_publish)', e['path']) or e['path'] == '/rest/posts')]
started = [e for e in db['events'] if e['action'] == 'publish_started']
by_path = {}
for e in visible:
    key = 'rest/posts' if e['path'] == '/rest/posts' else e['path'].rsplit('/', 1)[-1]
    by_path[key] = by_path.get(key, 0) + 1
check('I1 visible calls at the stand-in == "publish started" records in the database', len(visible) == len(started), f'{len(visible)} calls ({by_path}) vs {len(started)} records; stand-in log {log_path.name}')

pub_targets = [t for t in db['targets'] if t['status'] == 'published']
ext = [t['external_post_id'] for t in pub_targets if t['external_post_id']]
dupes = sorted({x for x in ext if ext.count(x) > 1})
check('I2 no two published targets share an external id', not dupes, f'{len(ext)} external ids' + (f', duplicated: {dupes}' if dupes else ''))
resolved_ids = {e['target_id'] for e in db['events'] if e['action'] == 'confirmed_published'}
no_link = [t['id'] for t in pub_targets if not t['permalink']]
no_id = [t['id'] for t in pub_targets if not t['external_post_id'] and t['id'] not in resolved_ids]
check('I3 every published target has an address; every one without an external id was resolved by a person', not no_link and not no_id, f'{len(pub_targets)} published targets; without address {no_link}; without id and not resolved {no_id}')
published_events = {e['target_id'] for e in db['events'] if e['action'] == 'published'}
missing = [t['id'] for t in pub_targets if t['id'] not in published_events and t['id'] not in resolved_ids]
check('I3b every published target has a "published" (or "confirmed_published") event', not missing, f'missing for {missing}')
now = datetime.now(timezone.utc)
stuck_claim = [t['id'] for t in db['targets'] if t['status'] == 'publishing' and t['claimed_at'] and (now - datetime.fromisoformat(t['claimed_at'].replace(' ', 'T')).replace(tzinfo=timezone.utc)).total_seconds() > 600]
check('I4 no target is left "publishing" with a claim older than 10 minutes', not stuck_claim, f'{stuck_claim}')
due_pending = [p['id'] for p in posts if p['status'] in ('publishing', 'scheduled') and any(t['status'] == 'pending' and (not t['next_attempt_at'] or datetime.fromisoformat(t['next_attempt_at'].replace(' ', 'T')).replace(tzinfo=timezone.utc) <= now) for t in p['targets'])
               and p['scheduled_for'] and datetime.fromisoformat(p['scheduled_for'].replace(' ', 'T')).replace(tzinfo=timezone.utc) <= now]
check('I4b no post is waiting with a pending target that is ready now (the clock would have sent it)', not due_pending, f'{due_pending}')
stats = data['stats']
check('I5 the stand-in counters: no wrong host, no foreign media address, no unknown address, no call outside a scenario, no token in a URL or body',
      all(stats[k] == 0 for k in ('host_refusals', 'media_refusals', 'unhandled', 'outside_scenario', 'token_in_url_or_body')), json.dumps({k: stats[k] for k in ('host_refusals', 'media_refusals', 'unhandled', 'outside_scenario', 'token_in_url_or_body')}))
statuses = {}
for p in posts:
    statuses[p['status']] = statuses.get(p['status'], 0) + 1
LINES.append(f'info  posts at the end by status: {json.dumps(statuses, sort_keys=True)}; targets: {len(db["targets"])}; events: {len(db["events"])}')
print(LINES[-1])
(q1env.Q1 / 'post-run-invariants.txt').write_text('\n'.join(LINES) + f'\n\n{len(LINES) - 1 - len(FAILED)} of {len(LINES) - 1} invariants hold\n', encoding='utf-8')
sys.exit(1 if FAILED else 0)
