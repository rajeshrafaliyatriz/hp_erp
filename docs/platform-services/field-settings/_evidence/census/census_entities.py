#!/usr/bin/env python
"""
E2 census, part 6: the ENTITY list (entities.csv) and its CHECKLIST (CHECKLIST.md, CHECKLIST-legacy.md), built ONLY from the other census files.

Run last, after census_routes.py, census_ui.mjs, menu_tree.php, census_resolve.py and census_tables.php (README.md gives the order):
    python -I Docs/platform-services/field-settings/_evidence/census/census_entities.py

An ENTITY is a record a person creates and edits. A candidate is:
  * one of the 15 tables allowlisted in config/platform_services.php `custom_field_tables` (known), or
  * a record table (census_resolve.py primary_table) whose controllers have at least one create-like AND one update-like WRITE route, or
  * a controller with both kinds of route whose table could not be resolved (key `ctrl:<Controller>`).
Routes under /api are the new front end's. A route that does not start with /api/ belongs to the legacy Blade application: those candidates are listed with
surface `legacy web route` and rendered in CHECKLIST-legacy.md, because the new front end's apiClient does not reach them.

Everything not known is a GUESS and says so: confidence `candidate (to confirm)`. entity-overrides.csv holds the corrections this run was given
(columns entity_key, field, value, reason; fields: route_prefix, route_exclude, record_table, label, category, exclude, note) so a correction is data, not a code edit.

How each column is found (all re-checkable in the input files):
  record table / id / organisation column / soft delete  census_resolve.py picks the table; table-columns.csv (information_schema on dev) verifies it.
  write routes                                           routes-write.csv rows of the entity's controllers (+ any `route_prefix` override).
  create / edit / detail / list screen                   ui-api-calls.csv: the UI files that call the entity's create / update / GET-detail / GET-list route
                                                         (verb + path equal, `{}` for parameters); form-like for create/edit, a `detail` file for detail, a `table` file for list.
  sub-module (menu path)                                 those UI files -> the screens whose import closure holds them (ui-screens-files.csv) -> the menu row with the
                                                         same access_link (menu-tree.csv). "no menu row" when no chain exists.
  has import / has export                                an import / export route under the entity's base URI (routes-io.csv) and / or a caller file of kind import / export.
  custom fields today                                    the UI files that pass recordTable="<table>" to the shared section (ui-forms-tables.csv custom_field_table): exact.
"""
import collections
import csv
import importlib.util
import pathlib
import re
import sys

sys.dont_write_bytecode = True  # importing census_resolve.py must not leave a __pycache__ folder behind

HERE = pathlib.Path(__file__).resolve().parent
REPO = HERE.parents[4]
BS = chr(92)

spec = importlib.util.spec_from_file_location('census_resolve', HERE / 'census_resolve.py')
cr = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cr)


def read(name, required=True):
    p = HERE / name
    if not p.is_file():
        if required:
            raise SystemExit('missing %s: run the earlier census steps first (see README.md)' % name)
        return []
    with open(p, encoding='utf-8', newline='') as f:
        return list(csv.DictReader(f))


def norm_uri(u):
    return re.sub(r'\{[^}]*\}', '{}', u).strip('/')


def base_of(uri):
    segs = norm_uri(uri).split('/')
    while segs and segs[-1] == '{}':
        segs.pop()
    return '/'.join(segs)


def short(cls):
    return cls.split(BS)[-1]


def words(s):
    return re.sub(r'[_\s]+', ' ', re.sub(r'(?<=[a-z0-9])(?=[A-Z])', ' ', s)).strip().lower()


MODULE_PREFIX = ('task_management_', 'agentic_', 'talent_', 'hrms_', 'crm_', 'lms_', 'gtm_', 'g2g_')  # always a module name: dropped from a label
SHORT_PREFIX = ('org_', 'task_', 's_', 'tbl')  # dropped only when something specific is left (two words or a long word): `org_details` stays "Org detail"


def label_from_table(t):
    for p in MODULE_PREFIX:
        if t.startswith(p) and len(t) > len(p) + 2:
            t = t[len(p):]
            break
    else:
        for p in SHORT_PREFIX:
            rest = t[len(p):]
            if t.startswith(p) and len(rest) > 2 and ('_' in rest or len(rest) >= 9):
                t = rest
                break
    ws = t.split('_')
    ws[-1] = cr.sing(ws[-1]) if len(ws[-1]) > 3 else ws[-1]
    s = ' '.join(ws)
    return s[:1].upper() + s[1:]


