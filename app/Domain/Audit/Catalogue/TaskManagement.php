<?php

/**
 * Task Management: the events of its planning screens (backlog, projects, calendar, options ...), in the words a person who works in the module knows.
 *
 * These types are written by the coverage floor from the route declarations in `../Routes/TaskManagement.php` (no controller was changed): the floor reads the record before and
 * after the request, so a before/after is real. A type that is also written by a controller's own `Audit::event()` call must not be declared as a route there (the floor stays
 * silent for a request that wrote its own event, so both would be harmless, but one writer per action keeps the trail honest).
 */

$backlog = ['module' => 'task', 'sub_module' => 'Backlog', 'tier' => 'business', 'subject' => 'backlog_item'];

$types = ['NEW' => 'New', 'FIX' => 'Fix', 'IMPROVE' => 'Improvement', 'SETUP' => 'Setup', 'ROUTINE' => 'Routine', 'REQUEST' => 'Request'];
$statuses = ['OPEN' => 'Open', 'ASSIGNED' => 'Assigned', 'DONE' => 'Done', 'DROPPED' => 'Dropped'];

$backlogFields = [
    'title' => ['label' => 'Title'],
    'notes' => ['label' => 'Notes'],
    // A word map is applied only to the `status` type (LabelRegistry::display); `kind` keeps the change worded "changed", not "status".
    'type' => ['label' => 'Kind', 'type' => 'status', 'kind' => 'changed', 'map' => $types],
    'priority' => ['label' => 'Priority', 'type' => 'priority'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => $statuses],
    'project_id' => ['label' => 'Project', 'type' => 'reference', 'ref' => 'project', 'kind' => 'relationship'],
];

// ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------
// COVERAGE TRACK A (21 Dec 2026): projects, workstreams, calendar, milestones, dependencies, templates and the task actions no controller records by itself.
//
// Two honest limits, repeated where they matter:
//  - The workstream tables (task_management_workstreams and everything under it) have NO organisation column, so the floor may not read a row from them. A workstream route is
//    therefore declared on the PROJECT it belongs to (that table has the column): the event names the project, and says what was done to its workstreams, but carries no values.
//    The records under a workstream (deliverables, checkpoints, KPIs, risks, dependencies) have nothing to read at all: those events say who did what, to which record id, when.
//  - A task or a person's id inside a dependency is shown as a number: `config('audit.references')` has no `task` reference yet (asked of the lead).
// ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------

$person = fn (string $label, string $kind = 'assignment') => ['label' => $label, 'type' => 'reference', 'ref' => 'user', 'kind' => $kind];

$project = ['module' => 'task', 'sub_module' => 'Projects', 'tier' => 'business', 'subject' => 'project'];
$projectStatuses = ['PLANNING' => 'Planning', 'IN PROGRESS' => 'In progress', 'AT RISK' => 'At risk', 'COMPLETED' => 'Completed', 'ARCHIVED' => 'Archived'];
$projectFields = [
    'name' => ['label' => 'Name'],
    'description' => ['label' => 'Description'],
    'category' => ['label' => 'Category'],
    'priority' => ['label' => 'Priority', 'type' => 'priority'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => $projectStatuses],
    'manager_id' => $person('Project manager'),
    'sponsor_id' => $person('Sponsor'),
    'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'],
    'start_date' => ['label' => 'Start date', 'type' => 'date'],
    'due_date' => ['label' => 'Due date', 'type' => 'date'],
    'budget_estimate' => ['label' => 'Budget estimate', 'type' => 'money'],
    'client_name' => ['label' => 'Client'],
];

$workstream = ['module' => 'task', 'sub_module' => 'Workstreams', 'tier' => 'business', 'subject' => 'project', 'changes' => false];
$stream = ['module' => 'task', 'sub_module' => 'Workstreams', 'tier' => 'business', 'changes' => false];

