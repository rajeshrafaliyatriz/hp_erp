<?php

/**
 * Task Management: the change routes the coverage floor reads the record for (see Floor/RouteDeclarations.php for what each key means).
 * The events are the types of `../Catalogue/TaskManagement.php`. No controller is edited.
 */

$backlog = ['table' => 'task_management_backlog_items', 'tenant' => 'sub_institute_id', 'label' => ['title']];
// A PRIVATE task or calendar entry is hidden by the module from everyone but its owner and the privileged tier, and a Support Project from everyone but the people who run it:
// the Audit Log must not name them or show their values to people the module would not show them to (RouteDeclarations::isConfidential).
$project = ['table' => 'task_management_projects', 'tenant' => 'sub_institute_id', 'label' => ['name'], 'confidential' => ['column' => 'project_kind', 'values' => ['SUPPORT']]];
$event = ['table' => 'task_management_calendar_events', 'tenant' => 'sub_institute_id', 'label' => ['title'], 'confidential' => ['column' => 'visibility', 'values' => ['PRIVATE']]];
$milestone = ['table' => 'task_management_milestones', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$dependency = ['table' => 'task_management_dependencies', 'tenant' => 'sub_institute_id'];
$template = ['table' => 'task_management_templates', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$task = ['table' => 'task', 'tenant' => 'sub_institute_id', 'label' => ['task_title'], 'confidential' => ['column' => 'visibility', 'values' => ['PRIVATE']]];

// The workstream tables have no organisation column: a route on a workstream is declared on its PROJECT (named in the event, no values), and a route on a record under a
// workstream has no table at all (the event carries the actor, the action and the record's id only).
$record = fn (string $kind, string $plural) => [
    "POST api/task-management/workstreams/{id}/{$plural}" => ['type' => "task.workstream_{$kind}_added", 'create' => true],
    "PUT api/task-management/workstreams/{id}/{$plural}/{recordId}" => ['type' => "task.workstream_{$kind}_changed", 'param' => 'recordId'],
    "DELETE api/task-management/workstreams/{id}/{$plural}/{recordId}" => ['type' => "task.workstream_{$kind}_removed", 'param' => 'recordId'],
];

return $record('deliverable', 'deliverables') + $record('checkpoint', 'checkpoints') + $record('kpi', 'kpis') + $record('risk', 'risks') + $record('dependency', 'dependencies') + [
    // -------------------------------------------------------------- projects
    'POST api/task-management/projects' => $project + ['type' => 'task.project_created', 'create' => true],
    'PUT api/task-management/projects/{id}' => $project + ['type' => 'task.project_updated'],
    'PATCH api/task-management/projects/{id}/archive' => $project + ['type' => 'task.project_archived'],
    'PUT api/task-management/projects/{id}/members' => $project + ['type' => 'task.project_team_changed'],
    'PUT api/task-management/projects/{id}/tasks' => $project + ['type' => 'task.project_tasks_changed'],
    'POST api/task-management/projects/{id}/tasks' => $project + ['type' => 'task.project_task_linked'],
    'DELETE api/task-management/projects/{id}/tasks/{taskId}' => $project + ['type' => 'task.project_task_unlinked'],
    // The tickets of a project under Project Management (22 Dec 2026): the same two events as the Support routes of the same work (`Routes/Support.php`), so both doors read alike in the log.
    'POST api/task-management/projects/{id}/tickets' => $project + ['type' => 'support.project_ticket_linked'],
    'DELETE api/task-management/projects/{id}/tickets/{ticketId}' => $project + ['type' => 'support.project_ticket_unlinked'],

    // ----------------------------------------------------------- workstreams
    'POST api/task-management/projects/{id}/workstreams' => $project + ['type' => 'task.workstream_added'],
    'PUT api/task-management/projects/{projectId}/workstreams/{workstreamId}' => $project + ['type' => 'task.workstream_changed', 'param' => 'projectId'],
    'DELETE api/task-management/projects/{projectId}/workstreams/{workstreamId}' => $project + ['type' => 'task.workstream_removed', 'param' => 'projectId'],
    'POST api/task-management/projects/{id}/workstream-links' => $project + ['type' => 'task.workstream_link_added'],
    'DELETE api/task-management/workstream-links/{id}' => ['type' => 'task.workstream_link_removed'],
    'PUT api/task-management/workstreams/{id}/members' => ['type' => 'task.workstream_members_saved'],
    'PUT api/task-management/workstreams/{id}/statements' => ['type' => 'task.workstream_statements_saved'],
    'PATCH api/task-management/workstreams/{id}/kpis/{recordId}/measurement' => ['type' => 'task.workstream_kpi_measured', 'param' => 'recordId'],

    // -------------------------------------------------------------- calendar
    'POST api/task-management/calendar/events' => $event + ['type' => 'task.calendar_event_created', 'create' => true],
    'PUT api/task-management/calendar/events/{id}' => $event + ['type' => 'task.calendar_event_updated'],
    'PATCH api/task-management/calendar/events/{id}/reschedule' => $event + ['type' => 'task.calendar_event_rescheduled'],
    'DELETE api/task-management/calendar/events/{id}' => $event + ['type' => 'task.calendar_event_removed'],
    'PUT api/task-management/calendar/events/{id}/recurrence' => $event + ['type' => 'task.calendar_event_repeat_set'],
    'DELETE api/task-management/calendar/events/{id}/recurrence' => $event + ['type' => 'task.calendar_event_repeat_cleared'],
    'POST api/task-management/calendar/events/{id}/attendees' => $event + ['type' => 'task.calendar_attendee_invited'],
    'DELETE api/task-management/calendar/events/{id}/attendees/{attendeeId}' => $event + ['type' => 'task.calendar_attendee_removed', 'param' => 'id'],
    'POST api/task-management/calendar/import' => ['type' => 'task.calendar_events_imported'],
    'POST api/task-management/calendar/shares' => ['type' => 'task.calendar_shared'],
    'DELETE api/task-management/calendar/shares/{id}' => ['table' => 'task_management_calendar_shares', 'tenant' => 'sub_institute_id', 'label' => [], 'label_ref' => ['viewer_user_id' => 'user'], 'type' => 'task.calendar_share_removed'],

    // ------------------------------------------------- milestones, dependencies
    'POST api/task-management/milestones' => $milestone + ['type' => 'task.milestone_created', 'create' => true],
    'PUT api/task-management/milestones/{id}' => $milestone + ['type' => 'task.milestone_updated'],
    'DELETE api/task-management/milestones/{id}' => $milestone + ['type' => 'task.milestone_removed'],
    'POST api/task-management/dependencies' => $dependency + ['type' => 'task.dependency_created', 'create' => true],
    'PUT api/task-management/dependencies/{id}' => $dependency + ['type' => 'task.dependency_updated'],
    'DELETE api/task-management/dependencies/{id}' => $dependency + ['type' => 'task.dependency_removed'],

    // ------------------------------------------------------------- templates
    'POST api/task-management/templates' => $template + ['type' => 'task.template_saved', 'create' => true],
    'DELETE api/task-management/templates/{id}' => $template + ['type' => 'task.template_removed'],

    // ----------------------------------------------------------------- tasks
    // The task routes that write no event of their own. (update, delete, follow-up, approve, bulk approve/reassign/delete, status, subtasks, timers, deadline extensions, schedule moves
    // and the legacy PUT/DELETE already do, through TaskAuditService: they are not declared here.) The two creates that call n8n and notify the assignee are declared, never executed.
    'POST api/task-management/my-tasks/quick' => $task + ['type' => 'task.task_added', 'create' => true],
    'POST api/task-management/legacy-tasks' => $task + ['type' => 'task.task_added', 'create' => true],
    'POST api/task-management/legacy-tasks/idempotent' => $task + ['type' => 'task.task_added', 'create' => true],
    'PUT api/task-management/my-tasks/{id}/project' => $task + ['type' => 'task.task_project_linked'],
    'PATCH api/task-management/workspace/{id}/visibility' => $task + ['type' => 'task.task_visibility_changed'],
    'POST api/task-management/workspace/{id}/comments' => $task + ['type' => 'task.task_commented'],
    'PUT api/task-management/workspace/{id}/recurrence' => $task + ['type' => 'task.task_repeat_set'],
    'DELETE api/task-management/workspace/{id}/recurrence' => $task + ['type' => 'task.task_repeat_cleared'],
    'PUT api/task-management/workspace/{id}/competencies' => $task + ['type' => 'task.task_competencies_saved'],
    'POST api/task-management/workspace/{id}/competencies/from-duty' => $task + ['type' => 'task.task_competencies_saved'],
    'POST api/task-management/workspace/{id}/attachments' => $task + ['type' => 'task.task_file_added'],
    'POST api/task-management/workspace/{id}/attachments/{version}/restore' => $task + ['type' => 'task.task_file_restored', 'param' => 'id'],
    'POST api/task-management/tasks/{taskId}/documents' => $task + ['type' => 'task.task_document_added', 'param' => 'taskId'],
    'DELETE api/task-management/tasks/{taskId}/documents/{id}' => $task + ['type' => 'task.task_document_removed', 'param' => 'taskId'],
    'POST api/task-management/bulk-tasks/import' => ['type' => 'task.tasks_imported'],
    'POST api/bulk-task/import' => ['type' => 'task.tasks_imported'],

    // --------------------------------------------------------------- backlog
    'POST api/task-management/backlog' => $backlog + ['type' => 'task.backlog_item_created', 'create' => true],
    'PUT api/task-management/backlog/{id}' => $backlog + ['type' => 'task.backlog_item_updated'],
    'DELETE api/task-management/backlog/{id}' => $backlog + ['type' => 'task.backlog_item_removed'],
    'PATCH api/task-management/backlog/{id}/rank' => $backlog + ['type' => 'task.backlog_item_ranked'],
    'PATCH api/task-management/backlog/{id}/assign' => $backlog + ['type' => 'task.backlog_item_assigned'],
];
