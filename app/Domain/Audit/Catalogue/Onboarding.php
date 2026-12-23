<?php

/**
 * Talent Management > Onboarding: the journey of a new hire (stages, tasks, documents, notes, probation and confirmation, assets, benefits, policies, payroll set-up).
 *
 * Written by the coverage floor from the route declarations in `../Routes/Onboarding.php`; no controller was changed (the onboarding controllers are open in other sessions).
 * The controllers also write an OLD per-module trail (`talent_onboarding_activity_log`) through `logOnboardingActivity()`: that table reaches the unified log only by a manual
 * backfill, so every change route is declared here and the unified log gets a real event now. The old trail is untouched.
 *
 * What is NOT copied into the log: the text of a note (only "changed, value hidden"), a nominee's name, the coverage amount of a benefit, and every payroll detail (bank, PAN, Aadhaar,
 * UAN: the payroll route records only THAT payroll details were saved). A candidate's e-mail and phone are masked by the platform's classifier.
 */

$journey = ['module' => 'onboarding', 'sub_module' => 'Journeys', 'tier' => 'business', 'subject' => 'onboarding_journey'];
$stage = ['module' => 'onboarding', 'sub_module' => 'Journey stages', 'tier' => 'business', 'subject' => 'onboarding_stage'];
$task = ['module' => 'onboarding', 'sub_module' => 'Tasks', 'tier' => 'business', 'subject' => 'onboarding_task'];
$document = ['module' => 'onboarding', 'sub_module' => 'Documents', 'tier' => 'business', 'subject' => 'onboarding_document'];
$note = ['module' => 'onboarding', 'sub_module' => 'Notes', 'tier' => 'business', 'subject' => 'onboarding_note'];
$probation = ['module' => 'onboarding', 'sub_module' => 'Probation and confirmation', 'tier' => 'business', 'subject' => 'onboarding_journey'];
$workstream = ['module' => 'onboarding', 'sub_module' => 'Assets, benefits and policies', 'tier' => 'business', 'subject' => 'onboarding_journey'];

$person = fn (string $label, string $kind = 'assignment') => ['label' => $label, 'type' => 'reference', 'ref' => 'user', 'kind' => $kind];

$journeyStage = ['label' => 'Stage', 'type' => 'status', 'map' => [
    'offer_accepted' => 'Offer accepted', 'preboarding' => 'Preboarding', 'first_day' => 'First day', 'orientation' => 'Orientation',
    'team_integration' => 'Team integration', 'probation' => 'Probation', 'confirmed' => 'Confirmed', 'exited' => 'Exited',
]];
$journeyStatus = ['label' => 'Status', 'type' => 'status', 'map' => [
    'not-started' => 'Not started', 'in-progress' => 'In progress', 'completed' => 'Completed', 'on-hold' => 'On hold', 'cancelled' => 'Cancelled',
]];
$confirmation = ['label' => 'Confirmation', 'type' => 'status', 'map' => ['pending' => 'Pending', 'confirmed' => 'Confirmed', 'extended' => 'Probation extended', 'terminated' => 'Terminated']];

$journeyFields = [
    'candidate_name' => ['label' => 'Name'],
    'candidate_email' => ['label' => 'Email'],
    'candidate_phone' => ['label' => 'Phone'],
    'employee_id' => $person('Employee'),
    'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'],
    'location' => ['label' => 'Location'],
    'position' => ['label' => 'Position'],
    'joining_date' => ['label' => 'Joining date', 'type' => 'date'],
    'stage' => $journeyStage,
    'status' => $journeyStatus,
    'buddy_id' => $person('Onboarding buddy'),
    'manager_id' => $person('Reporting manager'),
    'probation_start' => ['label' => 'Probation start', 'type' => 'date'],
    'probation_end' => ['label' => 'Probation end', 'type' => 'date'],
    'notes' => ['label' => 'Notes', 'class' => 'changed_only'],
];

$stageStatus = ['label' => 'Status', 'type' => 'status', 'map' => ['pending' => 'Pending', 'in_progress' => 'In progress', 'completed' => 'Completed', 'skipped' => 'Skipped']];

$taskCategory = ['label' => 'Category', 'type' => 'status', 'map' => [
    'documents' => 'Documents', 'compliance' => 'Compliance', 'it' => 'IT', 'learning' => 'Learning', 'payroll' => 'Payroll', 'benefits' => 'Benefits', 'personal' => 'Personal',
]];
$taskStatus = ['label' => 'Status', 'type' => 'status', 'map' => ['pending' => 'Pending', 'in_progress' => 'In progress', 'sent' => 'Sent', 'completed' => 'Completed', 'blocked' => 'Blocked']];
$taskFields = [
    'title' => ['label' => 'Task'],
    'category' => $taskCategory,
    'owner_id' => $person('Owner'),
    'owner_label' => ['label' => 'Owning team'],
    'due_date' => ['label' => 'Due date', 'type' => 'date'],
    'status' => $taskStatus,
];

