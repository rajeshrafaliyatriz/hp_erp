# E and D: Master Setup > Leaving the company through the real API on dev, rolled back (2026-12-30 08:01 server time)

Administrator 1 of organisation 1.

GET areas: HTTP 200; the list carries `people.leaving_rules`: yes (title "Leaving the company", module talent)
GET area: HTTP 200; scopes ["organisation"]; settings: access_grace_days (whole, default 30, readers not sent to the screen), day_of_pay_basis (choice, default "calendar_days", readers not sent to the screen), recover_unserved_notice (choice, default "not_decided", readers not sent to the screen)

POST preview of {"access_grace_days":14,"day_of_pay_basis":"fixed_30","recover_unserved_notice":"basic"}: HTTP 200
- After the last working day: For 14 days after their last working day a person can still open their own payslips and documents, and nothing else. After that their login is switched off.
- One day of pay: One day of pay is a month's pay divided by 30, whatever the month.
- Notice not served: A person who resigns and does not serve all their notice is charged the days missing, at their basic pay per day. A person whose job is ended by the organisation is never charged.
- example `work`: If somebody's last working day is 18 Dec 2026, their work access closes on 19 Dec 2026. From then they can open only their own payslips and documents.
- example `login`: They can open their payslips and documents until 1 Jan 2027. Their login is switched off on 2 Jan 2027.
- example `day_of_pay`: In December 2026 (31 days) one day of pay is 1/30 of the month's pay, a fixed 30.

POST a version (organisation): HTTP 201
Read back by the code that obeys it, as of today (a version applies from its effective day, so as of an earlier day the defaults still answer): grace days 14, how a day is valued `fixed_30`, unserved notice `"basic"`; as of 18 Dec 2026: grace days 30 (the default).

POST a version with three mistakes: HTTP 422; the boxes named: ["access_grace_days","day_of_pay_basis","recover_unserved_notice"]

Rolled back: policy versions before 0, after 0.
