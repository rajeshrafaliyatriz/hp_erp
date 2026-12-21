<?php

/**
 * Talent Management > Mobility and succession: the internal job board and its applications, transfers, promotions, succession plans and talent pools.
 *
 * Written by the coverage floor from the route declarations in `../Routes/Mobility.php`; no controller was changed (the mobility controllers are open in other sessions).
 * Free text written about a person (remarks on an application, a transfer or a promotion) is not copied into the log: "changed (value hidden)".
 *
 * Controllers that write their own events (EventRecorder) are therefore NOT declared where they do; their events are given a place and words below:
 *   `talent_pool_member.changed`   adding or removing a member of a pool.
 *   `employee_department.changed`  completing a transfer (written by the transfer controller only).
 *   `employee.role_assigned`       completing a promotion or a transfer: SHARED with the HR employee directory, so it is NOT defined here; it stays under HR (see the report).
 */

$job = ['module' => 'mobility', 'sub_module' => 'Internal jobs', 'tier' => 'business', 'subject' => 'mobility_job'];
$application = ['module' => 'mobility', 'sub_module' => 'Internal applications', 'tier' => 'business', 'subject' => 'mobility_application'];
$transfer = ['module' => 'mobility', 'sub_module' => 'Transfers', 'tier' => 'business', 'subject' => 'mobility_transfer'];
$promotion = ['module' => 'mobility', 'sub_module' => 'Promotions', 'tier' => 'business', 'subject' => 'mobility_promotion'];
$succession = ['module' => 'mobility', 'sub_module' => 'Succession plans', 'tier' => 'business', 'subject' => 'mobility_succession_plan'];
$pool = ['module' => 'mobility', 'sub_module' => 'Talent pools', 'tier' => 'business', 'subject' => 'mobility_talent_pool'];