$event = ['module' => 'task', 'sub_module' => 'Calendar', 'tier' => 'business', 'subject' => 'calendar_event'];
$eventFields = [
    'title' => ['label' => 'Title'],
    'description' => ['label' => 'Description'],
    'location' => ['label' => 'Location'],
    'start_at' => ['label' => 'Starts', 'type' => 'datetime'],
    'end_at' => ['label' => 'Ends', 'type' => 'datetime'],
    'all_day' => ['label' => 'All day', 'type' => 'bool'],
    'visibility' => ['label' => 'Who can see it', 'type' => 'status', 'map' => ['PUBLIC' => 'Everyone', 'PRIVATE' => 'Only the owner']],
    'owner_id' => $person('Owner'),
];

$milestone = ['module' => 'task', 'sub_module' => 'Milestones', 'tier' => 'business', 'subject' => 'milestone'];
$milestoneFields = [
    'name' => ['label' => 'Name'],
    'description' => ['label' => 'Description'],
    'target_date' => ['label' => 'Target date', 'type' => 'date'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['UPCOMING' => 'Upcoming', 'AT RISK' => 'At risk', 'COMPLETED' => 'Completed']],
    'project_id' => ['label' => 'Project', 'type' => 'reference', 'ref' => 'project', 'kind' => 'relationship'],
];

$dependency = ['module' => 'task', 'sub_module' => 'Dependencies', 'tier' => 'business', 'subject' => 'task_dependency'];
$dependencyFields = [
    'predecessor_task_id' => ['label' => 'Must finish first (task number)', 'kind' => 'relationship'],
    'successor_task_id' => ['label' => 'Waits for it (task number)', 'kind' => 'relationship'],
    'dependency_type' => ['label' => 'Kind of dependency', 'type' => 'status', 'kind' => 'changed', 'map' => ['FS' => 'Finish to start', 'SS' => 'Start to start', 'FF' => 'Finish to finish', 'SF' => 'Start to finish']],
    'lag_days' => ['label' => 'Lag (days)', 'type' => 'number'],
    'project_id' => ['label' => 'Project', 'type' => 'reference', 'ref' => 'project', 'kind' => 'relationship'],
    'notes' => ['label' => 'Notes'],
];

$template = ['module' => 'task', 'sub_module' => 'Templates', 'tier' => 'business', 'subject' => 'task_template'];

$taskItem = ['module' => 'task', 'sub_module' => 'Tasks', 'tier' => 'business', 'subject' => 'task'];
$optionStatus = ['module' => 'task', 'sub_module' => 'Statuses', 'tier' => 'business', 'subject' => 'task_status', 'changes' => false];
$optionPriority = ['module' => 'task', 'sub_module' => 'Priorities', 'tier' => 'business', 'subject' => 'task_priority', 'changes' => false];

// One set of three types (added, changed, removed) per record a workstream holds. The record has no organisation column, so no values and no name.
$records = [];
foreach (['deliverable' => 'deliverable', 'checkpoint' => 'checkpoint', 'kpi' => 'success measure (KPI)', 'risk' => 'risk', 'dependency' => 'outside dependency'] as $kind => $word) {
    $records["task.workstream_{$kind}_added"] = $stream + ['subject' => "workstream_{$kind}", 'label' => ucfirst($word) . ' added to a workstream', 'summary' => "{actor} added a {$word} to a project workstream"];
    $records["task.workstream_{$kind}_changed"] = $stream + ['subject' => "workstream_{$kind}", 'label' => ucfirst($word) . ' of a workstream changed', 'summary' => "{actor} changed a {$word} of a project workstream"];
    $records["task.workstream_{$kind}_removed"] = $stream + ['subject' => "workstream_{$kind}", 'label' => ucfirst($word) . ' removed from a workstream', 'summary' => "{actor} removed a {$word} from a project workstream"];
}

