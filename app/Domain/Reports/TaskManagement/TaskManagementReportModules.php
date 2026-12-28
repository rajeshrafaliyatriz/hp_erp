<?php

namespace App\Domain\Reports\TaskManagement;

use App\Domain\Reports\ReportFieldDefinition;
use App\Domain\Reports\ReportJoinDefinition;
use App\Domain\Reports\ReportModuleDefinition;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Database\Query\Builder;

/**
 * Task Management's reportable modules — the proving ground for the
 * generic report engine (Docs/reports-engine/PLAN.md, Phase 1), registered
 * here and nowhere else; ReportModuleRegistry only merges this array in.
 *
 * Schema verified directly against the real migrations before writing
 * this (not assumed from an earlier research pass):
 * `database/migrations/2025_06_21_050744_create_task_table.php` +
 * `2026_08_04_130000_add_planning_columns_to_task_table.php` (tasks),
 * `2026_10_10_090000_create_task_management_calendar_events_table.php`
 * (events — its own table, deliberately not a type column on `task`),
 * `2026_07_28_000000_create_task_management_project_tables.php` (projects
 * + the `task_management_project_tasks` pivot). `task_management_projects`
 * has NO soft-delete column (`archived_at` is a different, domain-specific
 * concept, not a generic delete) — confirmed, not assumed.
 */
final class TaskManagementReportModules
{
    /**
     * 'ongoing' or 'action' for the task a task_links row (alias $linkAlias) belongs to. A task with no link row is an action (CONTRACT C9). Plain SQL for MariaDB 10.1 and SQLite.
     * Used by the Tasks report's Kind field and by the AI "Tasks" source, so the two cannot disagree.
     */
    public static function kindSql(string $linkAlias): string
    {
        $types = LinkedTaskService::ongoingTypes();
        if ($types === []) {
            return "'action'";
        }
        $in = implode(', ', array_map(fn (string $t) => "'" . str_replace("'", '', $t) . "'", $types));

        return "CASE WHEN {$linkAlias}.source_type IN ({$in}) THEN 'ongoing' ELSE 'action' END";
    }

    /** The label of the record a task stands for ("Lead", "Support ticket"), NULL for a task made by hand. Read from the registry, like LinkedTaskService::describeLink(). */
    public static function sourceLabelSql(string $linkAlias): string
    {
        $labels = ['ticket' => 'Support ticket', 'calendar_event' => 'Calendar event', 'process_step' => 'Process step', 'onboarding_task' => 'Onboarding task'];
        foreach ((array) config('task_link_sources', []) as $type => $entry) {
            if (is_array($entry)) {
                $labels[(string) $type] = (string) ($entry['label'] ?? ucfirst(str_replace('_', ' ', (string) $type)));
            }
        }
        $when = '';
        foreach ($labels as $type => $label) {
            $when .= " WHEN '" . str_replace("'", '', $type) . "' THEN '" . str_replace("'", "''", $label) . "'";
        }

        return "CASE {$linkAlias}.source_type{$when} ELSE NULL END";
    }

    /**
     * Who may see which row (CONTRACT C10.4): a task that stands for a CRM record or a ticket carries that record's text, so a tenant-wide report shows it only to the people who may see it.
     * The engine (ReportQueryExecutionService) knows no viewer today and caches one result per organisation, so it must call this on the query of a viewer-specific run and put the
     * viewer in its cache key; until it does, the report is as visible as it always was.
     */
    public static function scopeToViewer(Builder $query, string $moduleKey, int $viewerId, bool $privileged): void
    {
        if ($moduleKey === 'task_management.tasks') {
            LinkedTaskService::whereVisibleTo($query, 't', $viewerId, $privileged);
        }
    }

    /** @return ReportModuleDefinition[] */
    public static function definitions(): array
    {
        return [
            self::tasks(),
            self::events(),
            self::projects(),
        ];
    }

