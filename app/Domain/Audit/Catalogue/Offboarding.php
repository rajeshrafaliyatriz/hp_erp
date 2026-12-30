<?php

/**
 * Talent Management > Offboarding: the exit cases (resignation to closure), their clearance, exit interview, documents and comments.
 *
 * Written by the coverage floor from `../Routes/Offboarding.php`; the controller was not changed (it keeps its own JSON activity column, which is not read by the Audit Log).
 * A case is named by the person who is leaving (`label_ref` on `employee_id`), so the sentence reads "Esha Shah's exit case", not "case 12".
 */

$case = ['module' => 'offboarding', 'sub_module' => 'Exit cases', 'tier' => 'business', 'subject' => 'offboarding_case'];

$caseFields = [
    'exit_type' => ['label' => 'Kind of exit'],
    'exit_reason' => ['label' => 'Reason'],
    'notice_date' => ['label' => 'Notice date', 'type' => 'date'],
    'last_working_day' => ['label' => 'Last working day', 'type' => 'date'],
    'status' => ['label' => 'Stage', 'type' => 'status'],
    'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'],
    'manager_id' => ['label' => 'Manager', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
    'location' => ['label' => 'Location'],
];

return [
    'offboarding.case_created' => $case + ['label' => 'Exit case opened', 'summary' => '{actor} opened the exit case of {subject}', 'fields' => $caseFields],
    'offboarding.case_updated' => $case + ['label' => 'Exit case changed', 'summary' => '{actor} changed the exit case of {subject}', 'fields' => $caseFields],
    // `case_deleted` stays: the lines already in the log (HR's "Withdraw resignation" used to delete the case) keep their words, and a real deletion, if one ever returns, has its type.
    'offboarding.case_deleted' => $case + ['label' => 'Exit case deleted', 'changes' => false, 'summary' => '{actor} deleted the exit case of {subject}'],
    // Finish run, 24 Dec 2026 (D3): HR's "Withdraw resignation" (`DELETE api/offboarding/cases/{id}`) no longer deletes: the case becomes `Withdrawn` and stays in HR's lists. The change recorded is the
    // stage (for example Notice Period to Withdrawn). The optional note HR may type is NOT a field here and the floor reads nothing of the request, so it never reaches the log.
    'offboarding.case_withdrawn' => $case + ['label' => 'Exit case withdrawn', 'summary' => '{actor} withdrew the resignation of {subject}', 'fields' => ['status' => $caseFields['status']]],
    'offboarding.case_stage_changed' => $case + ['label' => 'Exit case moved to another stage', 'summary' => '{actor} moved the exit case of {subject} to another stage', 'fields' => ['status' => $caseFields['status']]],
    'offboarding.clearance_updated' => $case + ['label' => 'Clearance checklist updated', 'changes' => false, 'summary' => '{actor} updated the clearance checklist of {subject}'],
    'offboarding.closure_decided' => $case + ['label' => 'Exit closure approved or rejected', 'summary' => '{actor} decided the closure of the exit case of {subject}', 'fields' => ['status' => $caseFields['status']]],
    'offboarding.exit_interview_updated' => $case + ['label' => 'Exit interview updated', 'summary' => '{actor} updated the exit interview of {subject}', 'fields' => [
        'exit_interview_done' => ['label' => 'Exit interview done', 'type' => 'bool'],
        'exit_interview_date' => ['label' => 'Exit interview date', 'type' => 'date'],
    ]],
    'offboarding.documents_updated' => $case + ['label' => 'Exit documents updated', 'changes' => false, 'summary' => '{actor} updated the exit documents of {subject}'],
    'offboarding.comment_added' => array_replace($case, ['tier' => 'activity']) + ['label' => 'Comment added to an exit case', 'changes' => false, 'summary' => '{actor} commented on the exit case of {subject}'],

    // ---- the employee's OWN resignation (My Talent, 21 Dec 2026; typed events added 23 Dec 2026) ------------------------------------------------------------------------------
    // The actor and the person the case is about are the same here, which is how an auditor tells a resignation the employee typed from a case HR opened for them (`case_created`). The notes box of a
    // resignation is kept in the case's `comments` column, which NO field below names, so it can never reach the log; the reason is stored in full, as HR's own case events store it.
    'offboarding.resignation_submitted_by_employee' => $case + ['label' => 'Resignation submitted by the employee', 'summary' => '{actor} submitted their resignation', 'fields' => [
        'last_working_day' => $caseFields['last_working_day'],
        'exit_reason' => $caseFields['exit_reason'],
    ]],
    // A withdrawn resignation is marked cancelled on the case and left out of HR's own lists: this entry is the only place HR can still see that it was ever made.
    'offboarding.resignation_withdrawn_by_employee' => $case + ['label' => 'Resignation withdrawn by the employee', 'changes' => false, 'summary' => '{actor} withdrew their resignation'],

    // ---- the two doors of an exit (S2 / E, 30 Dec 2026) -------------------------------------------------------------------------------------------------------------------------------
    // Door 1: the person's work access closes after their last working day (they keep their own payslips and documents). Door 2: the login itself is switched off. The actor is the HR person who
    // pressed the button, or the daily job (`schedule`). Restore puts back exactly what the doors changed. The person is the subject, so "my activity" and the people filter find the line.
    'offboarding.access_closed' => $case + ['label' => 'Work access closed', 'summary' => '{actor} closed the work access of {subject}', 'fields' => [
        'terminated_date' => ['label' => 'Leaving date', 'type' => 'date'],
        'relieving_date' => ['label' => 'Relieving date', 'type' => 'date'],
    ]],
    'offboarding.login_closed' => $case + ['label' => 'Login switched off', 'summary' => '{actor} switched off the login of {subject}', 'fields' => [
        'sign_in_allowed' => ['label' => 'Can sign in', 'type' => 'bool'],
    ]],
    'offboarding.access_restored' => $case + ['label' => 'Access restored', 'summary' => '{actor} restored the access of {subject}', 'fields' => [
        'terminated_date' => ['label' => 'Leaving date', 'type' => 'date'],
        'relieving_date' => ['label' => 'Relieving date', 'type' => 'date'],
        'sign_in_allowed' => ['label' => 'Can sign in', 'type' => 'bool'],
    ]],
];
