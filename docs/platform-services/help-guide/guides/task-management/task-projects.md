---
slug: task-projects
title: Create a project and its workstreams
module_link: /module/task-management
place_link: /module/task-management/projects-and-workstreams
content_type: task
required_link: /module/task-management/projects-and-workstreams
summary: Start a project in four short steps, then split it into workstreams that its tasks belong to.
status: published
roles: Administrator
flow:
  - Open Projects and Workstreams
  - New Project
  - Basics and governance
  - Timeline
  - Finalize Project
  - Add workstreams
order: 10
verified: 2026-12-24
verified_commit: hp_erp@613bcf42f g2gv0@3376a0d3
---

## Before you start
- You are signed in as an Administrator. Other roles can use this screen only if an Administrator has given them rights to it.
- The person who will lead the project exists in the Employee Directory.
- Task Management is switched on for your organisation. If it is not, there is no clipboard icon in the sidebar; ask your administrator to switch it on on the Modules screen.

## Example values
- **Project Name** (required): `Customer Support Revamp`
- **Executive Summary** (required): `Cut the average reply time to one day`
- **Project Manager (Lead)** (required): `Demo Employee 01 (branch2)`
- **Start Date** (required): `today`
- **Target End Date** (required): `three months later`
- **Name**: `Ticket Triage`

## Steps
1. The sidebar shows only icons at first. Select the clipboard icon (Task Management), then select **Projects & Workstreams**.
2. Select **New Project**.
3. On **Basics**, type **Project Name** and **Executive Summary**, then select **Continue**.
   ![The Basics step](shots/task-projects/03-basics.png)
4. On **Governance**, choose the **Project Manager (Lead)**, then select **Continue**.
5. On **Timeline & Scope**, the **Start Date** and **Target End Date** boxes are empty and each opens a small calendar. Choose today in **Start Date**; in **Target End Date** select the arrow to the next month three times and choose the same day. **Continue** only works once both dates are set. Then select **Continue**.
   ![The Timeline & Scope step with both dates chosen](shots/task-projects/05-timeline.png)
6. On **Compliance**, select **Finalize Project**.
7. Open the project from the list and select the **Workstreams** tab.
8. Select **New**, type the **Name** of the workstream (the **Code** is filled in for you, `WS01`), then select **Create workstream**. The button stays pale until a name is typed.

## Expected result
The project appears in the **Projects & Workstreams** list, and the new workstream is listed under the **Workstreams** tab of that project.

## Next
[Create a task and assign it](task-create-assign)
