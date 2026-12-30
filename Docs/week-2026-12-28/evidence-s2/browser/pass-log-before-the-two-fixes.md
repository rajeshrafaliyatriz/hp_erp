# Browser pass log, before the two front-end fixes

## Run 1: HR on a phone and on a desktop, "Close work access"
## HR at 390 px (read only)
  screenshot e01-offboarding-register-390.png
  screenshot e01b-case-overview-390.png
  ok: open the exit case
  screenshot e02-case-two-doors-390.png
  card: Access after leaving Work access Closing now Closes now: the last working day has passed Close work access Login On Switches off after 26 Jan 2027 Switch off login After the last working day, a person can only open their own payslips and documents, for 30 days. After that their login is switched off. The exit has not been withdrawn.
  screenshot e03-handover-390.png
  handover: Waiting on this person Open tasks 32 Clean databases to remove duplicated, outdated or irrelevant information Due 15 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 16 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 17 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 18 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 19 Jul 2025 and 27 more Hand over People who repor
  ok: the handover list
  screenshot e04-final-dues-draft-390.png
  draft: Final dues A draft for HR to check. Nothing here is saved, sent or paid. Draft, to be checked by HR <first> <last> Exit Resignation Notice date 27 Nov 2026 Last working day 27 Dec 2026 Notice not served ₹0.00 30 days of notice are required and 30 days were served, so nothing is short. Leave cash-in Needs HR input Leave policy is not turned on for your organisation. No attendance is recorded for the notice period (21 days working). Shown for HR, not taken off. One day of pay: Every calendar day of the month, so 31 days in December 2026. 1 line still needs HR input. Worked out so far: ₹0.00 Not included in this draft Salary for the days worked in the last month Bonus Gratuity PF and ESI Tax Advances and loans Close Close
  ok: the draft final dues

## HR at 1440 px
  screenshot e01-offboarding-register-1440.png
  screenshot e01b-case-overview-1440.png
  ok: open the exit case
  screenshot e02-case-two-doors-1440.png
  card: Access after leaving Work access Closing now Closes now: the last working day has passed Close work access Login On Switches off after 26 Jan 2027 Switch off login After the last working day, a person can only open their own payslips and documents, for 30 days. After that their login is switched off. The exit has not been withdrawn.
  screenshot e03-handover-1440.png
  handover: Waiting on this person Open tasks 32 Clean databases to remove duplicated, outdated or irrelevant information Due 15 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 16 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 17 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 18 Jul 2025 Clean databases to remove duplicated, outdated or irrelevant information Due 19 Jul 2025 and 27 more Hand over People who repor
  ok: the handover list
  screenshot e04-final-dues-draft-1440.png
  draft: Final dues A draft for HR to check. Nothing here is saved, sent or paid. Draft, to be checked by HR <first> <last> Exit Resignation Notice date 27 Nov 2026 Last working day 27 Dec 2026 Notice not served ₹0.00 30 days of notice are required and 30 days were served, so nothing is short. Leave cash-in Needs HR input Leave policy is not turned on for your organisation. No attendance is recorded for the notice period (21 days working). Shown for HR, not taken off. One day of pay: Every calendar day of the month, so 31 days in December 2026. 1 line still needs HR input. Worked out so far: ₹0.00 Not included in this draft Salary for the days worked in the last month Bonus Gratuity PF and ESI Tax Advances and loans Close Close
  ok: the draft final dues
  screenshot e05-close-work-question-1440.png
  question (door 1): Close work access for <first> <last>? They will keep only their own payslips and documents. Cancel Close work access
  screenshot e06-after-close-work-1440.png
  card after (door 1): Access after leaving Work access Closed Closed on 30 Dec 2026 by Admin User Work access is already closed. Login On Switches off after 26 Jan 2027 Switch off login After the last working day, a person can only open their own payslips and documents, for 30 days. After that their login is switched off. The exit has not been withdrawn. Work access closed for <first> <last>. They can still open their payslips and documents until 26 Jan 2027.
  ok: Close work access (the question, then the card)

