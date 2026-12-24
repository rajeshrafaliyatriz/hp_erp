"""FRONT END <-> API CONTRACT CHECK (the plan's cross-cutting foundation 4), Talent Management.

Every `apiClient.get|post|put|patch|delete(<url>, ...)` call of the Talent front end (g2gv0) is read from the source and matched against the real route table of the back end
(`php artisan route:list --json --path=api`). A call with no route behind it is a DEAD CALL (the screen would answer 404); a back-end route of a Talent controller that no screen
calls is listed for information.

  python contract_check.py <routes.json> <g2gv0 root> <report.md>

READ-ONLY on both repositories. A URL that is not a string literal (a variable) is reported as UNRESOLVED, never guessed.
"""
import json
import os
import re
import sys

routes_file, g2gv0, out = sys.argv[1:4]

SCAN_DIRS = ['services/talent', 'hooks', 'components/domain/talent', 'lib/talent', 'app']
SKIP = re.compile(r'(\.test\.|\.spec\.|node_modules|\.next)')
VERBS = {'get': 'GET', 'post': 'POST', 'put': 'PUT', 'patch': 'PATCH', 'delete': 'DELETE'}


def norm(path):
    path = path.split('?')[0]
    path = re.sub(r'\$\{[^}]*\}', '{p}', path)
    path = re.sub(r'\{[^}]*\}', '{p}', path)
    path = re.sub(r'^https?://[^/]+', '', path)
    path = path.strip('/')
    if path.startswith('api/'):
        path = path[4:]
    return path


# ---- the front end calls
calls = []   # (file, line, method, raw, normalised or None)
for base in SCAN_DIRS:
    root = os.path.join(g2gv0, base)
    for dirpath, dirs, files in os.walk(root):
        dirs[:] = [d for d in dirs if d not in ('node_modules', '.next')]
        for name in files:
            if not name.endswith(('.ts', '.tsx')) or SKIP.search(name):
                continue
            path = os.path.join(dirpath, name)
            text = open(path, encoding='utf-8', errors='replace').read()
            consts = {}
            for _ in range(3):   # a constant may be built from another one
                for cm in re.finditer(r'(?:^|\n)[ \t]*(?:export[ \t]+)?const[ \t]+([A-Za-z_][A-Za-z0-9_]*)[ \t]*=[ \t]*([\'"`])([^\'"`\n]*)\2', text):
                    value = cm.group(3)
                    for k, v in consts.items():
                        value = value.replace('${' + k + '}', v)
                    consts[cm.group(1)] = value
            for m in re.finditer(r'apiClient\s*\.\s*(get|post|put|patch|delete)\b', text):
                i = m.end()
                n = len(text)
                while i < n and text[i] in ' \t\r\n':
                    i += 1
                if i < n and text[i] == '<':          # generics: skip a balanced <...>
                    depth = 0
                    while i < n:
                        if text[i] == '<':
                            depth += 1
                        elif text[i] == '>' and text[i - 1] != '=':
                            depth -= 1
                            if depth == 0:
                                i += 1
                                break
                        i += 1
                while i < n and text[i] in ' \t\r\n':
                    i += 1
                if i >= n or text[i] != '(':
                    continue
                i += 1
                while i < n and text[i] in ' \t\r\n':
                    i += 1
                line = text.count('\n', 0, m.start()) + 1
                rel = os.path.relpath(path, g2gv0).replace(os.sep, '/')
                if i < n and text[i] in '\'"`':
                    q = text[i]
                    j = i + 1
                    buf = []
                    depth = 0
                    while j < n:
                        c = text[j]
                        if q == '`' and c == '$' and j + 1 < n and text[j + 1] == '{':
                            depth += 1
                            buf.append('${')
                            j += 2
                            continue
                        if depth and c == '}':
                            depth -= 1
                            buf.append('}')
                            j += 1
                            continue
                        if not depth and c == q:
                            break
                        buf.append(c)
                        j += 1
                    raw = ''.join(buf)
                    for k, v in consts.items():
                        raw = raw.replace('${' + k + '}', v)
                    calls.append((rel, line, VERBS[m.group(1)], raw, norm(raw)))
                else:
                    ident = re.match(r'[A-Za-z_][A-Za-z0-9_]*', text[i:i + 80])
                    if ident and ident.group(0) in consts:
                        raw = consts[ident.group(0)]
                        calls.append((rel, line, VERBS[m.group(1)], raw, norm(raw)))
                    else:
                        calls.append((rel, line, VERBS[m.group(1)], text[i:i + 40].split('\n')[0], None))

