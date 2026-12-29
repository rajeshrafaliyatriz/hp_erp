"""Read the evidence files of an apply loop and print, per migration: the apply line, and for each table the row count BEFORE and AFTER and whether the CREATE TABLE text changed (columns / keys).
usage: python verify_evidence.py <evidence-dir>"""
import os
import re
import sys

d = sys.argv[1]
for name in sorted(os.listdir(d)):
    if not name.endswith('.txt'):
        continue
    text = open(os.path.join(d, name), encoding='utf-8', errors='replace').read()
    apply_line = re.search(r'--- APPLY: exit (\d+) in ([\d.]+) s\s*\n(.*)', text)
    mig_row = re.search(r'--- migrations table: (.*)', text)
    sections = re.split(r'^--- (BEFORE|AFTER): (\S+)\s*$', text, flags=re.M)
    before, after = {}, {}
    # sections = [pre, kind, table, body, kind, table, body, ...]
    for i in range(1, len(sections) - 2, 3):
        kind, table, body = sections[i], sections[i + 1], sections[i + 2]
        rows = re.search(r'^rows: (\d+)', body, flags=re.M)
        ddl = re.sub(r'\s+', ' ', body.split('rows:')[0]).strip()
        (before if kind == 'BEFORE' else after)[table] = (int(rows.group(1)) if rows else None, ddl, body.strip().startswith('(no table)'))
    parts = []
    for t in sorted(set(before) | set(after)):
        b, a = before.get(t), after.get(t)
        if b is None or a is None:
            parts.append(t + ': ?')
            continue
        if b[2] and not a[2]:
            parts.append('%s: CREATED (%s rows)' % (t, a[0]))
        else:
            parts.append('%s: rows %s -> %s, structure %s' % (t, b[0], a[0], 'CHANGED' if b[1] != a[1] else 'same'))
    print(name[:-4])
    print('    apply:', ('exit %s in %s s: %s' % (apply_line.group(1), apply_line.group(2), apply_line.group(3).strip()[:70])) if apply_line else 'NO APPLY LINE', '|', mig_row.group(1) if mig_row else 'NO migrations row')
    for p in parts:
        print('    ' + p)
