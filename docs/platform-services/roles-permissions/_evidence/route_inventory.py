"""Classify every write route (POST/PUT/PATCH/DELETE) by how it is gated. Input: routes.json from `php artisan route:list --json`."""
import collections
import json
import re
import sys

src = sys.argv[1]
r = json.load(open(src, encoding='utf-8'))


def short(m: str) -> str:
    m = re.sub(r':.*', '', m)
    return m.split('\\')[-1]


RIGHTS = {'RequirePlatformRight', 'RequireMatrixGate', 'RequireMenuRight', 'RequireAnyAccess'}
ROLE = {'RequireProfile', 'RequireHritRole', 'RequireSubjectAuthority', 'RequireGroupAdmin', 'RequirePlatformOwner', 'TaskPermissionMiddleware'}
AUTHN = {'RequireApiToken', 'authMiddleware', 'AiAuth'}

cats = collections.Counter()
ex = collections.defaultdict(list)
for x in r:
    methods = [m for m in x['method'].split('|') if m in ('POST', 'PUT', 'PATCH', 'DELETE')]
    if not methods:
        continue
    mw = {short(m) for m in x['middleware']}
    if mw & RIGHTS:
        cat = 'D rights-gated (menu matrix)'
    elif mw & ROLE:
        cat = 'C role-gated (profile/subject/owner)'
    elif mw & AUTHN:
        cat = 'B authenticated only (any signed-in user)'
    else:
        cat = 'A no auth middleware at all'
    cats[cat] += 1
    action = x['action'].split('\\')[-1] if x['action'] != 'Closure' else 'Closure'
    ex[cat].append((x['method'], x['uri'], action, sorted(mw - {'api', 'web'})))

print('WRITE routes by gate (of %d routes in total):' % len(r))
for k in sorted(cats):
    print('  %-48s %d' % (k, cats[k]))
print('  total write routes', sum(cats.values()))

kw = re.compile(r'user|role|profile|right|permission|menu|admin|tenant|organi[sz]ation|institute|signup|password|token', re.I)
print('\n--- B (authenticated only) write routes whose URI looks identity / RBAC related:')
for m, u, a, mw in ex['B authenticated only (any signed-in user)']:
    if kw.search(u):
        print('  %-14s %-70s -> %s' % (m, u, a))

print('\n--- A (no auth middleware) write routes:')
for m, u, a, mw in ex['A no auth middleware at all']:
    print('  %-14s %-70s -> %s %s' % (m, u, a, mw))
