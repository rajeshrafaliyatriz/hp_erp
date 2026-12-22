#!/usr/bin/env python
"""
E2 census, part 4: for every controller that has a WRITE route, which TABLES does it write to? (static read of the PHP source, no database, no server)

Re-run (after census_routes.py):
    python -I Docs/platform-services/field-settings/_evidence/census/census_resolve.py

Reads   routes-write.csv, app/Http/Controllers/**, the controllers' `use`d models, services and domain classes.
Writes  controller-tables.csv   one row per controller class: its write routes by kind and its likely RECORD TABLE.

HOW A TABLE IS FOUND (all heuristics, every row is a candidate to confirm):
  1. each route action is classed create / update / delete / other from its HTTP verb and its method name;
  2. the body of each create-like and update-like method (and of the private helpers it calls with $this->helper(), two levels) is searched for WRITES:
       DB::table('x') ... ->insert / insertGetId / update / updateOrInsert / upsert / delete          (also `$q = DB::table('x'); $q->update(...)`)
       Model::create / updateOrCreate / firstOrCreate / insert, `new Model(...)` with ->save(), Model::where(...)->update / delete
       raw SQL: INSERT INTO x / UPDATE x SET / DELETE FROM x
     A model's table is its `protected $table`, else the Laravel default (snake_case plural of the class name), marked "guessed".
  3. a `use`d class from App\\Domain, App\\Services or App\\Support that the method names, or a constructor-injected one it calls, is read whole (weaker evidence).
  4. the PRIMARY table is the one with the best score: a direct write in a create method counts 3, in an update method 3, elsewhere 1, via a delegate class 1;
     a table that is written by BOTH a create and an update method gets a bonus; log / audit / event / history / notification tables are demoted.
A dynamic table (DB::table($var)) cannot be read: it is counted in `dynamic_writes`, never guessed.
"""
import collections
import csv
import pathlib
import re

HERE = pathlib.Path(__file__).resolve().parent
REPO = HERE.parents[4]
BS = chr(92)

NOISE = re.compile(r'(^|_)(log|logs|audit|audits|activity|activities|event|events|history|histories|notification|notifications|outbox|jobs|cache|sessions|session|tokens|token|reads|views|metrics|runs|deliveries)(_|$)')
GENERIC_SINGLE = {'get', 'set', 'run', 'index', 'show'}


# ---- PHP text helpers ---------------------------------------------------------------------------------------------------
def strip_php_comments(s):
    out, i, n, q = [], 0, len(s), None
    while i < n:
        c = s[i]
        if q:
            out.append(c)
            if c == '\\' and i + 1 < n:
                out.append(s[i + 1])
                i += 2
                continue
            if c == q:
                q = None
            i += 1
            continue
        if c in ('"', "'"):
            q = c
            out.append(c)
            i += 1
            continue
        if c == '/' and s[i + 1:i + 2] == '/':
            j = s.find('\n', i)
            i = n if j < 0 else j
            continue
        if c == '#' and s[i + 1:i + 2] != '[':
            j = s.find('\n', i)
            i = n if j < 0 else j
            continue
        if c == '/' and s[i + 1:i + 2] == '*':
            j = s.find('*/', i + 2)
            j = n if j < 0 else j + 2
            out.append('\n' * s.count('\n', i, j))
            i = j
            continue
        out.append(c)
        i += 1
    return ''.join(out)


def block_end(s, open_idx):
    """index just after the `}` that closes the `{` at open_idx (string aware)"""
    depth, q, i, n = 0, None, open_idx, len(s)
    while i < n:
        c = s[i]
        if q:
            if c == '\\':
                i += 2
                continue
            if c == q:
                q = None
        elif c in ('"', "'"):
            q = c
        elif c == '{':
            depth += 1
        elif c == '}':
            depth -= 1
            if depth == 0:
                return i + 1
        i += 1
    return n


def methods_of(src):
    """{name: body} for every named method (nested closures stay inside their method)"""
    res = {}
    for m in re.finditer(r'\bfunction\s+(&?\s*)?(\w+)\s*\(', src):
        name = m.group(2)
        # skip the argument list, then find the opening brace of the body
        i, depth, n = m.end() - 1, 0, len(src)
        while i < n:
            if src[i] == '(':
                depth += 1
            elif src[i] == ')':
                depth -= 1
                if depth == 0:
                    break
            i += 1
        j = i
        while j < n and src[j] not in '{;':
            j += 1
        if j >= n or src[j] == ';':
            continue  # abstract / interface method
        res.setdefault(name, src[j:block_end(src, j)])
    return res


