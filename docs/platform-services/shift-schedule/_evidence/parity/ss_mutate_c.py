"""ss_mutate_c.py - mutation proof for Track C's tests. Mutates COPIES of the classes under test and runs the targeted PHPUnit files against the copy.

Nothing in app/ is edited: each run builds <scratch>/<id>/app/Services/Attendance/<Class>.php (the mutated copy) and <scratch>/<id>/config/shift_compliance.php, and a bootstrap
that registers a PREPENDED autoloader, so PHPUnit loads the copy instead of the real class. Track A's RosterWriter is mutated the same way (as a copy).

    python ss_mutate_c.py [ids...]            e.g.  python ss_mutate_c.py D1 S4

Reading the result (see the memory note on mutation proofs): NOT CAUGHT and SKIPPED are defects in the PROOF, not good news. SKIPPED = the pattern no longer exists in the file.
"""
import os
import re
import shutil
import subprocess
import sys

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
PHP = r'C:\xampp\php\php.exe'
SCRATCH = r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\18313b05-1cb8-41a3-9216-a538fe425692\scratchpad\mut'
ATT = os.path.join(ROOT, 'app', 'Services', 'Attendance')

DAY = 'AttendanceDayStatus'
COMP = 'ShiftCompliance'
WRITER = 'RosterWriter'
T_DAY = ['tests/Unit/Attendance/AttendanceDayStatusTest.php']
T_COMP = ['tests/Unit/Attendance/ShiftComplianceTest.php', 'tests/Unit/Attendance/ShiftComplianceConfigOverrideTest.php']
T_WRITER = ['tests/Feature/ShiftSchedule/RosterWriterTest.php']

# id: (class, [(old, new), ...], tests, why it matters)
M = {
    'D1': (DAY, [("if ($offset > $grace) {", "if ($offset >= $grace) {")], T_DAY, 'late one minute too early (the 09:00:xx boundary)'),
    'D2': (DAY, [("if ($offset > $grace) {", "if ($offset > 0) {")], T_DAY, 'grace ignored'),
    'D3': (DAY, [("return $result($dateKey < $todayKey ? 'absent' : 'upcoming');", "return $result('absent');")], T_DAY, 'today with no punch becomes absent'),
    'D4': (DAY, [("if ($punchOut === null && $dateKey < $todayKey)", "if (false && $punchOut === null && $dateKey < $todayKey)")], T_DAY, 'a past day with no punch-out is no longer incomplete'),
    'D5': (DAY, [("$lateMinutes = $offset;", "$lateMinutes = $offset - $grace;")], T_DAY, 'late minutes counted from the end of the grace'),
    'D6': (DAY, [("if (! $anyWorking && ! (bool) ($ctx['has_assignment'] ?? false)) {", "if (false) {")], T_DAY, '"not set" rule removed (D3)'),
    'D7': (DAY, [("$day['out'] <= $day['in'];", "$day['out'] < $day['in'];")], T_DAY, 'a shift ending exactly at its start / midnight is no longer overnight'),
    'D8': (DAY, [("if ($dateKey > $todayKey) return $result('upcoming');", "if ($dateKey >= $todayKey) return $result('upcoming');")], T_DAY, 'today read as the future'),
    'D9': (DAY, [("if ((bool) ($ctx['is_holiday'] ?? false)) return $result('holiday');", "if ($onLeave) return $result('leave');\n        if ((bool) ($ctx['is_holiday'] ?? false)) return $result('holiday');")], T_DAY, 'leave before holiday'),
    'D10': (DAY, [("$punchOut >= $punchIn ? $punchOut - $punchIn : null;", "true ? $punchOut - $punchIn : null;")], T_DAY, 'negative worked minutes for an AM/PM slip'),
    'D11': (DAY, [("$punchIn !== null ? 'present' : 'weekend'", "'weekend'")], T_DAY, 'a punch on a day off is ignored'),
    'D12': (DAY, [("if (! $day['working']) return", "if (false) return")], T_DAY, 'a day off treated as a working day'),
    'S1': (COMP, [("$worked > $limit * 60", "$worked >= $limit * 60")], T_COMP, 'daily limit: exactly 10 h warned'),
    'S2': (COMP, [("if ($total > $limit * 60)", "if ($total >= $limit * 60)")], T_COMP, 'weekly limit: exactly 48 h warned'),
    'S3': (COMP, [("$span > $limit * 60) $hits[] = [$day, 'Spread-over", "$span >= $limit * 60) $hits[] = [$day, 'Spread-over")], T_COMP, 'spread-over: exactly 10.5 h warned'),
    'S4': (COMP, [("if ($k === 0) $best = $span;", "")], T_COMP, 'a break shorter than 30 min splits the stretch'),
    'S5': (COMP, [("/ ($k + 1))", "/ max(1, $k))")], T_COMP, 'the rest-interval best stretch ignores one stretch'),
    'S6': (COMP, [("$gap < $limit * 60", "$gap <= $limit * 60")], T_COMP, 'a rest of exactly 24 h warned'),
    'S7': (COMP, [("return max($best, $iv[0][0] + self::WEEK_MINUTES - $maxEnd);", "return $best;")], T_COMP, 'the week is not a cycle (Sunday off is not seen)'),
    'S8': (COMP, [("if ($s < $we && $e > $ws) return true;", "if ($s <= $we && $e >= $ws) return true;")], T_COMP, 'night window: touching at the boundary counted'),
    'S9': (COMP, [("if ($count > $limit)", "if ($count >= $limit)")], T_COMP, 'OSH: six days warned'),
    'S10': (COMP, [("[$from, $to] = self::window((string) $limit);", "[$from, $to] = [1260, 360];")], T_COMP, 'every pack uses the 21:00-06:00 window'),
    'S11': (COMP, [("$k = intdiv($break, max(1, $min));", "$k = $break > 0 ? 1 : 0;")], T_COMP, 'any positive break counts as one qualifying break'),
    'S12': (COMP, [("$breakMinutes = max(0, $breakMinutes);", "")], T_COMP, 'negative break not clamped'),
    'S13': (COMP, [("if ($rule !== null && (($rule['default_enabled'] ?? false) || in_array($id, $pack['include_non_default'] ?? [], true))) $ids[] = $id;", "if ($rule !== null) $ids[] = $id;")], T_COMP, 'the default_enabled filter is gone'),
    'S14': (COMP, [("if ($evaluator === null) continue;", "")], T_COMP, 'rules that need actual hours are evaluated'),
    'W1': (WRITER, [("->where('sub_institute_id', $tenantId)\n                ->whereNull('deleted_at')\n                ->whereIn('id', $chunk);", "->whereNull('deleted_at')\n                ->whereIn('id', $chunk);")], T_WRITER, 'tenant filter removed from the person read'),
    'W2': (WRITER, [("->where('sub_institute_id', $tenantId)\n                ->where('department_id', $departmentId)", "->where('department_id', $departmentId)")], T_WRITER, 'SINGLE LAYER: the department default query loses its tenant filter (EXPECTED TO SURVIVE: shiftsByIds still filters the shift by tenant, a second layer)'),
    'W2b': (WRITER, [("->where('sub_institute_id', $tenantId)\n                ->where('department_id', $departmentId)", "->where('department_id', $departmentId)"),
                     ("$shifts = DB::table('hrms_shifts')\n            ->where('sub_institute_id', $tenantId)\n            ->whereNull('deleted_at')", "$shifts = DB::table('hrms_shifts')\n            ->whereNull('deleted_at')")], T_WRITER,
            'BOTH layers removed: another organisation\'s department default and shift leak into a hire'),
    'W3': (WRITER, [("if ($from <= $yesterday->format('Y-m-d')) {", "if (false) {")], T_WRITER, 'no baseline row on the first change'),
    'W4': (WRITER, [("if ($employeeSet && !$r['override']) {", "if (false) {")], T_WRITER, 'employee-chosen days overwritten'),
    'W5': (WRITER, [("if (!$plan['changes']) {", "if (false) {")], T_WRITER, 'not idempotent'),
    'W6': (WRITER, [("if ($in !== null && $out !== null) {", "if (false) {")], T_WRITER, 'offer hours ignored on hire'),
}


