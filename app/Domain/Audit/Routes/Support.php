<?php

/**
 * Support (inside CRM): the change routes the coverage floor reads the record for (see Floor/RouteDeclarations.php for what each key means).
 * The events are the types of `../Catalogue/Support.php`. No controller is edited.
 *
 * Not declared on purpose, because the CRM controllers already write an event of their own for them (HasCrmAuditTrail / EventRecorder): PUT and DELETE of tickets, FAQs and service
 * contracts, and the support-queue claim. The Support Projects routes are the Task Management ProjectController under another prefix, so they are declared by "METHOD uri" with the
 * `support.*` types (the floor files them under module `support` by path, see config/audit.php floor.paths).
 */

$ticket = ['table' => 'crm_tickets', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$faq = ['table' => 'crm_faqs', 'tenant' => 'sub_institute_id', 'label' => ['question']];
$contract = ['table' => 'crm_service_contracts', 'tenant' => 'sub_institute_id', 'label' => ['subject']];
$sla = ['table' => 'crm_sla_policies', 'tenant' => 'sub_institute_id', 'label' => ['priority']];
$project = ['table' => 'task_management_projects', 'tenant' => 'sub_institute_id', 'label' => ['name'], 'confidential' => ['column' => 'project_kind', 'values' => ['SUPPORT']]];

return [
    // ------------------------------------------------------------------ tickets
    'POST api/crm/tickets' => $ticket + ['type' => 'support.ticket_created', 'create' => true],
    'PUT api/crm/tickets/{id}/status' => $ticket + ['type' => 'support.ticket_status_changed'],
    'POST api/crm/tickets/{id}/comments' => $ticket + ['type' => 'support.ticket_commented'],
    'POST api/crm/tickets/{id}/documents' => $ticket + ['type' => 'support.ticket_document_attached'],
    'POST api/crm/tickets/bulk/assign' => ['type' => 'support.tickets_assigned'],
    'POST api/crm/tickets/bulk/delete' => ['type' => 'support.tickets_deleted'],
    'POST api/crm/tickets/import' => ['type' => 'support.tickets_imported'],

    // --------------------------------------------------------------------- FAQs
    'POST api/crm/faqs' => $faq + ['type' => 'support.faq_created', 'create' => true],
    'POST api/crm/faqs/bulk/assign' => ['type' => 'support.faqs_assigned'],
    'POST api/crm/faqs/bulk/delete' => ['type' => 'support.faqs_deleted'],
    'POST api/crm/faqs/import' => ['type' => 'support.faqs_imported'],

    // ------------------------------------------------------------ service contracts
    'POST api/crm/service-contracts' => $contract + ['type' => 'support.contract_created', 'create' => true],
    'POST api/crm/service-contracts/bulk/assign' => ['type' => 'support.contracts_assigned'],
    'POST api/crm/service-contracts/bulk/delete' => ['type' => 'support.contracts_deleted'],
    'POST api/crm/service-contracts/import' => ['type' => 'support.contracts_imported'],

    // -------------------------------------------------------------- SLA policies
    'POST api/crm/sla-policies' => $sla + ['type' => 'support.sla_policy_saved', 'create' => true],
    'PATCH api/crm/sla-policies/{id}/escalation' => $sla + ['type' => 'support.sla_policy_escalation_changed'],
    'DELETE api/crm/sla-policies/{id}' => $sla + ['type' => 'support.sla_policy_removed'],

    // ----------------------------------------------------------- support projects
    'POST api/support-projects' => $project + ['type' => 'support.project_created', 'create' => true],
    'PUT api/support-projects/{id}' => $project + ['type' => 'support.project_updated'],
    'POST api/support-projects/{id}/archive' => $project + ['type' => 'support.project_archived'],
    'POST api/support-projects/{id}/tickets' => $project + ['type' => 'support.project_ticket_linked'],
    'DELETE api/support-projects/{id}/tickets/{ticketId}' => $project + ['type' => 'support.project_ticket_unlinked'],
];
