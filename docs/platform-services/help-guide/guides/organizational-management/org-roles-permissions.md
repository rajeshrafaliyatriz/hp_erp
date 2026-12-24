---
slug: org-roles-permissions
title: Give a role access to a screen
module_link: /module/organizational-management
place_link: /module/organizational-management/user-management/role-and-permissions
content_type: task
required_link: /module/organizational-management/user-management/role-and-permissions
summary: Create a role, tick the screens it may open and what it may do there, and save.
status: published
roles: Administrator
flow:
  - Open Role and Permissions
  - Add a role
  - Find the screen
  - Tick what it may do
  - Save Changes
order: 60
verified: 2026-12-24
verified_commit: hp_erp@613bcf42f g2gv0@3376a0d3
---

## Before you start
- You are signed in as an Administrator. Everyone else can read this screen but not change it.
- Know which screen the role needs and whether people in it only look (View) or also add, edit or delete.

## Example values
- **Role Name** (required): `Project Coordinator`
- **Description**: `Keeps project tasks moving`
- **Search screens**: `My Tasks`

## Steps
1. The sidebar shows only icons at first. Select the building icon (Organizational Management), open **User Management**, then select **Role & Permissions**.
   ![Role & Permissions, with the Access Roles list on the left](shots/org-roles-permissions/01-roles.png)
2. In the **Access Roles** list, select **Add**.
3. Type the name in **Role Name** and a short line in **Description**.
   ![The Add New Role window](shots/org-roles-permissions/03-add-role.png)
4. Select **Save Role**. The new role opens with no screens granted.
5. Type the screen name in **Search screens**.
6. After the search the module that holds the screen is already open: if its rows are hidden, open the module first (a click on an open module closes it). Then tick **View** on the row of the screen.
   > View is what puts a screen in this role's sidebar. Tick **Add**, **Edit** or **Delete** only when people in the role may do that on the screen.
   ![View ticked on the screen's row](shots/org-roles-permissions/06-matrix.png)
7. Select **Save Changes**.

## Expected result
The button turns to **Saved** and the header count goes from 0 to 2: the screen and the module that holds it are both granted. People who hold this role now have that screen in their sidebar.

## Next
[Start here: tasks, projects and workstreams](task-start-here)
