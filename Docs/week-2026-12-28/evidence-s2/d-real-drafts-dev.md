# D: the draft final dues of the real exit cases on dev, as the system works them out today (2026-12-30 07:43 UTC, SELECT only, names never printed)

Exit cases on dev: 3.

## Case 1 (organisation 3, person 98, status Notice Period, exit type involuntary)

- notice date 2026-07-31, last working day 2026-08-30, exit type read as `involuntary`
- month of the last working day: 2026-08, 31 calendar days; the person's own week gives 9 weekly offs (so 22 working days, a 5-day week); source of the week: {"live_columns":31}
- divisor of one day of pay: calendar days 31, fixed 30, the person's shift working days 22
- day of pay chosen by the organisation: {"basis":"calendar_days","label":"Every calendar day of the month","month":"2026-08","divisor":31,"payroll_divisor":31}
- line `notice`: **ok**, amount 0.00 - 30 days of notice are required and 30 days were served, so nothing is short.
- line `leave_cash_in`: **needs_input** - needs: Leave policy is not turned on for your organisation. | The joining date is not filled in.
- info: No attendance is recorded for the notice period (21 days working). Shown for HR, not taken off.
- total: {"open":true,"amount":null,"amount_text":null,"so_far":0,"so_far_text":"0.00","reason":"1 line still needs HR input."}

## Case 2 (organisation 3, person 88, status Clearance, exit type voluntary)

- notice date 2026-07-31, last working day 2026-08-30, exit type read as `voluntary`
- month of the last working day: 2026-08, 31 calendar days; the person's own week gives 5 weekly offs (so 26 working days, a 6-day week); source of the week: {"live_columns":31}
- divisor of one day of pay: calendar days 31, fixed 30, the person's shift working days 26
- day of pay chosen by the organisation: {"basis":"calendar_days","label":"Every calendar day of the month","month":"2026-08","divisor":31,"payroll_divisor":31}
- line `notice`: **ok**, amount 0.00 - 30 days of notice are required and 30 days were served, so nothing is short.
- line `leave_cash_in`: **needs_input** - needs: Leave policy is not turned on for your organisation. | The joining date is not filled in.
- info: No attendance is recorded for the notice period (25 days working). Shown for HR, not taken off.
- total: {"open":true,"amount":null,"amount_text":null,"so_far":0,"so_far_text":"0.00","reason":"1 line still needs HR input."}

## Case 3 (organisation 3, person 151, status Notice Period, exit type voluntary)

- notice date 2026-07-31, last working day 2026-08-30, exit type read as `voluntary`
- month of the last working day: 2026-08, 31 calendar days; the person's own week gives 5 weekly offs (so 26 working days, a 6-day week); source of the week: {"live_columns":31}
- divisor of one day of pay: calendar days 31, fixed 30, the person's shift working days 26
- day of pay chosen by the organisation: {"basis":"calendar_days","label":"Every calendar day of the month","month":"2026-08","divisor":31,"payroll_divisor":31}
- line `notice`: **ok**, amount 0.00 - 30 days of notice are required and 30 days were served, so nothing is short.
- line `leave_cash_in`: **needs_input** - needs: Leave policy is not turned on for your organisation. | The joining date is not filled in.
- info: No attendance is recorded for the notice period (25 days working). Shown for HR, not taken off.
- total: {"open":true,"amount":null,"amount_text":null,"so_far":0,"so_far_text":"0.00","reason":"1 line still needs HR input."}

Written by this run: nothing (the session is READ ONLY)