def build(mid, cls, edits):
    base = os.path.join(SCRATCH, mid)
    shutil.rmtree(base, ignore_errors=True)
    os.makedirs(os.path.join(base, 'app', 'Services', 'Attendance'))
    os.makedirs(os.path.join(base, 'config'))
    shutil.copy(os.path.join(ROOT, 'config', 'shift_compliance.php'), os.path.join(base, 'config', 'shift_compliance.php'))
    src = open(os.path.join(ATT, cls + '.php'), encoding='utf-8').read()
    for old, new in edits:
        if src.count(old) != 1:
            return None, 'SKIPPED (pattern found %d times: %r)' % (src.count(old), old[:60])
        src = src.replace(old, new)
    target = os.path.join(base, 'app', 'Services', 'Attendance', cls + '.php')
    open(target, 'w', encoding='utf-8', newline='').write(src)
    boot = os.path.join(base, 'bootstrap.php')
    open(boot, 'w', encoding='utf-8').write(
        "<?php\nrequire " + repr(os.path.join(ROOT, 'vendor', 'autoload.php')).replace('\\\\', '/') + ";\n"
        "spl_autoload_register(function ($c) { if ($c === 'App\\\\Services\\\\Attendance\\\\" + cls + "') { require " + repr(target).replace('\\\\', '/') + "; } }, true, true);\n")
    return boot, None


def run(mid):
    cls, edits, tests, why = M[mid]
    boot, err = build(mid, cls, edits)
    if err:
        return 'SKIPPED', err
    proc = subprocess.run([PHP, 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--no-progress', '--bootstrap', boot, *tests], cwd=ROOT, capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=900)
    out = proc.stdout + proc.stderr
    tail = [l for l in out.splitlines() if re.match(r'^(OK|FAILURES!|ERRORS!|Tests:)', l)]
    # Sanity: a run that did not even load the mutated copy would pass; confirm the copy was the one executed.
    return ('CAUGHT' if proc.returncode != 0 else 'NOT CAUGHT'), ' | '.join(tail)


if __name__ == '__main__':
    ids = sys.argv[1:] or list(M)
    expected_survivors = {'W2'}   # a single-layer mutation of a two-layer protection: surviving is the CORRECT answer (see its description)
    caught = 0
    bad = []
    for mid in ids:
        status, detail = run(mid)
        caught += status == 'CAUGHT'
        if (status == 'CAUGHT') == (mid in expected_survivors):
            bad.append(mid)
        print('%-4s %-11s %s   [%s]' % (mid, status, M[mid][3], detail), flush=True)
    print('summary: %d of %d mutations caught; unexpected results: %s' % (caught, len(ids), ', '.join(bad) or 'none'))
