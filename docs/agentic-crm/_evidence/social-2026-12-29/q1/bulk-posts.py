"""Makes many posts through the REAL API (for the list's paging and filters, the calendar's "+n more", counts per status).  Needs the stack up and seeded.

    python bulk-posts.py <count> [--account facebook|instagram|linkedin] [--status draft|waiting|approved|scheduled]
                                 [--start 2027-01-12T09:00:00Z] [--every-minutes 60]

  --status   how far each post is taken: draft (default) | waiting (submitted) | approved | scheduled (needs --start)
  --start    the wanted time of the first post (planned_for for draft / waiting / approved, the schedule for scheduled); each next post is --every-minutes later (default 60)
Posts are written by the "E2E Writer" and decided by the administrator, like a real team.  The server allows 30 writes and 30 decisions a minute for everybody at this address, so the driver
paces itself: 100 posts take a few minutes.  Everything it makes is removed by `python stack.py cleanup`.  Prints counts and ids only.
"""
import argparse
import json
import sys
import time
from datetime import timedelta

import media_fixtures
import q1env
from q1lib import Api, iso, parse, utcnow

q1env.utf8_stdout()
ap = argparse.ArgumentParser()
ap.add_argument('count', type=int)
ap.add_argument('--account', default='facebook', choices=['facebook', 'instagram', 'linkedin'])
ap.add_argument('--status', default='draft', choices=['draft', 'waiting', 'approved', 'scheduled'])
ap.add_argument('--start')
ap.add_argument('--every-minutes', type=int, default=60)
args = ap.parse_args()
if args.status == 'scheduled' and not args.start:
    sys.exit('--status scheduled needs --start (a time in the future)')

manifest = json.loads((q1env.Q1 / 'seed-manifest.json').read_text(encoding='utf-8'))
connector = manifest['connector_ids'][args.account]
api = Api()
media_dir = q1env.SCRATCH / 'media'
files = media_fixtures.make_all(str(media_dir)) if args.account == 'instagram' else {}
start = parse(args.start) if args.start else None
nonce = time.strftime('%H%M%S')
made, failed = [], []
for i in range(args.count):
    at = start + timedelta(minutes=i * args.every_minutes) if start else None
    fields = [('message', f'Bulk post {i + 1} of {args.count} ({args.account}, {args.status}) {nonce}'), ('connector_ids[]', str(connector))]
    if at and args.status != 'scheduled':
        fields.append(('planned_for', iso(at)))
    parts = [('image', ('pic.jpg', (media_dir / 'pic.jpg').read_bytes(), 'image/jpeg'))] if args.account == 'instagram' else []
    r = api.call('writer', 'POST', '/api/social/posts', fields=fields, files=parts)
    if r.status != 201:
        failed.append((i + 1, r.status, r.code))
        continue
    post = r.data
    if args.status in ('waiting', 'approved', 'scheduled'):
        r = api.call('writer', 'POST', f'/api/social/posts/{post["id"]}/submit')
        if r.status != 200:
            failed.append((i + 1, r.status, r.code))
            continue
    if args.status == 'approved':
        r = api.call('admin', 'POST', f'/api/social/posts/{post["id"]}/approve', json_body={'content_hash': post['content_hash']})
    elif args.status == 'scheduled':
        r = api.call('admin', 'POST', f'/api/social/posts/{post["id"]}/release', json_body={'when': iso(at)})
    if args.status in ('approved', 'scheduled') and r.status != 200:
        failed.append((i + 1, r.status, r.code))
        continue
    made.append(post['id'])
print(json.dumps({'made': len(made), 'first_id': made[0] if made else None, 'last_id': made[-1] if made else None, 'failed': failed, 'throttled_429': api.throttled}))
sys.exit(1 if failed else 0)
