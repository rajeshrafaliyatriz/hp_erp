#!/usr/bin/env python
"""
E2 census, part 1: the WRITE routes of the back end (hp_erp).

Re-run (from anywhere):
    python -I Docs/platform-services/field-settings/_evidence/census/census_routes.py

What it does
  1. Runs `php artisan route:list --json` with an in-memory SQLite environment, so NO database is opened
     (DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
      LOG_CHANNEL=stderr APP_ENV=testing). It starts no server, runs no migration and writes nothing to the repo.
  2. Keeps the routes whose methods include POST, PUT, PATCH or DELETE.
  3. Writes, next to this script:
       routes-write.csv    one row per write route
       routes-summary.csv  one row per module, with middleware counts
       routes-io.csv       every route (any method) whose URI or action names import / export / download / csv / xlsx / template

Nothing here reads or prints a credential, a token or a person's data. The output folder is this script's own folder.

Method notes (also in README.md)
  * `route:list --json` prints middleware as CLASS names (`App\\Http\\Middleware\\RequirePlatformRight:/a|/b`). They are mapped back to the
    ALIASES registered in bootstrap/app.php lines 136-184 (`platformright`, `menuright`, `profile`, `api.token`, ...), parameters dropped
    ("names only", as the brief says).
  * `module` = the URI segment after `api/`. A route that does not start with `api/` has no such segment, and `route:list --json` does not say
    which routes file a controller route came from (`path` is null for controller routes), so its module is `web:<first URI segment>`.
    `controller_group` (the folder under App\\Http\\Controllers) is given as a second hint.
  * Token columns: `api.token`, `AiAuth` and `IntelligenceIdentity` REQUIRE a token. `auth` (App\\Http\\Middleware\\authMiddleware) accepts a
    session OR a token (its own docblock). They are counted separately and together.
  * `platformright`, `menuright` and `profile` read the bearer token themselves and answer 401 without one (read in source:
    RequirePlatformRight.php:84-91, RequireMenuRight.php:71-78, RequireProfile.php:87-110), so a route that has only one of them is still
    authenticated. `no_guard_mw` counts the routes with NO token/session middleware and NO rights gate at all. The other gates
    (`hrit.role`, `subject`, `anyaccess`, `capgate`, `platform.owner`, `group.admin`, `task.permission`) were not individually read for how
    they authenticate (unverified), they are only counted as "a gate".
"""
import argparse
import collections
import csv
import json
import os
import pathlib
import shutil
import subprocess
import sys

HERE = pathlib.Path(__file__).resolve().parent
DEFAULT_REPO = HERE.parents[4]  # census -> _evidence -> field-settings -> platform-services -> Docs -> repo root

BS = chr(92)  # a backslash, written this way so no quoting trap can eat it
MW_NS = BS.join(['App', 'Http', 'Middleware']) + BS

# alias -> class, from bootstrap/app.php:136-184 (read in source). The reverse map is used below.
ALIASES = {
    'menu': 'MenuMiddleware',
    'session': 'SessionMiddleware',
    'auth': 'authMiddleware',
    'task.sanitize': 'TaskSanitizeMiddleware',
    'task.permission': 'TaskPermissionMiddleware',
    'api.token': 'RequireApiToken',
    'profile': 'RequireProfile',
    'hrit.role': 'RequireHritRole',
    'subject': 'RequireSubjectAuthority',
    'menuright': 'RequireMenuRight',
    'platformright': 'RequirePlatformRight',
    'anyaccess': 'RequireAnyAccess',
    'capgate': 'RequireMatrixGate',
    'platform.owner': 'RequirePlatformOwner',
    'group.admin': 'RequireGroupAdmin',
}
CLASS_TO_ALIAS = {MW_NS + cls: alias for alias, cls in ALIASES.items()}
FRAMEWORK = {
    BS.join(['Illuminate', 'Routing', 'Middleware', 'ThrottleRequests']): 'throttle',
    BS.join(['Illuminate', 'Routing', 'Middleware', 'ValidateSignature']): 'signed',
}

