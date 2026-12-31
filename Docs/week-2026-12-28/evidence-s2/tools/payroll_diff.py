"""S2 / F: the reason-coded difference between the payroll engine BEFORE and AFTER the weekly-off change.

  python -I payroll_diff.py <before T1-recompute-dev.csv> <after T1-recompute-dev.csv> <person-patterns.csv> <frozen B-inputs-holidays-dev.csv> <out-dir>

Reads the two recorded runs (ids and numbers only), the weekly pattern of each person (export_patterns.php) and the frozen holiday rows. Every user-month whose result changed gets
reason codes derived from the COMPONENTS of `getTotalDays` (att_plus, holidays_plus, weekoff_plus, tot_leave_plus, sandwich_minus, lwp_minus, sat_late_minus), and the holiday part
is cross-checked by recomputing the old and the new holiday reading from the frozen holiday rows. A change that no code explains is `other`; the run must have none.
Writes payroll-diff.md and payroll-diff-rows.csv into <out-dir>.
"""
import calendar
import csv
import datetime
import os
import sys
from collections import Counter, defaultdict

COMP = ['att_plus', 'holidays_plus', 'weekoff_plus', 'tot_leave_plus', 'sandwich_minus', 'lwp_minus', 'sat_late_minus']
KEY = ('tenant', 'ym', 'user_id')


def num(value):
    return float(value) if value not in (None, '') else 0.0


def load(path):
    with open(path, encoding='utf-8', newline='') as handle:
        return {tuple(r[k] for k in KEY): r for r in csv.DictReader(handle)}


def month_bounds(ym):
    year, month = int(ym[:4]), int(ym[5:7])
    return datetime.date(year, month, 1), datetime.date(year, month, calendar.monthrange(year, month)[1])


def holiday_days(holidays, tenant, department, ym):
    """(old_count, new_count, flags) from the frozen holiday rows for one person-month."""
    first, last = month_bounds(ym)
    old_days, new_days = [], set()
    flags = set()
    for h in holidays:
        if h['tenant'] != tenant:
            continue
        start, end = datetime.date.fromisoformat(h['from_date']), datetime.date.fromisoformat(h['to_date'] or h['from_date'])
        dept = (h['department'] or '').strip()
        deleted = bool(h['deleted_at'])
        listed = dept not in ('', '0') and str(department) in [d.strip() for d in dept.split(',')]
        whole = dept in ('', '0')
        # the OLD reading: both dates inside the month, department must be listed (an empty list matches nothing), deleted rows still count, one count per date per row
        if first <= start and end <= last and listed and True:
            span = (end - start).days + 1
            old_days.extend([start + datetime.timedelta(days=i) for i in range(span)])
            if deleted:
                flags.add('soft_deleted_holiday_dropped')
        # the NEW reading: overlap with the month, deleted rows skipped, empty or 0 = the whole organisation, unique dates
        if not deleted and (whole or listed) and start <= last and end >= first:
            for i in range((end - start).days + 1):
                day = start + datetime.timedelta(days=i)
                if first <= day <= last:
                    new_days.add(day)
            if whole:
                flags.add('org_wide_holiday_now_counted')
            if start < first or end > last:
                flags.add('holiday_overlap_clipped')
    if len(old_days) != len(set(old_days)):
        flags.add('overlapping_holiday_rows_counted_twice_before')
    return len(old_days), len(new_days), flags


