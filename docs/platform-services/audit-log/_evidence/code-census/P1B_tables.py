# P1B: list audit-ish tables found in database/migrations (read only; no database).
import re, os, sys, json
root = r'C:\Users\MILAN\Downloads\hp_erp\database\migrations'
pat_name = re.compile(r'audit|activity|event|history|log|trail|feed|journey|ledger', re.I)
excl = {'jobs','failed_jobs','sessions','cache','cache_locks','migrations','personal_access_tokens','job_batches','password_reset_tokens','password_resets'}
create_re = re.compile(r"Schema::create\(\s*['\"]([^'\"]+)['\"]")
raw_re = re.compile(r"CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`'\"]?([A-Za-z0-9_]+)[`'\"]?", re.I)
found = {}
for fn in sorted(os.listdir(root)):
    if not fn.endswith('.php'): continue
    p = os.path.join(root, fn)
    try:
        txt = open(p, encoding='utf-8', errors='replace').read()
    except Exception as e:
        continue
    for m in create_re.finditer(txt):
        t = m.group(1)
        line = txt.count('\n', 0, m.start()) + 1
        found.setdefault(t, []).append((fn, line, 'Schema::create'))
    for m in raw_re.finditer(txt):
        t = m.group(1)
        line = txt.count('\n', 0, m.start()) + 1
        found.setdefault(t, []).append((fn, line, 'raw CREATE TABLE'))
sel = {t:v for t,v in found.items() if pat_name.search(t) and t not in excl}
for t in sorted(sel):
    print(t, '|', '; '.join(f"{f}:{l} ({k})" for f,l,k in sel[t]))
print('TOTAL tables created in migrations:', len(found), ' audit-ish:', len(sel), file=sys.stderr)