WRITE = ('POST', 'PUT', 'PATCH', 'DELETE')
TOKEN_REQUIRED = {'api.token', 'AiAuth', 'IntelligenceIdentity'}
SESSION_OR_TOKEN = {'auth'}
OTHER_GATES = {'hrit.role', 'subject', 'anyaccess', 'capgate', 'platform.owner', 'group.admin', 'task.permission'}


def middleware_name(raw):
    """One middleware entry from route:list -> a short name, parameters dropped."""
    cls = raw.split(':', 1)[0]
    if cls in CLASS_TO_ALIAS:
        return CLASS_TO_ALIAS[cls]
    if cls in FRAMEWORK:
        return FRAMEWORK[cls]
    if cls.startswith(MW_NS):
        return cls[len(MW_NS):]
    return cls  # `api`, `web`, or anything else, as printed


def module_of(uri):
    segs = [s for s in uri.split('/') if s]
    if segs and segs[0] == 'api':
        if len(segs) == 1:
            return 'api', ''
        first = 'api:{param}' if segs[1].startswith('{') else segs[1]
        second = segs[2] if len(segs) > 2 else ''
        return first, ('{param}' if second.startswith('{') else second)
    first = segs[0] if segs else ''
    first = '{param}' if first.startswith('{') else first
    second = segs[1] if len(segs) > 1 else ''
    return 'web:' + first, ('{param}' if second.startswith('{') else second)


def controller_group(action):
    """The folder under App\\Http\\Controllers, or a short hint for any other namespace."""
    if action == 'Closure':
        return 'Closure'
    cls = action.split('@', 1)[0]
    ns = BS.join(['App', 'Http', 'Controllers']) + BS
    if cls.startswith(ns):
        rest = cls[len(ns):].split(BS)
        return rest[0] if len(rest) > 1 else '(root)'
    parts = cls.split(BS)
    return '/'.join(parts[:3]) if len(parts) > 2 else cls