## Run 2: the person who left, behind the first door
## the person who left, behind Door 1 (1440 px)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/group/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  screenshot e07-leaver-my-hr-1440.png
  My HR (1440) path: /module/hrit-solutions/my-hr
  My HR (1440) text: G2G Agent KS <first> <last> employee HRMS Workflows Schedules Communication AI Stack Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph HRIT Management Intelligence Browse every module → Home > HRIT Management > My HR Your last working day was 27 Dec 2026. You can still open your payslips and documents until 26 Jan 2027. My HR Your leave, your pay and your documents — for the 2026–2027 leave year. My attendance LEAVE REMAINING 0 across 0 leave types WAITING ON SOMEONE 0 nothing out
  ok: My HR (their payslips and documents)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/group/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  screenshot e08-leaver-opens-the-directory-1440.png
  where the Directory left them (1440): /module/hrit-solutions/my-hr
  Directory (1440) text: G2G Agent KS <first> <last> employee HRMS Workflows Schedules Communication AI Stack Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph HRIT Management Intelligence Browse every module → Home > HRIT Management > My HR Your last working day was 27 Dec 2026. You can still open your payslips and documents until 26 Jan 2027. My 
  ok: the Directory (closed to them)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/group/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/documents
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/documents/folders/tree
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/documents
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/documents/folders/tree
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  screenshot e08b-leaver-documents-1440.png
  documents (1440) path after 6 s: /documents
  documents (1440) path after 12 s: /documents (the same path twice means no loop)
  documents (1440) text: G2G Agent KS <first> <last> employee PLATFORM SERVICES Workflows Schedules Communication AI Stack Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph Intelligence Browse every module → Home Document Library Upload anything, and find it later by what's written inside it — not just its name. Generate Form 16 Upload All categori
  ok: the document library (their own documents)

## the person who left, behind Door 1 (390 px)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/group/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  screenshot e07-leaver-my-hr-390.png
  My HR (390) path: /module/hrit-solutions/my-hr
  My HR (390) text: G2G GapstoGrowth HRMS Platform HRIT Management My HR Agent KS <first> <last>, account menu HRMS Workflows Schedules Communication AI Stack Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph HRIT Management Intelligence Browse every module → Home > HRIT Management > My HR Your last working day was 27 Dec 2026. You can still open your payslips and documents until 26 Jan 2027. My HR Your leave, your pay and your documents — for the 2026–2027 leave year. My attendance LEAVE REMAINING 0
  ok: My HR (their payslips and documents)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/group/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  screenshot e08-leaver-opens-the-directory-390.png
  where the Directory left them (390): /module/hrit-solutions/my-hr
  Directory (390) text: G2G GapstoGrowth HRMS Platform HRIT Management My HR Agent KS <first> <last>, account menu HRMS Workflows Schedules Communication AI Stack Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph HRIT Management Intelligence Browse every module → Home > HRIT Management > My HR Your last working day was 27 Dec 2026. You can still o
  ok: the Directory (closed to them)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/group/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/documents
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/documents/folders/tree
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/documents
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  [leaver] 403 /api/documents/folders/tree
  [leaver] console error: Failed to load resource: the server responded with a status of 403 (Forbidden)
  screenshot e08b-leaver-documents-390.png
  documents (390) path after 6 s: /documents
  documents (390) path after 12 s: /documents (the same path twice means no loop)
  documents (390) text: G2G GapstoGrowth HRMS Platform HRIT Management Agent KS <first> <last>, account menu PLATFORM SERVICES Workflows Schedules Communication AI Stack Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph Intelligence Browse every module → Home Document Library Upload anything, and find it later by what's written inside it — not jus
  ok: the document library (their own documents)

## Run 3: "Switch off login", the person who left with the login off, Directory, Master Setup (first attempt)
## HR at 1440 px: the second door
  screenshot e01-offboarding-register-1440-door2.png
  screenshot e01b-case-overview-1440-door2.png
  ok: open the exit case
  screenshot e09-switch-off-question-1440.png
  question (door 2): Switch off the login of <first> <last>? They will not be able to sign in. Nothing is deleted. Cancel Switch off login
  screenshot e10-after-switch-off-1440.png
  card after (door 2): Access after leaving Work access Closed Closed on 30 Dec 2026 by Admin User Work access is already closed. Login Off Switched off on 30 Dec 2026 by Admin User The login is already switched off. After the last working day, a person can only open their own payslips and documents, for 30 days. After that their login is switched off. The exit has not been withdrawn. The login of <first> <last> is switched off.
  ok: Switch off login (the question, then the card)

## the person who left, login off (1440 px)
  [leaver] 401 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/group/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  FAILED: My HR sends them to the login page with a plain sentence: page.waitForURL: Timeout 120000ms exceeded.

## the person who left, login off (390 px)
  [leaver] 401 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/group/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/notifications/unread-count
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  [leaver] 401 /api/platform/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  FAILED: My HR sends them to the login page with a plain sentence: page.waitForURL: Timeout 120000ms exceeded.