def statement_after(body, pos):
    """text from pos to the first `;` at depth 0 (parentheses and braces), string aware"""
    depth, q, i, n = 0, None, pos, len(body)
    while i < n:
        c = body[i]
        if q:
            if c == '\\':
                i += 2
                continue
            if c == q:
                q = None
        elif c in ('"', "'"):
            q = c
        elif c in '({[':
            depth += 1
        elif c in ')}]':
            depth -= 1
        elif c == ';' and depth <= 0:
            return body[pos:i]
        i += 1
    return body[pos:min(n, pos + 2000)]


# ---- model / class resolution -----------------------------------------------------------------------------------------------
def snake(name):
    return re.sub(r'(?<!^)(?=[A-Z])', '_', name).lower()


def plural(word):
    if re.search(r'(s|x|z|ch|sh)$', word):
        return word + 'es'
    if re.search(r'[^aeiou]y$', word):
        return word[:-1] + 'ies'
    return word + 's'


_model_cache = {}


def class_file(fqcn):
    if not fqcn.startswith('App' + BS):
        return None
    p = REPO / 'app' / (fqcn[len('App' + BS):].replace(BS, '/') + '.php')
    return p if p.is_file() else None


def model_table(fqcn):
    """(table, how) or None when the class is not a model file"""
    if fqcn in _model_cache:
        return _model_cache[fqcn]
    res = None
    f = class_file(fqcn)
    if f:
        src = strip_php_comments(f.read_text(encoding='utf-8', errors='replace'))
        m = re.search(r"protected\s+\$table\s*=\s*['\"]([\w.]+)['\"]", src)
        if m:
            res = (m.group(1), 'model $table')
        elif re.search(r'extends\s+(Model|Authenticatable|Pivot|\w*Model)\b', src) or (BS + 'Models' + BS) in fqcn:
            base = fqcn.split(BS)[-1]
            res = (plural(snake(base)), 'model default (guessed)')
    _model_cache[fqcn] = res
    return res


def uses_of(src):
    uses = {}
    for m in re.finditer(r'^use\s+([\w\\]+)(?:\s+as\s+(\w+))?\s*;', src, re.M):
        uses[m.group(2) or m.group(1).split(BS)[-1]] = m.group(1)
    for m in re.finditer(r'^use\s+([\w\\]+)\\\{([^}]+)\}\s*;', src, re.M):
        for part in m.group(2).split(','):
            part = part.strip()
            if part:
                nm = re.split(r'\s+as\s+', part)
                uses[nm[-1].split(BS)[-1]] = m.group(1) + BS + nm[0].strip()
    return uses


# ---- write extraction -------------------------------------------------------------------------------------------------------
TABLE_RE = re.compile(r"""(?:DB::(?:connection\([^)]*\)->)?|->)table\(\s*(?:'([A-Za-z0-9_]+)(?:\s+as\s+\w+)?'|"([A-Za-z0-9_]+)(?:\s+as\s+\w+)?"|(\$[A-Za-z_]\w*|self::[A-Z_]+|static::[A-Z_]+|\$this->\w+))\s*\)""")
VERB_RE = re.compile(r'->\s*(insertGetId|insertOrIgnore|insertUsing|insert|updateOrInsert|upsert|update|delete|increment|decrement|truncate|forceDelete)\s*\(')
VERB_KIND = {'insertGetId': 'create', 'insertOrIgnore': 'create', 'insertUsing': 'create', 'insert': 'create', 'updateOrInsert': 'upsert', 'upsert': 'upsert',
             'update': 'update', 'increment': 'update', 'decrement': 'update', 'delete': 'delete', 'truncate': 'delete', 'forceDelete': 'delete'}
