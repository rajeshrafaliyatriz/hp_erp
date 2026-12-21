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
    'offboarding.case_deleted' => $case + ['label' => 'Exit case deleted', 'changes' => false, 'summary' => '{actor} deleted the exit case of {subject}'],
    'offboarding.case_stage_changed' => $case + ['label' => 'Exit case moved to another stage', 'summary' => '{actor} moved the exit case of {subject} to another stage', 'fields' => ['status' => $caseFields['status']]],
    'offboarding.clearance_updated' => $case + ['label' => 'Clearance checklist updated', 'changes' => false, 'summary' => '{actor} updated the clearance checklist of {subject}'],
    'offboarding.closure_decided' => $case + ['label' => 'Exit closure approved or rejected', 'summary' => '{actor} decided the closure of the exit case of {subject}', 'fields' => ['status' => $caseFields['status']]],
    'offboarding.exit_interview_updated' => $case + ['label' => 'Exit interview updated', 'summary' => '{actor} updated the exit interview of {subject}', 'fields' => [
        'exit_interview_done' => ['label' => 'Exit interview done', 'type' => 'bool'],
        'exit_interview_date' => ['label' => 'Exit interview date', 'type' => 'date'],
    ]],
    'offboarding.documents_updated' => $case + ['label' => 'Exit documents updated', 'changes' => false, 'summary' => '{actor} updated the exit documents of {subject}'],
    'offboarding.comment_added' => array_replace($case, ['tier' => 'activity']) + ['label' => 'Comment added to an exit case', 'changes' => false, 'summary' => '{actor} commented on the exit case of {subject}'],
];