def label_from_controller(cls):
    n = short(cls)
    n = re.sub(r'(?i)controller$', '', n)
    n = re.sub(r'^(Api|Crm|Lms)', '', n)
    s = words(n)
    return (s[:1].upper() + s[1:]) if s else short(cls)


def category_of(module, table, label):
    if module in ('ai', 'platform', 'agentic', 'agent', 'account', 'auth', 'nango', 'gamma-api', 'gemini', 'excel-agent', 'user-journey-logs'):
        return 'configuration or platform'
    if re.search(r'(_|^)(log|logs|audit|history|event|events|activity|activities|notification|notifications)(_|$)', table or ''):
        return 'log or side effect'
    return 'business record'


def main():
    routes = read('routes-write.csv')
    ctl = {r['controller']: r for r in read('controller-tables.csv')}
    tcols = {r['table'].lower(): r for r in read('table-columns.csv', required=False)}
    menu = read('menu-tree.csv')
    screens = read('ui-screens.csv')
    sfiles = read('ui-screens-files.csv')
    uifiles = {r['file']: r for r in read('ui-forms-tables.csv')}
    calls = read('ui-api-calls.csv')
    io = read('routes-io.csv')
    overrides = read('entity-overrides.csv', required=False)

    # the 15 known entities, from the app's own config (read in source, config/platform_services.php `custom_field_tables`)
    cfg = (REPO / 'config' / 'platform_services.php').read_text(encoding='utf-8')
    block = cfg[cfg.index("'custom_field_tables' => ["):]
    block = block[:block.index('\n    ],')]
    known = {m.group(1): (m.group(2), m.group(3)) for m in re.finditer(r"'([a-z0-9_]+)'\s*=>\s*\['label'\s*=>\s*'([^']+)',\s*'module'\s*=>\s*'([^']+)'\]", block)}
    assert len(known) == 15, 'expected 15 allowlisted tables, found %d' % len(known)

    # overrides
    ov = collections.defaultdict(lambda: collections.defaultdict(list))
    for o in overrides:
        ov[o['entity_key']][o['field']].append((o['value'], o['reason']))

    # ---- group routes into candidate entities --------------------------------------------------------------------------------
    groups = collections.OrderedDict()

    def group(key):
        return groups.setdefault(key, {'routes': [], 'controllers': collections.OrderedDict(), 'tables': set()})

    retable = {k: v['record_table'][0][0] for k, v in ov.items() if 'record_table' in v}
    for r in routes:
        cls = r['controller_action'].split('@')[0]
        c = ctl.get(cls)
        if not c:
            continue
        legacy = r['module'].startswith('web:')
        table = c['primary_table']
        auto_key = table if table else 'ctrl:' + short(cls)
        key = retable.get(auto_key, auto_key)
        if legacy:
            key = 'legacy:' + key
        g = group(key)
        act = r['controller_action'].partition('@')[2] or '__invoke'
        g['routes'].append((r, cr.action_kind(r['method'], act)))
        g['controllers'][cls] = c
        g['legacy'] = legacy
    # known entities exist even when no controller was matched to them
    for t in known:
        group(t)
    # route_prefix overrides attach routes (any controller) to an entity
    for key, fields in ov.items():
        for prefix, _why in fields.get('route_prefix', []):
            g = group(key)
            have = {id(x[0]) for x in g['routes']}
            for r in routes:
                if r['uri'] == prefix or r['uri'].startswith(prefix.rstrip('/') + '/'):
                    if id(r) not in have:
                        act = r['controller_action'].partition('@')[2] or '__invoke'
                        g['routes'].append((r, cr.action_kind(r['method'], act)))
                        have.add(id(r))
                        g['controllers'][r['controller_action'].split('@')[0]] = ctl.get(r['controller_action'].split('@')[0], {})

    # ---- lookups --------------------------------------------------------------------------------------------------------------
    callers = collections.defaultdict(set)
    for c in calls:
        callers[(c['verb'], c['path'])].add(c['ui_file'])
    menu_by_link = collections.defaultdict(list)
    for m in menu:
        menu_by_link[m['access_link']].append(m)
    screens_of_file = collections.defaultdict(set)
    for s in sfiles:
        screens_of_file[s['file']].add((s['access_link'], s['source'], int(s['hops'])))
    files_of_screen = collections.defaultdict(set)
    for s_ in sfiles:
        files_of_screen[s_['access_link']].add(s_['file'])
    cf_files = collections.defaultdict(list)
    for f, r in uifiles.items():
        for t in (r.get('custom_field_table') or '').split('|'):
            if t:
                cf_files[t].append(f)
    reports_src = ''
    reports_files = {}
    for p in (REPO / 'app' / 'Domain' / 'Reports').rglob('*.php'):
        txt = p.read_text(encoding='utf-8', errors='replace')
        reports_files[str(p.relative_to(REPO)).replace('\\', '/')] = txt
    io_import = [r for r in io if 'import' in r['matched']]
    io_export = [r for r in io if re.search(r'export|download|csv|xlsx', r['matched'])]

    def kinds_ok(f, *cols):
        r = uifiles.get(f)
        return bool(r) and any(r[c] == '1' for c in cols)

    def pick(files, *cols, limit=3):
        out = [f for f in sorted(files) if kinds_ok(f, *cols)]
        return out[:limit]

    def nice(files):
        return '; '.join(f.replace('components/domain/', '') for f in files)

    def kinds_ok_name(f, *cols):
        return kinds_ok(f.replace(' (inputs only)', ''), *cols)

    entities = []
    for key, g in groups.items():
        legacy = key.startswith('legacy:')
        base_key = key[len('legacy:'):] if legacy else key
        is_known = key in known
        o = ov.get(key) or ov.get(base_key) or {}
        # CORE routes: for a known entity with a route_prefix override, only the routes under those prefixes are used to find its screens and menu row
        # (the employee record is also written by an LMS user import and a sign-up form; those are listed as `other_writers`, not used to place it in the menu)
        prefixes = [v for v, _ in o.get('route_prefix', [])]
        excludes = [norm_uri(v) for v, _ in o.get('route_exclude', [])]
        under = lambda uri: any(uri == p or uri.startswith(p.rstrip('/') + '/') for p in prefixes)
        excluded = lambda uri: any(norm_uri(uri) == x or norm_uri(uri).startswith(x + '/') for x in excludes)
        core = [(r, k) for r, k in g['routes'] if under(r['uri']) and not excluded(r['uri'])] if (prefixes and is_known) else list(g['routes'])
        others = [(r, k) for r, k in g['routes'] if (r, k) not in core]
        creates = [r for r, k in core if k in ('create', 'both')]
        updates = [r for r, k in core if k in ('update', 'both')]
        if not is_known and not (creates and updates):
            continue
        table = '' if base_key.startswith('ctrl:') else base_key
        if 'exclude' in ov.get(key, {}) or 'exclude' in ov.get(base_key, {}):
            continue
        # module of the routes
        mods = collections.Counter(r['module'] for r, _ in g['routes'])
        route_module = mods.most_common(1)[0][0] if mods else (known[key][1] if is_known else '')
        # label
        if 'label' in o:
            label = o['label'][0][0]
        elif is_known:
            label = known[key][0]
        elif table:
            best = min(g['controllers'], key=lambda c: -len(set(words(short(c)).split()) & set(words(table).split()))) if g['controllers'] else None
            label = label_from_table(table) if table else label_from_controller(best)
        else:
            label = label_from_controller(next(iter(g['controllers'])))
        # table verification
        tc = tcols.get(table.lower()) if table else None
        if not table:
            id_col, org_col, deleted, rows_est, exists = '', '', '', '', 'no table resolved'
        elif not tc:
            id_col, org_col, deleted, rows_est, exists = '', '', '', '', 'not checked'
        elif tc['exists'] == '0':
            id_col, org_col, deleted, rows_est, exists = '', '', '', '', 'NOT FOUND on dev'
        else:
            id_col = 'id' if tc['has_id'] == '1' else (tc['primary_key'] or 'no id column')
            if tc['has_sub_institute_id'] == '1':
                org_col = 'sub_institute_id' + (' (NULL allowed)' if tc['sub_institute_id_nullable'] == 'YES' else '')
            elif tc['other_org_columns']:
                org_col = 'no sub_institute_id; has ' + tc['other_org_columns']
            else:
                org_col = 'none found (a table with no organisation column)'
            deleted = 'yes' if tc['has_deleted_at'] == '1' else 'no'
            rows_est, exists = tc['approx_rows'], 'yes'
        # screens through the front-end call links
        def callers_of(verbs, uris):
            s = set()
            for u in uris:
                for v in verbs:
                    s |= callers.get((v, norm_uri(u)), set())
            return s

        create_uris = [r['uri'] for r in creates]
        update_uris = [r['uri'] for r in updates]
        bases = sorted({base_of(u) for u in create_uris + update_uris if base_of(u)})
        create_callers = set()
        for r in creates:
            create_callers |= callers_of([v for v in r['method'].split('|') if v in ('POST', 'PUT', 'PATCH')], [r['uri']])
        update_callers = set()
        for r in updates:
            update_callers |= callers_of([v for v in r['method'].split('|') if v in ('POST', 'PUT', 'PATCH')], [r['uri']])
        list_callers = set()
        detail_callers = set()
        for b in bases:
            list_callers |= callers.get(('GET', b), set())
            detail_callers |= callers.get(('GET', b + '/{}'), set())
        all_write_callers = set()
        for r, _k in core:
            all_write_callers |= callers_of([v for v in r['method'].split('|') if v in ('POST', 'PUT', 'PATCH', 'DELETE')], [r['uri']])
        every = create_callers | update_callers | list_callers | detail_callers | all_write_callers
        n_routes = len(g['routes'])
        n_with_caller = sum(1 for r, _k in g['routes'] if callers_of([v for v in r['method'].split('|') if v in ('POST', 'PUT', 'PATCH', 'DELETE')], [r['uri']]))
        # menu path
        # a file that SAVES the entity counts 3, one that only reads it 1; a file that is the screen itself counts x3, one hop away x2, further x1;
        # an active menu row whose ancestors are active counts 3, an active row 2, a hidden row 1
        role = {f: 1 for f in list_callers | detail_callers}
        for f in all_write_callers:
            role[f] = 2
        for f in create_callers | update_callers:
            role[f] = 3
        score = collections.Counter()
        chosen = {}
        for f, rw in role.items():
            for link, src, hop in screens_of_file.get(f, ()):
                hm = 3 if hop == 0 else (2 if hop == 1 else 1)
                for m in menu_by_link.get(link, ()):
                    w = 3 if (m['listing'] == 'active' and m['ancestors_active'] == '1') else (2 if m['listing'] == 'active' else 1)
                    score[m['id']] += rw * hm * w
                    chosen[m['id']] = m
        # ties (one screen mounted on two menu rows) go to the row that comes first in menu-tree.csv; the others are listed in other_menu_rows
        menu_pos = {m['id']: i for i, m in enumerate(menu)}
        menu_rows = [chosen[i] for i in sorted(score, key=lambda i: (-score[i], menu_pos.get(i, 0)))]
        if menu_rows:
            best = menu_rows[0]
            module = best['root_module']
            sub = best['path'][len(best['root_module']):].lstrip(' >').strip() or '(module root)'
            also = ' | '.join(m['path'] for m in menu_rows[1:4])
        else:
            module = '(no menu row) ' + route_module
            sub = 'no menu row'
            also = ''
        # The evidence below is limited to the files under the chosen menu row's screen (and the rows that tie with it) when there is one: a file that only READS the
        # entity for a drop-down on another screen is not that entity's screen. With no menu row every caller is kept.
        best_score = score[menu_rows[0]['id']] if menu_rows else 0
        scope = set()
        for m in menu_rows:
            if score[m['id']] == best_score:
                scope |= files_of_screen.get(m['access_link'], set())

        def scoped(files):
            files = set(files)
            hit = files & scope
            return hit if hit else files

        # The screen that SAVES the entity. Callers of the entity's OWN route (POST <base>, PUT / PATCH <base>/{id}) come before callers of a sub-action (set status, invite...):
        #   1. a primary caller with a <form> or a dialog with inputs, 2. a primary caller with input controls only, 3. a primary caller of any kind (a container, marked),
        #   4. any caller with a form, 5. any caller with input controls only. Never a guess by name.
        primary_create = set()
        primary_update = set()
        for b in bases:
            primary_create |= callers.get(('POST', b), set())
            for v in ('PUT', 'PATCH'):
                primary_update |= callers.get((v, b + '/{}'), set())

        def screens(primary, anyc, *cols):
            P, A = scoped(primary), scoped(anyc)
            for pool in (P, A):
                hit = pick(pool, *cols)
                if hit:
                    return hit
                hit = pick(pool, 'inputs')
                if hit and pool is P:
                    return [f + ' (inputs only)' for f in hit]
                if pool is P and P:
                    return [f + ' (container: no form or inputs of its own)' for f in sorted(P)[:3]]
            hit = pick(A, 'inputs')
            return [f + ' (inputs only)' for f in hit]

        create_screen = screens(primary_create & create_callers, create_callers, 'form', 'modal_form')
        edit_screen = screens(primary_update & update_callers, update_callers, 'form', 'modal_form')
        detail_screen = pick(scoped(detail_callers | update_callers), 'detail')
        list_screen = pick(scoped(list_callers), 'table')
        every = scoped(every)
        # import / export
        imp_routes = sorted({r['method'].split('|')[0] + ' ' + r['uri'] for r in io_import if any(r['uri'] == b or r['uri'].startswith(b + '/') for b in bases)})
        exp_routes = sorted({r['method'].split('|')[0] + ' ' + r['uri'] for r in io_export if any(r['uri'] == b or r['uri'].startswith(b + '/') for b in bases)})
        imp_screen = [f for f in sorted(every) if kinds_ok(f, 'import')]
        exp_screen = [f for f in sorted(every) if kinds_ok(f, 'export')]
        has_import = '+'.join(x for x in (('route' if imp_routes else ''), ('screen' if imp_screen else '')) if x)
        has_export = '+'.join(x for x in (('route' if exp_routes else ''), ('screen' if exp_screen else '')) if x)
        filt = [f for f in sorted(scoped(list_callers) | every) if kinds_ok(f, 'filter')][:2]
        srch = [f for f in sorted(scoped(list_callers) | every) if kinds_ok(f, 'search')][:2]
        # custom fields today (exact)
        cff = sorted(cf_files.get(table, [])) if table else []
        if legacy:
            cf_today = 'not measured (legacy Blade screens are not scanned)'
            cff = []
        elif cff:
            # exact: the shared section renders nothing for an unsaved record unless the file passes allowNew (custom-fields-section.tsx:51-66)
            on_create = any(uifiles[f].get('custom_field_allow_new') == '1' for f in cff if f in uifiles)
            cf_today = 'yes (create and edit)' if on_create else 'yes (existing records only: detail / edit)'
        else:
            cf_today = 'no'
        # report surface: the table appears in a report module
        rep = sorted(f for f, txt in reports_files.items() if table and ("'" + table + "'") in txt)[:2]
        sample = lambda lst, n=4: '; '.join(lst[:n]) + ('; (+%d more)' % (len(lst) - n) if len(lst) > n else '')
        ctl_names = sorted({short(c) for c in g['controllers']})
        how = next(iter(g['controllers'].values())).get('primary_how', '') if g['controllers'] and table else ''
        other_writers = sorted({short(r['controller_action'].split('@')[0]) for r, _k in others})
        # why this row may be wrong (each flag is a reason to look, none is a verdict)
        flags = []
        if is_known:
            pass  # a known entity's table is exact (the config allowlist); nothing about how the resolver found it matters
        elif not table:
            flags.append('no table resolved')
        elif exists == 'NOT FOUND on dev':
            flags.append('table not found on dev')
        elif 'guessed' in how:
            flags.append('table name is the Laravel default, not a declared one')
        elif how.startswith('via'):
            flags.append('table found inside a service class, not in the controller')
        if len(g['controllers']) > 2 and not is_known:
            flags.append('%d controllers write this table' % len(g['controllers']))
        if not is_known and not legacy and n_with_caller == 0:
            flags.append('no front-end caller for any write route')
        if sub == 'no menu row' and not legacy:
            flags.append('no menu row')
        if org_col.startswith('none found'):
            flags.append('table has no organisation column')
        if 'NULL allowed' in org_col:
            flags.append('organisation column allows NULL')
        if other_writers:
            flags.append('also written by %s' % sample(other_writers, 3))
        doubt = sum(1 for x in flags if not x.startswith(('no menu row', 'also written', 'table has no org', 'organisation column allows')))
        entities.append({
            'entity_key': key,
            'label': label,
            'module': module,
            'sub_module': sub,
            'record_table': table,
            'id_column': id_col,
            'organisation_column': org_col,
            'create_screen': nice(create_screen),
            'edit_screen': nice(edit_screen),
            'detail_screen': nice(detail_screen),
            'list_screen': nice(list_screen),
            'has_import': has_import or 'no',
            'has_export': has_export or 'no',
            'custom_fields_today': cf_today,
            'write_routes_create': sample(sorted({r['method'] + ' ' + r['uri'] for r in creates})),
            'write_routes_update': sample(sorted({r['method'] + ' ' + r['uri'] for r in updates})),
            'status': 'not started',
            'confidence': 'known (allowlisted)' if is_known else 'candidate (to confirm)',
            'surface': 'legacy web route (Blade)' if legacy else 'api (new front end)',
            'category': (o['category'][0][0] if 'category' in o else category_of(route_module, table, label)),
            'route_module': route_module,
            'controllers': sample(ctl_names, 3),
            'write_routes_total': n_routes,
            'write_routes_with_front_end_caller': n_with_caller,
            'table_exists_on_dev': exists,
            'has_deleted_at': deleted,
            'approx_rows': rows_est,
            'import_evidence': sample(imp_routes + [nice([f]) for f in imp_screen[:2]], 3),
            'export_evidence': sample(exp_routes + [nice([f]) for f in exp_screen[:2]], 3),
            'filter_files': nice(filt),
            'search_files': nice(srch),
            'report_evidence': nice(rep),
            'custom_fields_files': nice(cff),
            'other_menu_rows': also,
            'resolver_how': how,
            'other_writers': '; '.join(other_writers),
            'doubts': doubt,
            'confidence_notes': '; '.join(flags),
            'note': '; '.join(n for n, _ in o.get('note', [])),
        })

    order = {m['root_module']: i for i, m in reversed(list(enumerate(menu)))}
    entities.sort(key=lambda e: (e['surface'] != 'api (new front end)', e['module'].startswith('(no menu row)'), order.get(e['module'], 999), e['module'], e['sub_module'], e['label']))

    cols = ['entity_key', 'label', 'module', 'sub_module', 'record_table', 'id_column', 'organisation_column', 'create_screen', 'edit_screen', 'detail_screen', 'list_screen',
            'has_import', 'has_export', 'custom_fields_today', 'write_routes_create', 'write_routes_update', 'status', 'confidence', 'surface', 'category', 'route_module',
            'controllers', 'write_routes_total', 'write_routes_with_front_end_caller', 'table_exists_on_dev', 'has_deleted_at', 'approx_rows', 'import_evidence',
            'export_evidence', 'filter_files', 'search_files', 'report_evidence', 'custom_fields_files', 'other_menu_rows', 'resolver_how', 'other_writers', 'doubts',
            'confidence_notes', 'note']
    with open(HERE / 'entities.csv', 'w', newline='', encoding='utf-8') as f:
        w = csv.DictWriter(f, fieldnames=cols, lineterminator='\n')
        w.writeheader()
        w.writerows(entities)

    # routes-coverage.csv: per module, how many /api write routes the new front end calls (verb + path equal in ui-api-calls.csv) and how many nobody calls
    cov = collections.OrderedDict()
    for r in routes:
        if r['module'].startswith('web:'):
            continue
        c = cov.setdefault(r['module'], {'module': r['module'], 'write_routes': 0, 'with_front_end_caller': 0, 'without': 0})
        verbs = [v for v in r['method'].split('|') if v in ('POST', 'PUT', 'PATCH', 'DELETE')]
        reached = any(callers.get((v, norm_uri(r['uri']))) for v in verbs)
        c['write_routes'] += 1
        c['with_front_end_caller' if reached else 'without'] += 1
    with open(HERE / 'routes-coverage.csv', 'w', newline='', encoding='utf-8') as f:
        w = csv.DictWriter(f, fieldnames=['module', 'write_routes', 'with_front_end_caller', 'without'], lineterminator='\n')
        w.writeheader()
        tot = {'module': 'TOTAL (api/*)', 'write_routes': 0, 'with_front_end_caller': 0, 'without': 0}
        for c in sorted(cov.values(), key=lambda x: (-x['write_routes'], x['module'])):
            w.writerow(c)
            for k in ('write_routes', 'with_front_end_caller', 'without'):
                tot[k] += c[k]
        w.writerow(tot)

    render_checklist(entities, 'api (new front end)', HERE / 'CHECKLIST.md', 'Checklist of entities and surfaces, new front end (routes under /api)')
    render_checklist(entities, 'legacy web route (Blade)', HERE / 'CHECKLIST-legacy.md', 'Checklist of entities and surfaces, legacy Blade routes (not under /api)',
                     'The screens of the old Blade application (resources/views) are NOT scanned and the new front end does not call these routes through apiClient, so `none found` in this file means `not measured`, not `absent`.')

    api = [e for e in entities if e['surface'].startswith('api')]
    leg = [e for e in entities if e['surface'].startswith('legacy')]
    print('entities                       :', len(entities), '(api %d, legacy web %d)' % (len(api), len(leg)))
    print('  known (allowlisted)          :', sum(1 for e in entities if e['confidence'].startswith('known')))
    print('  candidates, api              :', sum(1 for e in api if e['confidence'].startswith('candidate')), '| with no table resolved:', sum(1 for e in api if not e['record_table']))
    print('  table NOT FOUND on dev       :', sum(1 for e in entities if e['table_exists_on_dev'] == 'NOT FOUND on dev'))
    print('  api entities with a menu row :', sum(1 for e in api if e['sub_module'] != 'no menu row'), 'of', len(api))
    print('  custom fields today = yes    :', sum(1 for e in entities if e['custom_fields_today'].startswith('yes')))
    print('  has import / has export      :', sum(1 for e in api if e['has_import'] != 'no'), '/', sum(1 for e in api if e['has_export'] != 'no'), '(api entities)')
    print('api write routes the front end calls:', tot['with_front_end_caller'], 'of', tot['write_routes'], '(routes-coverage.csv)')
    print('wrote entities.csv, routes-coverage.csv, CHECKLIST.md, CHECKLIST-legacy.md in', HERE)


