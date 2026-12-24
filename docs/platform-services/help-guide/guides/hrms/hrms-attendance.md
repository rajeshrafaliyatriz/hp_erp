---
slug: hrms-attendance
title: Punch in and punch out
module_link: /module/hrit-solutions
place_link: /module/hrit-solutions/attendance-management/attendance-tracking
content_type: task
required_link: /module/hrit-solutions/attendance-management/attendance-tracking
summary: Record the start and end of your working day on Attendance Tracking and find it again in your recent attendance.
status: published
roles: Administrator, HR Manager, Employee
order: 30
flow:
  - Open Attendance Tracking
  - Choose where you work
  - Punch In
  - Punch Out
  - Check Recent Attendance
verified: 2026-12-24
verified_commit: hp_erp@613bcf42f g2gv0@3376a0d3
---

## Before you start
- Your role must have the Attendance Tracking screen. As shipped, the Employee role sees only the Main Dashboard, so there is no HRIT Management icon in the sidebar until an administrator gives that role the screen in Role & Permissions. If **Attendance Tracking** is not listed under Attendance Management, ask your administrator to do that.
- Punch In and Punch Out write a real record with the time of the click, one row for each day. The time is read from the clock of the computer you are using (the screen sends it), not from the server: if that clock is wrong, the punch time is wrong too. This screen has no button to undo a punch. Once a day has both a punch in and a punch out, **Punch In** is refused for that day (the screen says the day is already recorded as worked and asks for a correction request): use **Regularize Attendance** to correct a day. This guide does not cover it.
- Without a working week, the screen says "No shift set" and "No roster configured": it still records your punches, but lateness cannot be worked out. A working week is set on the employee's record (see the guide on adding an employee), or a person asks for one in **My Office Hours** and HR approves it.

## Steps
1. The sidebar shows only icons at first. Select the icon with two people (HRIT Management), open **Attendance Management**, then select **Attendance Tracking**.
   ![Attendance Tracking before the first punch](shots/hrms-attendance/01-first-view.png)
2. In **Today's Attendance** choose where you are working from: **Office**, **Home** or **Field**. **Office** is already chosen. Changing it before you punch in costs nothing; it only decides what the punch records.
3. Select **Punch In**. The button turns into **Punch Out**, the screen shows your punch-in time and counts the time worked.
   > If a red box with a message and the words "Try again" appears instead, "Try again" only loads the screen again: it does not punch. Look at the message, then select **Punch In** once more.
   ![After Punch In](shots/hrms-attendance/03-punched-in.png)
4. At the end of the day select **Punch Out**. The button reads **Punch In** again and the total hours of the day replace the running count.
   ![After Punch Out](shots/hrms-attendance/04-punched-out.png)
   ![Pressing Punch In again on the same day is refused](shots/hrms-attendance/06-refused.png)
5. Reload the page and look under **Recent Attendance**: today's row is there with the punch-in and punch-out times, the total hours and where you worked from.
   ![Today in Recent Attendance](shots/hrms-attendance/05-recent.png)

## Expected result
Today's punch-in and punch-out times are shown in **Today's Attendance** and as a row under **Recent Attendance**, and they are still there after a reload.

## Next
[Apply for leave and approve it](hrms-leave-request)
