"""P1B_logscan.py - READ-ONLY scan of storage/logs/laravel.log for failed audit/event writes.
No database. Prints counts and message TEMPLATES only (digits and quoted values are masked), never raw lines.
Usage: python -I P1B_logscan.py > P1B_logscan_out.txt
"""
import os, re, sys, collections, json, time

LOG = r'C:\Users\MILAN\Downloads\hp_erp\storage\logs\laravel.log'
size = os.path.getsize(LOG)          # freeze the snapshot: read only up to this many bytes
t0 = time.time()

head_re = re.compile(r'^\[(\d{4}-\d\d-\d\d) (\d\d:\d\d:\d\d)\] (\w+)\.(\w+): (.*)$')
# what counts as an audit / event write problem (matched against the header line only)
KEY = re.compile(
    r'EventRecorder|uq_event_idem|uq_event_uuid|g2g_event|g2g_audit_log|g2g_event_delivery|audit_event_failed|audit event not recorded|automation\.audit_failed|'
    r'Event projection failed|supersession not recorded|event type is not registered|AuditLogProjector|events:project|events:react|Duplicate entry|Data too long|'
    r'competency_activity_log|performance_activity_log|onboarding_activity_log|Reactor|reactor failed|projector', re.I)

def norm(s: str) -> str:
    s = re.sub(r"'[^']*'", "'?'", s)
    s = re.sub(r'"(?:[^"\\]|\\.)*"', '"?"', s) if False else s
    s = re.sub(r'\d+', 'N', s)
    return s[:170]

def conn_of(rest: str) -> str:
    m = re.search(r'\(Connection: (\w+)', rest)
    if not m:
        return 'no-connection-tag'
    c = m.group(1)
    if c == 'sqlite':
        return 'sqlite-memory(test run)'
    if c == 'mysql':
        return 'mysql(dev)'
    return c + '(remote)'

def template(rest: str) -> str:
    """message part + the first 'error' value if the JSON context has one; digits and quoted values masked."""
    m = re.split(r' \{"| \[\{|\s\[object\]', rest, maxsplit=1)
    msg = m[0]
    err = ''
    mm = re.search(r'"(?:error|message|exception)":"((?:[^"\\]|\\.){0,160})', rest)
    if mm:
        err = ' | error: ' + mm.group(1)
    full = msg + err
    # keep the NAME of the unique key / the column that refused the data (they are schema names, not personal data), mask every quoted value
    keys = re.findall(r"for key '([A-Za-z0-9_.]+)'", rest)
    cols = re.findall(r"Data too long for column '([A-Za-z0-9_]+)'", rest)
    t = norm(full)
    if keys:
        t += ' [key=' + keys[0] + ']'
    if cols:
        t += ' [column=' + cols[0] + ']'
    if '@' in t:
        t = re.sub(r'\S+@\S+', '<email>', t)
    return t

total_lines = 0
headers = 0
by_level = collections.Counter()
first_ts = last_ts = None
per_day_all = collections.Counter()          # headers per day
per_day_task_audit_info = collections.Counter()   # the task.audit INFO line that TaskAuditService writes on every change
per_day_key = collections.defaultdict(collections.Counter)      # day -> template -> n  (KEY matches, level != INFO or message not task.audit)
tmpl_total = collections.Counter()
tmpl_levels = collections.defaultdict(collections.Counter)
tmpl_first = {}
tmpl_last = {}
read = 0
with open(LOG, 'rb') as fh:
    for raw in fh:
        read += len(raw)
        if read > size:
            break
        total_lines += 1
        try:
            line = raw.decode('utf-8', 'replace').rstrip('\r\n')
        except Exception:
            continue
        m = head_re.match(line)
        if not m:
            continue
        headers += 1
        day, tm, env, level, rest = m.groups()
        by_level[level] += 1
        per_day_all[day] += 1
        ts = day + ' ' + tm
        if first_ts is None: first_ts = ts
        last_ts = ts
        if level == 'INFO' and rest.startswith('task.audit'):
            per_day_task_audit_info[day] += 1
            continue
        if KEY.search(rest):
            t = level + ' | ' + conn_of(rest) + ' | ' + template(rest)
            per_day_key[day][t] += 1
            tmpl_total[t] += 1
            tmpl_levels[t][level] += 1
            tmpl_first.setdefault(t, ts)
            tmpl_last[t] = ts

print('LOG FILE', 'laravel.log', 'bytes read', min(read, size), 'of', size, 'seconds', round(time.time() - t0, 1))
print('lines', total_lines, 'entries(headers)', headers)
print('first entry', first_ts, ' last entry', last_ts)
print('entries by level', dict(by_level))
print()
print('ENTRIES PER DAY (all levels):')
for d in sorted(per_day_all):
    print('  ', d, per_day_all[d], ' of which task.audit INFO:', per_day_task_audit_info.get(d, 0))
print()
print('KEYWORD MATCHES (not task.audit INFO): distinct templates', len(tmpl_total), 'total entries', sum(tmpl_total.values()))
for t, n in tmpl_total.most_common(80):
    print(f'  {n:7d}  {tmpl_first[t]} .. {tmpl_last[t]}  {t}')
print()
print('KEYWORD MATCHES PER DAY (entries), split by where the failing statement ran:')
conn_total = collections.Counter()
for d in sorted(per_day_key):
    byc = collections.Counter()
    for t, n in per_day_key[d].items():
        c = t.split(' | ')[1]
        byc[c] += n
        conn_total[c] += n
    print('  ', d, sum(per_day_key[d].values()), dict(byc))
print()
print('TOTAL BY CONNECTION CLASS:', dict(conn_total))
print()
print('DEV (mysql) AND REMOTE (live/db3) TEMPLATES ONLY, with day counts:')
for t, n in tmpl_total.most_common():
    c = t.split(' | ')[1]
    if c.startswith('sqlite'):
        continue
    days = collections.Counter()
    for d, ctr in per_day_key.items():
        if t in ctr:
            days[d] = ctr[t]
    print(f'  {n:6d}  {t[:230]}')
    print('          days:', dict(sorted(days.items())))
json.dump({'per_day_key': {d: dict(c) for d, c in per_day_key.items()}, 'per_day_all': dict(per_day_all), 'per_day_task_audit_info': dict(per_day_task_audit_info),
           'by_level': dict(by_level), 'first': first_ts, 'last': last_ts, 'bytes': size}, open(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'P1B_logscan_summary.json'), 'w'))
