# Draft final dues: two worked examples

**Draft, to be checked by HR. Unverified until HR checks.** Nothing here is a final settlement, and nothing is posted to payroll or sent to anybody.

Written for: one HR person who will check the arithmetic and the rules, not for a programmer. The same numbers, with live formulas you can change, are in `final-dues-worked-examples.xlsx` (sheet "A five-day person" and sheet "B six-day person").

## What the draft is

When somebody leaves, the exit case has a card "Draft final dues". It works out two things, only from what your organisation has already entered:

1. **Notice not served.** Days of notice required, less days served. A shortfall is charged only if the person **resigned**, and only if your organisation decided to charge it. A person whose job you ended is never charged.
2. **Leave cash-in.** The leave days each leave type lets a person cash in, times the value of one day.

Every line shows its working in one sentence. If something is missing, the line says **"Needs HR input"** and what is missing, and the total stays **open**: the system never guesses money. The card also says what it does **not** include: salary for the days worked in the last month, bonus, gratuity, PF and ESI, tax, advances and loans.

**One day of pay** is a month's BASIC divided by a number your organisation chooses (Master Setup, Talent, "Leaving the company"):

| Choice | The number | Note |
|---|---|---|
| Every calendar day of the month | 28 to 31 | what payroll does today; the default, so nothing changes until you choose |
| A fixed 30 | 30 | the same every month |
| The working days of the person's own shift | the days of the month less the person's weekly offs | a five-day person's day is worth more than a six-day person's; a public holiday stays in |

Payroll itself is not changed: it pays each head by the days of the month, and its paid days include the weekly offs. This choice is only for valuing **one** day, in the draft and in leave cash-in (both read the same rule, so they can never disagree).

Every amount is rounded **half up to a whole rupee, once per line**, the same way the leave cash-in already pays.

## What the real exit cases on the development database say today

Three exit cases exist there (all in organisation 3, persons 98, 88 and 151; names are not in this file). Notice date 31 Jul 2026, last working day 30 Aug 2026, so **30 days were served** against the **30 required** (the default): nothing is short, and the notice line reads *"30 days of notice are required and 30 days were served, so nothing is short"* with an amount of 0.00.

The leave line says **Needs HR input** for all three: *"Leave policy is not turned on for your organisation."* and *"The joining date is not filled in."* (the joining date is `0000-00-00`). No salary is entered for them either. So the total is **open**. That is the system doing what it should: it refuses to guess. (Evidence: `evidence-s2/d-real-drafts-dev.md`.)

To show the arithmetic anyway, the two examples below use **one clearly labelled illustration**: BASIC **30,000** (the real BASIC of another person of the same organisation, not these people), a **9-day** notice shortfall for "what if the person had resigned and left 9 days short", and a leave policy of **Casual 21 days (keep 5)** and **Earned 21 days (keep 5, at most 10 at one time)**, which is the policy the leave cash-in tests use. Casual can cash in 21 - 5 = **16** days, Earned min(21 - 5, 10) = **10** days.

## Example A: a five-day person (real exit case 1, person 98)

- Exit type: **involuntary** (your organisation ended the job). Notice 31 Jul 2026, last working day 30 Aug 2026. 30 days served, 30 required.
- Week: **Monday to Friday**. August 2026 has 31 days. Weekly offs: Saturdays 1, 8, 22, 29 and Sundays 2, 9, 16, 23, 30, which is **9**. Saturday **15 Aug is a public holiday**, so it counts as a holiday, not as a weekly off (it stays in the working days). Working days of the shift: 31 - 9 = **22**.
- What the system says for the real case: notice **0.00**; leave **Needs HR input**; total **open**.

The value of one day, with BASIC 30,000:

| One day of pay is BASIC divided by | Divisor | One day |
|---|---|---|
| every calendar day | 31 | 967.74 |
| a fixed 30 | 30 | 1,000.00 |
| the working days of the shift | 22 | 1,363.64 |

If this person had **resigned** 9 days short and your organisation charged it at BASIC: 9 x 30,000 / divisor = **8,710** (calendar), **9,000** (fixed 30), **12,273** (shift). For an involuntary exit the answer is always **0**: it is never charged.

Leave cash-in for 16 days of Casual and 10 of Earned, each rounded on its own: **25,161** (calendar: 15,484 + 9,677), **26,000** (fixed 30: 16,000 + 10,000), **35,454** (shift: 21,818 + 13,636).

The card for a resignation 9 days short, charged at BASIC: calendar basis 25,161 - 8,710 = **16,451**; shift basis 35,454 - 12,273 = **23,181**.

## Example B: a six-day person (real exit case 2, person 88)

- Exit type: **voluntary** (a resignation). Notice 31 Jul 2026, last working day 30 Aug 2026. 30 days served, 30 required: nothing short.
- Week: **Monday to Saturday**. Weekly offs: the 5 Sundays (2, 9, 16, 23, 30). Saturday 15 Aug is a public holiday and a working day for this person, so nothing changes. Working days of the shift: 31 - 5 = **26**.
- What the system says for the real case: notice **0.00**; leave **Needs HR input**; total **open**.

| One day of pay is BASIC divided by | Divisor | One day |
|---|---|---|
| every calendar day | 31 | 967.74 |
| a fixed 30 | 30 | 1,000.00 |
| the working days of the shift | 26 | 1,153.85 |

If this person had resigned 9 days short and your organisation charged it at BASIC: **8,710** (calendar), **9,000** (fixed 30), **10,385** (shift).

Leave cash-in for 16 days of Casual and 10 of Earned: **25,161** (calendar), **26,000** (fixed 30), **30,000** (shift: 18,462 + 11,538).

The card for a resignation 9 days short, charged at BASIC: calendar basis 25,161 - 8,710 = **16,451**; shift basis 30,000 - 10,385 = **19,615**.

## What to look at (five questions, none blocks anything)

1. **Which way of valuing a day?** Recommendation: keep "every calendar day" (what payroll does today) unless your appointment letters say otherwise. Choosing "the working days of the shift" gives a five-day person a bigger day than a six-day person: the same month's BASIC divides by 22 or 26.
2. **A public holiday on a weekly off** (15 Aug, a Saturday, for a five-day person): the draft counts it as a working day of the shift (22, not 21), because a holiday is a paid day. Is that right for you?
3. **Charge unserved notice?** Today nothing is decided, so the draft says "Needs HR input". If you choose to charge, it is charged only for a person who resigned, at BASIC per day. Charging on gross pay is not offered yet: gross depends on how payroll treats each earning head, and money is never guessed.
4. **Leave cash-in uses your leave settings:** which leave types can be cashed in, the days to keep, and the most at one time. Are those settings what you want to pay out at the last working day?
5. **Rounding:** half up to a whole rupee, once per line. Is that what you do by hand?

## Where the numbers come from

- The real rows: `evidence-s2/d-real-drafts-dev.md` (the three exit cases as the system works them out today; SELECT only).
- Every number in the two sheets is a formula; `evidence-s2/d-worked-examples-formula-check.txt` evaluates each formula again with plain arithmetic and shows they match.
- The calculation itself is tested on the same numbers (BASIC 30,000, 31 days: 15,484 + 9,677 = 25,161 and 8,710) in `tests/Feature/Talent/FinalDuesDraftTest.php`.
