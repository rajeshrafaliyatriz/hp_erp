"""ss_t1_mutation_proof.py - proof that the T1 harness catches a changed payroll-read value, WITHOUT touching production code or any database row.

It works on COPIES of the frozen files (scratch dir), flips one value in each copy, and runs the real harness against the copy:
  M1  a roster copy with ONE user's saturday_in_date flipped      -> check 1 (manifest sha256) fails AND check 3 (live db3 vs the copy) names the user and the column
  M2  an attendance copy with ONE punch time flipped              -> same, naming the attendance row
  M3  a recompute copy with sat_late_count 1 -> 0 on the two rows -> `--diff` names exactly those two rows and the column (offline, no database)
      that a production mutation of PayrollController::getSaturdayLateCount (compare with saturday_OUT_date instead of saturday_in_date) would change
  M4  the SAME M3 flip but in a column payroll does not read (a roster column that is not saturday_in_date/status/department_id) -> check 3 stays green by design
  E1  the equivalent-mutant trap: flipping getSaturdayLateCount to monday_in_date changes NOTHING on this data (user 6 has Monday 09:00 = Saturday 09:00): shown from the frozen files.

Run: python ss_t1_mutation_proof.py > T1-mutation-proof.txt     (needs the harness and .env; reads db3 read-only for M1, M2, M4)
"""
import csv
import os
import shutil
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
STAGE0 = os.path.join(os.path.dirname(HERE), 'stage0')
PHP = r'C:\xampp\php\php.exe'
SCRATCH = r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\18313b05-1cb8-41a3-9216-a538fe425692\scratchpad\t1mut'


def fresh(name):
    d = os.path.join(SCRATCH, name)
    shutil.rmtree(d, ignore_errors=True)
    shutil.copytree(STAGE0, d)
    return d


def edit_cell(path, key_col, key_val, col, new):
    """Rewrites ONE cell of a CSV, leaving every other byte as it was (line-level edit)."""
    with open(path, encoding='utf-8', newline='') as f:
        raw = f.read()
    lines = raw.split('\n')
    header = next(csv.reader([lines[0]]))
    ki, ci = header.index(key_col), header.index(col)
    for n in range(1, len(lines)):
        if not lines[n]:
            continue
        cells = next(csv.reader([lines[n]]))
        if cells[ki] == key_val:
            old = cells[ci]
            cells[ci] = new
            import io
            buf = io.StringIO()
            csv.writer(buf, lineterminator='').writerow(cells)
            lines[n] = buf.getvalue()
            with open(path, 'w', encoding='utf-8', newline='') as f:
                f.write('\n'.join(lines))
            return old
    raise SystemExit('row not found: %s=%s' % (key_col, key_val))


def run(args):
    p = subprocess.run([PHP, os.path.join(HERE, 'ss_t1_parity.php')] + args, capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=900)
    return (p.stdout + p.stderr).rstrip(), p.returncode


def show(title, args, grep=None):
    print('\n' + '=' * 100 + '\n' + title + '\n$ php ss_t1_parity.php ' + ' '.join(a.replace(SCRATCH, '<scratch>') for a in args) + '\n' + '-' * 100)
    out, code = run(args)
    for line in out.splitlines():
        if grep is None or any(g in line for g in grep):
            print(line.replace(SCRATCH, '<scratch>'))
    print('exit code: %d' % code)
    return code


