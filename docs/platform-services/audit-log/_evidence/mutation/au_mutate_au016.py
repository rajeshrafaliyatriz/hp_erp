"""
MUTATION CHECK of the AU-016 gates against the REAL stack (the oracle needs the sentinel organisations seeded: au_seed.php first, au_cleanup.php after).
For each gate: remove it, run au_oracle.php, expect at least one FAIL, restore the file byte for byte, and run the oracle once more to see it pass again.
"""
import os
import subprocess

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
os.chdir(ROOT)
SESSION = r'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/c7689b02-6bcc-4fb8-9952-8a1e780073e0/scratchpad/au_session.json'
ORACLE = 'Docs/platform-services/audit-log/_evidence/oracle/au_oracle.php'

MUTATIONS = [
    ('G1 talent audit-logs reader open again', 'app/Http/Controllers/Api/Talent/AdminWorkflowController.php',
     "$query = Visibility::scope(DB::table('g2g_event as e'), $viewer, 'central')",
     "$query = DB::table('g2g_event as e')->where('e.sub_institute_id', $sid)"),
    ('G2 performance feed open again', 'app/Http/Controllers/Api/Performance/PerformanceActivityController.php',
     "        $this->narrowFeedToCaller($query, $context, $tenant);\n\n        if ($reviewId",
     "        if ($reviewId"),
    ('G3 performance filter lists open again', 'app/Http/Controllers/Api/Performance/PerformanceActivityController.php',
     "        $this->narrowFeedToCaller($actorQuery, $context, $tenant);\n", ""),
]


def oracle():
    p = subprocess.run(['php', ORACLE, SESSION], capture_output=True, text=True, timeout=200)
    out = p.stdout + p.stderr
    return p.returncode, [line for line in out.splitlines() if line.startswith('FAIL')]


ok = True
for name, path, old, new in MUTATIONS:
    full = os.path.join(ROOT, path)
    original = open(full, 'rb').read()
    text = original.decode('utf-8')
    crlf = '\r\n' in text
    o = old.replace('\n', '\r\n') if crlf else old
    n = new.replace('\n', '\r\n') if crlf else new
    if text.count(o) != 1:
        print(name, '-> NOT APPLIED (pattern found %d times)' % text.count(o))
        ok = False
        continue
    try:
        open(full, 'wb').write(text.replace(o, n).encode('utf-8'))
        code, fails = oracle()
    finally:
        open(full, 'wb').write(original)
    assert open(full, 'rb').read() == original
    killed = code != 0 and len(fails) > 0
    ok = ok and killed
    print(name, '->', 'KILLED by:' if killed else 'SURVIVED', *[f[:110] for f in fails[:2]], sep='\n   ')

code, fails = oracle()
print('after restore, the oracle exit code:', code, '(0 = all pass)')
raise SystemExit(0 if ok and code == 0 else 1)
