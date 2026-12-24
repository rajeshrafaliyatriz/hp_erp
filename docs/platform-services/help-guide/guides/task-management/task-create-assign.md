---
slug: task-create-assign
title: Create a task and assign it
module_link: /module/task-management
place_link: /module/task-management/task-management-dashboard
content_type: task
required_link: /module/task-management/task-management-dashboard
summary: Give a task to a person with an observer, a due date and a priority, then find it in the Tasks list of the dashboard.
status: published
roles: Administrator
flow:
  - Open the dashboard
  - Select Assign Task
  - Choose who
  - Describe the task
  - Set the due date and priority
  - Assign task
order: 20
verified: 2026-12-23
verified_commit: hp_erp@5436b3b44 g2gv0@36f2fe15
---

## Before you start
- You are signed in with a role that may assign tasks. Employees add their own tasks in **My Tasks** instead.
- The **Department** list on the form is built from job roles: a department appears in it only when it has at least one job role. If your department is not in the list, open Department Management, open the department, select the **Job Roles** tab and add a role with **Add role**. An empty entry in the list does no harm as long as your department is listed too.
- The person already exists in the Employee Directory and belongs to that department.

## Example values
- **Department** (required): `Sales`
- **Assign To** (required): `Demo Employee 01 (branch2)`
- **Observer** (required): filled in from the person's supervisor when they have one; otherwise choose anyone
- **Task Title** (required): `Call back the three open complaints`
- **Repeat Once in every** (required): `1 day` (already chosen)
- **Repeat until** (required): `three days from today` (pick it in the calendar or type it)
- **Start date** (required): today (already filled in)
- **Task priority** (required): `Medium` (already highlighted)

## Steps
1. The sidebar shows only icons at first. Select the clipboard icon with a tick (Task Management), then select **Task Management Dashboard**.
2. Select **Assign Task**. A window called **New Assignment** opens.
3. Under **Assign to**, choose the **Department**. The people of that department appear under **Assign To** as a list with tick boxes: tick the person. (**Job Role** is optional; it narrows the people and offers the role's standard tasks.)
4. Check the **Observer**: the person who follows the work. It is filled in from the assignee's supervisor. When nobody is mapped as the person's supervisor the screen says so and the box is empty: choose one.
   ![Assign to and Observer filled in](shots/task-create-assign/04-assign-to.png)
5. Under **Task Title**, select **Custom task**, then describe the work in the box. (Select **From job role** instead to pick a standard duty of the person's job role.)
6. Under **Schedule**, set **Repeat until** to the day the work is due. The box starts empty: pick the day with the calendar button in the box, type it in the order the box shows (day-month-year in the picture), or select **+1 week**, **+2 weeks** or **Month end** under it.
   > **Start date** is already today and cannot be later than the **Repeat until** day. Leave **Repeat Once in every** at 1 day: this window saves one task for each person you ticked and gives it the **Repeat until** day as its due date; it does not make a copy for every day in between.
7. Scroll down in the window until you see **Task priority**. It is a row of four buttons, **Urgent**, **High**, **Medium** and **Low**, and **Medium** is already highlighted: select another one if the work is more or less urgent.
   ![The Schedule section down to Task priority](shots/task-create-assign/07-schedule.png)
   > The other boxes are optional: **Start time**, **End time** and **Task Description**. The tick box **Also save to the Job Role Task library** needs a job role. **Autofill details** asks an AI service to fill in boxes from the title: this guide does not use it. **Bulk Tasks** and **Upload Bulk Task** are for many tasks at once.
8. Select **Assign task** at the bottom of the window. The window closes and a green notice says **Added successfully**.
   ![The new task in the list](shots/task-create-assign/08-assigned.png)

## Expected result
The task is a row in the **Tasks** list of the **Task Management Dashboard**, with the person you ticked as **Assignee**, **Priority** Medium, **Status** Pending and the **Repeat until** day as **Due Date**. The row is still there after you reload the page. The person finds the task in My Tasks when their role has View on that screen.

## Next
[Create a project and its workstreams](task-projects)
