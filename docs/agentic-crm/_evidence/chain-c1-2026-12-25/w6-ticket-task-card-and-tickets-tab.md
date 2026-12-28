# W6 Ticket <-> Task card + Organization Tickets tab (track C1, 25 Dec 2026)

Tags: verified = I ran it and read the output.

## What was built
- BE `LinkedTaskService::taskForSource()` (new read method only): the live task of one record, `{id, title, status, priority, due, assignee, canOpen}`, no description; `canOpen` is the `visibleToSql` rule in one CASE expression; tenant-scoped on the link, the task join and the assignee join; null when linked tasks are off, no link, or the task is deleted. (verified)
- BE `CrmTicketController::task` + route `GET crm/tickets/{id}/task` (`platformright:/module/crm/support/tickets,view`): `{enabled, task, canPickUp}`; `enabled:false` answers `task:null, canPickUp:false`; `canPickUp` is the claim's own rule (unassigned, status not null, not Closed). `CrmTicketController::index` takes `customer_product_id` (behind `ColumnExists`; a host without the column finds none) and `open=1` (status empty or not Closed, the rule the "Open tickets" chip counts with). (verified)
- FE: `ticket-task-card.tsx` (Details tab of the ticket page), `lib/task/task-link.ts` + `?task=<id>` in `my-tasks-view.tsx` (read once, then stripped), `organization-tickets-tab.tsx` (shown only for the Support Tickets menu row, registered in `detail-tabs.ts` after Quotes and in the organization page), the "Open tickets: N" chip of `customer-product-panel.tsx` is a button that opens that tab on the product's open tickets (the callback travels through `OpenProductTicketsContext`, so `organization-products-tab.tsx`, which is not this track's, needed no change).

## Tests (verified)
- BE `TicketTaskRouteTest` (new): OK (10 tests, 78 assertions). `LinkedTaskServiceTest`: before OK (35 tests, 145 assertions), after OK (36 tests, 155 assertions). Neighbours unchanged and green: `SupportQueueAndProjectLinkTest` 28 tests, `CrmAssignmentMirrorTest` 46 tests.
- FE new: `lib/crm/ticket-task-card.test.tsx` 13, `lib/crm/organization-tickets-tab.test.tsx` 10, `lib/task/task-link.test.tsx` 7. Edited: `lib/org-accounts/detail-tabs.test.ts` 5 -> 6 tests (labels pin updated). Mount the ticket page and stayed green with no change: `lib/crm/ticket-finish-time.test.tsx` 14/14, `lib/product-picker/product-page-link.test.tsx` 5/5 (the new read gets the default `{status:1,data:[]}` and the card draws nothing).

## Mutation proofs (verified, each file restored and `cmp`-identical)
- Back end: `w6-mutations-backend-service.log` (7 mutations: canOpen x2, deleted task, tenant scope of the link, of the task join and of the assignee join, the PENDING default: 7 killed; two of them survived the route test and were killed by the service's own unit test, one after a case for a link that points at another organisation's task was added), `w6-mutations-backend-controller.log` (enabled:false, canPickUp x2, open filter, ColumnExists guard, tenant scope on the ticket, product filter: 7 killed).
- Front end: `w6-mutations-frontend.log` (27 mutations: page/tab/card/My Tasks/task-link). One survivor, W6-P5, is an EQUIVALENT mutant: the page derives `tab` as Details for a person without the Tickets row, so the second guard on the tab's content can never be the only thing that stops it (kept, like the People tab, as a second guard).
- Not browser-verified. `ticket-detail-page.tsx` passes `onPickedUp={() => onSaved()}`: the card itself shows the success sentence beside the button, so the page does not repeat it in its banner.
- Found by the tests while writing them: a double press on "Pick up this ticket" sent two claims (state read in the same render); fixed with a ref guard.
