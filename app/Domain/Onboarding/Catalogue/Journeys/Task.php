<?php

namespace App\Domain\Onboarding\Catalogue\Journeys;

use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;

/**
 * TASKS: projects, tasks and the calendar.
 *
 * `task.created_by` and `task.task_allocated_to` are user ids of the same organisation (checked on dev, c_usercol_check output). A project is counted without looking at
 * `project_kind` on purpose: that column came with Support Projects and is not on every host, so a missing column would break the step. The cost is that a Support project
 * also counts as a project (see CATALOGUE.md, "Known limits").
 */
final class Task
{
    private const STATUSES = '/module/task-management/task-status';

    private const PROJECTS = '/module/task-management/projects-and-workstreams';

    private const DEPENDENCIES = '/module/task-management/dependencies-and-workstreams';

    private const MY_TASKS = '/module/task-management/my-tasks';

    private const CALENDAR = '/module/task-management/task-calendar';

    public static function journey(): Journey
    {
        $managers = ['administrator', 'hr_manager', 'department_head', 'reporting_manager'];

        return new Journey('task', 'Tasks', 'Projects, tasks and your calendar', [
            new Step(
                key: 'task.statuses',
                kind: 'setup',
                scope: 'org',
                title: 'Set up your task statuses',
                why: 'The standard statuses work as they are; add your own only if your team uses other words.',
                doneWhen: 'At least one status of your own exists',
                gate: Gate::add(self::STATUSES),
                actionLabel: 'Open status management',
                actionLink: self::STATUSES,
                audience: ['administrator'],
                proof: Proof::rows('task_management_statuses', 1, softDelete: null, where: [['active', '=', 1]], noun: 'status/statuses'),
                skippable: true,
            ),
            new Step(
                key: 'task.project',
                kind: 'setup',
                scope: 'org',
                title: 'Create your first project',
                why: 'A project groups related tasks, people and dates in one place.',
                doneWhen: 'At least one project exists',
                gate: Gate::add(self::PROJECTS),
                actionLabel: 'Open projects',
                actionLink: self::PROJECTS,
                audience: $managers,
                proof: Proof::rows('task_management_projects', 1, softDelete: null, where: [['archived_at', '=', null]], noun: 'project'),
            ),
            new Step(
                key: 'task.dependency',
                kind: 'setup',
                scope: 'org',
                title: 'Link tasks that depend on each other',
                why: 'A dependency shows which task has to finish before another can start.',
                doneWhen: 'At least one dependency exists',
                gate: Gate::add(self::DEPENDENCIES),
                actionLabel: 'Open dependencies',
                actionLink: self::DEPENDENCIES,
                audience: $managers,
                proof: Proof::rows('task_management_dependencies', 1, softDelete: null, noun: 'dependency/dependencies'),
                after: ['task.project'],
                skippable: true,
            ),
            new Step(
                key: 'task.first_task',
                kind: 'use',
                scope: 'user',
                title: 'Create your first task',
                why: 'Tasks you create appear on your list with their due date and status.',
                doneWhen: 'You have created at least one task',
                gate: Gate::add(self::MY_TASKS),
                actionLabel: 'Open my tasks',
                actionLink: self::MY_TASKS,
                audience: ['*'],
                proof: Proof::rows('task', 1, userColumn: 'created_by', noun: 'task'),
            ),
            new Step(
                key: 'task.finish_task',
                kind: 'use',
                scope: 'user',
                title: 'Finish a task assigned to you',
                why: 'Completing a task updates your progress and what your manager sees.',
                doneWhen: 'You have completed at least one task',
                gate: Gate::view(self::MY_TASKS),
                actionLabel: 'Open my tasks',
                actionLink: self::MY_TASKS,
                audience: ['*'],
                proof: Proof::rows('task', 1, where: [['status', '=', 'COMPLETED']], userColumn: 'task_allocated_to', noun: 'completed task'),
            ),
            new Step(
                key: 'task.calendar',
                kind: 'use',
                scope: 'user',
                title: 'Add an event to your task calendar',
                why: 'Your calendar brings tasks, meetings and deadlines into one view.',
                doneWhen: 'You have added at least one calendar event',
                gate: Gate::add(self::CALENDAR),
                actionLabel: 'Open task calendar',
                actionLink: self::CALENDAR,
                audience: ['*'],
                proof: Proof::rows('task_management_calendar_events', 1, userColumn: 'owner_id', noun: 'event'),
                skippable: true,
            ),
        ]);
    }
}
