# Acceptance script for the people who reported these problems (V7)

Run on a dev build with the linked-tasks switch on (`TASK_LINKS_ENABLED=true`). Every scenario is at most 5 clicks. Tick the box only if you saw it with your own eyes. Until you do, the report says "verified by Claude" and not "confirmed by reporter".

Use an ordinary Employee account (not the administrator): the problems appear for them. For A4 you also need one second Employee account, and an administrator to create the ticket.

| # | You do | You should see | OK? |
|---|---|---|---|
| A1 | Task Calendar -> **Add Task** -> type a title, pick today -> Create. Then open **My Tasks**. | The task is in My Tasks. You did not create it a second time. | [ ] |
| A1 | Task Calendar -> **Assign Task** -> assign it to yourself -> Create. Open **My Tasks**. | It is there once. | [ ] |
| A2 | Task Calendar -> **Add Task** -> choose a project you are a member of (and a workstream) -> Create. Open that project: **Tasks** tab and **Workstream** tab. | The task is in the project's Tasks tab and counted in the workstream. | [ ] |
| A2 | Same, but choose a project you are NOT part of. | A red message says you are not part of that project and the task was not created. No green "created" message. | [ ] |
| A3 | Open the task from My Tasks, change title, priority and due date, save. Look at it in the project's Tasks tab and in the Task Calendar. | The same title, priority and date everywhere. | [ ] |
| A4 | (Administrator) Support -> Tickets -> create a ticket and leave **Assigned to** empty. (Employee) My Tasks -> **Support tickets waiting for someone** -> **Pick up** on that ticket. | The ticket moves into My Tasks with the title, description and priority. In Support the ticket now shows you as assignee. | [ ] |
| A4 | Mark that task **Completed**. Look at the ticket in Support. | The ticket is **Closed**. Reopen the task and the ticket is **Open** again. | [ ] |
| A4 | (Two Employees at the same moment) both press **Pick up** on the same ticket. | One gets it; the other is told someone else picked it up. | [ ] |
| A5 | CRM -> **Leads** -> create a lead and put an Employee in **Assigned to**. (As that Employee) open My Tasks. | A task for that lead is there. Its **From** link opens the lead. | [ ] |
| A5 | CRM -> Outreach -> assign a company or person to an Employee. (As that Employee) open My Tasks. | A task for it is there and opens the right screen. | [ ] |
| A5 | CRM -> a lead -> Activity -> schedule a follow-up for an Employee. | The follow-up is a task for them (and is not shown twice on the calendar). | [ ] |
| A6 | Create any task. Immediately open it and look at **Activity** and the created/updated times. | "just now" or "1 min ago" - not "5 h ago" or "6 h ago". | [ ] |
| A7 | Create a task and leave **Assign to** empty. Open it with **Edit**. Open **Department**, pick one, then open the **Assignee** list. | Title, description, dates, times and observer are all still there. Pick a person and save: it saves. | [ ] |
| A8 | Look at the left menu and at your mailbox/phone after doing all of the above. | No new menu entries. No email, SMS or message was sent to anyone. | [ ] |

## Added 8 Dec 2026: the organization owner as an ongoing responsibility, and one task shown the same way everywhere

| # | You do | You should see | OK? |
|---|---|---|---|
| N1 | CRM -> Organizations -> open a customer organization -> set **Owner** to an Employee -> Save. (As that Employee) open **My Tasks**. | A task "Look after customer: <name>" under **Ongoing responsibilities**. It says **Ongoing** where a due date would be, never "No due date" or "Overdue". Its **From** link opens the organization. | [ ] |
| N2 | Open that task. Look for **Completed**, **Ask for more time**, **Set up repeat**, **Reminder**. | None of them is offered. Trying to complete it any other way says it is an ongoing responsibility. | [ ] |
| N3 | Change the organization **Owner** to another Employee. Open My Tasks of both people. | The SAME task moved: gone from the first person, present for the second. Not two tasks. Clear the owner: it ends; set one again: it comes back. | [ ] |
| N4 | On that organization schedule a **follow-up call** for the Employee and finish it from My Tasks. | The call is its own task and completes. "Look after customer" is untouched and still active. | [ ] |
| N5 | Open the **Task Calendar** (month and list). | The ongoing responsibility is in an **Ongoing** list beside the calendar, never on a day. The follow-up call is on its day, once. | [ ] |
| N6 | Open the **Dashboard** (task management), then the **Employee home dashboard**. | Active/overdue/completion figures do not count the ongoing responsibility; there is a separate **Ongoing** number. The task row shows the same source chip and title as in My Tasks. | [ ] |
| N7 | Edit any task: change the title. Then try with a task that came from a ticket or lead. | Ordinary task saves. A ticket/lead task says the title comes from the record and must be changed there. Nobody else can edit your task. | [ ] |
| N8 | Phone width (about 390 px) and keyboard only (Tab, Enter, Space): open My Tasks, open a task, pick up a ticket. | Everything reachable and readable; no sideways page scroll. | [ ] |

Reporter: ________________  Date: ____________