# class names may start lower-case (legacy models such as `talent_jobposting`); a name only counts when a `use` line resolves it to a Model file
ELO_STATIC = re.compile(r'(?<![\w$>\\])([A-Za-z_]\w*)::(create|forceCreate|firstOrCreate|updateOrCreate|insert|insertGetId|upsert|insertOrIgnore)\s*\(')
ELO_CHAIN = re.compile(r'(?<![\w$>\\])([A-Za-z_]\w*)::(where|whereIn|find|findOrFail|firstOrFail|query|whereKey|withTrashed|withoutGlobalScopes)\b')
NEW_RE = re.compile(r'\bnew\s+([A-Za-z_]\w*)\s*\(')
SQL_INS = re.compile(r'(?i)\binsert\s+(?:ignore\s+)?into\s+`?(\w+)`?')
SQL_UPD = re.compile(r'(?i)\bupdate\s+`?(\w+)`?\s+(?:as\s+\w+\s+)?set\b')
SQL_DEL = re.compile(r'(?i)\bdelete\s+from\s+`?(\w+)`?')
ELO_KIND = {'create': 'create', 'forceCreate': 'create', 'firstOrCreate': 'create', 'updateOrCreate': 'upsert', 'insert': 'create', 'insertGetId': 'create', 'upsert': 'upsert', 'insertOrIgnore': 'create'}


def writes_in(body, uses):
    """list of (table, kind, how) found in a PHP text; ('?dynamic', kind, ...) for a table held in a variable"""
    found = []
    for m in TABLE_RE.finditer(body):
        stmt = statement_after(body, m.end())
        verbs = [v for v in VERB_RE.findall(stmt)]
        if not verbs:
            # `$q = DB::table('x'); ... $q->update(...)`
            pre = body[max(0, m.start() - 60):m.start()]
            av = re.search(r'\$(\w+)\s*=\s*$', pre)
            if av:
                later = body[m.end():]
                verbs = [v for v in re.findall(r'\$' + av.group(1) + r'\s*->\s*(insertGetId|insertOrIgnore|insert|updateOrInsert|upsert|update|delete|increment|decrement)\s*\(', later)]
        table = m.group(1) or m.group(2)
        for v in set(verbs):
            found.append((table if table else '?dynamic', VERB_KIND[v], 'DB::table'))
    for m in ELO_STATIC.finditer(body):
        fq = uses.get(m.group(1))
        mt = model_table(fq) if fq else None
        if mt:
            found.append((mt[0], ELO_KIND[m.group(2)], mt[1]))
    for m in ELO_CHAIN.finditer(body):
        stmt = statement_after(body, m.end())
        verbs = re.findall(r'->\s*(update|delete|forceDelete)\s*\(', stmt)
        fq = uses.get(m.group(1))
        mt = model_table(fq) if fq else None
        if mt:
            for v in set(verbs):
                found.append((mt[0], VERB_KIND[v], mt[1]))
    if '->save(' in body:
        for m in NEW_RE.finditer(body):
            fq = uses.get(m.group(1))
            mt = model_table(fq) if fq else None
            if mt and (BS + 'Models' + BS) in fq:
                found.append((mt[0], 'create', mt[1] + ' (new + save)'))
    for m in SQL_INS.finditer(body):
        found.append((m.group(1), 'create', 'raw SQL'))
    for m in SQL_UPD.finditer(body):
        found.append((m.group(1), 'update', 'raw SQL'))
    for m in SQL_DEL.finditer(body):
        found.append((m.group(1), 'delete', 'raw SQL'))
    return found


# ---- route action classes ---------------------------------------------------------------------------------------------------
def tokens(name):
    return [t.lower() for t in re.findall(r'[A-Z]?[a-z]+|[A-Z]+(?![a-z])|\d+', name)]


def sing(w):
    """a rough singular, enough to compare `locations` with `location`"""
    w = w.lower()
    if w.endswith('ies') and len(w) > 4:
        return w[:-3] + 'y'
    if re.search(r'(sses|xes|ches|shes|zes|uses)$', w):  # classes, boxes, matches, statuses: drop `es`; cases, databases: drop only `s`
        return w[:-2]
    if w.endswith('s') and not w.endswith('ss') and len(w) > 3:
        return w[:-1]
    return w


CREATE_T = {'store', 'create', 'add', 'insert', 'new', 'submit', 'apply', 'import', 'duplicate', 'clone', 'copy', 'generate', 'upload', 'request', 'invite', 'enrol', 'enroll', 'assign'}
UPDATE_T = {'update', 'edit', 'modify', 'change', 'rename', 'patch', 'reorder', 'set', 'toggle', 'move', 'reschedule', 'archive', 'restore'}
BOTH_T = {'save', 'upsert', 'sync', 'put'}
DELETE_T = {'destroy', 'delete', 'remove', 'purge', 'cancel', 'revoke'}


