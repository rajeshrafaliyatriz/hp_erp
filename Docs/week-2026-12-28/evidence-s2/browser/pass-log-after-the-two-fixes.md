# Browser pass log, after the two front-end fixes

## The hand over box: opened, a person chosen, the question read, then cancelled (nothing moved)
## HR at 1440 px: the hand over box (opened and cancelled, never confirmed)
  screenshot e01-offboarding-register-1440-handover.png
  screenshot e01b-case-overview-1440-handover.png
  ok: open the exit case
  screenshot e16-handover-box-1440.png
  box: Hand over open tasks <first> <last> has 32 open tasks. Choose who takes over. Who takes over Choose a person Cancel Hand over Close
  screenshot e17-handover-question-1440.png
  question: Hand over 32 open tasks to Admin System User? Admin System User becomes responsible for each task. If a task cannot be moved, you will see which one and why. Cancel Hand over
  ok: Hand over open tasks: the box, a person, the question, Cancel

## The person who left, behind the first door, after the two fixes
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
  screenshot e08b-leaver-documents-1440.png
  documents (1440) path after 6 s: /module/hrit-solutions/my-hr
  documents (1440) path after 12 s: /module/hrit-solutions/my-hr (the same path twice means no loop)
  documents (1440) text: G2G Agent KS <first> <last> employee HRMS Workflows Schedules Communication AI Stack Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph HRIT Management Intelligence Browse every module → Home > HRIT Management > My HR Your last working day was 27 Dec 2026. You can still open your payslips and documents until 26 Jan 2027. My 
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
  screenshot e08b-leaver-documents-390.png
  documents (390) path after 6 s: /module/hrit-solutions/my-hr
  documents (390) path after 12 s: /module/hrit-solutions/my-hr (the same path twice means no loop)
  documents (390) text: G2G GapstoGrowth HRMS Platform HRIT Management My HR Agent KS <first> <last>, account menu HRMS Workflows Schedules Communication AI Stack Onboarding Process builder Field settings Master setup Decentralized Knowledge Graph HRIT Management Intelligence Browse every module → Home > HRIT Management > My HR Your last working day was 27 Dec 2026. You can still o
  ok: the document library (their own documents)

## The person who left with the login switched off, after the two fixes
## the person who left, login off (1440 px)
  [leaver] 401 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  screenshot e11-leaver-login-off-1440.png
  landed on (1440): /login
  login page text (1440): HEALTHCARE TECHNOLOGY REAL ESTATE EDUCATION ELECTRONICS MANUFACTURING RETAIL FINANCE GOVERNMENT G2G GapstoGrowth HRMS Platform Sign in Welcome back to your workspace. You have been signed out. Sign in again, or ask HR if you think this is a mistake. Email address Password Forgot password? Keep me signed in Sign in © 2026 Gaps to Growth
  ok: My HR sends them to the login page with a plain sentence

## the person who left, login off (390 px)
  [leaver] 401 /api/account/me
  [leaver] console error: Failed to load resource: the server responded with a status of 401 (Unauthorized)
  screenshot e11-leaver-login-off-390.png
  landed on (390): /login
  login page text (390): G2G GapstoGrowth HRMS Platform Sign in Welcome back to your workspace. You have been signed out. Sign in again, or ask HR if you think this is a mistake. Email address Password Forgot password? Keep me signed in Sign in © 2026 Gaps to Growth
  ok: My HR sends them to the login page with a plain sentence

## The Directory, with the Employee column covered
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

## The documents card behind Door 1 (stage "card"), with the Download pressed
## the documents card, behind Door 1 (1440 px)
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
  the card shows 3 Download button(s); "My attendance" drawn: 0; "Apply for leave" drawn: 0 (both must be 0 for a person who has left)
  screenshot e18-leaver-my-hr-filed-documents-1440.png
  pressing the first Download: a file arrived (.pdf, 162630 bytes)
  ok: the documents filed for them (a card on My HR)

## the documents card, behind Door 1 (390 px)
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
  the card shows 3 Download button(s); "My attendance" drawn: 0; "Apply for leave" drawn: 0 (both must be 0 for a person who has left)
  screenshot e18-leaver-my-hr-filed-documents-390.png
  pressing the first Download: a file arrived (.pdf, 162630 bytes)
  ok: the documents filed for them (a card on My HR)
