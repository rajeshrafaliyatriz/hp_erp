<?php

/**
 * Talent Management > General: the change routes of `Api\Talent\*` that are not Recruitment's (see Floor/RouteDeclarations.php). Types: `../Catalogue/TalentGeneral.php`.
 * No controller is edited for the declaration. DECLARED ONLY: the invitation can e-mail a candidate and call an AI model, so no oracle spec runs it.
 *
 * Round-wise tests (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3): the plan of tests of a job role and their papers. The routes sit under `blueprints/` so the menu-rights rule of
 * the blueprints covers them. The blueprint routes themselves (`POST api/talent/assessment/blueprints`, `DELETE .../blueprints/{id}`) are declared by Recruitment (`recruitment.blueprint_*`); an
 * edit to a test and the pause of a test that candidates were sent write their own typed lines from the controller (`talent.test_changed`, `talent.test_paused`), which keeps the floor silent for
 * that request, so the log never says "created" for an edit.
 */

$blueprint = ['table' => 'talent_assessment_blueprints', 'tenant' => 'sub_institute_id', 'label' => ['title']];

return [
    'POST api/talent/applications/{id}/assessment/invite' => [
        'type' => 'talent.assessment_invited', 'table' => 'talent_job_applications', 'tenant' => 'sub_institute_id', 'label' => ['first_name', 'last_name'],
    ],

    // The paper of a test. The body (the questions, the answer key) is never read: the line says THAT a paper was saved or published, for which test.
    'POST api/talent/assessment/blueprints/{id}/paper' => $blueprint + ['type' => 'talent.test_paper_saved'],
    'POST api/talent/assessment/blueprints/{id}/paper/publish' => $blueprint + ['type' => 'talent.test_paper_published'],
    'POST api/talent/assessment/blueprints/{id}/copy-plan' => $blueprint + ['type' => 'talent.plan_copied'],
    // Pause or resume: the floor reads the test's `is_active` before and after, so the line says which of the two it was.
    'POST api/talent/assessment/blueprints/{id}/pause' => $blueprint + ['type' => 'talent.test_paused'],
    // No record behind it: the body names a job role and an order, and the line says only that a plan was put in a new order.
    'POST api/talent/assessment/blueprints/reorder' => ['type' => 'talent.plan_reordered'],
    // The id in the path is a SITTING, which has no name of its own: the controller writes the line itself (the candidate's name, which test, passed or not) and the floor stays silent.
    'POST api/talent/assessment/sittings/{id}/re-evaluate' => ['type' => 'talent.assessment_re_evaluated'],
];
