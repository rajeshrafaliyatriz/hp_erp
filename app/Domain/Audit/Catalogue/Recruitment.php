<?php

/**
 * Talent Management > Recruitment: job postings (requisitions), applications, interviews, offers, the hiring team and the assessment blueprints.
 *
 * Written by the coverage floor from the route declarations in `../Routes/Recruitment.php`; no controller was changed (the hiring controllers are open in other sessions).
 * Pay columns (`min_salary`, `max_salary`, `salary`, `expected_salary`) are listed on purpose: the platform's own classifier hides their values ("changed, value hidden").
 * Candidate-facing routes (careers page apply, assessment answers, offer response by token) carry no staff token, so the floor cannot see them: they are not here.
 */

$posting = ['module' => 'recruitment', 'sub_module' => 'Job postings', 'tier' => 'business', 'subject' => 'job_posting'];
$application = ['module' => 'recruitment', 'sub_module' => 'Applications', 'tier' => 'business', 'subject' => 'job_application'];
$interview = ['module' => 'recruitment', 'sub_module' => 'Interviews', 'tier' => 'business', 'subject' => 'interview_schedule'];
$offer = ['module' => 'recruitment', 'sub_module' => 'Offers', 'tier' => 'business', 'subject' => 'job_offer'];
$team = ['module' => 'recruitment', 'sub_module' => 'Hiring team', 'tier' => 'business', 'subject' => 'hiring_team_member'];
$blueprint = ['module' => 'recruitment', 'sub_module' => 'Assessments', 'tier' => 'business', 'subject' => 'assessment_blueprint'];
$feedback = ['module' => 'recruitment', 'sub_module' => 'Interview feedback', 'tier' => 'business', 'subject' => 'interview_feedback'];

$postingFields = [
    'title' => ['label' => 'Job title'],
    'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'],
    'location' => ['label' => 'Location'],
    'employment_type' => ['label' => 'Employment type'],
    'work_mode' => ['label' => 'Work mode'],
    'experience' => ['label' => 'Experience'],
    'education' => ['label' => 'Education'],
    'priority_level' => ['label' => 'Priority'],
    'positions' => ['label' => 'Positions', 'type' => 'number'],
    'start_date' => ['label' => 'Start date', 'type' => 'date'],
    'min_salary' => ['label' => 'Minimum salary'],
    'max_salary' => ['label' => 'Maximum salary'],
    'deadline' => ['label' => 'Apply by', 'type' => 'date'],
    'status' => ['label' => 'Status', 'type' => 'status'],
];

$applicationFields = [
    'job_id' => ['label' => 'Job posting', 'type' => 'reference', 'ref' => 'job_posting', 'kind' => 'relationship'],
    'status' => ['label' => 'Stage', 'type' => 'status'],
    'employment_type' => ['label' => 'Employment type'],
    'work_mode' => ['label' => 'Work mode'],
    'expected_salary' => ['label' => 'Expected salary'],
    'current_location' => ['label' => 'Current location'],
];

