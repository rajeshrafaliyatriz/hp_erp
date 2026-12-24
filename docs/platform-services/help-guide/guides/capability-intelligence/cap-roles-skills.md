---
slug: cap-roles-skills
title: Create job roles, tasks and skills
module_link: /module/capability-intelligence
place_link: /module/capability-intelligence/capability-library
content_type: task
required_link: /module/capability-intelligence/capability-library
summary: Add a job role to the organisation's role catalogue, give it a task, and add a skill to the skill library.
status: published
roles: Administrator, HR Manager
flow:
  - Open Roles, Tasks & Skills
  - Add Job Role
  - Add Task
  - Add Skill
  - Check after a reload
verified: 2026-12-24
verified_commit: hp_erp@613bcf42f g2gv0@3376a0d3
---

## Before you start
- You are signed in as an Administrator or an HR Manager, and Capability Intelligence is switched on for your organisation. An HR Manager also needs the **Add** right on **Roles, Tasks & Skills** in Role & Permissions; without it, **Add Task** is refused with a message that ends in 403. If that happens, ask your administrator to give the role that right.
- The department already exists (see the guide on departments). The **Department** lists offer only existing departments.
- A job role has to exist before you can give it a task: a task is filed under a role by the role's name, and the **Job Role** list of the Add Task window offers only roles that exist.
- Job roles, tasks and skills are three separate lists. Adding a task or a skill does not change the role.

## Example values
- **Job Role** (required): `Customer Support Lead`
- **Department**: `Sales`
- **Status**: `Active`
- **Task** (required): `Reply to open customer tickets within one working day`
- **Title** (required, in Add Skill): `Ticket handling`

## Steps
1. The sidebar shows only icons at first. Click the **Capability Intelligence** icon (a page with a star), select **Capability Model**, then **Roles, Tasks & Skills**.
   ![The sidebar with icons only](shots/cap-roles-skills/01-sidebar.png)
   ![Roles, Tasks & Skills](shots/cap-roles-skills/01-library.png)
   > A new organisation starts with empty lists, so you may see fewer role cards than in the picture, or none.
2. On the **Job Role** tab select **Add Job Role**. A window opens.
3. Type the **Job Role**, then open **Department** and choose `Sales` (the list also offers "+ Add a new department..."; do not choose that one), and open **Status** and choose `Active`.
   ![The Add Job Role window](shots/cap-roles-skills/03-role-form.png)
   > Do not leave **Department** or **Status** on their first line ("Select department", "Select status"): the role is then saved with no department and no status, and it never shows up in the Job Title list when you open a job. Leave **Sub Department**, **Role Category**, **Description**, **More details** and **What this role requires** as they are: they are optional, and **What this role requires** needs competencies, which a new organisation does not have yet.
4. Select **Add Job Role** in the window. A notice says the job role was created and the role appears as a card.
5. Reload the page. The **Job Role** list of the Add Task window is read when the page opens, so a role you added a moment ago is not in it until you reload; the numbers on the tabs also keep their old values until then.
6. Open the **Job Role Task** tab and select **Add Task**. Type the **Task**, choose the **Department** first (the **Job Role** list stays empty until a department is chosen; the task itself is stored under the role, not the department), then choose the **Job Role**, and select **Add Task** in the window.
   ![The Add Task window](shots/cap-roles-skills/06-task-form.png)
7. Open the **Skill** tab and select **Add Skill**. Type the **Title**, open **Status** and choose `Active`, and select **Add Skill** in the window.
   ![The Add Skill window](shots/cap-roles-skills/07-skill-form.png)
8. Reload the page again and look at the three tabs.

## Expected result
After the reload, the **Job Role** tab lists `Customer Support Lead`, the **Job Role Task** tab lists the task `Reply to open customer tickets within one working day`, and the **Skill** tab lists `Ticket handling`. The numbers on the tabs count them, but a tab keeps its old number until the page is reloaded.

## Next
[Start here: roles, skills, gaps and development](cap-start-here)
