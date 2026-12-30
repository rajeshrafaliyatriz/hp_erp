"""Independent oracle for App\\Services\\Attendance\\WorkingDays::classify (S2, 30 Dec 2026).

WHY THIS EXISTS. A test that re-implements the same reading as the code agrees by construction. This file is written from the SPECIFICATION below, in another language, with
another calendar (Python's datetime, Monday = 0), and it shares no code with the PHP. It writes seeded random cases AND the answers it computes, to
tests/Fixtures/working_days/oracle_cases.json; PHPUnit (tests/Unit/Attendance/WorkingDaysOracleTest.php) runs the same cases through the PHP class and compares every date.
Re-run it to regenerate (same seed, same file):  python -I Docs/week-2026-12-28/evidence-s2/tools/working_days_oracle.py [output.json]

SPECIFICATION (per person, per date D of the range):
  1. If the person is employed only inside a window and D is outside it            -> kind E (not employed), source X, weekly_off 0, no holiday.
  2. The person's own week on D is the LAST segment whose `from` is null or <= D. It has a source (assignment | live_columns) and a flag `recorded`.
  3. If that week has no working day AND it was not recorded:
        a department default week with a working day  -> use it, source D;
        else a fallback week with a working day       -> use it, source F;
        else                                          -> a gap: source X.
     A week with no working day that WAS recorded is kept as it is (every day off).
  4. weekly_off = (not a gap) and the week says the weekday is off.
  5. A holiday covers D when from <= D <= to and (departments is null, or the person's department is in the list). A full-day holiday beats a half-day one.
  6. kind = H if a holiday covers D, else N if a gap, else O if weekly_off, else W.
Characters used in the fixture: kinds W working, O weekly off, H holiday, N not set, E not employed; sources A assignment, L live columns, D department default,
F fallback (org default), X none; weekly_off 0/1; holiday f full, h half, - none.
"""
import datetime
import json
import os
import random
import sys

SEED = 30122026
CASES = 320
HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, '..', '..', '..', '..'))
DEFAULT_OUT = os.path.join(ROOT, 'tests', 'Fixtures', 'working_days', 'oracle_cases.json')


def d(text):
    return datetime.date.fromisoformat(text)


def iso(day):
    return day.isoformat()


def week_str(flags):
    return ''.join('1' if f else '0' for f in flags)


def flags(text):
    return [c == '1' for c in text]


def week_on(segments, day):
    chosen = None
    for seg in segments:  # segments are sorted by from; the first has from None
        if seg['from'] is None or d(seg['from']) <= day:
            chosen = seg
    return chosen


def covering_holiday(holidays, department_id, day):
    half = None
    for h in holidays:
        if not (d(h['from']) <= day <= d(h['to'])):
            continue
        if h['departments'] is not None and (department_id is None or department_id not in h['departments']):
            continue
        if h['day_type'] == 'full':
            return 'f'
        if half is None:
            half = 'h'
    return half


def answer(case):
    kinds, sources, offs, hols = [], [], [], []
    start, end = d(case['from']), d(case['to'])
    emp = case['employed']
    dept_week = flags(case['department_week']) if case['department_week'] else None
    fall_week = flags(case['fallback_week']) if case['fallback_week'] else None
    day = start
    while day <= end:
        if emp and ((emp['from'] and day < d(emp['from'])) or (emp['to'] and day > d(emp['to']))):
            kinds.append('E'); sources.append('X'); offs.append('0'); hols.append('-')
        else:
            seg = week_on(case['segments'], day)
            week = flags(seg['week'])
            source = 'A' if seg['source'] == 'assignment' else 'L'
            gap = False
            if not any(week) and not seg['recorded']:
                if dept_week and any(dept_week):
                    week, source = dept_week, 'D'
                elif fall_week and any(fall_week):
                    week, source = fall_week, 'F'
                else:
                    gap, source = True, 'X'
            off = (not gap) and (not week[day.weekday()])
            hol = covering_holiday(case['holidays'], case['department_id'], day)
            kind = 'H' if hol else ('N' if gap else ('O' if off else 'W'))
            kinds.append(kind); sources.append(source); offs.append('1' if off else '0'); hols.append(hol or '-')
        day += datetime.timedelta(days=1)
    counts = {k: kinds.count(k) for k in 'WOHNE'}
    return {'kinds': ''.join(kinds), 'sources': ''.join(sources), 'weekly_off': ''.join(offs), 'holiday': ''.join(hols), 'counts': counts}


def random_week(rng, recorded_all_off=False):
    r = rng.random()
    if r < 0.35:
        return [True] * 5 + [False] * 2                    # Monday to Friday
    if r < 0.65:
        return [True] * 6 + [False]                        # Monday to Saturday
    if r < 0.72:
        return [False] * 7                                 # nothing
    while True:
        w = [rng.random() < 0.6 for _ in range(7)]
        if any(w):
            return w


