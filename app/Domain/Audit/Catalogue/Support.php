<?php

/**
 * Support (inside CRM): tickets, FAQs, SLA policies, service contracts. (The `support.project_*` types below belong to the Support Projects sub-module, removed on 22 Dec 2026; no route writes
 * them any more, they stay so the events already stored still render.)
 *
 * The types written by the coverage floor come from `../Routes/Support.php` (no controller was changed). The seven `crm.*` types at the bottom are written by the CRM controllers
 * themselves (HasCrmAuditTrail, SupportQueueController): they are listed here only so that they are filed under the Support section instead of the general CRM one, and read in words.
 */

$person = fn (string $label) => ['label' => $label, 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'];

$ticket = ['module' => 'support', 'sub_module' => 'Tickets', 'tier' => 'business', 'subject' => 'ticket'];
$ticketFields = [
    'title' => ['label' => 'Title'],
    'status' => ['label' => 'Status', 'type' => 'status'],
    'priority' => ['label' => 'Priority'],
    'severity' => ['label' => 'Severity'],
    'category' => ['label' => 'Category'],
    'assigned_to' => $person('Assigned to'),
    'description' => ['label' => 'Description'],
    'solution' => ['label' => 'Solution'],
    'hours' => ['label' => 'Hours spent', 'type' => 'number'],
    'days' => ['label' => 'Days spent', 'type' => 'number'],
];

$faq = ['module' => 'support', 'sub_module' => 'FAQs', 'tier' => 'business', 'subject' => 'faq'];
$faqFields = [
    'question' => ['label' => 'Question'],
    'answer' => ['label' => 'Answer'],
    'category' => ['label' => 'Category'],
    'status' => ['label' => 'Status', 'type' => 'status'],
    'assigned_to' => $person('Assigned to'),
];

$contract = ['module' => 'support', 'sub_module' => 'Service contracts', 'tier' => 'business', 'subject' => 'service_contract'];
$contractFields = [
    'subject' => ['label' => 'Subject'],
    'contract_status' => ['label' => 'Status', 'type' => 'status'],
    'contract_type' => ['label' => 'Kind of contract'],
    'priority' => ['label' => 'Priority'],
    'tracking_unit' => ['label' => 'Counted in'],
    'total_units' => ['label' => 'Units in the contract', 'type' => 'number'],
    'start_date' => ['label' => 'Starts', 'type' => 'date'],
    'end_date' => ['label' => 'Ends', 'type' => 'date'],
    'due_date' => ['label' => 'Due', 'type' => 'date'],
    'assigned_to' => $person('Assigned to'),
];

$sla = ['module' => 'support', 'sub_module' => 'SLA policies', 'tier' => 'business', 'subject' => 'sla_policy'];
$slaFields = [
    'priority' => ['label' => 'Priority'],
    'response_hours' => ['label' => 'First response within (hours)', 'type' => 'number'],
    // Master Setup B9 (24 Dec 2026): the time to finish a ticket of this priority; empty = no finish time. The column exists once the migration of 28 Jan 2027 has run on a host.
    'resolution_hours' => ['label' => 'Finish hours', 'type' => 'number'],
    'escalate_to_user_id' => $person('Escalate to'),
    'auto_reassign_on_breach' => ['label' => 'Reassign automatically when late', 'type' => 'bool', 'kind' => 'changed'],
];

$project = ['module' => 'support', 'sub_module' => 'Support projects', 'tier' => 'business', 'subject' => 'support_project'];
$projectFields = [
    'name' => ['label' => 'Name'],
    'description' => ['label' => 'Description'],
    'priority' => ['label' => 'Priority'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['PLANNING' => 'Planning', 'IN PROGRESS' => 'In progress', 'AT RISK' => 'At risk', 'COMPLETED' => 'Completed', 'ARCHIVED' => 'Archived']],
    'manager_id' => $person('Project manager'),
    'sponsor_id' => $person('Sponsor'),
    'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'],
    'parent_project_id' => ['label' => 'Main project', 'type' => 'reference', 'ref' => 'project', 'kind' => 'relationship'],
    'start_date' => ['label' => 'Start date', 'type' => 'date'],
    'due_date' => ['label' => 'Due date', 'type' => 'date'],
];