# ---- the back end routes
routes = json.load(open(routes_file, encoding='utf-8'))
table = {}   # (method, normalised uri) -> action
by_uri = {}
for r in routes:
    uri = norm(r['uri'].replace('\\/', '/'))
    for method in r['method'].split('|'):
        if method == 'HEAD':
            continue
        table[(method, uri)] = r['action']
        by_uri.setdefault(uri, set()).add(method)
        if method == 'PATCH':
            table[('PUT', uri)] = r['action']

matched, dead, unresolved = [], [], []
called = set()
for rel, line, method, raw, n in calls:
    if n is None:
        unresolved.append((rel, line, method, raw))
        continue
    if (method, n) in table:
        hit = [(method, n)]
    else:
        # a {p} of the front end (a variable segment, for example ${decision}) matches any segment of a route
        rx = re.compile('^' + '/'.join('[^/]+' if s == '{p}' else re.escape(s) for s in n.split('/')) + '$')
        hit = [(mm, uu) for (mm, uu) in table if mm == method and rx.match(uu)]
    if hit:
        matched.append((rel, line, method, n))
        called.update(hit)
    else:
        # the same uri with another method? say so
        other = sorted(by_uri.get(n, []))
        dead.append((rel, line, method, raw, other))

TALENT = re.compile(r'(Talent|Onboarding|Offboarding|Mobility|Performance|Recruit|Interview|Offer|Candidate|Careers|JobPosting|Hiring|Probation)', re.I)
unused = []
for (method, uri), action in sorted(table.items(), key=lambda kv: (kv[0][1], kv[0][0])):
    if not TALENT.search(action or '') and not re.match(r'(talent|performance|mobility|onboarding|offboarding|me/talent|recruitment|job-postings|interviewers|offers)', uri):
        continue
    if method == 'PUT' and ('PATCH' in by_uri.get(uri, set())):
        continue
    if (method, uri) not in called:
        unused.append((method, uri, action))

with open(out, 'w', encoding='utf-8', newline='\n') as f:
    f.write('# Front end <-> API contract check (Talent), %s\n\n' % os.environ.get('CHECK_DATE', ''))
    f.write('Front end calls read from `%s`; routes from `php artisan route:list --json --path=api` (%d routes).\n\n' % (', '.join(SCAN_DIRS), len(routes)))
    f.write('| | count |\n|---|---:|\n')
    f.write('| `apiClient` calls found | %d |\n| matched a real route (method and path) | %d |\n| **DEAD CALLS** (no route: the screen would get a 404) | **%d** |\n| URL is not a literal (not checked) | %d |\n| back-end routes of Talent controllers no screen calls (information) | %d |\n\n' % (len(calls), len(matched), len(dead), len(unresolved), len(unused)))
    f.write('## Dead calls\n\n')
    if not dead:
        f.write('None.\n\n')
    for rel, line, method, raw, other in dead:
        f.write('- `%s:%d` %s `%s`%s\n' % (rel, line, method, raw, (' (the path exists for ' + '/'.join(other) + ')') if other else ' (no such path)'))
    f.write('\n## Not checked: the URL is not a string literal\n\n')
    for rel, line, method, raw in unresolved:
        f.write('- `%s:%d` %s `%s`\n' % (rel, line, method, raw.strip()))
    f.write('\n## Back-end routes of Talent controllers that no screen calls (information)\n\n')
    for method, uri, action in unused:
        f.write('- %s `%s` -> %s\n' % (method, uri, (action or '').replace('App\\Http\\Controllers\\', '')))
print(len(calls), 'calls;', len(matched), 'matched;', len(dead), 'dead;', len(unresolved), 'unresolved;', len(unused), 'unused talent routes')