def render_checklist(entities, surface, path, title, extra=''):
    rows = [e for e in entities if e['surface'] == surface]
    out = ['# ' + title, '',
           'Generated by `census_entities.py` from the other census files; do not edit by hand, change `entity-overrides.csv` or the code and re-run. Every row is a status line: the main session only changes the **Status** column (`not started` -> ...). ',
           '`known` = one of the 15 allowlisted record tables; everything else is `candidate (to confirm)`. "Seen today" is evidence the census found, not a verdict: `none found` means the census could not see one (see README, blind spots).',
           '', ((extra + ' ') if extra else '') + '%d entities, %d surface lines.' % (len(rows), len(rows) * 7), '']
    cur_mod = cur_sub = None
    for e in rows:
        if e['module'] != cur_mod:
            cur_mod, cur_sub = e['module'], None
            out += ['## ' + e['module'], '']
        if e['sub_module'] != cur_sub:
            cur_sub = e['sub_module']
            out += ['### ' + e['sub_module'], '']
        tag = e['confidence']
        out.append('**%s** (`%s`) - %s - table `%s`, id `%s`, organisation `%s`' % (e['label'], e['entity_key'], tag, e['record_table'] or 'unresolved', e['id_column'] or '-', e['organisation_column'] or '-'))
        out += ['', '| Surface | Seen today | Status |', '|---|---|---|']
        form = ('create: ' + e['create_screen'] if e['create_screen'] else '') + (' / ' if e['create_screen'] and e['edit_screen'] else '') + ('edit: ' + e['edit_screen'] if e['edit_screen'] else '')
        det = (' / detail: ' + e['detail_screen']) if e['detail_screen'] else ''
        out.append('| form | %s | not started |' % ((form + det) or 'none found'))
        out.append('| table | %s | not started |' % (e['list_screen'] or 'none found'))
        out.append('| filter | %s | not started |' % (e['filter_files'] or 'none found'))
        out.append('| search | %s | not started |' % (e['search_files'] or 'none found'))
        out.append('| import | %s | not started |' % ((e['has_import'] + ': ' + e['import_evidence']) if e['has_import'] != 'no' else 'none found'))
        out.append('| export | %s | not started |' % ((e['has_export'] + ': ' + e['export_evidence']) if e['has_export'] != 'no' else 'none found'))
        out.append('| report | %s | not started |' % (e['report_evidence'] or 'not in app/Domain/Reports'))
        out.append('')
    (path).write_text('\n'.join(out).replace('|  |', '| |') + '\n', encoding='utf-8')


if __name__ == '__main__':
    main()