    private static function tasks(): ReportModuleDefinition
    {
        $linked = LinkedTaskService::enabled();

        return new ReportModuleDefinition(
            key: 'task_management.tasks',
            label: 'Tasks',
            table: 'task',
            alias: 't',
            tenantColumn: 'sub_institute_id',
            softDeleteColumn: 'deleted_at',
            primaryKey: 'id',
            // Order here is the DEFAULT column order a new report (or a
            // drill-down table) shows before anyone has dragged a column
            // elsewhere — Assignee leads (so it's the sticky/pinned column
            // by default too, since both the builder wizard and TabularView
            // just render `columns` in array order), matching what was
            // actually asked for live rather than the previous order, which
            // buried Assignee 12th and cut it out of every drill-down table
            // entirely (`defaultDrilldownColumns()`'s own first-8 slice).
            fields: [
                ReportFieldDefinition::userRef('task_allocated_to', 'Assignee', "TRIM(CONCAT_WS(' ', u_assignee.first_name, u_assignee.middle_name, u_assignee.last_name))", defaultColumn: true),
                ReportFieldDefinition::varchar('task_title', 'Task', 't.task_title', groupable: false, defaultColumn: true),
                ReportFieldDefinition::varchar('task_description', 'Description', 't.task_description', groupable: false, defaultColumn: true),
                ReportFieldDefinition::date('task_date', 'Due Date', 't.task_date', defaultColumn: true),
                ReportFieldDefinition::varchar('status', 'Status', 't.status', defaultColumn: true),
                ReportFieldDefinition::userRef('task_allocated', 'Assigned By', "TRIM(CONCAT_WS(' ', u_allocator.first_name, u_allocator.middle_name, u_allocator.last_name))", defaultColumn: true),
                // The stored word (Urgent, High, Medium, Low or a custom priority) is what every filter, sort and grouping compares; what a person READS in a column, a group, a chart or an export
                // is the organisation's own word for it (ReportQueryExecutionService::worded).
                ReportFieldDefinition::varchar('task_type', 'Priority', 't.task_type', words: ReportFieldDefinition::TASK_PRIORITY),
                // Real `time` columns (confirmed: `SHOW COLUMNS FROM task`),
                // not a separate start/end DATE — task_date is the one due
                // date this module has. Offered, not default-checked, per
                // the user's own "(optional)" on both.
                ReportFieldDefinition::varchar('time_start', 'Start', 't.time_start', groupable: false),
                ReportFieldDefinition::varchar('time_end', 'End', 't.time_end', groupable: false),
                ReportFieldDefinition::date('planned_start_date', 'Planned Start', 't.planned_start_date'),
                ReportFieldDefinition::varchar('kra', 'KRA', 't.kra'),
                ReportFieldDefinition::varchar('kpa', 'KPA', 't.kpa'),
                ReportFieldDefinition::numeric('estimated_hours', 'Estimated Hours', 't.estimated_hours'),
                ReportFieldDefinition::numeric('actual_hours', 'Actual Hours', 't.actual_hours'),
                ReportFieldDefinition::numeric('remaining_hours', 'Remaining Hours', 't.remaining_hours'),
                ReportFieldDefinition::varchar('delay_category', 'Delay Category', 't.delay_category'),
                // Where the task came from and whether it is an ongoing responsibility (CONTRACT C10.1). Optional columns, read through a LEFT JOIN on task_links that exists only
                // while linked tasks are on; off, there is no join, Source is empty and every task is an action.
                ReportFieldDefinition::varchar('source_label', 'Source', $linked ? self::sourceLabelSql('tl_src') : "''"),
                ReportFieldDefinition::varchar('source_kind', 'Kind', $linked ? self::kindSql('tl_src') : "'action'"),
                // Sort only: the same due date with a task that has none LAST (an ascending sort puts NULL first, which would open "All Open Tasks" with every ongoing responsibility).
                ReportFieldDefinition::varchar('task_date_undated_last', 'Due Date (no date last)', "COALESCE(t.task_date, '9999-12-31')", groupable: false),
            ],
            joins: [
                'task_management.projects' => ReportJoinDefinition::pivot(
                    'task_management.projects',
                    'task_management_project_tasks',
                    'task_id',
                    'project_id',
                ),
            ],
            alwaysJoins: array_merge([
                ['table' => 'tbluser', 'alias' => 'u_assignee', 'localColumn' => 'task_allocated_to', 'foreignColumn' => 'id'],
                ['table' => 'tbluser', 'alias' => 'u_allocator', 'localColumn' => 'task_allocated', 'foreignColumn' => 'id'],
            ], $linked ? [
                // One row at most: task_links is unique on (organisation, task) and a task id belongs to one organisation.
                ['table' => 'task_links', 'alias' => 'tl_src', 'localColumn' => 'id', 'foreignColumn' => 'task_id'],
            ] : []),
            colorByUserColumn: 't.task_allocated_to',
        );
    }

