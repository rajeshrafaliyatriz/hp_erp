# Payroll weekly off from the shift: before and after (dev, 30 Dec 2026)

Tags: [verified] I ran both recordings (read-only, ids and numbers only). Reasons are derived from the components of `getTotalDays`; the holiday part is cross-checked by recomputing the old and the new holiday reading from the frozen holiday rows. **unverified until HR checks** the people-level meaning below.

- user-months compared: 2036 (the frozen Jul-Nov 2026 window plus today's data; December is open and excluded)
- changed: 1128; unchanged: 908
- paid days over all user-months: before 4718.5, after 4931.5 (difference +213)
- **changes no code explains ("other"): 0**
- user-months whose PAID DAYS changed: 106 (the other 1022 changed components only, with zero paid days before and after: nobody attended, so the engine forces 0)
- people with a 6-day week (Sunday off) or no roster whose paid days changed: 0 (must be 0 unless a newly counted holiday explains it)
- people with a 6-day week (Sunday off) or no roster whose WEEKLY OFF moved for any reason other than a holiday: 0 (must be 0)

## By weekly pattern

| pattern | user-months | unchanged | changed |
|---|---|---|---|
| 5-day | 1125 | 0 | 1125 |
| 6-day | 878 | 875 | 3 |
| no roster | 33 | 33 | 0 |
| other week | 0 | 0 | 0 |

## By reason code (a user-month can carry more than one)

| reason | user-months |
|---|---|
| weekly_off_from_shift | 1125 |
| org_wide_holiday_now_counted | 33 |
| only_attendance_was_on_a_weekly_off | 3 |

## Changed user-months by organisation and pattern (paid days: sum of before, sum of after)

| organisation | pattern | changed user-months | paid days before | paid days after | difference |
|---|---|---|---|---|---|
| 1 | 5-day | 18 | 13 | 16 | +3 |
| 3 | 5-day | 900 | 156 | 161 | +5 |
| 6 | 5-day | 151 | 1474 | 1679 | +205 |
| 6 | 6-day | 3 | 0 | 0 | +0 |
| 7 | 5-day | 56 | 31 | 31 | +0 |

## One sentence per kind of change

- **weekly_off_from_shift (5-day, Saturday now a weekly off)**: the Saturdays of the month are paid as weekly offs (+1 each) and a punch on such a Saturday no longer counts as attendance (-1); the net is +1 for every Saturday the person did NOT punch. The sandwich rule now judges a Saturday-Sunday block as one, like a lone Sunday: a weekend between two absent days is cut whole (it could never be cut before, because each day's neighbour was the other day), so somebody who was absent around weekends does not gain, and a few such people lose a day or two compared with the old arithmetic.
- **only_attendance_was_on_a_weekly_off**: the only punch of the month was on the person's own weekly off (a Saturday), which never counts as attendance (a Sunday punch never did), so the "no attendance, no pay" rule applies.
- **org_wide_holiday_now_counted**: a holiday saved with no department (the newer "whole organisation") used to match nobody in payroll; it now counts, as it always did in attendance and leave.
- **holiday_overlap_clipped**: a holiday that starts before or ends after the month used to be dropped completely; its days inside the month now count.
- **soft_deleted_holiday_dropped**: a deleted holiday no longer counts.

