---
slug: task-my-tasks
title: Add a task for yourself in My Tasks
module_link: /module/task-management
place_link: /module/task-management/my-tasks
content_type: task
required_link: /module/task-management/my-tasks
summary: Type one line to add a task to your own list, find it again, and move it to In Progress.
status: published
roles: Administrator
flow:
  - Open My Tasks
  - Type the task
  - Add it
  - Find it in the list
  - Change its status
order: 15
verified: 2026-12-23
verified_commit: hp_erp@5436b3b44 g2gv0@36f2fe15
---

## Before you start
- This adds a task for yourself. To give a task to someone else, use Assign Task on the Task Management Dashboard.
- Your role needs View on **Task Management** and on **My Tasks**. If you do not see the clipboard icon in the sidebar, or **My Tasks** is not listed under it, ask an administrator to give your role View on both in Role & Permissions.

## Example values
- **Add a task for today… press Enter** (required): `Call the vendor about the invoice`
- **Remarks** (required): `Started the call list`

## Steps
1. You can start from any screen. The sidebar shows only icons at first: select the clipboard icon with a tick (Task Management), then select **My Tasks**.
   > When you have no tasks yet, the four counters (**Due Today**, **On Hold**, **In Progress**, **Completed**) read 0 and the list says "No tasks match the selected filters."
   ![My Tasks before the first task](shots/task-my-tasks/01-first-view.png)
2. Click the box that reads **Add a task for today… press Enter** and type the task.
   ![The task typed in the bar](shots/task-my-tasks/02-bar.png)
3. Select **Add**, or press Enter. The **Add** button stays pale blue until you have typed something. A green notice says "Task added."
4. Reload the page. **All Tasks** is already selected: the new task is in the list. **Assigned By** shows you, **Department** and **Start Date** show a dash, **Due Date** is today, **Priority** is Medium and **Status** is PENDING.
   ![The task in the All Tasks list](shots/task-my-tasks/04-list.png)
5. Select the task's title. A panel opens on the right with the task's details; at the top are its number, its status and the buttons **Edit / Reassign** and **Ask for more time**.
   ![The task panel](shots/task-my-tasks/05-panel.png)
6. At the top of the panel select the status badge, **PENDING** (it has a small arrow). A small window offers **PENDING**, **IN-PROGRESS**, **ON HOLD** and **COMPLETED**: choose **IN-PROGRESS**, type a remark in **Remarks (required)** and select **Confirm**. If you leave the remark empty the screen says "Say why the status is changing."
   ![Choosing the new status](shots/task-my-tasks/06-status-menu.png)
7. Close the panel. The **In Progress** counter now reads 1 and the **Status** of the row says IN PROGRESS.
   ![The counters and the row after the change](shots/task-my-tasks/07-cards.png)

## Expected result
A green notice says "Task added.", the task is in **All Tasks** after a reload, and after step 6 it has the status IN PROGRESS and the **In Progress** counter shows it. The task is due today and has priority Medium, unless your organisation has set working hours for the priority Medium in Master Setup (then the due date follows those hours). This quick bar sets nothing else: to give a task another due date or priority use **Edit / Reassign** in the task panel.

## Next
[Plan your week in the Task Calendar](task-calendar)
