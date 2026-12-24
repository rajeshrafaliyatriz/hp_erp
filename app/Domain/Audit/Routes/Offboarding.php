<?php

/**
 * Talent Management > Offboarding: the change routes of the exit cases (see Floor/RouteDeclarations.php). Types: `../Catalogue/Offboarding.php`. No controller is edited.
 */

$case = ['table' => 'talent_offboarding_cases', 'tenant' => 'sub_institute_id', 'label' => [], 'label_ref' => ['employee_id' => 'user']];

return [
    'POST api/offboarding/cases' => $case + ['type' => 'offboarding.case_created', 'create' => true],
    'PUT api/offboarding/cases/{id}' => $case + ['type' => 'offboarding.case_updated'],
    // Finish run, 24 Dec 2026 (D3): this route no longer deletes (HR's "Withdraw resignation" now marks the case Withdrawn), so it writes `case_withdrawn`; `case_deleted` stays in the catalogue for the old lines.
    'DELETE api/offboarding/cases/{id}' => $case + ['type' => 'offboarding.case_withdrawn'],
    'POST api/offboarding/cases/{id}/status' => $case + ['type' => 'offboarding.case_stage_changed'],
    'POST api/offboarding/cases/{id}/clearance' => $case + ['type' => 'offboarding.clearance_updated'],
    'POST api/offboarding/cases/{id}/closure-decision' => $case + ['type' => 'offboarding.closure_decided'],
    'POST api/offboarding/cases/{id}/exit-interview' => $case + ['type' => 'offboarding.exit_interview_updated'],
    'POST api/offboarding/cases/{id}/documents' => $case + ['type' => 'offboarding.documents_updated'],
    'POST api/offboarding/cases/{id}/documents/{docId}/upload' => $case + ['type' => 'offboarding.documents_updated'],
    'POST api/offboarding/cases/{id}/comments' => $case + ['type' => 'offboarding.comment_added'],

    // The employee's OWN resignation (My Talent, 21 Dec 2026). It CREATES the case, so the case is the one the answer carries (`create`); the notes box goes into the case's `comments`
    // column, which no catalogue field names. The withdraw route names no case (the person's own is found by the token) and its answer is the person's NEXT visible case or nothing: type only.
    // Where the path has no id the floor takes the record id from the answer, so a withdrawal answered with ANOTHER case (an older one, closed in the last 90 days, still on the person's page) is
    // filed under that case's id: rare, seen in a scratch run on 23 Dec 2026, and a declaration cannot prevent it. The person, the time and the words of the entry are right in every case.
    'POST api/me/talent/exit/resign' => $case + ['type' => 'offboarding.resignation_submitted_by_employee', 'create' => true],
    'POST api/me/talent/exit/withdraw' => ['type' => 'offboarding.resignation_withdrawn_by_employee'],
];
