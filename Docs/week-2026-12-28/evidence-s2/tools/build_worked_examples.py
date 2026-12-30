"""S2 / D: builds Docs/week-2026-12-28/final-dues-worked-examples.xlsx (live formulas) and PROVES the formulas by evaluating them again, independently, in Python.

    python -I Docs/week-2026-12-28/evidence-s2/tools/build_worked_examples.py

Two worked examples of the draft final dues, from the REAL exit cases on dev (read with `d_real_drafts.php`, names never printed):
  A  a five-day person   case 1, organisation 3, person 98   involuntary exit, notice 2026-07-31, last working day 2026-08-30, a Monday-to-Friday week
  B  a six-day person    case 2, organisation 3, person 88   voluntary exit,   notice 2026-07-31, last working day 2026-08-30, a Monday-to-Saturday week
The real rows hold no salary, no joining date and no leave policy, so the system itself says "Needs HR input" for the leave line; to SHOW THE ARITHMETIC the sheets use ONE clearly labelled
illustration: BASIC 30,000 (the real BASIC of another person of the same organisation), a 9-day notice shortfall, and the leave policy of the leave cash-in tests (Casual 21 days keep 5,
Earned 21 days keep 5 and at most 10 at a time).

Every number is a formula, so HR can change BASIC, the days short or the week and watch the answer move. The rounding is the system's: half up to a whole rupee, once per line (`ROUND`).
"""
import datetime as dt
import io
import re
import sys
from decimal import ROUND_HALF_UP, Decimal

import openpyxl
from openpyxl.styles import Alignment, Font, PatternFill
from openpyxl.utils import get_column_letter

OUT = r'C:\Users\MILAN\Downloads\hp_erp\Docs\week-2026-12-28\final-dues-worked-examples.xlsx'

BLUE = '1F5FBF'