def run_route_list(repo, php):
    env = dict(os.environ)
    env.update({
        'DB_CONNECTION': 'sqlite', 'DB_DATABASE': ':memory:', 'CACHE_STORE': 'array', 'SESSION_DRIVER': 'array',
        'QUEUE_CONNECTION': 'sync', 'LOG_CHANNEL': 'stderr', 'APP_ENV': 'testing',
    })
    proc = subprocess.run([php, 'artisan', 'route:list', '--json'], cwd=str(repo), env=env, capture_output=True, timeout=600)
    text = proc.stdout.decode('utf-8', errors='replace')
    if proc.returncode != 0:
        sys.exit('route:list failed (exit %s): %s' % (proc.returncode, proc.stderr.decode('utf-8', errors='replace')[:800]))
    try:
        return json.loads(text)
    except ValueError:
        cut = text.find('[{')  # tolerate a PHP notice printed before the JSON
        if cut < 0:
            sys.exit('route:list did not print JSON')
        return json.loads(text[cut:])


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--repo', default=str(DEFAULT_REPO), help='hp_erp root (default: derived from this file)')
    ap.add_argument('--php', default=None, help='php executable (default: first php on PATH)')
    args = ap.parse_args()
    repo = pathlib.Path(args.repo)
    if not (repo / 'artisan').is_file():
        sys.exit('no artisan in %s' % repo)
    php = args.php or shutil.which('php') or 'php'

    routes = run_route_list(repo, php)
    write = [r for r in routes if any(m in WRITE for m in r['method'].split('|'))]

    rows = []
    for r in write:
        names = [middleware_name(m) for m in r.get('middleware', [])]
        s = set(names)
        module, sub = module_of(r['uri'])
        action = r.get('action') or ''
        rows.append({
            'method': r['method'],
            'uri': r['uri'],
            'controller_action': action,
            'middleware': '|'.join(names),
            'module': module,
            'submodule': sub,
            'controller_group': controller_group(action),
            'route_name': r.get('name') or '',
            'token_required': int(bool(s & TOKEN_REQUIRED)),
            'session_or_token': int(bool(s & SESSION_OR_TOKEN)),
            'platformright': int('platformright' in s),
            'menuright': int('menuright' in s),
            'profile': int('profile' in s),
            'other_gate': int(bool(s & OTHER_GATES)),
        })
    rows.sort(key=lambda x: (x['module'], x['uri'], x['method']))

    cols = ['method', 'uri', 'controller_action', 'middleware', 'module', 'submodule', 'controller_group', 'route_name',
            'token_required', 'session_or_token', 'platformright', 'menuright', 'profile', 'other_gate']
    with open(HERE / 'routes-write.csv', 'w', newline='', encoding='utf-8') as f:
        w = csv.DictWriter(f, fieldnames=cols, lineterminator='\n')
        w.writeheader()
        w.writerows(rows)

    agg = collections.OrderedDict()
    for x in rows:
        a = agg.setdefault(x['module'], collections.Counter())
        a['write_routes'] += 1
        a['token_required'] += x['token_required']
        a['session_or_token'] += x['session_or_token']
        a['with_token_mw'] += int(bool(x['token_required'] or x['session_or_token']))
        a['platformright'] += x['platformright']
        a['menuright'] += x['menuright']
        a['profile'] += x['profile']
        a['other_gate'] += x['other_gate']
        gated = bool(x['platformright'] or x['menuright'] or x['profile'] or x['other_gate'])
        a['any_rights_gate'] += int(gated)
        # no token / session middleware AND no rights gate: the route guards itself in its controller, or not at all
        a['no_guard_mw'] += int(not (x['token_required'] or x['session_or_token'] or gated))
    scols = ['module', 'write_routes', 'with_token_mw', 'token_required', 'session_or_token', 'platformright', 'menuright',
             'profile', 'other_gate', 'any_rights_gate', 'no_guard_mw']
    ordered = sorted(agg.items(), key=lambda kv: (-kv[1]['write_routes'], kv[0]))
    total = collections.Counter()
    with open(HERE / 'routes-summary.csv', 'w', newline='', encoding='utf-8') as f:
        w = csv.writer(f, lineterminator='\n')
        w.writerow(scols)
        for module, a in ordered:
            w.writerow([module] + [a[c] for c in scols[1:]])
            total.update(a)
        w.writerow(['TOTAL'] + [total[c] for c in scols[1:]])

    # every route (any method) that moves a file in or out: its URI or action names import / export / download / csv / xlsx / template.
    # Export endpoints are GET routes, which the write list does not hold; this file is what lets a screen's "export" be matched to a record.
    io_words = ('import', 'export', 'download', 'csv', 'xlsx', 'template')
    io_rows = []
    for r in routes:
        text = (r['uri'] + ' ' + (r.get('action') or '')).lower()
        hit = [w for w in io_words if w in text]
        if hit and not r['uri'].startswith('_'):
            module, sub = module_of(r['uri'])
            io_rows.append({'method': r['method'], 'uri': r['uri'], 'controller_action': r.get('action') or '', 'module': module, 'submodule': sub, 'matched': '|'.join(hit)})
    io_rows.sort(key=lambda x: (x['module'], x['uri'], x['method']))
    with open(HERE / 'routes-io.csv', 'w', newline='', encoding='utf-8') as f:
        w = csv.DictWriter(f, fieldnames=['method', 'uri', 'controller_action', 'module', 'submodule', 'matched'], lineterminator='\n')
        w.writeheader()
        w.writerows(io_rows)

    api_w = sum(1 for x in rows if not x['module'].startswith('web:'))
    print('routes total          :', len(routes))
    print('write routes          :', len(rows), '(api/*: %d, other: %d)' % (api_w, len(rows) - api_w))
    print('modules (distinct)    :', len(agg))
    print('with token middleware :', total['with_token_mw'], '(token required: %d, session or token: %d)' % (total['token_required'], total['session_or_token']))
    print('platformright / menuright / profile:', total['platformright'], '/', total['menuright'], '/', total['profile'])
    print('any rights gate       :', total['any_rights_gate'], '(platformright, menuright, profile or another gate)')
    print('no guard middleware   :', total['no_guard_mw'], '(no token/session middleware and no rights gate)')
    print('import/export routes  :', len(io_rows), '(any method; URI or action names import, export, download, csv, xlsx or template)')
    print('wrote                 : routes-write.csv, routes-summary.csv, routes-io.csv in', HERE)


if __name__ == '__main__':
    main()
