---
slug: org-employees
title: Add and manage an employee
module_link: /module/organizational-management
place_link: /module/organizational-management/user-management/employee-directory
content_type: task
required_link: /module/organizational-management/user-management/employee-directory
summary: Add a person, give them a role in the product, and pass on their set-password link.
status: published
roles: Administrator, HR Manager
flow:
  - Open Employee Directory
  - Add Employee
  - Personal details
  - Employment
  - Attendance
  - Create Employee
order: 50
verified: 2026-12-23
verified_commit: hp_erp@4a65c8c5f g2gv0@a1b92085
---

## Before you start
- You are signed in as an Administrator or an HR Manager.
- The employee's department already exists (see the department guide). Job roles are created under Capability Intelligence, Capability Model, Roles, Tasks & Skills.
- Use the person's own work email: the screen creates their login from it. The address must be new in G2G: one that anybody has used before, even a person who is now suspended, is refused.

## Example values
- **First Name** (required): `Asha`
- **Last Name** (required): `Patel`
- **Corporate Email** (required): `asha.patel@g2g-demo.example`
- **Center** (required when your organisation has centres): `Adajan`
- **Department**: `Sales`
- **User Profile** (required): `Employee`
- **How their week is set**: `Set later`
- Everything else on the form (Middle Name, Suffix, Phone Number, Date of Birth, Job Role, Level of Responsibility, Joined Date, Experience, Address, Reporting & Bank): leave as it is

## Steps
1. The sidebar shows only icons at first. Select the building icon (Organizational Management), open **User Management**, then select **Employee Directory**.
2. Select **Add Employee**.
3. On **Personal Details**, fill in **First Name**, **Last Name** and **Corporate Email**. **Gender** already says Male: change it if it is wrong. Leave Middle Name, Suffix, Phone Number and Date of Birth empty, they are optional.
   ![Personal Details](shots/org-employees/03-personal.png)
4. Select **Next Step**.
5. On **Employment**, choose the **Center** (it is required when your organisation has centres), then the **Department**. **Job Role** says "This department has no job roles yet" when the department has none: leave it empty. **Employee Number** is already filled with the next free number: keep it (clear it and the next number is used automatically). Leave Level of Responsibility, Joined Date and Experience empty.
6. Choose the **User Profile**, the person's role in the product: it decides which screens this person can open.
   ![The Employment step](shots/org-employees/06-employment.png)
7. Select **Next Step** three times to pass **Address** and **Reporting & Bank**, which are optional, and reach **Attendance**.
8. On **Attendance**, under "How their week is set", choose **A shift**, **Custom hours** or **Set later**. The screen opens on the choice that fits your organisation (a default shift, a working week that most people already have, or neither), so look at which one is on. For this guide choose **Set later**: the screen says "No hours are set", and the person's schedule reads "Not set" until someone sets it. Select **Next Step**.
   ![The Attendance step with Set later chosen](shots/org-employees/08-attendance.png)
   > To give the person hours now: **A shift** shows a **Shift** list to choose from; **Custom hours** shows the week, where you tick the working days and set the hours, or tick **Monday** and select **Apply Monday to Tue–Fri** to give Tuesday to Friday the same hours. With **Custom hours** the form will not go further until at least one working day is ticked: it stays on **Attendance** and says "Select at least one working day." That red line stays on the screen after you tick a day; it goes when you move on.
9. On **Review**, check the details (under Attendance it says Schedule, Not set) and select **Create Employee**.
   > If your organisation has email switched on, the person is emailed a link to set a password. If not, the screen shows the link once: copy it and send it to them yourself. It works once and expires after 24 hours.
10. Find the new person in the list: type their name in **Search Employee**. Reload the page and search again to see that the person was kept.
   ![The new person in the Employee Directory](shots/org-employees/10-new-person.png)

## Expected result
A notice says the employee was created, and **Asha Patel** appears in the Employee Directory with the center and department you chose, the word "No role" (it means no Job Role was chosen; the User Profile you picked is separate) and the status Active. The person stays in the list after a reload.

## Next
[Give a role access to a screen](org-roles-permissions)
