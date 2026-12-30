import re
from datetime import datetime, timedelta

SP = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/e65b842f-457c-46c2-9109-b4697f71d604/scratchpad'

# 1. the pasted listing (server time, which the ledger will show to be India time)
files = {}
for line in open(SP + '/server_ls_2026-12-30.txt', encoding='utf-8').read().splitlines():
    m = re.match(r'^(\S+)\s+\d+\s+(\S+)\s+(\S+)\s+(\d+)\s+(\w{3})\s+(\d+)\s+(\d\d):(\d\d)\s+(schedule-[0-9a-f]{40}\.log)$', line)
    assert m, line
    mode, owner, group, size, mon, day, hh, mm, name = m.groups()
    files[name] = dict(mode=mode, owner=owner, group=group, size=int(size), at=datetime(2026, 12, int(day), int(hh), int(mm)))

# 2. the Linux file name of every scheduled entry
sched = {}
for line in open(SP + '/linux_file_map.tsv', encoding='utf-8').read().splitlines():
    name, expr, cmd = line.split('\t')
    sched[name] = (expr, cmd)

# 3. the ledger (live, read only): newest ok / newest failed per task, UTC
ledger = {}
for line in open(SP + '/live_clock_now_raw.txt', encoding='utf-8', errors='replace').read().splitlines():
    m = re.match(r'^\s{2}(\S+)\s+(\d+)\s+(\d+)\s+(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)?\s+(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)?\s*$', line)
    if m:
        task, ok90, f90, last_ok, last_failed = m.groups()
        ledger[task] = dict(ok90=int(ok90), f90=int(f90), last_ok=datetime.fromisoformat(last_ok) if last_ok else None, last_failed=datetime.fromisoformat(last_failed) if last_failed else None)

print('files in the listing:', len(files), '| scheduled entries here:', len(sched), '| tasks in the ledger table:', len(ledger))
print('owners:', sorted({(f['owner'], f['group'], f['mode']) for f in files.values()}))
unknown = [n for n in files if n not in sched]
print('files that match no scheduled entry of this application:', unknown)
missing = [(n, sched[n]) for n in sched if n not in files]
print('scheduled entries with NO output file on the server (never ran there, or held):', len(missing))
for n, (e, c) in missing:
    print('   ', e.ljust(14), c[:70])

recovery_ist = datetime(2026, 12, 30, 13, 7)  # first good tick 07:37 UTC
IST = timedelta(hours=5, minutes=30)
rows = []
for name, f in files.items():
    expr, cmd = sched.get(name, ('?', '?'))
    task = cmd.split()[0] if cmd and not cmd.startswith('callback') else cmd
    led = ledger.get(task)
    rows.append((f['at'], task, expr, f, led))
rows.sort(key=lambda r: r[0])
print()
print('%-17s %-40s %-14s %-17s %s' % ('file written', 'task', 'expression', 'ledger newest ok', 'verdict'))
agree = disagree = 0
for at, task, expr, f, led in rows:
    ok_ist = (led['last_ok'] + IST) if led and led['last_ok'] else None
    if ok_ist is None:
        verdict = 'no ok row in the last 3 days'
    else:
        diff = abs((ok_ist - at).total_seconds()) / 60
        # the file is written when the command ends; the ledger records the START; a task that failed after writing (or ran but was not ok) can differ, so only ok rows are compared
        if diff <= 2:
            verdict = 'agrees (within %d min)' % round(diff); agree += 1
        else:
            verdict = 'DIFFERS by %d min' % round(diff); disagree += 1
    print('%-17s %-40s %-14s %-17s %s' % (at.strftime('%d %b %H:%M'), task[:40], expr, ok_ist.strftime('%d %b %H:%M') if ok_ist else '-', verdict))
print()
print('agree', agree, 'differ', disagree)
after = [r for r in rows if r[0] >= recovery_ist]
before = [r for r in rows if r[0] < recovery_ist]
print('files written at or after the recovery (13:07 IST today):', len(after), '| older:', len(before))
print('OLDER files (a task that has not had a good run since):')
for at, task, expr, f, led in before:
    fail = led['last_failed'] + IST if led and led['last_failed'] else None
    print('   %-17s %-40s %-14s failed %s' % (at.strftime('%d %b %H:%M'), task[:40], expr, fail.strftime('%d %b %H:%M') if fail else '-'))