    private static function events(): ReportModuleDefinition
    {
        return new ReportModuleDefinition(
            key: 'task_management.events',
            label: 'Events',
            table: 'task_management_calendar_events',
            alias: 'e',
            tenantColumn: 'sub_institute_id',
            softDeleteColumn: 'deleted_at',
            primaryKey: 'id',
            fields: [
                ReportFieldDefinition::varchar('title', 'Event Title', 'e.title', groupable: false),
                ReportFieldDefinition::date('start_at', 'Start', 'e.start_at'),
                ReportFieldDefinition::date('end_at', 'End', 'e.end_at'),
                ReportFieldDefinition::varchar('location', 'Location', 'e.location'),
                ReportFieldDefinition::varchar('status', 'Status', 'e.status'), // Planned | Held | Cancelled
                ReportFieldDefinition::userRef('owner_id', 'Owner', "TRIM(CONCAT_WS(' ', u_owner.first_name, u_owner.middle_name, u_owner.last_name))"),
                /*
                 * What this event is attached to (LEAD|CONTACT|ORGANIZATION|
                 * OPPORTUNITY|TICKET|PROJECT|WORKSTREAM|TASK|BACKLOG_ITEM|
                 * null) - this is CRM's real "Activity Reports" data
                 * source, NOT a separate crm_activities table. CRM already
                 * has a working "Activity" tab (CrmScheduleTab) that reads
                 * and writes events here filtered by linked_type/linked_id
                 * (CalendarController::linkedTargetExists()), built
                 * specifically to reuse this table instead of a parallel
                 * CRM-only calendar. A prior pass of this same engine
                 * (since reverted) built crm_activities as a new table
                 * before discovering this — Phase 3's CRM "Activity
                 * Reports" folder filters this same module to the 5 CRM
                 * linked_type values via an advanced_filter, nothing more.
                 */
                ReportFieldDefinition::varchar('linked_type', 'Linked To', 'e.linked_type'),
                ReportFieldDefinition::varchar('linked_id', 'Linked Record Id', 'e.linked_id', groupable: false),
            ],
            alwaysJoins: [
                ['table' => 'tbluser', 'alias' => 'u_owner', 'localColumn' => 'owner_id', 'foreignColumn' => 'id'],
            ],
            colorByUserColumn: 'e.owner_id',
        );
    }

    private static function projects(): ReportModuleDefinition
    {
        return new ReportModuleDefinition(
            key: 'task_management.projects',
            label: 'Projects',
            table: 'task_management_projects',
            alias: 'p',
            tenantColumn: 'sub_institute_id',
            softDeleteColumn: null, // confirmed: no deleted_at — archived_at is a different concept, not a generic delete
            primaryKey: 'id',
            fields: [
                ReportFieldDefinition::varchar('code', 'Code', 'p.code', groupable: false),
                ReportFieldDefinition::varchar('name', 'Project', 'p.name', groupable: false),
                ReportFieldDefinition::varchar('category', 'Category', 'p.category'),
                ReportFieldDefinition::varchar('priority', 'Priority', 'p.priority'),
                ReportFieldDefinition::varchar('status', 'Status', 'p.status'),
                ReportFieldDefinition::date('start_date', 'Start Date', 'p.start_date'),
                ReportFieldDefinition::date('due_date', 'Due Date', 'p.due_date'),
                ReportFieldDefinition::numeric('budget_estimate', 'Budget Estimate', 'p.budget_estimate'),
                ReportFieldDefinition::userRef('manager_id', 'Manager', "TRIM(CONCAT_WS(' ', u_manager.first_name, u_manager.middle_name, u_manager.last_name))"),
            ],
            alwaysJoins: [
                ['table' => 'tbluser', 'alias' => 'u_manager', 'localColumn' => 'manager_id', 'foreignColumn' => 'id'],
            ],
        );
    }
}