return $records + [
    // ---------------------------------------------------------------- projects
    'task.project_created' => $project + ['label' => 'Project created', 'summary' => '{actor} created the project {subject}', 'fields' => $projectFields],
    'task.project_updated' => $project + ['label' => 'Project changed', 'summary' => '{actor} changed the project {subject}', 'fields' => $projectFields],
    'task.project_archived' => $project + ['label' => 'Project archived', 'summary' => '{actor} archived the project {subject}',
        'fields' => ['status' => $projectFields['status'], 'archived_at' => ['label' => 'Archived on', 'type' => 'datetime']]],
    'task.project_deleted' => $project + ['label' => 'Project deleted permanently', 'changes' => false,
        'summary' => '{actor} permanently deleted the project {subject} ({with:tasks_kept|0} tasks kept without a project, {with:records_deleted|0} related records deleted)'],
    'task.project_team_changed' => $project + ['label' => 'Project team changed', 'changes' => false, 'summary' => '{actor} changed the team of the project {subject}'],
    'task.project_tasks_changed' => $project + ['label' => 'Project task list replaced', 'changes' => false, 'summary' => '{actor} replaced the list of tasks of the project {subject}'],
    'task.project_task_linked' => $project + ['label' => 'Task added to a project', 'changes' => false, 'summary' => '{actor} added a task to the project {subject}'],
    'task.project_task_unlinked' => $project + ['label' => 'Task taken out of a project', 'changes' => false, 'summary' => '{actor} took a task out of the project {subject}'],

    // -------------------------------------------------------------- workstreams
    'task.workstream_added' => $workstream + ['label' => 'Workstream added', 'summary' => '{actor} added a workstream to the project {subject}'],
    'task.workstream_changed' => $workstream + ['label' => 'Workstream changed', 'summary' => '{actor} changed a workstream of the project {subject}'],
    'task.workstream_removed' => $workstream + ['label' => 'Workstream removed', 'summary' => '{actor} removed a workstream from the project {subject}'],
    'task.workstream_link_added' => $workstream + ['label' => 'Workstreams linked', 'summary' => '{actor} linked two workstreams of the project {subject}'],
    'task.workstream_link_removed' => $stream + ['subject' => 'workstream_link', 'label' => 'Workstream link removed', 'summary' => '{actor} removed a link between two project workstreams'],
    'task.workstream_members_saved' => $stream + ['subject' => 'workstream', 'label' => 'Workstream contributors saved', 'summary' => '{actor} saved the contributors of a project workstream'],
    'task.workstream_statements_saved' => $stream + ['subject' => 'workstream', 'label' => 'Workstream scope saved', 'summary' => '{actor} saved the responsibilities or scope of a project workstream'],
    'task.workstream_kpi_measured' => $stream + ['subject' => 'workstream_kpi', 'label' => 'Success measure reading recorded', 'summary' => '{actor} recorded a reading of a success measure (KPI) of a project workstream'],

    // ----------------------------------------------------------------- calendar
    'task.calendar_event_created' => $event + ['label' => 'Calendar event created', 'summary' => '{actor} created the calendar event {subject}', 'fields' => $eventFields],
    'task.calendar_event_updated' => $event + ['label' => 'Calendar event changed', 'summary' => '{actor} changed the calendar event {subject}', 'fields' => $eventFields],
    'task.calendar_event_rescheduled' => $event + ['label' => 'Calendar event moved', 'summary' => '{actor} moved the calendar event {subject} to another time',
        'fields' => ['start_at' => $eventFields['start_at'], 'end_at' => $eventFields['end_at']]],
    'task.calendar_event_removed' => $event + ['label' => 'Calendar event deleted', 'changes' => false, 'summary' => '{actor} deleted the calendar event {subject}'],
    'task.calendar_event_repeat_set' => $event + ['label' => 'Calendar event repeat set', 'changes' => false, 'summary' => '{actor} set the repeat of the calendar event {subject}'],
    'task.calendar_event_repeat_cleared' => $event + ['label' => 'Calendar event repeat removed', 'changes' => false, 'summary' => '{actor} removed the repeat of the calendar event {subject}'],
    'task.calendar_attendee_invited' => $event + ['label' => 'Attendee invited to an event', 'changes' => false, 'summary' => '{actor} invited an attendee to the calendar event {subject}'],
    'task.calendar_attendee_removed' => $event + ['label' => 'Attendee removed from an event', 'changes' => false, 'summary' => '{actor} removed an attendee from the calendar event {subject}'],
    'task.calendar_events_imported' => ['module' => 'task', 'sub_module' => 'Calendar', 'tier' => 'business', 'subject' => 'calendar_event', 'label' => 'Calendar file imported', 'changes' => false,
        'summary' => '{actor} imported events from a calendar file'],
    'task.calendar_shared' => ['module' => 'task', 'sub_module' => 'Calendar', 'tier' => 'business', 'subject' => 'calendar_share', 'label' => 'Calendar shared', 'changes' => false,
        'summary' => '{actor} shared their calendar'],
    'task.calendar_share_removed' => ['module' => 'task', 'sub_module' => 'Calendar', 'tier' => 'business', 'subject' => 'calendar_share', 'label' => 'Calendar sharing removed', 'changes' => false,
        'summary' => '{actor} stopped sharing their calendar with {subject}'],

    // ------------------------------------------------- milestones, dependencies
    'task.milestone_created' => $milestone + ['label' => 'Milestone added', 'summary' => '{actor} added the milestone {subject}', 'fields' => $milestoneFields],
    'task.milestone_updated' => $milestone + ['label' => 'Milestone changed', 'summary' => '{actor} changed the milestone {subject}', 'fields' => $milestoneFields],
    'task.milestone_removed' => $milestone + ['label' => 'Milestone removed', 'changes' => false, 'summary' => '{actor} removed the milestone {subject}'],
    'task.dependency_created' => $dependency + ['label' => 'Task dependency added', 'summary' => '{actor} linked two tasks as dependent', 'fields' => $dependencyFields],
    'task.dependency_updated' => $dependency + ['label' => 'Task dependency changed', 'summary' => '{actor} changed a dependency between two tasks', 'fields' => $dependencyFields],
    'task.dependency_removed' => $dependency + ['label' => 'Task dependency removed', 'changes' => false, 'summary' => '{actor} removed a dependency between two tasks'],

    // ---------------------------------------------------------------- templates
    'task.template_saved' => $template + ['label' => 'Task template saved', 'summary' => '{actor} saved the task template {subject}', 'fields' => ['name' => ['label' => 'Name']]],
    'task.template_removed' => $template + ['label' => 'Task template deleted', 'changes' => false, 'summary' => '{actor} deleted the task template {subject}'],

    // -------------------------------------------------------------------- tasks
    'task.task_added' => $taskItem + ['label' => 'Task created', 'summary' => '{actor} created the task {subject}', 'fields' => [
        'task_title' => ['label' => 'Title'],
        'task_date' => ['label' => 'Due date', 'type' => 'date'],
        'status' => ['label' => 'Status', 'type' => 'status'],
        'task_type' => ['label' => 'Priority', 'type' => 'priority'],
        'task_allocated_to' => $person('Assigned to'),
    ]],
    'task.task_project_linked' => $taskItem + ['label' => 'Task put into a project', 'changes' => false, 'summary' => '{actor} put the task {subject} into a project'],
    'task.task_visibility_changed' => $taskItem + ['label' => 'Task visibility changed', 'summary' => '{actor} changed who can see the task {subject}',
        'fields' => ['visibility' => ['label' => 'Who can see it', 'type' => 'status', 'map' => ['PRIVATE' => 'Only the people on it', 'PUBLIC' => 'Everyone']]]],
    'task.task_commented' => array_replace($taskItem, ['tier' => 'activity']) + ['label' => 'Comment added to a task', 'changes' => false, 'summary' => '{actor} commented on the task {subject}'],
    'task.task_repeat_set' => $taskItem + ['label' => 'Task repeat set', 'changes' => false, 'summary' => '{actor} set the repeat of the task {subject}'],
    'task.task_repeat_cleared' => $taskItem + ['label' => 'Task repeat removed', 'changes' => false, 'summary' => '{actor} removed the repeat of the task {subject}'],
    'task.task_competencies_saved' => $taskItem + ['label' => 'Task skills saved', 'changes' => false, 'summary' => '{actor} saved the skills linked to the task {subject}'],
    // The job-role duty a task is an instance of (S1, 30 Dec 2026, item B). A link is written only when a person says yes: a manager approving a proposal in "Duty links", or the Edit Task form. The values
    // are the words of the duty; the id and the role are in the entry's facts.
    'task.duty_linked' => $taskItem + ['label' => 'Task linked to a job-role duty', 'summary' => '{actor} linked the task {subject} to the duty "{new:duty}"',
        'fields' => ['duty' => ['label' => 'Job-role duty', 'kind' => 'assignment']]],
    'task.duty_unlinked' => $taskItem + ['label' => 'Task unlinked from a job-role duty', 'summary' => '{actor} removed the duty "{old:duty}" from the task {subject}',
        'fields' => ['duty' => ['label' => 'Job-role duty', 'kind' => 'assignment']]],
    'task.duty_link_skipped' => $taskItem + ['label' => 'Duty link proposal skipped', 'changes' => false, 'summary' => '{actor} skipped the proposed job-role duty for the task {subject}'],
    'task.task_file_added' => $taskItem + ['label' => 'File added to a task', 'changes' => false, 'summary' => '{actor} added a file to the task {subject}'],
    'task.task_file_restored' => $taskItem + ['label' => 'Earlier file version restored', 'changes' => false, 'summary' => '{actor} restored an earlier version of a file of the task {subject}'],
    'task.task_document_added' => $taskItem + ['label' => 'Document added to a task', 'changes' => false, 'summary' => '{actor} added a document to the task {subject}'],
    'task.task_document_removed' => $taskItem + ['label' => 'Document removed from a task', 'changes' => false, 'summary' => '{actor} removed a document from the task {subject}'],
    'task.tasks_imported' => ['module' => 'task', 'sub_module' => 'Tasks', 'tier' => 'business', 'subject' => 'task', 'label' => 'Tasks imported from a file', 'changes' => false,
        'summary' => '{actor} imported tasks from a file'],

    // ------------------------------------------- statuses and priorities (configuration)
    // Written by TaskOptionController through TaskAuditService::configChanged (type `task_config.<event>`, payload `subject` = 'Status "Review"'). Without an entry here the event is
    // filed under a module called `task_config`, which no module view contains: the entry only files it under Task Management and words it.
    'task_config.status_created' => $optionStatus + ['label' => 'Task status added', 'summary' => '{actor} added a custom task status: {with:subject}'],
    'task_config.status_updated' => $optionStatus + ['label' => 'Task status changed', 'summary' => '{actor} changed a custom task status: {with:subject}'],
    'task_config.status_deactivated' => $optionStatus + ['label' => 'Task status switched off', 'summary' => '{actor} switched off a custom task status: {with:subject}'],
    'task_config.priority_created' => $optionPriority + ['label' => 'Task priority added', 'summary' => '{actor} added a custom task priority: {with:subject}'],
    'task_config.priority_updated' => $optionPriority + ['label' => 'Task priority changed', 'summary' => '{actor} changed a custom task priority: {with:subject}'],
    'task_config.priority_deactivated' => $optionPriority + ['label' => 'Task priority switched off', 'summary' => '{actor} switched off a custom task priority: {with:subject}'],

    // ------------------------------------------------------------------ backlog
    'task.backlog_item_created' => $backlog + [
        'label' => 'Backlog item added',
        'summary' => '{actor} added the backlog item {subject}',
        'fields' => $backlogFields,
    ],

    'task.backlog_item_updated' => $backlog + [
        'label' => 'Backlog item changed',
        'summary' => '{actor} changed the backlog item {subject}',
        'fields' => $backlogFields,
    ],

    'task.backlog_item_removed' => $backlog + [
        'label' => 'Backlog item removed', 'changes' => false,
        'summary' => '{actor} removed the backlog item {subject}',
    ],

    // Dragging an item up or down only changes its place in the list: activity, not a business change.
    'task.backlog_item_ranked' => array_replace($backlog, [
        'label' => 'Backlog item moved', 'tier' => 'activity', 'changes' => false,
        'summary' => '{actor} moved the backlog item {subject} in the list',
    ]),

    'task.backlog_item_assigned' => $backlog + [
        'label' => 'Backlog item turned into a task',
        'summary' => '{actor} turned the backlog item {subject} into a task',
        'fields' => ['status' => $backlogFields['status']],
    ],
];
