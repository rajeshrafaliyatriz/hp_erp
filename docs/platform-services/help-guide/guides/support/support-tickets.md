---
slug: support-tickets
title: Raise a support ticket and close it
module_link: /module/crm/support
place_link: /module/crm/support/tickets
content_type: task
required_link: /module/crm/support/tickets
summary: Record a support case, set its priority, close it when it is done and write down the solution.
status: published
roles: Administrator
flow:
  - Open Tickets
  - Add a ticket
  - Set the priority
  - Open the ticket
  - Close it
  - Write the solution
order: 10
verified: 2026-12-24
verified_commit: hp_erp@33f5bd43d g2gv0@3376a0d3
---

## Before you start
- Support is switched on for your organisation. If it is not, there is no life-ring icon in the sidebar and this guide does not apply to you.
- You are signed in as an Administrator, or as a person whose role holds the **Tickets** screen in Role & Permissions.
- A ticket needs only a title. The Organization, Contact, Asset and Service Contract lists link it to something you already recorded in Support: leave them as they are if you have nothing recorded yet.

## Example values
- **Title** (required): `Printer on floor 2 is offline`
- **Priority**: `High`
- **Description**: `The shared printer shows offline since the morning.`
- **Solution**: `Restarted the print service and added the printer again.`

## Steps
1. The sidebar shows only icons at first. Select the life-ring icon, **Support**, then select **Tickets**. A new organisation has no ticket yet: the list says "No tickets yet. Click “Add Ticket” to create one."
   ![The Tickets list](shots/support-tickets/01-list.png)
2. Select **Add Ticket**. The New Ticket window opens.
3. Type the **Title**. It is the only field you must fill: the **Create Ticket** button stays pale until there is a title.
4. Choose the **Priority**: Normal, High or Urgent. The same window also holds Severity, Category, Assigned To, Hours and Days, and the lists that link the ticket to an Organization, Contact, Asset or Service Contract.
   ![The New Ticket window](shots/support-tickets/04-form.png)
5. Type the **Description**, then select **Create Ticket**. The notice "Ticket created." shows and the new row appears in the list with the status Open and the SLA "No SLA".
   ![The ticket in the list](shots/support-tickets/05-created.png)
6. Select the ticket's title to open it. The page has the tabs **Details**, **Comments**, **History**, **Schedule**, **Documents** and **Emails**.
   ![The ticket page](shots/support-tickets/06-detail.png)
7. Use the drop-down at the top right of the page (**Change ticket status**) and choose **Closed**. The status changes at once, with no question asked. Its other choices are Open and Wait For Response. The **History** tab keeps the change ("Open → Closed", who made it and when).
   ![The History tab](shots/support-tickets/07-history.png)
8. Select **Details**, then **Edit**. Type the **Solution** and select **Save Changes**. The Solution section of the ticket now shows your text instead of "Not resolved yet."
   ![The Edit Ticket window](shots/support-tickets/08-edit.png)

## Expected result
The ticket is in the list with its status, priority and SLA. Closing it is recorded in History, and its Solution is written on the ticket.

## Next
[Start here: Support](support-start-here)