def action_kind(method, action):
    """create | update | delete | other, from the HTTP verb and the method name"""
    toks = set(tokens(action))
    verbs = set(method.split('|'))
    if verbs & {'PUT', 'PATCH'}:
        return 'update'
    if 'DELETE' in verbs:
        return 'delete'
    if toks & BOTH_T:
        return 'both'
    if toks & DELETE_T:
        return 'delete'
    if toks & UPDATE_T:
        return 'update'
    if toks & CREATE_T or action == '__invoke':
        return 'create'
    return 'other'


def main():
    routes = list(csv.DictReader(open(HERE / 'routes-write.csv', encoding='utf-8')))
    by_cls = collections.OrderedDict()
    for r in routes:
        cls, _, act = r['controller_action'].partition('@')
        by_cls.setdefault(cls, []).append((r, act or '__invoke'))

    out = []
    for cls, rs in by_cls.items():
        module = collections.Counter(r['module'] for r, _ in rs).most_common(1)[0][0]
        kinds = collections.Counter(action_kind(r['method'], act) for r, act in rs)
        row = {
            'controller': cls, 'file': '', 'module': module, 'surface': 'web' if module.startswith('web:') else 'api',
            'routes_write': len(rs), 'routes_create': kinds['create'] + kinds['both'], 'routes_update': kinds['update'] + kinds['both'],
            'routes_delete': kinds['delete'], 'primary_table': '', 'primary_how': '', 'other_tables': '', 'dynamic_writes': 0, 'notes': '',
        }
        f = class_file(cls) if cls != 'Closure' else None
        if not f:
            row['notes'] = 'no controller file under app/ (closure, vendor or package route)'
            out.append(row)
            continue
        row['file'] = str(f.relative_to(REPO)).replace('\\', '/')
        src = strip_php_comments(f.read_text(encoding='utf-8', errors='replace'))
        # a controller that keeps its table in a method: `protected function table(): string { return 'department_sops'; }`
        tm = re.search(r"function\s+table\s*\(\s*\)\s*(?::\s*string)?\s*\{\s*return\s+['\"]([A-Za-z0-9_]+)['\"]\s*;", src)
        # one level of inheritance: `class DepartmentPolicyController extends DepartmentLibraryController` writes through its parent's methods
        parent_src = ''
        pm = re.search(r'\bclass\s+\w+\s+extends\s+([\w\\]+)', src)
        if pm:
            pshort = pm.group(1).split(BS)[-1]
            nsm = re.search(r'^namespace\s+([\w\\]+)\s*;', src, re.M)
            # imported by `use`, or a fully-qualified name, or a sibling in the same namespace
            pfq = uses_of(src).get(pshort) or (pm.group(1).lstrip(BS) if BS in pm.group(1) else ((nsm.group(1) + BS + pshort) if nsm else pshort))
            pf = class_file(pfq) if pfq.startswith('App' + BS) else None
            if pf and pf.name != 'Controller.php':
                parent_src = strip_php_comments(pf.read_text(encoding='utf-8', errors='replace'))
        consts = dict(re.findall(r"\bconst\s+([A-Z_][A-Z0-9_]*)\s*=\s*['\"]([A-Za-z0-9_]+)['\"]\s*;", parent_src))
        consts.update(dict(re.findall(r"\bconst\s+([A-Z_][A-Z0-9_]*)\s*=\s*['\"]([A-Za-z0-9_]+)['\"]\s*;", src)))
        full = src + '\n' + parent_src
        if tm:
            full = full.replace('$this->table()', "'" + tm.group(1) + "'").replace('self::table()', "'" + tm.group(1) + "'").replace('static::table()', "'" + tm.group(1) + "'")
        for cname, cval in consts.items():  # DB::table(self::TABLE) -> DB::table('s_career_paths')
            full = full.replace('self::' + cname, "'" + cval + "'").replace('static::' + cname, "'" + cval + "'")
        src = full
        uses = uses_of(src)
        methods = methods_of(src)
        ctor_types = {}
        for m in re.finditer(r'(?:private|protected|public)\s+(?:readonly\s+)?([A-Z]\w+)\s+\$(\w+)', src):
            ctor_types[m.group(2)] = m.group(1)

        def reach(name, depth=2, seen=None):
            """method text plus the private helpers it calls"""
            seen = seen or set()
            if name in seen or name not in methods:
                return ''
            seen.add(name)
            body = methods[name]
            extra = ''
            if depth > 0:
                for h in set(re.findall(r'\$this->(\w+)\s*\(', body)):
                    extra += reach(h, depth - 1, seen)
            return body + '\n' + extra

        score = collections.Counter()
        seen_create, seen_update = set(), set()
        how_by_table = {}
        dynamic = 0
        delegate_cache = {}
        for r, act in rs:
            kind = action_kind(r['method'], act)
            if kind in ('delete', 'other'):
                continue
            if act not in methods:
                continue
            body = reach(act)
            ws = writes_in(body, uses)
            # delegates: a used Domain / Services / Support class named in the body, or a constructor-injected one called through $this->prop->
            names = set(re.findall(r'\b([A-Z]\w+)\s*(?:::|\()', body)) | {ctor_types[p] for p in re.findall(r'\$this->(\w+)->', body) if p in ctor_types}
            delegates = {uses[nm] for nm in names if nm in uses}
            # fully-qualified references: app(\App\Services\Talent\OnboardingJourneyFactory::class), \App\Domain\X\Y::method()
            delegates |= {m.group(1) for m in re.finditer(r'\\?(App\\(?:Domain|Services|Support)\\[A-Za-z0-9_\\]*[A-Za-z0-9_])', body)}
            for fq in delegates:
                if not re.match(r'App' + re.escape(BS) + r'(Domain|Services|Support)' + re.escape(BS), fq):
                    continue
                if fq not in delegate_cache:
                    df = class_file(fq)
                    delegate_cache[fq] = writes_in(strip_php_comments(df.read_text(encoding='utf-8', errors='replace')), uses_of(strip_php_comments(df.read_text(encoding='utf-8', errors='replace')))) if df else []
                for t, k, _how in delegate_cache[fq]:
                    if t != '?dynamic':
                        score[t] += 1
                        how_by_table.setdefault(t, 'via ' + fq.split(BS)[-1])
            for t, k, how in ws:
                if t == '?dynamic':
                    dynamic += 1
                    continue
                w = 3 if (k in ('create', 'upsert') and kind in ('create', 'both')) or (k in ('update', 'upsert') and kind in ('update', 'both')) else 1
                if k == 'delete':
                    w = 0.5
                score[t] += w
                how_by_table.setdefault(t, how)
                if k in ('create', 'upsert') and kind in ('create', 'both'):
                    seen_create.add(t)
                if k in ('update', 'upsert') and kind in ('update', 'both'):
                    seen_update.add(t)
        for t in seen_create & seen_update:
            score[t] += 4
        for t in list(score):
            if NOISE.search(t):
                score[t] *= 0.3
        # name affinity: the controller `OrgLocationController` and the table `org_locations` share the words org and location
        ctl_tokens = {sing(t) for t in tokens(cls.split(BS)[-1].replace('Controller', '').replace('controller', '').replace('_', ' ').replace(' ', '')) if t not in ('api', 'crm')}
        ctl_tokens |= {sing(t) for t in re.split(r'[_\s]+', cls.split(BS)[-1].lower().replace('controller', '')) if t}
        for t in list(score):
            aff = len(ctl_tokens & {sing(x) for x in t.split('_') if x})
            if aff:
                score[t] += 2.5 * aff
        ranked = score.most_common()
        if ranked:
            row['primary_table'] = ranked[0][0]
            row['primary_how'] = how_by_table.get(ranked[0][0], '')
            row['other_tables'] = '|'.join('%s:%g' % (t, s) for t, s in ranked[1:6])
        row['dynamic_writes'] = dynamic
        out.append(row)

    cols = ['controller', 'file', 'module', 'surface', 'routes_write', 'routes_create', 'routes_update', 'routes_delete', 'primary_table', 'primary_how', 'other_tables', 'dynamic_writes', 'notes']
    with open(HERE / 'controller-tables.csv', 'w', newline='', encoding='utf-8') as fh:
        w = csv.DictWriter(fh, fieldnames=cols, lineterminator='\n')
        w.writeheader()
        w.writerows(out)

    resolved = [o for o in out if o['primary_table']]
    both = [o for o in out if o['routes_create'] and o['routes_update']]
    print('controllers with write routes   :', len(out))
    print('  with a controller file        :', sum(1 for o in out if o['file']))
    print('  a primary table was found     :', len(resolved), '| guessed from a model default:', sum(1 for o in resolved if 'guessed' in o['primary_how']))
    print('  create-like AND update-like   :', len(both), '| of those with a table:', sum(1 for o in both if o['primary_table']))
    print('wrote controller-tables.csv in', HERE)


if __name__ == '__main__':
    main()