def make_range(rng, index):
    special = [
        ('2028-02-01', '2028-02-29'),                      # leap February
        ('2026-02-01', '2026-02-28'),                      # 28 days starting on a Sunday
        ('2026-08-01', '2026-08-31'),                      # five Saturdays and five Sundays
        ('2026-12-01', '2026-12-31'),
        ('2026-12-20', '2027-01-10'),                      # across the year end
        ('2027-03-31', '2027-03-31'),                      # a single day
        ('2026-12-14', '2026-12-14'),
    ]
    if index < len(special):
        return special[index]
    if rng.random() < 0.5:
        year, month = rng.choice([2026, 2027, 2028]), rng.randint(1, 12)
        first = datetime.date(year, month, 1)
        nxt = datetime.date(year + (month == 12), (month % 12) + 1, 1)
        return iso(first), iso(nxt - datetime.timedelta(days=1))
    start = datetime.date(2026, 1, 1) + datetime.timedelta(days=rng.randint(0, 900))
    return iso(start), iso(start + datetime.timedelta(days=rng.randint(0, 44)))


def make_case(rng, index):
    frm, to = make_range(rng, index)
    start, end = d(frm), d(to)
    span = (end - start).days + 1

    segments = [{'from': None, 'week': week_str(random_week(rng)), 'source': rng.choice(['assignment', 'live_columns']), 'recorded': rng.random() < 0.25}]
    for _ in range(rng.choice([0, 0, 1, 1, 2])):
        change = start + datetime.timedelta(days=rng.randint(0, max(span - 1, 0)))
        segments.append({'from': iso(change), 'week': week_str(random_week(rng)), 'source': rng.choice(['assignment', 'live_columns']), 'recorded': rng.random() < 0.25})
    segments.sort(key=lambda s: (s['from'] is not None, s['from'] or ''))

    holidays = []
    for _ in range(rng.choice([0, 0, 1, 2, 3, 4])):
        hs = start + datetime.timedelta(days=rng.randint(-6, span + 3))
        he = hs + datetime.timedelta(days=rng.choice([0, 0, 0, 1, 2, 4]))
        holidays.append({
            'from': iso(hs), 'to': iso(he),
            'departments': None if rng.random() < 0.6 else sorted(rng.sample(range(1, 10), rng.randint(1, 3))),
            'day_type': 'half' if rng.random() < 0.2 else 'full',
            'name': None if rng.random() < 0.2 else 'H%d' % rng.randint(1, 99),
        })

    r = rng.random()
    fallback = None if r < 0.3 else ('1111110' if r < 0.9 else week_str(random_week(rng)))
    department_week = None if rng.random() < 0.7 else week_str(random_week(rng))
    employed = None
    if rng.random() < 0.3:
        employed = {
            'from': iso(start + datetime.timedelta(days=rng.randint(-5, span // 2))) if rng.random() < 0.7 else None,
            'to': iso(start + datetime.timedelta(days=rng.randint(span // 2, span + 5))) if rng.random() < 0.6 else None,
        }

    case = {
        'id': index, 'from': frm, 'to': to,
        'department_id': None if rng.random() < 0.2 else rng.randint(1, 9),
        'segments': segments, 'holidays': holidays,
        'department_week': department_week, 'fallback_week': fallback, 'employed': employed,
    }
    case['expected'] = answer(case)
    return case


def main():
    out = sys.argv[1] if len(sys.argv) > 1 else DEFAULT_OUT
    rng = random.Random(SEED)
    cases = [make_case(rng, i) for i in range(CASES)]
    payload = {
        'generator': 'Docs/week-2026-12-28/evidence-s2/tools/working_days_oracle.py',
        'seed': SEED,
        'note': 'Independent oracle for WorkingDays::classify. Characters: kinds W O H N E; sources A L D F X; weekly_off 0/1; holiday f h -.',
        'cases': cases,
    }
    os.makedirs(os.path.dirname(out), exist_ok=True)
    with open(out, 'w', encoding='utf-8', newline='\n') as handle:
        json.dump(payload, handle, separators=(',', ':'), sort_keys=True)
        handle.write('\n')

    totals = {k: sum(c['expected']['counts'][k] for c in cases) for k in 'WOHNE'}
    print('cases', len(cases), 'days', sum(len(c['expected']['kinds']) for c in cases), 'by kind', totals)
    print('with a mid-range change', sum(1 for c in cases if len(c['segments']) > 1),
          '| with holidays', sum(1 for c in cases if c['holidays']),
          '| with employment window', sum(1 for c in cases if c['employed']),
          '| with department week', sum(1 for c in cases if c['department_week']),
          '| with fallback', sum(1 for c in cases if c['fallback_week']))
    print('wrote', out, os.path.getsize(out), 'bytes')


if __name__ == '__main__':
    main()
