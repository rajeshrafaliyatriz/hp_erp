---
slug: hrms-leave-request
title: Apply for leave and approve it
module_link: /module/hrit-solutions
place_link: /module/hrit-solutions/leave-management/leave-requests
content_type: task
required_link: /module/hrit-solutions/leave-management/leave-requests
summary: Check who may decide leave, raise a leave request for one day on behalf of an employee, then open it and approve it.
status: published
roles: Administrator, HR Manager
order: 20
flow:
  - Check Roles & Access
  - Open Leave Requests
  - Apply Leave
  - Choose person, type and dates
  - Submit
  - Approve
verified: 2026-12-23
verified_commit: hp_erp@4a0660a02 g2gv0@d8770f03
---

## Before you start
- You are signed in as an Administrator or an HR Manager, so you can both apply for other people and decide requests. Nobody can decide their own request (the screen answers "You cannot decide your own leave request. Ask your approver."), so this guide applies for another person.
- Your organisation has at least one leave type. An administrator adds them in Leave Configuration (**Add Leave Type**); until then the **Leave Type** list is empty.
- Who may see and decide requests is set in a table on **Leave Configuration**, tab **Roles & Access**; steps 1 and 2 check it. The table is created the first time anybody opens that tab. Until then an administrator sees only their own requests (the list says 0 Requests even after you apply for somebody else) and cannot approve.
- A day that is a weekly off or a holiday is not counted, and a request made only of such days is refused. The dates must fall inside the leave year (April to March unless your organisation chose another) and must not overlap leave the person already has.
- An employee applies the same way for themselves, from **Leave Requests** or from **My HR**, if the employee's role has those screens; in the demonstration organisation the Employee role has none, so this guide is written for the administrator.

## Example values
- **Employee**: `Demo Employee 01 (branch1)` (leave it empty to apply for yourself)
- **Leave Type** (required): `Casual Leave`
- **Start Date** (required): a working day next week
- **End Date** (required): the same day, for one day of leave
- **Reason** (required, at least 3 characters): `Family function`

## Steps
1. The sidebar shows only icons at first. Select the icon with two people (HRIT Management), open **Leave management**, then select **Leave Configuration**. Select the tab **Roles & Access**.
2. Find the row of your role, for example **Administrator**. Its **Scope of Access** should read Organization and **Approve Leave** should be ticked: only then do you see everybody's requests and may decide them. If your role has less, tick **Approve Leave** and select **Save Changes**; otherwise leave the table as it is.
   ![The Roles and Access table](shots/hrms-leave-request/02-roles.png)
3. Select the HRIT Management icon again (the sidebar went back to icons), open **Leave management**, then select **Leave Requests**.
   ![The Leave Requests screen](shots/hrms-leave-request/03-list.png)
4. Select **Apply Leave**. A window opens on the right.
5. In **Employee** choose the person the leave is for. The box starts on "Apply for myself".
6. In **Leave Type** choose `Casual Leave`.
7. Pick the **Start Date** and the **End Date**: select each box (they read "Pick start date" and "Pick end date"), then the day in the calendar. **Duration** fills in by itself. The calendars open on the current month, the End Date calendar too: use their arrows to change the month. For half a day tick **Half Day** instead; the end date is then not needed and a box asks which half.
8. Type the **Reason**.
   ![The Apply Leave window filled in](shots/hrms-leave-request/08-apply.png)
9. Select **Submit Request**. The window closes, a notice says **Leave applied successfully**, and the request appears in the list with the status Pending.
   ![The request in the list](shots/hrms-leave-request/09-submitted.png)
10. Select the eye button on the request's row, named **View Demo Employee 01 (branch1) details**. A panel opens with the request's details and, at its foot, the buttons **Send Back**, **Cancel Request**, **Reject** and **Approve**.
    ![The request panel with the approval buttons](shots/hrms-leave-request/10-details.png)
11. Select **Approve**. The panel closes, a notice says **Leave request updated successfully**, and the status in the list changes to Approved. The **Approver** column fills in only after the approval, and **Submitted Date** stays "—" in the list.
    ![The approved request](shots/hrms-leave-request/11-approved.png)

## Expected result
The request is listed as Approved with the leave type, the dates and the approver, and it is still Approved after you reload the page. The **Leave Balance Snapshot** in the request panel shows the day as used. A pending request already counts against the balance, so approving it does not take a second day.

## Next
[Punch in and punch out](hrms-attendance)