## HR, the Directory (1440 px)
  screenshot e12-directory-default-1440.png
  default list mentions the person who left: true
  ok: default list (current employees)
  screenshot e13-directory-former-only-1440.png
  former only mentions the person who left: true
  former only text: Active Headcount 0 1 inactive · 1 shown Incomplete Contact 0 Missing an email or a mobile number Unassigned 0 Not in any department No Job Role 0 Blocks competency and learning assignment Total Employees 1 matching member Refresh Import Export Add Employee Search Employee Center All Department All Job Role All Status All Show Former employees only EMPLOYEE CENTER DEPARTMENT JOB ROLE STATUS ACTION <first> <middle> <last>
  ok: former employees only

## HR, Master Setup: leaving the company (1440 px)
  screenshot e14-master-setup-leaving-1440.png
  Master Setup text (1440): G2G AU Admin User administrator PLATFORM SERVICES Workflows Schedules Communication AI Stack Audit log Help guide Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph Platform Services Intelligence Browse every module → Platform services Setup and configuration Master setup Set how this organisation works, in plain words: leave, and then the other policies each module follows. See who a change reaches before you save it. Live
  ok: open the area

## HR, Master Setup: leaving the company (390 px)
  screenshot e14-master-setup-leaving-390.png
  Master Setup text (390): G2G GapstoGrowth HRMS Platform Main Dashboard Organizational Management Sales & Marketing Intelligence Capability Intelligence Talent Management LMS HRIT Management Task Management AU Admin User, account menu PLATFORM SERVICES Workflows Schedules Communication AI Stack Audit log Help guide Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph Platform Services Intelligence Browse every module → Platform services Setup and configuration Master setup Set how this organisation works, in plain words: leave, and then the other policies each module follows. See who a change reaches before you save it. Live
  ok: open the area

## Run 4: the Directory and Master Setup again, with proper waits
## HR, the Directory (1440 px)
  screenshot e12-directory-default-1440.png
  "Current employees" (the default) lists the person who left: false
  ok: default list (current employees)
  screenshot e13-directory-former-only-1440.png
  "Former employees only" lists the person who left: true
  "Former employees only" text: Active Headcount 0 1 inactive · 1 shown Incomplete Contact 0 Missing an email or a mobile number Unassigned 0 Not in any department No Job Role 0 Blocks competency and learning assignment Total Employees 1 matching member Refresh Import Export Add Employee Search Employee Center All Department All Job Role All Status All Show Former employees only EMPLOYEE CENTER DEPARTMENT JOB ROLE STATUS ACTION <first> <middle> <last>
  ok: former employees only
  screenshot e14-directory-include-former-1440.png
  "Include former employees" lists the person who left: true
  ok: current and former together

## HR, Master Setup: leaving the company (1440 px)
  screenshot e15-master-setup-leaving-1440.png
  Master Setup text (1440): Platform services Setup and configuration Master setup Set how this organisation works, in plain words: leave, and then the other policies each module follows. See who a change reaches before you save it. Live All settings Leaving the company Not set up Applies to: Everyone (4) History How long a person who has left can still open their payslips and documents, how one day of pay is worked out, and whether unserved notice is charged. Nothing is saved yet. Until you save, everyone works with the rules shown here. Use these values After the last working day Days a person can still open their payslips and documents after their last working day days Use a whole number from 0 to 365. On their last working day they work as usual. The day after, they can open only their own payslips and documents. When these days are over their login is switched off, and payroll and the attendance grid stop list
  ok: open the area (by its address, ?area=people.leaving_rules)

## HR, Master Setup: leaving the company (390 px)
  screenshot e15-master-setup-leaving-390.png
  Master Setup text (390): Platform services Setup and configuration Master setup Set how this organisation works, in plain words: leave, and then the other policies each module follows. See who a change reaches before you save it. Live All settings Leaving the company Not set up Everyone (4) · from 30 Dec How long a person who has left can still open their payslips and documents, how one day of pay is worked out, and whether unserved notice is charged. Nothing is saved yet. Until you save, everyone works with the rules shown here. Use these values After the last working day Days a person can still open their payslips and documents after their last working day days Use a whole number from 0 to 365. On their last working day they work as usual. The day after, they can open only their own payslips and documents. When these days are over their login is switched off, and payroll and the attendance grid stop listing th
  ok: open the area (by its address, ?area=people.leaving_rules)