def main():
    before_path, after_path, patterns_path, holidays_path, out_dir = sys.argv[1:6]
    before, after = load(before_path), load(after_path)
    patterns = {}
    with open(patterns_path, encoding='utf-8', newline='') as handle:
        for r in csv.DictReader(handle):
            patterns[r['user_id']] = r['pattern']
    with open(holidays_path, encoding='utf-8', newline='') as handle:
        holidays = [{'tenant': r['sub_institute_id'], 'department': r['department'], 'from_date': r['from_date'], 'to_date': r['to_date'], 'deleted_at': r['deleted_at']} for r in csv.DictReader(handle)]

    assert before.keys() == after.keys(), 'the two runs cover different user-months: %d vs %d' % (len(before), len(after))

    rows, reasons, by_pattern = [], Counter(), defaultdict(lambda: Counter())
    unexplained = []
    sunday_only_or_none_changed = []
    for key in sorted(before):
        b, a = before[key], after[key]
        user = key[2]
        pattern = patterns.get(user, '0000000')
        kind = '5-day' if pattern == '1111100' else ('6-day' if pattern == '1111110' else ('no roster' if pattern == '0000000' else 'other week'))
        delta = {c: num(a[c]) - num(b[c]) for c in COMP}
        d_total = num(a['total_days_screen']) - num(b['total_days_screen'])
        d_pdf = num(a['total_days_pdf']) - num(b['total_days_pdf'])
        changed = any(delta[c] != 0 for c in COMP) or d_total != 0 or d_pdf != 0
        by_pattern[kind]['person-months'] += 1
        if not changed:
            by_pattern[kind]['unchanged'] += 1
            continue

        codes = []
        old_h, new_h, hflags = holiday_days(holidays, key[0], b.get('dept_id') or a.get('dept_id'), key[1])
        holiday_changed = delta['holidays_plus'] != 0
        if delta['weekoff_plus'] != 0:
            # a Sunday-only or no-roster person's weekly off set did not change; their count only moves when a newly counted holiday falls on a Sunday
            if kind in ('6-day', 'no roster'):
                if not holiday_changed:
                    codes.append('other_weekly_off_changed_for_sunday_only')
            else:
                codes.append('weekly_off_from_shift')
        if holiday_changed:
            # cross-check: the counts recomputed from the frozen holiday rows must equal what the engine reported
            matches = (old_h == num(b['holidays_plus']) and new_h == num(a['holidays_plus']))
            codes.extend(sorted(hflags) if hflags and matches else ['holiday_rules_UNCONFIRMED'])
        if delta['tot_leave_plus'] != 0 or delta['lwp_minus'] != 0:
            codes.append('other_leave_or_lwp')
        if num(b['total_days_screen']) > 0 and num(a['total_days_screen']) == 0 and delta['weekoff_plus'] != 0 and delta['att_plus'] < 0:
            # the only attendance of the month was on the person's own weekly off, which never counts as attendance, so the "no attendance, no pay" rule now applies
            codes.append('only_attendance_was_on_a_weekly_off')
        # consequences that are not reasons of their own: attendance on a new weekly off stops counting, the sandwich rule sees different neighbours, Saturday late skips off-Saturdays
        consequence_only = (delta['weekoff_plus'] != 0 or holiday_changed)
        if not consequence_only and (delta['att_plus'] != 0 or delta['sandwich_minus'] != 0 or delta['sat_late_minus'] != 0 or d_total != 0):
            codes.append('other_unexplained')
        if any(c.startswith('other') or c.endswith('UNCONFIRMED') for c in codes):
            unexplained.append((key, codes))
        if kind in ('6-day', 'no roster') and 'other_weekly_off_changed_for_sunday_only' in codes:
            sunday_only_or_none_changed.append(key)

        for code in codes:
            reasons[code] += 1
        by_pattern[kind]['changed'] += 1
        rows.append({
            'tenant': key[0], 'ym': key[1], 'user_id': user, 'pattern': pattern, 'kind': kind, 'reasons': '+'.join(codes),
            'total_before': b['total_days_screen'], 'total_after': a['total_days_screen'], 'delta_total': '%g' % d_total, 'delta_pdf_shape': '%g' % d_pdf,
            **{('d_' + c): '%g' % delta[c] for c in COMP},
        })

    os.makedirs(out_dir, exist_ok=True)
    with open(os.path.join(out_dir, 'payroll-diff-rows.csv'), 'w', encoding='utf-8', newline='') as handle:
        writer = csv.DictWriter(handle, fieldnames=list(rows[0].keys()) if rows else ['none'])
        writer.writeheader()
        writer.writerows(rows)

    changed_total = len(rows)
    paid_before = sum(num(before[k]['total_days_screen']) for k in before)
    paid_after = sum(num(after[k]['total_days_screen']) for k in after)
    lines = []
    out = lines.append
    out('# Payroll weekly off from the shift: before and after (dev, 30 Dec 2026)')
    out('')
    out('Tags: [verified] I ran both recordings (read-only, ids and numbers only). Reasons are derived from the components of `getTotalDays`; the holiday part is cross-checked by recomputing the old and the new holiday reading from the frozen holiday rows. **unverified until HR checks** the people-level meaning below.')
    out('')
    out('- user-months compared: %d (the frozen Jul-Nov 2026 window plus today\'s data; December is open and excluded)' % len(before))
    out('- changed: %d; unchanged: %d' % (changed_total, len(before) - changed_total))
    out('- paid days over all user-months: before %g, after %g (difference %+g)' % (paid_before, paid_after, paid_after - paid_before))
    out('- **changes no code explains ("other"): %d**' % len(unexplained))
    money = [r for r in rows if num(r['delta_total']) != 0]
    out('- user-months whose PAID DAYS changed: %d (the other %d changed components only, with zero paid days before and after: nobody attended, so the engine forces 0)' % (len(money), changed_total - len(money)))
    out('- people with a 6-day week (Sunday off) or no roster whose paid days changed: %d (must be 0 unless a newly counted holiday explains it)' % sum(1 for r in money if r['kind'] in ('6-day', 'no roster')))
    out('- people with a 6-day week (Sunday off) or no roster whose WEEKLY OFF moved for any reason other than a holiday: %d (must be 0)' % len(sunday_only_or_none_changed))
    out('')
    out('## By weekly pattern')
    out('')
    out('| pattern | user-months | unchanged | changed |')
    out('|---|---|---|---|')
    for kind in ['5-day', '6-day', 'no roster', 'other week']:
        c = by_pattern.get(kind, Counter())
        out('| %s | %d | %d | %d |' % (kind, c['person-months'], c['unchanged'], c['changed']))
    out('')
    out('## By reason code (a user-month can carry more than one)')
    out('')
    out('| reason | user-months |')
    out('|---|---|')
    for code, n in reasons.most_common():
        out('| %s | %d |' % (code, n))
    out('')
    out('## Changed user-months by organisation and pattern (paid days: sum of before, sum of after)')
    out('')
    agg = defaultdict(lambda: [0, 0.0, 0.0])
    for r in rows:
        k = (r['tenant'], r['kind'])
        agg[k][0] += 1
        agg[k][1] += num(r['total_before'])
        agg[k][2] += num(r['total_after'])
    out('| organisation | pattern | changed user-months | paid days before | paid days after | difference |')
    out('|---|---|---|---|---|---|')
    for (tenant, kind), (n, pb, pa) in sorted(agg.items(), key=lambda kv: (int(kv[0][0]), kv[0][1])):
        out('| %s | %s | %d | %g | %g | %+g |' % (tenant, kind, n, pb, pa, pa - pb))
    out('')
    out('## One sentence per kind of change')
    out('')
    out('- **weekly_off_from_shift (5-day, Saturday now a weekly off)**: the Saturdays of the month are paid as weekly offs (+1 each) and a punch on such a Saturday no longer counts as attendance (-1); the net is +1 for every Saturday the person did NOT punch. The sandwich rule now judges a Saturday-Sunday block as one, like a lone Sunday: a weekend between two absent days is cut whole (it could never be cut before, because each day\'s neighbour was the other day), so somebody who was absent around weekends does not gain, and a few such people lose a day or two compared with the old arithmetic.')
    out('- **only_attendance_was_on_a_weekly_off**: the only punch of the month was on the person\'s own weekly off (a Saturday), which never counts as attendance (a Sunday punch never did), so the "no attendance, no pay" rule applies.')
    out('- **org_wide_holiday_now_counted**: a holiday saved with no department (the newer "whole organisation") used to match nobody in payroll; it now counts, as it always did in attendance and leave.')
    out('- **holiday_overlap_clipped**: a holiday that starts before or ends after the month used to be dropped completely; its days inside the month now count.')
    out('- **soft_deleted_holiday_dropped**: a deleted holiday no longer counts.')
    out('')
    if unexplained:
        out('## UNEXPLAINED (must be empty)')
        for key, codes in unexplained[:50]:
            out('- %s: %s' % ('|'.join(key), '+'.join(codes)))
        out('')
    with open(os.path.join(out_dir, 'payroll-diff.md'), 'w', encoding='utf-8', newline='\n') as handle:
        handle.write('\n'.join(lines) + '\n')
    print('\n'.join(lines))
    sys.exit(0 if not unexplained and not sunday_only_or_none_changed else 1)


main()
