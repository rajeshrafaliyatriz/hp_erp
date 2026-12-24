---
slug: org-departments
title: Create and manage departments
module_link: /module/organizational-management
place_link: /module/organizational-management/organization-setup/department-management
content_type: task
required_link: /module/organizational-management/organization-setup/department-management
summary: Add a department with its head, activate it, and know where to change or remove it later.
status: published
roles: Administrator, HR Manager
flow:
  - Open Department Management
  - Add Department
  - Basics
  - Head
  - Review
  - Finish and activate
order: 30
verified: 2026-12-21
verified_commit: hp_erp@c82cbad44 g2gv0@bd2d9c8c
---

## Before you start
- You are signed in as an Administrator or an HR Manager.
- The person who will lead the department already exists in the Employee Directory (optional: you can assign a head later).

## Example values
- **Department name** (required): `Customer Support`
- **Code**: `CS`
- **Description**: `Answers customer questions`

## Steps
1. The sidebar shows only icons at first. Select the building icon (Organizational Management), open **Organization Setup**, then select **Department Management**.
2. Select **Add Department**.
3. On the **Basics** step, type the name in **Department name**.
4. Fill in **Code** and **Description** if you want them, or choose a **Center** or a **Parent department**.
   ![The Basics step](shots/org-departments/04-basics.png)
5. Select **Save & continue**.
   > The department now exists but stays **Inactive** until the last step. If you close the window now, choose **Finish later**: it is kept in the list as Inactive.
6. On the **Head** step, select the person who will lead the department. The step is optional: you can assign a head later.
   ![The Head step](shots/org-departments/06-head.png)
7. Select **Next** four times. It takes you from **Head** through **Job Roles**, **Employees** and **Documents**, which are optional, to **Review**.
8. On the **Review** step, check the name, head and description.
9. Select **Finish & activate**.
10. To change or remove it later, open the **Department actions** menu on its row in the list.
   ![The Department actions menu](shots/org-departments/10-row-menu.png)

## Expected result
The page shows "Department created and activated." and **Customer Support** appears in the department list as Active, with its head.

## Next
[Add and manage an employee](org-employees)