$documentStatus = ['label' => 'Status', 'type' => 'status', 'map' => ['pending' => 'Requested', 'sent' => 'Sent', 'received' => 'Received', 'verified' => 'Verified', 'rejected' => 'Rejected']];
$documentFields = [
    'title' => ['label' => 'Document'],
    'status' => $documentStatus,
    'is_mandatory' => ['label' => 'Mandatory', 'type' => 'bool'],
    'due_date' => ['label' => 'Due date', 'type' => 'date'],
    'file_name' => ['label' => 'File'],
    'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
];

$noteFields = [
    'visibility' => ['label' => 'Visibility', 'type' => 'status', 'map' => ['internal' => 'Internal (HR only)', 'shared' => 'Shared']],
    'note' => ['label' => 'Note', 'class' => 'changed_only'],
];

return [
    // ---- the journey ------------------------------------------------------------------------------------------------------------------------------------------------------
    // Written by the journey factory itself (EventRecorder): the controller route AND the hiring reactor both end here, so this entry gives that existing event its place and its words.
    'onboarding.journey_started' => $journey + ['label' => 'Onboarding started', 'changes' => false, 'summary' => '{actor} started the onboarding journey {with:journey_code|}'],
    'onboarding.journey_updated' => $journey + ['label' => 'Onboarding journey changed', 'summary' => '{actor} changed the onboarding journey of {subject}', 'fields' => $journeyFields],
    'onboarding.journey_deleted' => $journey + ['label' => 'Onboarding journey deleted', 'changes' => false, 'summary' => '{actor} deleted the onboarding journey of {subject}'],

    // ---- stages of the journey --------------------------------------------------------------------------------------------------------------------------------------------
    'onboarding.stage_updated' => $stage + ['label' => 'Journey stage changed', 'summary' => '{actor} changed the journey stage {subject}', 'fields' => [
        'title' => ['label' => 'Stage'],
        'start_date' => ['label' => 'Start date', 'type' => 'date'],
        'end_date' => ['label' => 'End date', 'type' => 'date'],
        'status' => $stageStatus,
        'notes' => ['label' => 'Notes', 'class' => 'changed_only'],
    ]],
    // `completed_at` is tracked because pressing "complete" again re-stamps it (the oracle saw the table change with no tracked field different): that is a change to the recorded completion time.
    'onboarding.stage_completed' => $stage + ['label' => 'Journey stage completed or reopened', 'summary' => '{actor} marked the journey stage {subject} as {new:status|completed (again)}', 'fields' => [
        'status' => $stageStatus,
        'completed_at' => ['label' => 'Completed at', 'type' => 'datetime'],
    ]],

    // ---- tasks ------------------------------------------------------------------------------------------------------------------------------------------------------------
    'onboarding.task_created' => $task + ['label' => 'Onboarding task added', 'summary' => '{actor} added the onboarding task {subject}', 'fields' => $taskFields],
    'onboarding.task_updated' => $task + ['label' => 'Onboarding task changed', 'summary' => '{actor} changed the onboarding task {subject}', 'fields' => $taskFields],
    'onboarding.task_status_changed' => $task + ['label' => 'Onboarding task completed or reopened', 'summary' => '{actor} marked the onboarding task {subject} as {new:status|completed (again)}', 'fields' => [
        'status' => $taskStatus,
        'completed_at' => ['label' => 'Completed at', 'type' => 'datetime'],
    ]],
    'onboarding.task_deleted' => $task + ['label' => 'Onboarding task deleted', 'changes' => false, 'summary' => '{actor} deleted the onboarding task {subject}'],
    // A bulk action (complete, reopen, reassign, delete, record a reminder) names no single record and its kind is in the request body, which the floor never reads.
    'onboarding.tasks_bulk' => $task + ['label' => 'Bulk action on onboarding tasks', 'changes' => false, 'summary' => '{actor} applied a bulk action to onboarding tasks'],

    // ---- documents --------------------------------------------------------------------------------------------------------------------------------------------------------
    'onboarding.document_requested' => $document + ['label' => 'Onboarding document requested', 'summary' => '{actor} requested the onboarding document {subject}', 'fields' => $documentFields],
    'onboarding.document_updated' => $document + ['label' => 'Onboarding document changed', 'summary' => '{actor} changed the onboarding document {subject}', 'fields' => $documentFields],
    'onboarding.document_deleted' => $document + ['label' => 'Onboarding document removed', 'changes' => false, 'summary' => '{actor} removed the onboarding document {subject}'],

    // ---- notes (the text itself is never copied) --------------------------------------------------------------------------------------------------------------------------
    'onboarding.note_added' => $note + ['label' => 'Onboarding note added', 'summary' => '{actor} added a note to an onboarding journey', 'fields' => $noteFields],
    'onboarding.note_updated' => $note + ['label' => 'Onboarding note edited', 'summary' => '{actor} edited a note on an onboarding journey', 'fields' => $noteFields],
    'onboarding.note_deleted' => $note + ['label' => 'Onboarding note deleted', 'changes' => false, 'summary' => '{actor} deleted a note from an onboarding journey'],

    // ---- probation and confirmation ---------------------------------------------------------------------------------------------------------------------------------------
    'onboarding.probation_window_changed' => $probation + ['label' => 'Probation window set', 'summary' => '{actor} set the probation window of {subject}', 'fields' => [
        'probation_start' => ['label' => 'Probation start', 'type' => 'date'],
        'probation_end' => ['label' => 'Probation end', 'type' => 'date'],
    ]],
    'onboarding.probation_decided' => $probation + ['label' => 'Probation decision', 'summary' => '{actor} decided the probation of {subject}: {new:confirmation_status|recorded}', 'fields' => [
        'confirmation_status' => $confirmation,
        'confirmed_on' => ['label' => 'Decision date', 'type' => 'date'],
        'extension_end' => ['label' => 'Probation extended to', 'type' => 'date'],
        'probation_end' => ['label' => 'Probation end', 'type' => 'date'],
        'stage' => $journeyStage,
        'status' => $journeyStatus,
    ]],

    // ---- assets, benefits, policies, payroll set-up -----------------------------------------------------------------------------------------------------------------------
    'onboarding.asset_issued' => $workstream + ['label' => 'Asset issued to a new hire', 'summary' => '{actor} issued the asset {subject}', 'fields' => [
        'asset_type' => ['label' => 'Kind of asset', 'type' => 'status', 'map' => [
            'laptop' => 'Laptop', 'desktop' => 'Desktop', 'monitor' => 'Monitor', 'phone' => 'Phone', 'sim' => 'SIM card', 'access_card' => 'Access card',
            'headset' => 'Headset', 'software_licence' => 'Software licence', 'other' => 'Other',
        ]],
        'make_model' => ['label' => 'Make and model'],
        'serial_no' => ['label' => 'Serial number'],
        'issued_on' => ['label' => 'Issued on', 'type' => 'date'],
        'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['issued' => 'Issued', 'returned' => 'Returned', 'lost' => 'Lost', 'damaged' => 'Damaged']],
    ]],
    'onboarding.asset_returned' => $workstream + ['label' => 'Asset returned', 'summary' => '{actor} recorded the return of the asset {subject}', 'fields' => [
        'returned_on' => ['label' => 'Returned on', 'type' => 'date'],
        'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['issued' => 'Issued', 'returned' => 'Returned', 'lost' => 'Lost', 'damaged' => 'Damaged']],
        'condition_note' => ['label' => 'Condition'],
    ]],
    'onboarding.benefit_enrolled' => $workstream + ['label' => 'Benefit enrolment recorded', 'summary' => '{actor} recorded a benefit enrolment ({subject})', 'fields' => [
        'benefit_type' => ['label' => 'Benefit', 'type' => 'status', 'map' => [
            'health' => 'Group health cover', 'life' => 'Group life cover', 'accident' => 'Personal accident cover', 'gratuity' => 'Gratuity',
            'meal_card' => 'Meal card', 'transport' => 'Transport allowance', 'other' => 'Other',
        ]],
        'provider' => ['label' => 'Provider'],
        'policy_no' => ['label' => 'Policy number'],
        'coverage_amount' => ['label' => 'Cover amount', 'type' => 'money', 'class' => 'changed_only'],
        'effective_from' => ['label' => 'Effective from', 'type' => 'date'],
        'nominee_name' => ['label' => 'Nominee', 'class' => 'changed_only'],
        'nominee_relation' => ['label' => 'Nominee relation'],
        'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['enrolled' => 'Enrolled', 'pending' => 'Pending', 'declined' => 'Declined', 'ended' => 'Ended']],
    ]],
    // These two keep no per-field image: a policy acknowledgement is an upsert with no id in the answer, and the payroll route writes to the employee master (bank, PAN, Aadhaar, UAN),
    // none of which may enter a log. The event states that it happened, by whom and when.
    'onboarding.policy_acknowledged' => $workstream + ['label' => 'Policy acknowledged', 'changes' => false, 'summary' => '{actor} recorded a policy acknowledgement for a new hire'],
    'onboarding.payroll_saved' => $workstream + ['label' => 'Payroll set-up saved', 'changes' => false, 'summary' => '{actor} saved the payroll set-up details of a new hire (values are not recorded here)'],

    // ---- an Employee completing their OWN task (My Talent, 21 Dec 2026; typed event added 23 Dec 2026) -------------------------------------------------------------------------
    // The same row and the same two columns as HR completing it (`task_status_changed`), under its own type so that a person reads WHO did it: the actor is the owner of the task.
    // Pressing the button again changes nothing the floor tracks (the controller answers 200 without writing), so a repeat leaves no second line.
    'onboarding.task_completed_by_employee' => $task + ['label' => 'Onboarding task completed by the employee', 'summary' => '{actor} completed their own onboarding task {subject}', 'fields' => [
        'status' => $taskStatus,
        'completed_at' => ['label' => 'Completed at', 'type' => 'datetime'],
    ]],
];
