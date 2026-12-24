# The 12 reviewer notes against the owner's 14 points

Source: the Word file's 12 screenshots, each opened at full size on 23 Dec 2026 (copies stay outside the repo). The notes are in `_original/WORD-NOTES-AS-WRITTEN.md`. The screenshots come from the live site's demo organisation.

## The matrix

| Note | What the screenshot shows | Owner's point | What the note adds that the point does not say |
|---|---|---|---|
| 1 | Employee drawer > Personal Information > Address: five plain text boxes (Street Address, Address Line 2, City, State, Pincode). **No Country box at all.** The tab strip runs off the right edge ("Compe…") under a scroll bar. | 1 (also 2) | "Address input style as India". The reviewer tried "two to three times". India style means State, then City or district, then a 6-digit PIN, with a landmark. |
| 2 | Employee Directory page with the drawer open on **Jobrole Skill**: a list of 13 required skills (left), one skill's detail (right), two scroll bars inside each other, a "Save assessment" bar covering content, and two empty boxes "No specific knowledge items listed" and "No specific ability items listed" (the old K/A/B/A boxes). The drawer is about half the screen. | 2 and 5 | "Give why this menu, what is the use of this menu": each screen needs one short purpose line. The URL is `/module/organizational-management/user-management/employee-directory`. |
| 3 | Drawer > **Level of Responsibility**: a blue gradient banner "Level 3: Apply", a drop-down that reads **Level 7** while the banner says Level 3, a "Save level" button, three inner tabs (Description and Notes, Responsibility Attributes, Business Skills). | 7 | **The note is about this tab, not Job Role Tasks.** "Can we add here multiple responsibilities" and "is this for view purpose only or can we use it somewhere else": it asks for several levels or responsibilities per person, and for the purpose. |
| 4 | Drawer > **Competency**: "2 competencies required by this role", a red chip "1 mandatory item below target", rows with green "Met · L3.5" and amber "L2.4 · gap 0.6" chips and a "MANDATORY" tag. | 5 and 8 | The reviewer asks for **"Job role skill" and "Competency" together**, and for a description of the colour codes (green, amber, red, MANDATORY). Points 5 and 8 name other pairs, so the owner decides which pair is meant. |
| 5 | Drawer > Personal Information > **Reporting**: a Reporting Manager drop-down and a Reporting Method text box with the hint "e.g., Direct, Matrix". | 11 | A drop-down, "connected when we are giving report". |
| 6 | Drawer > Personal Information > **Additional Details**: "T-Shirt Size" and "Emergency Contact Number", both tenant custom fields ("configured under Platform Services > Fields Configuration"). | 12 | The only emergency contact today is one custom number. It has no name and no relationship. The reviewer wants Mother, Father, Wife, Sister, Brother, Guardian. |
| 7 | Drawer > Personal Information > **Attendance and Schedule**: seven days with working-day ticks and start and end times (Mon to Fri, 09:00 to 18:00), "Monday's start time is what attendance reports compare against for lateness". The header says "Early Shift 08:00–16:30". | 3 | Combine with the other Attendance menu; "put shift management here"; show attendance "in multiple tabs, which is the next tab". **The header's shift (08:00) and the schedule (09:00) disagree on one screen.** |
| 8 | The page `/organization/setup` ("Set up your organisation", 6 of 7 done). | outside the 14 | Guided Setup belongs in Onboarding. **Owner: already done.** |
| 9 | Organisation Profile > Sister Companies: two cards (RK Infratel, triz innovation Pvt Ltd) and only an "Add Sister Company" button. | 13 | Edit and delete. |
| 10 | Organisation Profile > "Organization Structure Preview" (root plus seven departments, "led by …"), ending with "Full interactive view available under Department Management". | 14 | "We already have structure on the next tab". |
| 11 | Organisation Profile page, tabs Profile, Centers, Structure, and the sidebar tree: Guided Setup, Organization Setup (Organization Profile, Department Management, Shift Master, Centers, My Department Documents), User Management, Compliance and Discipline, Readiness Gates. | outside the 14 | One-time set-up in a single tab. **Owner: already done.** Plus the sidebar order, which the owner turned into task (c). |
| 12 | The Sales and Marketing sidebar (Command Center, GTM > Market Signals, Playbooks, Marketing, Sales) beside the Organisation tree. | outside the 14 | Make the sub-menu design the same everywhere. **Owner (c): reorder in `tblmenumaster_g2g`.** What differs on screen: Organisation's second-level rows carry icons (Organization Setup, User Management, Compliance and Discipline) and some do not (Guided Setup, Readiness Gates); Sales' second-level rows carry none. |

## Notes outside the 14 points

Notes 8, 11 and 12. The owner has answered all three (23 Dec): 8 and 11 are done; 12 is the sidebar reorder (task W in `00-PROGRESS.md`).

## Points with no reviewer note

4 (Upload Documents), 6 (Job Role Tasks), 9 (Certificates), 10 (Transfer History and History). They stand on the owner's text alone.

## More problems the screenshots show (not in the owner's list)

1. Level of Responsibility: the drop-down shows Level 7 while the banner shows Level 3 (note 3).
2. Attendance: the header's shift hours and the schedule's hours disagree (note 7).
3. Organisation Profile, Registered Address: the screen reads City "Adajan Patiya", State "Surat", Postal code "Gujarat". The labels and values are shifted by one. The phone shows "+91 +91" with no number. The email is empty. To check in the code whether this is a display fault or the stored data.
4. The word "Direct Deposit" is a US payroll term. The sub-section is already known to be inert (the server drops its fields). It needs a decision: a real bank-details form, or remove it.
5. Spelling in the product is mixed: "Organization" in the sidebar and page titles against "Organisation" in the owner's text; "Center" against "centre". The label review fixes one convention for the drawer. Decision recorded in `DESIGN-LEDGER.md`.
6. The drawer's tab strip scrolls sideways and hides the last tabs. Eleven tabs is too many for one row.

## Questions for the owner this raises

1. Which pair does the reviewer mean in note 4, and how should the pairs sit together? Recommendation: one top tab "Skills and competencies" with two inner tabs, "Competencies" (merged with Capability Progress) and "Skills". The Skills tab is renamed. This satisfies points 5 and 8 and note 4 together.
2. What does "multiple responsibilities" mean in note 3? Either several levels of responsibility per person, or several responsibility statements per job role. The screenshot is the Level of Responsibility tab.
