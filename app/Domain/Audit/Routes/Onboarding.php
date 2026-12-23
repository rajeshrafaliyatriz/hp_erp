<?php

/**
 * Talent Management > Onboarding: the change routes of the new-hire journey (see Floor/RouteDeclarations.php). Types: `../Catalogue/Onboarding.php`. No controller is edited.
 *
 * NOT declared on purpose:
 *   POST api/onboarding/journeys and POST api/onboarding/journeys/from-offer/{offerId}   the journey factory writes its own `onboarding.journey_started` event (the floor stays silent).
 *   POST api/onboarding/next-steps/dismiss|restore   a person hiding a "next step" tip for themselves (Getting started guidance, not a new hire's journey): left to the floor's generic line.
 */

$journey = ['table' => 'talent_onboarding_journeys', 'tenant' => 'sub_institute_id', 'label' => ['candidate_name'], 'label_ref' => ['employee_id' => 'user']];
$stage = ['table' => 'talent_onboarding_journey_stages', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$task = ['table' => 'talent_onboarding_tasks', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$document = ['table' => 'talent_onboarding_documents', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$note = ['table' => 'talent_onboarding_notes', 'tenant' => 'sub_institute_id', 'label' => []];
$asset = ['table' => 'talent_onboarding_assets', 'tenant' => 'sub_institute_id', 'label' => ['asset_type', 'serial_no']];
$benefit = ['table' => 'talent_employee_benefits', 'tenant' => 'sub_institute_id', 'label' => ['benefit_type']];

return [
    // ---- the journey ---------------------------------------------------------------------------------------------------------------------------------------------------
    'PUT api/onboarding/journeys/{id}' => $journey + ['type' => 'onboarding.journey_updated'],
    'DELETE api/onboarding/journeys/{id}' => $journey + ['type' => 'onboarding.journey_deleted'],

    // ---- stages --------------------------------------------------------------------------------------------------------------------------------------------------------
    'PUT api/onboarding/stages/{id}' => $stage + ['type' => 'onboarding.stage_updated'],
    'POST api/onboarding/stages/{id}/complete' => $stage + ['type' => 'onboarding.stage_completed'],

    // ---- tasks ---------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/onboarding/tasks' => $task + ['type' => 'onboarding.task_created', 'create' => true],
    'PUT api/onboarding/tasks/{id}' => $task + ['type' => 'onboarding.task_updated'],
    'POST api/onboarding/tasks/{id}/complete' => $task + ['type' => 'onboarding.task_status_changed'],
    'DELETE api/onboarding/tasks/{id}' => $task + ['type' => 'onboarding.task_deleted'],
    // No single record (a list of task ids in the body) and so no table: the event says who ran a bulk action and when.
    'POST api/onboarding/tasks/bulk' => ['type' => 'onboarding.tasks_bulk'],

    // ---- documents (the route also accepts POST for a multipart upload) -------------------------------------------------------------------------------------------------
    'POST api/onboarding/journeys/{journeyId}/documents' => $document + ['type' => 'onboarding.document_requested', 'create' => true],
    'PUT api/onboarding/documents/{id}' => $document + ['type' => 'onboarding.document_updated'],
    'POST api/onboarding/documents/{id}' => $document + ['type' => 'onboarding.document_updated'],
    'DELETE api/onboarding/documents/{id}' => $document + ['type' => 'onboarding.document_deleted'],

    // ---- notes ---------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/onboarding/journeys/{journeyId}/notes' => $note + ['type' => 'onboarding.note_added', 'create' => true],
    'PUT api/onboarding/notes/{id}' => $note + ['type' => 'onboarding.note_updated'],
    'DELETE api/onboarding/notes/{id}' => $note + ['type' => 'onboarding.note_deleted'],

    // ---- probation and confirmation (the journey row carries the decision) -----------------------------------------------------------------------------------------------
    'PUT api/onboarding/probation/{journeyId}' => $journey + ['type' => 'onboarding.probation_window_changed'],
    'POST api/onboarding/probation/{journeyId}/confirm' => $journey + ['type' => 'onboarding.probation_decided'],
    'POST api/onboarding/probation/{journeyId}/extend' => $journey + ['type' => 'onboarding.probation_decided'],
    'POST api/onboarding/probation/{journeyId}/terminate' => $journey + ['type' => 'onboarding.probation_decided'],

    // ---- assets, benefits, policies, payroll set-up ---------------------------------------------------------------------------------------------------------------------
    'POST api/onboarding/journeys/{journeyId}/assets' => $asset + ['type' => 'onboarding.asset_issued', 'create' => true],
    'POST api/onboarding/assets/{assetId}/return' => $asset + ['type' => 'onboarding.asset_returned'],
    'POST api/onboarding/journeys/{journeyId}/benefits' => $benefit + ['type' => 'onboarding.benefit_enrolled', 'create' => true],
    // An upsert with no id in the answer, and a write to the employee master (bank, PAN, Aadhaar, UAN): no table, so no values are read; the event states that it happened.
    'POST api/onboarding/journeys/{journeyId}/acknowledge-policy' => ['type' => 'onboarding.policy_acknowledged'],
    'PUT api/onboarding/journeys/{journeyId}/payroll' => ['type' => 'onboarding.payroll_saved'],

    // An Employee completing their OWN task (My Talent, 21 Dec 2026): the same row and columns as HR completing it (above), under its own type so a person reads who did it.
    'POST api/me/talent/onboarding/tasks/{id}/complete' => $task + ['type' => 'onboarding.task_completed_by_employee'],
];
