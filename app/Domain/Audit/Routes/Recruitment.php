<?php

/**
 * Talent Management > Recruitment: the staff change routes the coverage floor reads the record for (see Floor/RouteDeclarations.php). Types: `../Catalogue/Recruitment.php`.
 * No controller is edited. Candidate-facing routes (a bearer token is not sent) are invisible to the floor and are not listed.
 */

$posting = ['table' => 'talent_job_postings', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$application = ['table' => 'talent_job_applications', 'tenant' => 'sub_institute_id', 'label' => ['first_name', 'last_name']];
$interview = ['table' => 'talent_interview_schedules', 'tenant' => 'sub_institute_id', 'label' => []];
$offer = ['table' => 'talent_offers', 'tenant' => 'sub_institute_id', 'label' => ['position']];
$team = ['table' => 'talent_team_members', 'tenant' => 'sub_institute_id', 'label' => ['role']];
$blueprint = ['table' => 'talent_assessment_blueprints', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$feedback = ['table' => 'talent_evaluation_form', 'tenant' => 'sub_institute_id', 'label' => []];

// The offer letter templates of Administration > Templates (22 Dec 2026). The organisation column is what keeps another organisation's template out of this one's log.
$template = ['table' => 'talent_offer_templates', 'tenant' => 'sub_institute_id', 'label' => ['title']];

return [
    'POST api/job-postings' => $posting + ['type' => 'recruitment.job_posting_created', 'create' => true],
    'PUT api/job-postings/{job_posting}' => $posting + ['type' => 'recruitment.job_posting_updated'],
    'DELETE api/job-postings/{job_posting}' => $posting + ['type' => 'recruitment.job_posting_deleted'],
    'POST api/job-postings/{id}/decision' => $posting + ['type' => 'recruitment.requisition_decided'],

    'POST api/job-applications' => $application + ['type' => 'recruitment.application_created', 'create' => true],
    'PUT api/job-applications/{job_application}' => $application + ['type' => 'recruitment.application_updated'],
    'POST api/job-applications/{id}/status' => $application + ['type' => 'recruitment.application_stage_changed'],
    'DELETE api/job-applications/{job_application}' => $application + ['type' => 'recruitment.application_deleted'],

    'POST api/interview-schedules' => $interview + ['type' => 'recruitment.interview_scheduled', 'create' => true],
    'PUT api/interview-schedules/{interview_schedule}' => $interview + ['type' => 'recruitment.interview_updated'],
    'DELETE api/interview-schedules/{interview_schedule}' => $interview + ['type' => 'recruitment.interview_deleted'],
    'POST api/interviews/{id}/decision' => $interview + ['type' => 'recruitment.interview_decided'],

    'POST api/talent-offers' => $offer + ['type' => 'recruitment.offer_created', 'create' => true],
    'POST api/talent-offers/{id}/decision' => $offer + ['type' => 'recruitment.offer_decided'],
    'POST api/talent-offers/{id}/accept' => $offer + ['type' => 'recruitment.offer_accepted'],
    'POST api/talent-offers/{id}/reject' => $offer + ['type' => 'recruitment.offer_rejected'],

    'POST api/talent/hiring-team' => $team + ['type' => 'recruitment.hiring_team_added', 'create' => true],
    'PUT api/talent/hiring-team/{id}' => $team + ['type' => 'recruitment.hiring_team_changed'],
    'DELETE api/talent/hiring-team/{id}' => $team + ['type' => 'recruitment.hiring_team_removed'],

    'POST api/evaluation' => $feedback + ['type' => 'recruitment.feedback_changed', 'create' => true],
    'PUT api/feedback/{id}' => $feedback + ['type' => 'recruitment.feedback_changed'],
    'DELETE api/feedback/{id}' => $feedback + ['type' => 'recruitment.feedback_deleted'],

    'POST api/talent/assessment/blueprints' => $blueprint + ['type' => 'recruitment.blueprint_created', 'create' => true, 'module' => 'recruitment'],
    'DELETE api/talent/assessment/blueprints/{id}' => $blueprint + ['type' => 'recruitment.blueprint_deleted', 'module' => 'recruitment'],

    // Bulk actions on candidates (the selection bar, 22 Dec 2026). The request holds a LIST of ids, so there is no single record and no table: the event says who did it and when. The floor reads
    // nothing of the request (candidates, tags, message text, addresses) and, of the answer, only what it reads for every route (a new record's id; `replayed`, `removed 0`): a replay of an e-mail
    // batch (`replayed: true` in the answer) writes nothing, as nothing was sent again.
    'POST api/talent/applications/bulk/recruiter' => ['type' => 'recruitment.applications_recruiter_assigned'],
    'POST api/talent/applications/bulk/tags' => ['type' => 'recruitment.applications_tags_changed'],
    'POST api/talent/applications/bulk/email' => ['type' => 'recruitment.applications_bulk_emailed'],

    // Offer letter templates (22 Dec 2026). NOT declared on purpose: `POST api/talent/admin/offer-templates/preview` makes a preview and saves nothing.
    'POST api/talent/admin/offer-templates' => $template + ['type' => 'recruitment.offer_template_created', 'create' => true],
    'PUT api/talent/admin/offer-templates/{id}' => $template + ['type' => 'recruitment.offer_template_updated'],
    'POST api/talent/admin/offer-templates/{id}/archive' => $template + ['type' => 'recruitment.offer_template_archived'],
    'POST api/talent/admin/offer-templates/{id}/restore' => $template + ['type' => 'recruitment.offer_template_restored'],
];