$interviewFields = [
    'interview_date' => ['label' => 'Interview date', 'type' => 'date'],
    'time' => ['label' => 'Time'],
    'round_no' => ['label' => 'Round', 'type' => 'number'],
    'interviewer_id' => ['label' => 'Interviewer', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
    'location' => ['label' => 'Location'],
    'duration' => ['label' => 'Duration'],
    'status' => ['label' => 'Status', 'type' => 'status'],
];

$offerFields = [
    'position' => ['label' => 'Position'],
    'salary' => ['label' => 'Salary'],
    'start_date' => ['label' => 'Start date', 'type' => 'date'],
    'expires_at' => ['label' => 'Offer valid until', 'type' => 'date'],
    'status' => ['label' => 'Status', 'type' => 'status'],
];

return [
    // ---- job postings (requisitions) -------------------------------------------------------------------------------------------------------------------------------------
    'recruitment.job_posting_created' => $posting + ['label' => 'Job posting created', 'summary' => '{actor} created the job posting {subject}', 'fields' => $postingFields],
    'recruitment.job_posting_updated' => $posting + ['label' => 'Job posting changed', 'summary' => '{actor} changed the job posting {subject}', 'fields' => $postingFields],
    'recruitment.job_posting_deleted' => $posting + ['label' => 'Job posting deleted', 'changes' => false, 'summary' => '{actor} deleted the job posting {subject}'],
    'recruitment.requisition_decided' => $posting + ['label' => 'Job requisition decided', 'summary' => '{actor} decided the job requisition {subject}', 'fields' => ['status' => $postingFields['status']]],

    // ---- applications ----------------------------------------------------------------------------------------------------------------------------------------------------
    'recruitment.application_created' => $application + ['label' => 'Application added', 'summary' => '{actor} added the application of {subject}', 'fields' => $applicationFields],
    'recruitment.application_updated' => $application + ['label' => 'Application changed', 'summary' => '{actor} changed the application of {subject}', 'fields' => $applicationFields],
    'recruitment.application_stage_changed' => $application + ['label' => 'Application moved to another stage', 'summary' => '{actor} moved the application of {subject} to another stage', 'fields' => ['status' => $applicationFields['status']]],
    'recruitment.application_deleted' => $application + ['label' => 'Application deleted', 'changes' => false, 'summary' => '{actor} deleted the application of {subject}'],

    // ---- interviews ------------------------------------------------------------------------------------------------------------------------------------------------------
    'recruitment.interview_scheduled' => $interview + ['label' => 'Interview scheduled', 'summary' => '{actor} scheduled an interview', 'fields' => $interviewFields],
    'recruitment.interview_updated' => $interview + ['label' => 'Interview changed', 'summary' => '{actor} changed an interview', 'fields' => $interviewFields],
    'recruitment.interview_deleted' => $interview + ['label' => 'Interview cancelled', 'changes' => false, 'summary' => '{actor} cancelled an interview'],
    'recruitment.interview_decided' => $interview + ['label' => 'Interview decision recorded', 'summary' => '{actor} recorded the decision of an interview', 'fields' => ['status' => $interviewFields['status']]],

    // ---- offers ----------------------------------------------------------------------------------------------------------------------------------------------------------
    'recruitment.offer_created' => $offer + ['label' => 'Offer created', 'summary' => '{actor} created the offer for {subject}', 'fields' => $offerFields],
    'recruitment.offer_decided' => $offer + ['label' => 'Offer approved or rejected', 'summary' => '{actor} decided the offer for {subject}', 'fields' => ['status' => $offerFields['status']]],
    'recruitment.offer_accepted' => $offer + ['label' => 'Offer accepted', 'summary' => '{actor} recorded that the offer for {subject} was accepted', 'fields' => ['status' => $offerFields['status']]],
    'recruitment.offer_rejected' => $offer + ['label' => 'Offer declined', 'summary' => '{actor} recorded that the offer for {subject} was declined', 'fields' => ['status' => $offerFields['status']]],

    // ---- hiring team, interview feedback, assessment blueprints ---------------------------------------------------------------------------------------------------------
    'recruitment.hiring_team_added' => $team + ['label' => 'Hiring team member added', 'summary' => '{actor} added a member to the hiring team', 'fields' => [
        'user_id' => ['label' => 'Person', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
        'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'],
        'role' => ['label' => 'Role in hiring'],
        'active' => ['label' => 'Active', 'type' => 'bool'],
    ]],
    'recruitment.hiring_team_changed' => $team + ['label' => 'Hiring team member changed', 'summary' => '{actor} changed a member of the hiring team', 'fields' => [
        'user_id' => ['label' => 'Person', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
        'role' => ['label' => 'Role in hiring'],
        'active' => ['label' => 'Active', 'type' => 'bool'],
    ]],
    'recruitment.hiring_team_removed' => $team + ['label' => 'Hiring team member removed', 'changes' => false, 'summary' => '{actor} removed a member from the hiring team'],

    'recruitment.feedback_changed' => $feedback + ['label' => 'Interview feedback saved', 'summary' => '{actor} saved interview feedback', 'fields' => [
        'recommendation' => ['label' => 'Recommendation'],
        'status' => ['label' => 'Status', 'type' => 'status'],
    ]],
    'recruitment.feedback_deleted' => $feedback + ['label' => 'Interview feedback deleted', 'changes' => false, 'summary' => '{actor} deleted interview feedback'],

    'recruitment.blueprint_created' => $blueprint + ['label' => 'Assessment blueprint created', 'summary' => '{actor} created the assessment blueprint {subject}', 'fields' => [
        'title' => ['label' => 'Title'],
        'question_count' => ['label' => 'Questions', 'type' => 'number'],
        'total_marks' => ['label' => 'Total marks', 'type' => 'number'],
        'qualification_marks' => ['label' => 'Pass marks', 'type' => 'number'],
        'time_limit_minutes' => ['label' => 'Time limit (minutes)', 'type' => 'number'],
        'is_active' => ['label' => 'Active', 'type' => 'bool'],
    ]],
    'recruitment.blueprint_deleted' => $blueprint + ['label' => 'Assessment blueprint deleted', 'changes' => false, 'summary' => '{actor} deleted the assessment blueprint {subject}'],
];
