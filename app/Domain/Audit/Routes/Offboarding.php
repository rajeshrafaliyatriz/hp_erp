<?php

/**
 * Talent Management > Offboarding: the change routes of the exit cases (see Floor/RouteDeclarations.php). Types: `../Catalogue/Offboarding.php`. No controller is edited.
 */

$case = ['table' => 'talent_offboarding_cases', 'tenant' => 'sub_institute_id', 'label' => [], 'label_ref' => ['employee_id' => 'user']];

return [
    'POST api/offboarding/cases' => $case + ['type' => 'offboarding.case_created', 'create' => true],
    'PUT api/offboarding/cases/{id}' => $case + ['type' => 'offboarding.case_updated'],
    'DELETE api/offboarding/cases/{id}' => $case + ['type' => 'offboarding.case_deleted'],
    'POST api/offboarding/cases/{id}/status' => $case + ['type' => 'offboarding.case_stage_changed'],
    'POST api/offboarding/cases/{id}/clearance' => $case + ['type' => 'offboarding.clearance_updated'],
    'POST api/offboarding/cases/{id}/closure-decision' => $case + ['type' => 'offboarding.closure_decided'],
    'POST api/offboarding/cases/{id}/exit-interview' => $case + ['type' => 'offboarding.exit_interview_updated'],
    'POST api/offboarding/cases/{id}/documents' => $case + ['type' => 'offboarding.documents_updated'],
    'POST api/offboarding/cases/{id}/documents/{docId}/upload' => $case + ['type' => 'offboarding.documents_updated'],
    'POST api/offboarding/cases/{id}/comments' => $case + ['type' => 'offboarding.comment_added'],
];