def build():
    wb = openpyxl.Workbook()
    read = wb.active
    read.title = 'Read me'
    lines = [
        ('Draft final dues: two worked examples', True),
        ('Draft, to be checked by HR. Unverified until HR checks. Nothing here is a final settlement and nothing is posted to payroll.', False),
        ('', False),
        ('What the sheets show: how the draft final dues are worked out for ONE exit, with live formulas. Change a yellow cell and everything below it moves.', False),
        ('Sheet A: a five-day person (real exit case 1 on the development database: Monday to Friday week).', False),
        ('Sheet B: a six-day person (real exit case 2: Monday to Saturday week).', False),
        ('The dates and the weekly offs are the real ones. The real rows have no salary, no joining date and no leave policy entered, so the system says "Needs HR input" for the leave line today.', False),
        ('To show the arithmetic the sheets use ONE illustration: BASIC 30,000 (the real BASIC of another person of the same organisation), 9 days of notice short, and a leave policy of Casual 21 days (keep 5) and Earned 21 days (keep 5, at most 10 at a time).', False),
        ('', False),
        ('The rules the system follows:', True),
        ('1. One day of pay = a month\'s BASIC divided by a number the organisation chooses (Master Setup > Leaving the company): every calendar day of the month (what payroll does today), a fixed 30, or the working days of the person\'s own shift.', False),
        ('2. Working days of the shift = the days of the month less the person\'s weekly offs. A public holiday stays in (it is a paid day), even when it falls on the person\'s weekly off.', False),
        ('3. Notice not served: the days required (the notice policy on the day the person resigned) less the days served (from the resignation date to the last working day). It is charged ONLY for a person who resigned, and ONLY if the organisation decided to charge it, at BASIC per day. A person whose job the organisation ended is never charged.', False),
        ('4. Leave cash-in: the days each leave type allows to be cashed in (above the days to keep, and at most the "most at one time"), times the value of a day.', False),
        ('5. Every amount is rounded half up to a whole rupee, once per line, the same way the leave cash-in pays. A line that cannot be worked out says "Needs HR input" and the total stays open.', False),
        ('6. Not included: salary for the days worked in the last month, bonus, gratuity, PF and ESI, tax, advances and loans.', False),
    ]
    for i, (text, bold) in enumerate(lines, start=1):
        c = read.cell(row=i, column=1, value=text)
        c.font = Font(bold=bold, size=14 if i == 1 else 11)
        c.alignment = Alignment(wrap_text=True, vertical='top')
    read.column_dimensions['A'].width = 120

    def sheet(title, who, kind, exit_type, weekly_offs, week_text):
        ws = wb.create_sheet(title)
        yellow = PatternFill('solid', fgColor='FFF2CC')
        head = PatternFill('solid', fgColor='DCE8FA')
        ws['A1'] = f'{who}'
        ws['A1'].font = Font(bold=True, size=14, color=BLUE)
        ws['A2'] = 'Draft, to be checked by HR. Unverified until HR checks. Yellow cells can be changed.'
        rows = [
            (4, 'From the real exit case (development database, names hidden)', None, None, 'head'),
            (5, 'Exit type', exit_type, 'real', None),
            (6, 'Resignation (notice) date', dt.date(2026, 7, 31), 'real', None),
            (7, 'Last working day', dt.date(2026, 8, 30), 'real', None),
            (8, 'Days of notice required (the notice policy; the organisation has not changed the 30)', 30, 'the default', 'input'),
            (9, 'Days served (resignation date to last working day)', '=B7-B6', 'formula', None),
            (10, 'Days short', '=MAX(0,B8-B9)', 'formula', None),
            (11, 'Calendar days in the pay month (the month of the last working day)', '=DAY(DATE(YEAR(B7),MONTH(B7)+1,0))', 'formula', None),
            (12, f'Weekly offs of this person\'s week in that month ({week_text})', weekly_offs, 'read from the system', 'input'),
            (13, 'Working days of the shift (holidays stay in)', '=B11-B12', 'formula', None),
            (15, 'Illustration of the money (BASIC is another person\'s real BASIC in the same organisation)', None, None, 'head'),
            (16, 'BASIC for the month', 30000, 'illustration', 'input'),
            (17, 'Value of one day: every calendar day of the month', '=B16/B11', 'formula', None),
            (18, 'Value of one day: a fixed 30', '=B16/30', 'formula', None),
            (19, 'Value of one day: the working days of the shift', '=B16/B13', 'formula', None),
            (21, 'Notice not served (charged only if the person RESIGNED and the organisation decided to charge it)', None, None, 'head'),
            (22, 'What if: days short', 9, 'illustration', 'input'),
            (23, 'Charge at BASIC, calendar-day basis', '=ROUND(B16*B22/B11,0)', 'formula', None),
            (24, 'Charge at BASIC, fixed 30', '=ROUND(B16*B22/30,0)', 'formula', None),
            (25, 'Charge at BASIC, shift working days', '=ROUND(B16*B22/B13,0)', 'formula', None),
            (27, 'Leave cash-in (Casual 21 days keep 5; Earned 21 days keep 5, at most 10 at one time)', None, None, 'head'),
            (28, 'Casual leave: days that can be cashed in', '=MAX(0,21-5)', 'formula', None),
            (29, 'Earned leave: days that can be cashed in', '=MIN(MAX(0,21-5),10)', 'formula', None),
            (30, 'Money, calendar-day basis', '=ROUND(B16*B28/B11,0)+ROUND(B16*B29/B11,0)', 'formula', None),
            (31, 'Money, fixed 30', '=ROUND(B16*B28/30,0)+ROUND(B16*B29/30,0)', 'formula', None),
            (32, 'Money, shift working days', '=ROUND(B16*B28/B13,0)+ROUND(B16*B29/B13,0)', 'formula', None),
            (34, 'The card, if this person had resigned 9 days short and the organisation charges at BASIC (calendar-day basis)', None, None, 'head'),
            (35, 'Leave cash-in (owed to the person)', '=B30', 'formula', None),
            (36, 'Notice not served (owed by the person, taken off)', '=-B23', 'formula', None),
            (37, 'Total of the two lines', '=B35+B36', 'formula', None),
            (39, 'The same, on the shift working-days basis', None, None, 'head'),
            (40, 'Leave cash-in', '=B32', 'formula', None),
            (41, 'Notice not served, taken off', '=-B25', 'formula', None),
            (42, 'Total of the two lines', '=B40+B41', 'formula', None),
        ]
        for r, label, value, note, style in rows:
            a = ws.cell(row=r, column=1, value=label)
            a.alignment = Alignment(wrap_text=True, vertical='top')
            if style == 'head':
                for col in (1, 2, 3):
                    ws.cell(row=r, column=col).fill = head
                a.font = Font(bold=True)
                continue
            b = ws.cell(row=r, column=2, value=value)
            if isinstance(value, dt.date):
                b.number_format = 'd mmm yyyy'
            elif isinstance(value, str) and value.startswith('=') and r in (17, 18, 19):
                b.number_format = '#,##0.00'
            elif r >= 16:
                b.number_format = '#,##0'
            if style == 'input':
                b.fill = yellow
            ws.cell(row=r, column=3, value=note).font = Font(italic=True, color='666666')
        ws['A44'] = 'Not included: salary for the days worked in the last month, bonus, gratuity, PF and ESI, tax, advances and loans.'
        ws['A44'].font = Font(italic=True)
        ws.column_dimensions['A'].width = 96
        ws.column_dimensions['B'].width = 18
        ws.column_dimensions['C'].width = 22
        ws.freeze_panes = 'A4'
        return ws

    sheet('A five-day person', 'Example A: a five-day person (real exit case 1, organisation 3)', 'A', 'involuntary (the organisation ended the job)', 9, 'Monday to Friday: 9 weekly offs, because Saturday 15 Aug is a public holiday')
    sheet('B six-day person', 'Example B: a six-day person (real exit case 2, organisation 3)', 'B', 'voluntary (a resignation)', 5, 'Monday to Saturday: the 5 Sundays')
    wb.save(OUT)


