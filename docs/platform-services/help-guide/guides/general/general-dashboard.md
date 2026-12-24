---
slug: general-dashboard
title: Read the Main Dashboard
module_link: /dashboard
module_name: Main Dashboard
place_link:
content_type: start_here
required_link:
summary: What the Main Dashboard shows an administrator, how to narrow it to a department or centre, and which parts stay empty until you add data.
status: published
roles: Administrator, HR Manager
order: 0
flow:
  - Open the dashboard
  - Do what is next
  - Narrow the figures
  - Read the cards
  - Follow a link
  - Read the other blocks
  - Use Quick Actions
verified: 2026-12-23
verified_commit: hp_erp@4a0660a02 g2gv0@d8770f03
---

## Before you start
- This is the dashboard an Administrator or HR Manager sees. People in other roles see a dashboard of their own: their tasks, their capability, their learning and their HR record.
- A figure comes from your organisation's own records. Where there are none yet, the card says so instead of showing a made-up number.

## Example values
- **Department**: `Sales`

## Steps
1. The sidebar shows only icons at first. Select **Main Dashboard**, the first icon (four small squares).
   ![The top of the Main Dashboard](shots/general-dashboard/live-01-top.png)
2. If your organisation still has setup steps open, a block called **What to do next** lists them: select the button on a row to go to its screen, or **See all setup steps** for the full list.
3. At the top choose a **Department**, for example `Sales`, then select **Refresh**: the cards now count only that department. **Center** works the same way. **All Units** is switched off: this organisation records no business units.
   > If two departments have the same name (for example one at each centre), the name is listed twice and the list does not say which is which: pick either.
4. Read the six cards: **Total Employees**, **Attendance Today**, **Pending Approvals**, **Overdue Tasks**, **Compliance Rate** and **Blocked Tasks**. A card that shows a dash has no data yet and says why: **Attendance Today** fills once people punch in or an attendance import runs, and **Compliance Rate** needs certification requirements defined under Capability Intelligence.
5. In **Action Center**, each row counts work that is waiting, such as **Leave Requests** or **Blocked Tasks**. A row opens its screen when your organisation uses that module. **View All Actions** stays greyed out: there is no combined approvals screen yet.
   ![Action Center](shots/general-dashboard/live-05-action-center.png)
   > **Leave Requests** opens the leave screen. A row whose module your organisation does not use does nothing and shows no message: **Blocked Tasks** is such a row when Task Management is not switched on.
6. Read **Intelligence** for things the system noticed in your records, and **Open in Organization** on a card to fix it.
7. Scroll down. Each block below **Intelligence** covers one area and links to its screen: **Talent Acquisition Funnel**, **Learning Progress Overview**, **Upcoming Events**, **Module Summary**, **Recent Activity**, **Top Departments by Headcount** and **HR workflows**. A block with nothing to show says so (**Upcoming Events**: "Nothing is scheduled.").
   > **Top Departments by Headcount** counts departments that share a name together. **HR workflows** holds workflows that do steps for you on their own: the strip "The clock is running." is the product's check that the scheduler which starts them is working, and the list says "No workflows yet" until one is made.
   ![The HR workflows block: the strip says The clock is running](shots/general-dashboard/live-07-workflows.png)
8. Use **Quick Actions** to jump to a screen. **Request Approval** is greyed out because no approval-request screen exists yet; raise the request from the module it belongs to.
   ![Quick Actions](shots/general-dashboard/live-08-quick-actions.png)

## Expected result
You know what needs attention today and can open the screen that handles it.

## Next
[Start here: set up your organisation](org-start-here)
