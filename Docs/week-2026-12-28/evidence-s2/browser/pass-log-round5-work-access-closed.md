# Browser pass log


## HR at 1440 px
  screenshot e01-offboarding-register-1440.png
  screenshot e01b-case-overview-1440.png
  ok: open the exit case
  screenshot e02-case-two-doors-1440.png
  card: Access after leaving Work access Closed Closed on 31 Dec 2026 by the daily job Work access is already closed. Login On Switches off after 27 Jan 2027 Switch off login After the last working day, a person can only open their own payslips and documents, for 30 days. After that their login is switched off. The exit has not been withdrawn.
  screenshot e03-handover-1440.png
  handover: Waiting on this person Open tasks 32 Clean databases to remove duplicated, outdated or irrelevant information Due 15 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 16 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 17 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 18 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 19 Jul 2025 and 27 more Hand over People who repor
  ok: the handover list
  screenshot e04-final-dues-draft-1440.png
  draft: Final dues A draft for HR to check. Nothing here is saved, sent or paid. Draft, to be checked by HR <first> <last> Exit Resignation Notice date 28 Nov 2026 Last working day 28 Dec 2026 Notice not served ₹0.00 30 days of notice are required and 30 days were served, so nothing is short. Leave cash-in Needs HR input Leave policy is not turned on for your organisation. No attendance is recorded for the notice period (21 days working). Shown for HR, not taken off. One day of pay: Every calendar day of the month, so 31 days in December 2026. 1 line still needs HR input. Worked out so far: ₹0.00 Not included in this draft Salary for the days worked in the last month Bonus Gratuity PF and ESI Tax Advances and loans Close Close
  ok: the draft final dues
  FAILED: Close work access (the question, then the card): locator.scrollIntoViewIfNeeded: Timeout 150000ms exceeded.

## HR, the Ex-employees tab, work access closed: payslips only (1440 px)
  tabs: Employees 4 | Ex-employees 2
  address: ?tab=ex
  columns: EMPLOYEE | DEPARTMENT | JOB ROLE | LEFT ON | EXIT | ACCESS | ACTION
  the person's row: <first> <last> <e-mail> | product management | Finance Manager | 28 Dec 2026 | Resigned | Payslips only until 27 Jan 2027 | 
  screenshot e37-ex-employees-tab-1440.png
  1440 wide in a 1440 px window: no sideways scroll on the page
  ok: open the Ex-employees tab by its address (?tab=ex)

## HR, the Ex-employees tab, work access closed: payslips only (390 px)
  tabs: Employees 4 | Ex-employees 2
  address: ?tab=ex
  columns: EMPLOYEE | DEPARTMENT | JOB ROLE | LEFT ON | EXIT | ACCESS | ACTION
  the person's row: <first> <last> <e-mail> | product management | Finance Manager | 28 Dec 2026 | Resigned | Payslips only until 27 Jan 2027 | 
  screenshot e37-ex-employees-tab-390.png
  390 wide in a 390 px window: no sideways scroll on the page
  ok: open the Ex-employees tab by its address (?tab=ex)
  card lines: Left on: 28 Dec 2026 | Exit: Resigned | Access: Payslips only until 27 Jan 2027 | Left on: Not recorded | Exit: — | Access: Login off
  screenshot e37b-ex-employees-grid-390.png
  ok: the grid view on a phone: three muted lines on the card
