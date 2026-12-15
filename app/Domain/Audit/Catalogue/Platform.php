<?php

/**
 * Platform Services: Workflows (the Automation engine), Schedules and Approvals. These modules already write their own events through EventRecorder with the record they belong to
 * (`entity_type` + `entity_id`: the automation, the run, the task); this file only gives those events their words and their module, so the central screen and a record's history read
 * "Asha activated the automation Welcome new hire" instead of "Automation activated. By Asha." The writers are NOT touched (their files belong to the Workflows session).
 *
 * A run's events point at the RUN (`automation_run`, the run id is in the payload); the automation they belong to is that run's own record. Nothing here invents a value: a sentence
 * uses only what the event stored.
 */
return [
    'automation.created' => [
        'module' => 'platform', 'sub_module' => 'Workflows', 'tier' => 'business', 'label' => 'Automation created', 'subject' => 'automation', 'changes' => false,
        'summary' => '{actor} created the automation {subject}',
    ],
    'automation.published' => [
        'module' => 'platform', 'sub_module' => 'Workflows', 'tier' => 'business', 'label' => 'Automation published', 'subject' => 'automation', 'changes' => false,
        'summary' => '{actor} published version {with:version|a new version} of {subject}',
    ],
    'automation.activated' => [
        'module' => 'platform', 'sub_module' => 'Workflows', 'tier' => 'business', 'label' => 'Automation activated', 'subject' => 'automation', 'changes' => false,
        'summary' => '{actor} switched on the automation {subject}',
    ],
    'automation.paused' => [
        'module' => 'platform', 'sub_module' => 'Workflows', 'tier' => 'business', 'label' => 'Automation paused', 'subject' => 'automation', 'changes' => false,
        'summary' => '{actor} paused the automation {subject} ({with:reason|no reason given})',
    ],
    'automation.resumed' => [
        'module' => 'platform', 'sub_module' => 'Workflows', 'tier' => 'business', 'label' => 'Automation resumed', 'subject' => 'automation', 'changes' => false,
        'summary' => '{actor} resumed the automation {subject}',
    ],
    'automation.archived' => [
        'module' => 'platform', 'sub_module' => 'Workflows', 'tier' => 'business', 'label' => 'Automation archived', 'subject' => 'automation', 'changes' => false,
        'summary' => '{actor} archived the automation {subject}',
    ],
    'automation.run_started' => [
        'module' => 'platform', 'sub_module' => 'Workflow runs', 'tier' => 'activity', 'label' => 'Run started', 'subject' => 'automation_run', 'changes' => false,
        'summary' => '{actor} started run {with:run_id|?} of an automation by hand',
    ],
    'automation.run_finished' => [
        'module' => 'platform', 'sub_module' => 'Workflow runs', 'tier' => 'activity', 'label' => 'Run finished', 'subject' => 'automation_run', 'changes' => false,
        'summary' => 'Run {with:run_id|?} of an automation finished ({with:records|0} records) by {actor}',
    ],
    'automation.run_failed' => [
        'module' => 'platform', 'sub_module' => 'Workflow runs', 'tier' => 'activity', 'label' => 'Run failed', 'subject' => 'automation_run', 'outcome' => 'failure', 'changes' => false,
        'summary' => 'Run {with:run_id|?} of an automation failed: {with:reason|no reason recorded}',
    ],
    'automation.notice' => [
        'module' => 'platform', 'sub_module' => 'Workflow runs', 'tier' => 'activity', 'label' => 'Notice sent by an automation', 'subject' => 'automation_run', 'changes' => false,
        'summary' => 'An automation sent a notice: {with:title|untitled}',
    ],

    // Schedules and approvals.
    'platform.scheduler.task_run_failed' => [
        'module' => 'platform', 'sub_module' => 'Schedules', 'tier' => 'activity', 'label' => 'Scheduled task failed', 'subject' => 'scheduled_task', 'outcome' => 'failure', 'changes' => false,
        'summary' => '{actor} ran the scheduled task {with:task_key|?} now, and it failed (exit code {with:exit_code|?})',
    ],
    'platform.approval.chain_voided' => [
        'module' => 'platform', 'sub_module' => 'Approvals', 'tier' => 'business', 'label' => 'Approval chain set aside', 'changes' => false,
        'summary' => 'The approval chain {with:workflow_name|?} was set aside for a record: {with:reason|no reason recorded}',
    ],
];
