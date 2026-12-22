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
];