$person = fn (string $label, string $kind = 'assignment') => ['label' => $label, 'type' => 'reference', 'ref' => 'user', 'kind' => $kind];
$department = fn (string $label) => ['label' => $label, 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'];

$moveStatus = ['label' => 'Status', 'type' => 'status', 'map' => ['Pending' => 'Pending', 'Approved' => 'Approved', 'Completed' => 'Completed', 'Cancelled' => 'Cancelled']];

$jobFields = [
    'title' => ['label' => 'Job title'],
    'department_id' => $department('Department'),
    'location' => ['label' => 'Location'],
    'grade' => ['label' => 'Grade'],
    'job_type' => ['label' => 'Job type'],
    'posted_on' => ['label' => 'Posted on', 'type' => 'date'],
    'deadline' => ['label' => 'Apply by', 'type' => 'date'],
    'hiring_manager_id' => $person('Hiring manager'),
    'current_incumbent' => ['label' => 'Current incumbent'],
    'vacancies' => ['label' => 'Vacancies', 'type' => 'number'],
    'relocation_required' => ['label' => 'Relocation required'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['Open' => 'Open', 'In Review' => 'In review', 'Closed' => 'Closed']],
];

$applicationStatus = ['label' => 'Status', 'type' => 'status', 'map' => [
    'Applied' => 'Applied', 'Screening' => 'Screening', 'Interviewing' => 'Interviewing', 'Offered' => 'Offered', 'Rejected' => 'Rejected', 'Closed' => 'Closed',
]];

$transferFields = [
    'from_department_id' => $department('From department'),
    'to_department_id' => $department('To department'),
    'from_jobrole' => ['label' => 'From role'],
    'to_jobrole' => ['label' => 'To role'],
    'effective_date' => ['label' => 'Effective date', 'type' => 'date'],
    'status' => $moveStatus,
    'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
];

$promotionFields = [
    'current_grade' => ['label' => 'Current grade'],
    'proposed_grade' => ['label' => 'Proposed grade'],
    'current_designation' => ['label' => 'Current designation'],
    'proposed_designation' => ['label' => 'Proposed designation'],
    'effective_date' => ['label' => 'Effective date', 'type' => 'date'],
    'status' => $moveStatus,
    'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
];

$successionFields = [
    'critical_jobrole_id' => ['label' => 'Critical role', 'type' => 'reference', 'ref' => 'jobrole', 'kind' => 'relationship'],
    'successor_user_id' => $person('Successor'),
    'readiness' => ['label' => 'Readiness'],
    'emergency_successor' => ['label' => 'Emergency successor', 'type' => 'bool'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['Active' => 'Active', 'Inactive' => 'Inactive']],
];

return [
    // ---- the internal job board --------------------------------------------------------------------------------------------------------------------------------------
    'mobility.job_created' => $job + ['label' => 'Internal job posted', 'summary' => '{actor} posted the internal job {subject}', 'fields' => $jobFields],
    'mobility.job_updated' => $job + ['label' => 'Internal job changed', 'summary' => '{actor} changed the internal job {subject}', 'fields' => $jobFields],
    'mobility.job_deleted' => $job + ['label' => 'Internal job deleted', 'changes' => false, 'summary' => '{actor} deleted the internal job {subject}'],

    // ---- applications for an internal job (an employee applies for themselves; HR may file one on someone's behalf) ------------------------------------------------------
    'mobility.application_created' => $application + ['label' => 'Internal application submitted', 'summary' => '{actor} submitted the internal application of {subject}', 'fields' => [
        'status' => $applicationStatus,
        'applied_on' => ['label' => 'Applied on', 'type' => 'date'],
        'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
    ]],
    'mobility.application_status_changed' => $application + ['label' => 'Internal application moved to another stage', 'summary' => '{actor} moved the internal application of {subject} to {new:status|another stage}', 'fields' => [
        'status' => $applicationStatus,
        'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
    ]],

    // ---- transfers ---------------------------------------------------------------------------------------------------------------------------------------------------
    'mobility.transfer_created' => $transfer + ['label' => 'Transfer recorded', 'summary' => '{actor} recorded the transfer of {subject}', 'fields' => $transferFields],
    'mobility.transfer_status_changed' => $transfer + ['label' => 'Transfer moved to another status', 'summary' => '{actor} moved the transfer of {subject} to {new:status|another status}', 'fields' => [
        'status' => $moveStatus,
        'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
    ]],
    // The sign-off of a completion that an approval chain gates. Whether the step was approved or rejected is in the request body, which the floor never reads.
    // Written by the controller when a transfer is COMPLETED (it moves the person's department in the HR master): the transfer controller is the only writer of this type.
    'employee_department.changed' => $transfer + ['label' => 'Employee department changed by a transfer', 'changes' => false, 'summary' => '{actor} moved {subject} to another department (transfer completed)'],
    'mobility.transfer_completion_decided' => $transfer + ['label' => 'Transfer completion approval decided', 'changes' => false, 'summary' => '{actor} decided a completion approval step of the transfer of {subject}'],

    // ---- promotions --------------------------------------------------------------------------------------------------------------------------------------------------
    'mobility.promotion_created' => $promotion + ['label' => 'Promotion recorded', 'summary' => '{actor} recorded the promotion of {subject}', 'fields' => $promotionFields],
    'mobility.promotion_status_changed' => $promotion + ['label' => 'Promotion moved to another status', 'summary' => '{actor} moved the promotion of {subject} to {new:status|another status}', 'fields' => [
        'status' => $moveStatus,
        'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
    ]],

    // ---- succession plans ---------------------------------------------------------------------------------------------------------------------------------------------
    'mobility.succession_created' => $succession + ['label' => 'Successor nominated', 'summary' => '{actor} nominated {subject} as a successor', 'fields' => $successionFields],
    'mobility.succession_updated' => $succession + ['label' => 'Succession nomination changed', 'summary' => '{actor} changed the succession nomination of {subject}', 'fields' => $successionFields],
    'mobility.succession_deleted' => $succession + ['label' => 'Succession nomination removed', 'changes' => false, 'summary' => '{actor} removed the succession nomination of {subject}'],

    // ---- talent pools ------------------------------------------------------------------------------------------------------------------------------------------------
    'mobility.pool_created' => $pool + ['label' => 'Talent pool created', 'summary' => '{actor} created the talent pool {subject}', 'fields' => [
        'name' => ['label' => 'Pool'],
        'description' => ['label' => 'Description'],
        'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['Active' => 'Active', 'Inactive' => 'Inactive']],
    ]],
    // Written by the controller itself (EventRecorder) when a member is added to or removed from a pool; the event is about the PERSON (entity type employee).
    'talent_pool_member.changed' => $pool + ['label' => 'Talent pool membership changed', 'changes' => false, 'summary' => '{actor} changed the talent pool membership of {subject}'],
];