# ── an independent evaluation of every formula, with plain Python arithmetic ─────────────────────────────

class D:
    """A date that subtracts to a number of days, as a spreadsheet does."""

    def __init__(self, d):
        self.d = d

    def __sub__(self, other):
        return (self.d - other.d).days


def rnd(x, digits=0):
    return int(Decimal(str(x)).quantize(Decimal(1), rounding=ROUND_HALF_UP)) if digits == 0 else x


def date_(y, m, d):
    y += (m - 1) // 12
    m = (m - 1) % 12 + 1
    return D(dt.date(y, m, 1) + dt.timedelta(days=d - 1))


def evaluate(path):
    wb = openpyxl.load_workbook(path)
    results = {}
    for ws in wb.worksheets[1:]:
        values = {}

        def v(ref, ws=ws, values=values):
            if ref in values:
                return values[ref]
            cell = ws[ref].value
            if isinstance(cell, str) and cell.startswith('='):
                expr = cell[1:]
                expr = re.sub(r'\bB(\d+)\b', lambda m: f'v("B{m.group(1)}")', expr)
                expr = expr.replace('ROUND(', 'rnd(').replace('MAX(', 'max(').replace('MIN(', 'min(')
                expr = expr.replace('DAY(', 'day_(').replace('YEAR(', 'year_(').replace('MONTH(', 'month_(').replace('DATE(', 'date_(')
                out = eval(expr, {'v': v, 'rnd': rnd, 'max': max, 'min': min, 'day_': lambda x: x.d.day, 'year_': lambda x: x.d.year, 'month_': lambda x: x.d.month, 'date_': date_})
            elif isinstance(cell, (dt.date, dt.datetime)):
                out = D(cell if isinstance(cell, dt.date) and not isinstance(cell, dt.datetime) else cell.date())
            else:
                out = cell
            values[ref] = out
            return out

        results[ws.title] = {r: v(f'B{r}') for r in range(5, 43) if ws[f'B{r}'].value is not None}
    return results


def main():
    build()
    got = evaluate(OUT)

    # the hand calculation, written separately with plain arithmetic: BASIC 30,000, August 2026 has 31 days
    def hand(weekly_offs):
        basic, days, short = 30000, 31, 9
        working = days - weekly_offs

        def r(x):
            return int(Decimal(x).quantize(Decimal(1), rounding=ROUND_HALF_UP))

        casual, earned = 16, 10
        return {
            9: 30, 10: 0, 11: 31, 13: working,
            17: basic / days, 18: basic / 30, 19: basic / working,
            23: r(Decimal(basic * short) / days), 24: r(Decimal(basic * short) / 30), 25: r(Decimal(basic * short) / working),
            28: casual, 29: earned,
            30: r(Decimal(basic * casual) / days) + r(Decimal(basic * earned) / days),
            31: r(Decimal(basic * casual) / 30) + r(Decimal(basic * earned) / 30),
            32: r(Decimal(basic * casual) / working) + r(Decimal(basic * earned) / working),
        }

    ok = True
    for title, offs in (('A five-day person', 9), ('B six-day person', 5)):
        want = hand(offs)
        for row, expected in want.items():
            actual = got[title][row]
            same = abs(float(actual) - float(expected)) < 1e-9
            ok &= same
            print(f'{title:18} B{row:<3} formula {float(actual):>12,.4f}   hand {float(expected):>12,.4f}   {"OK" if same else "DIFFERENT"}')
        # the two cards
        for label, cash, notice in (('calendar', 30, 23), ('shift', 32, 25)):
            total = got[title][cash] - got[title][notice]
            print(f'{title:18} card on the {label:8} basis: leave {got[title][cash]:,} - notice {got[title][notice]:,} = {total:,}')
    print('ALL FORMULAS MATCH THE HAND ARITHMETIC' if ok else 'MISMATCH')
    return 0 if ok else 1


if __name__ == '__main__':
    sys.exit(main())
