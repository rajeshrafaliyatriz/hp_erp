-- V1 oracle, part 1: structural drift checks over task_links. READ-ONLY (SELECT only). Written from the acceptance lines
-- A1-A5 and CONTRACT C1/C2, NOT from the sync code: it asks the database whether the two sides still agree.
-- Every count must be 0. Statements are separated by ;; for the read-only runner (ro.php).

-- S1 a link whose task is missing, deleted, or in another organisation
SELECT 'S1 orphan or foreign task' AS check_name, COUNT(*) AS drift
FROM task_links l LEFT JOIN task t ON t.id = l.task_id
WHERE t.id IS NULL OR t.deleted_at IS NOT NULL OR t.sub_institute_id <> l.sub_institute_id;;

-- S2 a linked ticket's assignee and its task's assignee disagree (a finished task stays with whoever finished it)
SELECT 'S2 ticket assignee mismatch' AS check_name, COUNT(*) AS drift
FROM task_links l JOIN crm_tickets k ON l.source_type = 'ticket' AND k.id = l.source_id AND k.sub_institute_id = l.sub_institute_id
JOIN task t ON t.id = l.task_id
WHERE k.deleted_at IS NULL AND k.assigned_to IS NOT NULL AND t.task_allocated_to <> k.assigned_to AND t.status <> 'COMPLETED';;

-- S3 a linked ticket and its task mean different things: Closed <-> COMPLETED, Wait For Response <-> ON HOLD, anything else <-> open
SELECT 'S3 ticket/task status mismatch' AS check_name, COUNT(*) AS drift
FROM task_links l JOIN crm_tickets k ON l.source_type = 'ticket' AND k.id = l.source_id AND k.sub_institute_id = l.sub_institute_id
JOIN task t ON t.id = l.task_id
WHERE k.deleted_at IS NULL AND (
     (LOWER(k.status) = 'closed' AND t.status <> 'COMPLETED')
  OR (LOWER(k.status) = 'wait for response' AND t.status <> 'ON HOLD')
  OR (LOWER(k.status) NOT IN ('closed', 'wait for response') AND t.status IN ('COMPLETED', 'ON HOLD'))
);;

-- S4 a ticket the task says is Closed but whose service contract was never settled is checked by the ledger test; here: a Closed ticket must have a status-history row
SELECT 'S4 closed ticket without a history row' AS check_name, COUNT(*) AS drift
FROM task_links l JOIN crm_tickets k ON l.source_type = 'ticket' AND k.id = l.source_id AND k.sub_institute_id = l.sub_institute_id
WHERE k.deleted_at IS NULL AND LOWER(k.status) = 'closed'
  AND NOT EXISTS (SELECT 1 FROM crm_ticket_status_history h WHERE h.ticket_id = k.id AND LOWER(h.to_status) = 'closed');;

-- S5 a linked CRM calendar event and its task: owner = assignee (unless finished), Held <-> COMPLETED
SELECT 'S5 event owner mismatch' AS check_name, COUNT(*) AS drift
FROM task_links l JOIN task_management_calendar_events e ON l.source_type = 'calendar_event' AND e.id = l.source_id AND e.sub_institute_id = l.sub_institute_id
JOIN task t ON t.id = l.task_id
WHERE e.deleted_at IS NULL AND t.task_allocated_to <> e.owner_id AND t.status <> 'COMPLETED';;

SELECT 'S6 event status mismatch' AS check_name, COUNT(*) AS drift
FROM task_links l JOIN task_management_calendar_events e ON l.source_type = 'calendar_event' AND e.id = l.source_id AND e.sub_institute_id = l.sub_institute_id
JOIN task t ON t.id = l.task_id
WHERE e.deleted_at IS NULL AND ((e.status = 'Held' AND t.status <> 'COMPLETED') OR (e.status = 'Planned' AND t.status = 'COMPLETED'));;

-- S7 two tasks for one source (the unique key forbids it; this proves the key is there and works)
SELECT 'S7 duplicate source' AS check_name, COUNT(*) AS drift
FROM (SELECT sub_institute_id, source_type, source_id FROM task_links GROUP BY sub_institute_id, source_type, source_id HAVING COUNT(*) > 1) d;;

-- S8 one task standing for two sources
SELECT 'S8 task with two sources' AS check_name, COUNT(*) AS drift
FROM (SELECT sub_institute_id, task_id FROM task_links GROUP BY sub_institute_id, task_id HAVING COUNT(*) > 1) d;;

-- S9 a linked task a person cannot see: its assignee is not a user of the task's own organisation
SELECT 'S9 linked task assigned outside its organisation' AS check_name, COUNT(*) AS drift
FROM task_links l JOIN task t ON t.id = l.task_id
LEFT JOIN tbluser u ON u.id = t.task_allocated_to AND u.sub_institute_id = t.sub_institute_id
WHERE t.deleted_at IS NULL AND u.id IS NULL;;

-- S10 a linked task stamped with a school year the organisation does not have (invisible in My Tasks)
SELECT 'S10 linked task with an unknown school year' AS check_name, COUNT(*) AS drift
FROM task_links l JOIN task t ON t.id = l.task_id
WHERE t.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM academic_year a WHERE a.sub_institute_id = t.sub_institute_id AND a.syear = t.SYEAR);;