if __name__ == '__main__':
    results = {}

    d = fresh('m1')
    old = edit_cell(os.path.join(d, 'B-inputs-roster-db3.csv'), 'id', '6', 'saturday_in_date', '09:45:00')
    print('M1: in a COPY of B-inputs-roster-db3.csv, user 6 (tenant 3) saturday_in_date %s -> 09:45:00' % old)
    results['M1'] = show('M1  flipped saturday_in_date in the frozen roster copy', ['db3', '--skip-recompute', '--frozen-dir=' + d, '--out-dir=' + os.path.join(SCRATCH, 'out')],
                         grep=['[FAIL]', 'roster', 'changed id', 'frozen-window', 'RESULT', 'frozen files'])

    d = fresh('m2')
    old = edit_cell(os.path.join(d, 'B-inputs-attendance-db3.csv'), 'id', '242', 'punchin_time', '2025-12-13 08:55:44')
    print('\nM2: in a COPY of B-inputs-attendance-db3.csv, attendance row 242 punchin_time %s -> 2025-12-13 08:55:44' % old)
    results['M2'] = show('M2  flipped one punch-in time in the frozen attendance copy', ['db3', '--skip-recompute', '--frozen-dir=' + d, '--out-dir=' + os.path.join(SCRATCH, 'out')],
                         grep=['[FAIL]', 'attendance', 'changed id', 'frozen-window', 'RESULT', 'frozen files'])

    d = fresh('m3')
    path = os.path.join(d, 'B-recompute-db3.csv')
    with open(path, encoding='utf-8', newline='') as f:
        lines = f.read().split('\n')
    header = lines[0].split(',')
    idx = header.index('sat_late_count')
    flipped = []
    for n in range(1, len(lines)):
        c = lines[n].split(',')
        if len(c) > idx and c[1] == '3' and c[3] == '6' and c[idx] == '1':
            c[idx] = '0'
            lines[n] = ','.join(c)
            flipped.append(c[2])
    with open(path, 'w', encoding='utf-8', newline='') as f:
        f.write('\n'.join(lines))
    print('\nM3: in a COPY of B-recompute-db3.csv, sat_late_count 1 -> 0 for tenant 3 user 6 in months %s (what compare-with-saturday_out_date would produce: 09:30:44 and 12:03:32 are both before 13:01)' % flipped)
    actual = os.path.join(STAGE0, 'B-recompute-db3.csv')
    results['M3'] = show('M3  the recompute differs in sat_late_count on exactly the two rows (expected = the frozen baseline, actual = what the mutated payroll would write)', ['--diff', actual, path])

    d = fresh('m4')
    old = edit_cell(os.path.join(d, 'B-inputs-roster-db3.csv'), 'id', '6', 'monday_out_date', '17:30:00')
    print('\nM4: in a COPY of B-inputs-roster-db3.csv, user 6 monday_out_date %s -> 17:30:00 (a column payroll does NOT read)' % old)
    results['M4'] = show('M4  a column payroll does not read: check 1 still catches the file edit, check 3 ignores it by design', ['db3', '--skip-recompute', '--frozen-dir=' + d, '--out-dir=' + os.path.join(SCRATCH, 'out')],
                         grep=['[FAIL]', 'roster', 'changed id', 'frozen-window', 'RESULT', 'frozen files'])

    print('\n' + '=' * 100 + '\nE1  the equivalent-mutant trap')
    roster = {r['id']: r for r in csv.DictReader(open(os.path.join(STAGE0, 'B-inputs-roster-db3.csv'), encoding='utf-8'))}
    u = roster['6']
    print('user 6 (tenant 3): monday_in_date=%s saturday_in_date=%s saturday_out_date=%s' % (u['monday_in_date'], u['saturday_in_date'], u['saturday_out_date']))
    print('=> flipping getSaturdayLateCount to monday_in_date would change NOTHING here (09:00:00 = 09:00:00): an EQUIVALENT mutant, useless as a proof.')
    print('=> flipping it to saturday_out_date (13:01:00) changes exactly the two rows of M3. The proof uses that one.')

    print('\n' + '=' * 100)
    print('summary (each mutation must make the harness exit 1; M4 is stopped by check 1 only, check 3 correctly ignores a column payroll does not read): ' + ', '.join('%s %s' % (k, 'CAUGHT' if v == 1 else ('NOT CAUGHT (exit %d)' % v)) for k, v in results.items()))
    sys.exit(0 if all(v == 1 for v in results.values()) else 1)