return [
    // ------------------------------------------------------------------ tickets
    'support.ticket_created' => $ticket + ['label' => 'Ticket created', 'summary' => '{actor} created the ticket {subject}', 'fields' => $ticketFields],
    'support.ticket_status_changed' => $ticket + ['label' => 'Ticket status changed', 'summary' => '{actor} changed the status of the ticket {subject} from {old:status|none} to {new:status}',
        'fields' => ['status' => $ticketFields['status']]],
    'support.ticket_commented' => array_replace($ticket, ['tier' => 'activity']) + ['label' => 'Comment added to a ticket', 'changes' => false, 'summary' => '{actor} commented on the ticket {subject}'],
    'support.ticket_document_attached' => $ticket + ['label' => 'Document attached to a ticket', 'changes' => false, 'summary' => '{actor} attached a document to the ticket {subject}'],
    'support.tickets_assigned' => $ticket + ['label' => 'Tickets reassigned in bulk', 'changes' => false, 'summary' => '{actor} reassigned several tickets at once'],
    'support.tickets_deleted' => $ticket + ['label' => 'Tickets deleted in bulk', 'changes' => false, 'summary' => '{actor} deleted several tickets at once'],
    'support.tickets_imported' => $ticket + ['label' => 'Tickets imported from a file', 'changes' => false, 'summary' => '{actor} imported tickets from a file'],

    // --------------------------------------------------------------------- FAQs
    'support.faq_created' => $faq + ['label' => 'FAQ created', 'summary' => '{actor} created the FAQ {subject}', 'fields' => $faqFields],
    'support.faqs_assigned' => $faq + ['label' => 'FAQs reassigned in bulk', 'changes' => false, 'summary' => '{actor} reassigned several FAQs at once'],
    'support.faqs_deleted' => $faq + ['label' => 'FAQs deleted in bulk', 'changes' => false, 'summary' => '{actor} deleted several FAQs at once'],
    'support.faqs_imported' => $faq + ['label' => 'FAQs imported from a file', 'changes' => false, 'summary' => '{actor} imported FAQs from a file'],

    // ------------------------------------------------------------ service contracts
    'support.contract_created' => $contract + ['label' => 'Service contract created', 'summary' => '{actor} created the service contract {subject}', 'fields' => $contractFields],
    'support.contracts_assigned' => $contract + ['label' => 'Service contracts reassigned in bulk', 'changes' => false, 'summary' => '{actor} reassigned several service contracts at once'],
    'support.contracts_deleted' => $contract + ['label' => 'Service contracts deleted in bulk', 'changes' => false, 'summary' => '{actor} deleted several service contracts at once'],
    'support.contracts_imported' => $contract + ['label' => 'Service contracts imported from a file', 'changes' => false, 'summary' => '{actor} imported service contracts from a file'],

    // -------------------------------------------------------------- SLA policies
    // The route is an upsert (one policy per priority): the event says "saved", and the before image is empty for a policy that did not exist.
    'support.sla_policy_saved' => $sla + ['label' => 'SLA policy saved', 'summary' => '{actor} saved the SLA policy for {subject} priority', 'fields' => ['priority' => $slaFields['priority'], 'response_hours' => $slaFields['response_hours'], 'resolution_hours' => $slaFields['resolution_hours']]],
    'support.sla_policy_escalation_changed' => $sla + ['label' => 'SLA escalation changed', 'summary' => '{actor} changed who a late {subject} priority ticket is escalated to',
        'fields' => ['escalate_to_user_id' => $slaFields['escalate_to_user_id'], 'auto_reassign_on_breach' => $slaFields['auto_reassign_on_breach']]],
    'support.sla_policy_removed' => $sla + ['label' => 'SLA policy removed', 'changes' => false, 'summary' => '{actor} removed the SLA policy for {subject} priority'],

    // ----------------------------------------------------------- support projects
    'support.project_created' => $project + ['label' => 'Support project created', 'summary' => '{actor} created the support project {subject}', 'fields' => $projectFields],
    'support.project_updated' => $project + ['label' => 'Support project changed', 'summary' => '{actor} changed the support project {subject}', 'fields' => $projectFields],
    'support.project_archived' => $project + ['label' => 'Support project archived', 'summary' => '{actor} archived the support project {subject}',
        'fields' => ['status' => $projectFields['status'], 'archived_at' => ['label' => 'Archived on', 'type' => 'datetime']]],
    'support.project_ticket_linked' => $project + ['label' => 'Ticket linked to a support project', 'changes' => false, 'summary' => '{actor} linked a ticket to the support project {subject}'],
    'support.project_ticket_unlinked' => $project + ['label' => 'Ticket unlinked from a support project', 'changes' => false, 'summary' => '{actor} unlinked a ticket from the support project {subject}'],

    // ------------------------------------------------------ written by the controllers
    // These carry the diff of the raw columns in their payload (not as field rows), so they stay "partial": the catalogue only files them under Support and words them.
    'crm.ticket.updated' => $ticket + ['label' => 'Ticket changed', 'summary' => '{actor} changed a ticket'],
    'crm.ticket.deleted' => $ticket + ['label' => 'Ticket deleted', 'summary' => '{actor} deleted a ticket'],
    'crm.ticket.claimed' => $ticket + ['label' => 'Ticket picked up as a task', 'summary' => '{actor} picked up the ticket {with:ticket_no} as a task'],
    'crm.faq.updated' => $faq + ['label' => 'FAQ changed', 'summary' => '{actor} changed a FAQ'],
    'crm.faq.deleted' => $faq + ['label' => 'FAQ deleted', 'summary' => '{actor} deleted a FAQ'],
    'crm.service_contract.updated' => $contract + ['label' => 'Service contract changed', 'summary' => '{actor} changed a service contract'],
    'crm.service_contract.deleted' => $contract + ['label' => 'Service contract deleted', 'summary' => '{actor} deleted a service contract'],
];
