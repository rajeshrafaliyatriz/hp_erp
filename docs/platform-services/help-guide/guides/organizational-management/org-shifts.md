---
slug: org-shifts
title: Create a work shift
module_link: /module/organizational-management
place_link: /module/organizational-management/organization-setup/shift-master
content_type: task
required_link: /module/organizational-management/organization-setup/shift-master
summary: SUPERSEDED DRAFT, DO NOT PUBLISH: the Shift Master dialog is gone; the screen redirects to the Shifts tab of Manage Employee Attendance.
status: draft
roles: Administrator, HR Manager
flow:
  - Open Shift Master
  - Add Shift
  - Name and times
  - Break and grace
  - Save the shift
order: 45
verified:
verified_commit:
---

## Before you start
- You are signed in as an Administrator or an HR Manager whose profile has the Shift Master screen. If **Shift Master** is not listed under **Organization Setup**, ask your administrator to give your profile that screen in Role & Permissions.
- Know the shift hours. An end time earlier than the start time means the shift runs past midnight.

## Example values
- **Shift Name** (required): `General Shift`
- **Code**: `GS`
- **Start Time** (required): `09:00` (already filled in)
- **End Time** (required): `18:00` (already filled in)
- **Break (minutes)**: `60` (already filled in)
- **Grace for late arrival (minutes)**: `10` (the box starts at 0: select the old text and type over it)

## Steps
1. The sidebar shows only icons at first. Select the building icon (Organizational Management), open **Organization Setup**, then select **Shift Master**. A new organisation sees "No shifts yet."
2. Select **Add Shift**.
3. Type the **Shift Name** and, if you want one, a **Code**.
4. **Start Time** and **End Time** already read 09:00 and 18:00. Change them only if your shift is different: type new hours into the box.
5. **Break (minutes)** already reads 60. In **Grace for late arrival (minutes)** select the 0 and type `10`. The grey line under the boxes shows the working time that results ("8h of working time" for these values).
   ![The Add Shift window filled in](shots/org-shifts/05-form.png)
6. Leave **Colour** and **Description** as they are (both are optional) and keep **Active** switched on, so the shift can be given to people.
7. Select **Add Shift** at the bottom of the window to save it.
8. Reload the page: the shift is still in the **Shift Master** list, with its times, its working hours and the status Active.
   ![The new shift in the list](shots/org-shifts/08-saved.png)

## Expected result
The window closes and the shift appears in the **Shift Master** list with the number of employees on it (0 at first). Nobody is on the shift yet: as the screen itself says, people are put on a shift from their profile in the Employee Directory.

## Next
[Add a centre](org-centers)
