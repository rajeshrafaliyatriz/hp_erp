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
$teamRole = ['module' => 'recruitment', 'sub_module' => 'Hiring team', 'tier' => 'business', 'subject' => 'hiring_role'];
$blueprint = ['module' => 'recruitment', 'sub_module' => 'Assessments', 'tier' => 'business', 'subject' => 'assessment_blueprint'];
$feedback = ['module' => 'recruitment', 'sub_module' => 'Interview feedback', 'tier' => 'business', 'subject' => 'interview_feedback'];
// Closure run, 24 Dec 2026 (I1): the staff writes that still left only the generic floor line.
$panel = ['module' => 'recruitment', 'sub_module' => 'Interview panels', 'tier' => 'business', 'subject' => 'interview_panel'];
$aiScreening = ['module' => 'recruitment', 'sub_module' => 'Screening', 'tier' => 'business', 'subject' => 'screening_result'];
$cvScreening = ['module' => 'recruitment', 'sub_module' => 'Screening', 'tier' => 'business', 'subject' => 'resume_screening'];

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

// Offer letter templates (Administration > Templates, 22 Dec 2026), typed events added 23 Dec 2026 (docs/talent-management/AUDIT-EVENTS-FOR-NEW-ROUTES.md).
// `status` is a NUMBER on `talent_offer_templates` (1 = offered in the picker, 0 = archived). `html_content` is the letter text (kept as safe HTML): the log says THAT it changed and never what it
// said, not a word of the HTML. `changed_only` is stated here because no name-based rule of config('audit.classify') catches this column.
$template = ['module' => 'recruitment', 'sub_module' => 'Offer templates', 'tier' => 'business', 'subject' => 'offer_template'];
$templateStatus = ['label' => 'Status', 'type' => 'status', 'map' => [1 => 'Active', 0 => 'Archived']];
$templateLetter = ['label' => 'Letter text', 'class' => 'changed_only'];

// Interview panels (`talent_interview_panel`). The description is free text and the list of interviewers is a list of people (stored as ids): the log says THAT they changed, never what they
// said and never an id on a screen. `status` is a word of the controller's own list.
$panelFields = [
    'panel_name' => ['label' => 'Panel name'],
    'target_positions' => ['label' => 'Positions it interviews for'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['available' => 'Available', 'assigned' => 'Assigned', 'inactive' => 'Inactive', 'active' => 'Active']],
    'description' => ['label' => 'Description', 'class' => 'changed_only'],
    'available_interviewers' => ['label' => 'Interviewers', 'class' => 'changed_only'],
];

// A recruiter's own review of one CV (`talent_resume_screenings`): the score is a decision an auditor follows; the keywords found and the comments are a hiring judgement about a person, so the
// log says THAT they changed and never the words.
$cvScreeningFields = [
    'ai_score' => ['label' => 'Score', 'type' => 'number'],
    'keywords_matched' => ['label' => 'Keywords found', 'class' => 'changed_only'],
    'comments' => ['label' => 'Comments', 'class' => 'changed_only'],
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
    // The shortlist decision after the tests (Talent interviewer programme, wave 1, 26 Dec 2026): Move to interview, Hold or Do not move forward, or cleared. Written by
    // App\Services\Talent\ShortlistVerdict inside the transaction of the change (so the line and the decision stand or fall together); the route is declared too, and the floor stays silent for a
    // request that wrote its own line. The reason is a hiring judgement about a person: the log says THAT it changed, never what it said. A move of the application to Interview Scheduled that
    // an "advance" causes is its own line (`recruitment.application_stage_changed`); this line only names the stage in its facts.
    'recruitment.shortlist_decided' => $application + ['label' => 'Shortlist decision recorded', 'summary' => '{actor} recorded the shortlist decision for {subject}', 'fields' => [
        'shortlist_verdict' => ['label' => 'Shortlist decision', 'type' => 'status', 'map' => ['advance' => 'Move to interview', 'hold' => 'Hold', 'decline' => 'Do not move forward']],
        'shortlist_reason' => ['label' => 'Reason', 'class' => 'changed_only'],
    ]],

    // ---- interviews ------------------------------------------------------------------------------------------------------------------------------------------------------
    'recruitment.interview_scheduled' => $interview + ['label' => 'Interview scheduled', 'summary' => '{actor} scheduled an interview', 'fields' => $interviewFields],
    'recruitment.interview_updated' => $interview + ['label' => 'Interview changed', 'summary' => '{actor} changed an interview', 'fields' => $interviewFields],
    'recruitment.interview_deleted' => $interview + ['label' => 'Interview cancelled', 'changes' => false, 'summary' => '{actor} cancelled an interview'],
    'recruitment.interview_decided' => $interview + ['label' => 'Interview decision recorded', 'summary' => '{actor} recorded the decision of an interview', 'fields' => ['status' => $interviewFields['status']]],
    // Finish run, 24 Dec 2026 (D2): HR cancels an interview that has not started, with a reason (`POST api/interview-schedules/{id}/cancel`). The reason is free text about a person (a candidate's
    // availability, a hiring judgement), so it is NOT a field here and the floor reads nothing of the request: the line says THAT a reason was given, never what it was; the change it
    // records is the status (Scheduled to Cancelled). Its label differs from `interview_deleted`'s ("Interview cancelled"), which is the legacy DELETE route that deletes nothing.
    'recruitment.interview_cancelled' => $interview + ['label' => 'Interview cancelled with a reason', 'summary' => '{actor} cancelled an interview, giving a reason', 'fields' => ['status' => $interviewFields['status']]],

    // ---- offers ----------------------------------------------------------------------------------------------------------------------------------------------------------
    'recruitment.offer_created' => $offer + ['label' => 'Offer created', 'summary' => '{actor} created the offer for {subject}', 'fields' => $offerFields],
    'recruitment.offer_decided' => $offer + ['label' => 'Offer approved or rejected', 'summary' => '{actor} decided the offer for {subject}', 'fields' => ['status' => $offerFields['status']]],
    'recruitment.offer_accepted' => $offer + ['label' => 'Offer accepted', 'summary' => '{actor} recorded that the offer for {subject} was accepted', 'fields' => ['status' => $offerFields['status']]],
    'recruitment.offer_rejected' => $offer + ['label' => 'Offer declined', 'summary' => '{actor} recorded that the offer for {subject} was declined', 'fields' => ['status' => $offerFields['status']]],
    // The candidate's OWN answer on the link they were sent (closure run, 24 Dec 2026): a public route with no staff token, so the coverage floor cannot see it and the controller writes the line
    // itself (OfferResponseController::auditAnswer). The sentence starts with the candidate's NAME (the actor of the row is "a person who is not signed in"); nothing else about them is stored.
    'recruitment.offer_accepted_by_candidate' => $offer + ['label' => 'Offer accepted by the candidate', 'changes' => false, 'summary' => '{with:candidate|A candidate} accepted the offer for {subject|a position} using the link they were sent'],
    'recruitment.offer_declined_by_candidate' => $offer + ['label' => 'Offer declined by the candidate', 'changes' => false, 'summary' => '{with:candidate|A candidate} declined the offer for {subject|a position} using the link they were sent'],

    // ---- hiring team, interview feedback, assessment blueprints ---------------------------------------------------------------------------------------------------------
    'recruitment.hiring_team_added' => $team + ['label' => 'Hiring team member added', 'summary' => '{actor} added a member to the hiring team', 'fields' => [
        'user_id' => ['label' => 'Person', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
        'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'],
        'role' => ['label' => 'Role in hiring'],
        'role_id' => ['label' => 'Hiring role number', 'type' => 'number'],
        'active' => ['label' => 'Active', 'type' => 'bool'],
    ]],
    'recruitment.hiring_team_changed' => $team + ['label' => 'Hiring team member changed', 'summary' => '{actor} changed a member of the hiring team', 'fields' => [
        'user_id' => ['label' => 'Person', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
        'role' => ['label' => 'Role in hiring'],
        'role_id' => ['label' => 'Hiring role number', 'type' => 'number'],
        'active' => ['label' => 'Active', 'type' => 'bool'],
    ]],
    'recruitment.hiring_team_removed' => $team + ['label' => 'Hiring team member removed', 'changes' => false, 'summary' => '{actor} removed a member from the hiring team'],

    // The hiring roles (Administration > Hiring team > Manage roles, 25 Dec 2026). `profile_id` is the system role the hiring role is linked to; the two flags are what "Assign recruiter"
    // and the interview panel picker read. A role is switched off with `active`, never deleted, so there is no "removed" type.
    'recruitment.hiring_role_created' => $teamRole + ['label' => 'Hiring role added', 'summary' => '{actor} added the hiring role {subject}', 'fields' => [
        'name' => ['label' => 'Name'],
        'can_recruit' => ['label' => 'Can be assigned as recruiter', 'type' => 'bool'],
        'can_interview' => ['label' => 'Can sit on interview panels', 'type' => 'bool'],
        'profile_id' => ['label' => 'System role', 'type' => 'reference', 'ref' => 'role', 'kind' => 'relationship'],
    ]],
    'recruitment.hiring_role_updated' => $teamRole + ['label' => 'Hiring role changed', 'summary' => '{actor} changed the hiring role {subject}', 'fields' => [
        'name' => ['label' => 'Name'],
        'can_recruit' => ['label' => 'Can be assigned as recruiter', 'type' => 'bool'],
        'can_interview' => ['label' => 'Can sit on interview panels', 'type' => 'bool'],
        'profile_id' => ['label' => 'System role', 'type' => 'reference', 'ref' => 'role', 'kind' => 'relationship'],
        'active' => ['label' => 'Active', 'type' => 'bool'],
        'sort_order' => ['label' => 'Order in the list', 'type' => 'number'],
    ]],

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

    // ---- bulk actions on candidates (the selection bar of the Recruitment screen, 22 Dec 2026) -----------------------------------------------------------------------------------
    // A bulk request holds a LIST of candidate ids: there is no single record to read, so the event says who did it and when. The floor reads nothing of the request and, of the answer, only what it
    // reads for every route (the id of a NEW record; the words `replayed` and `removed 0`), so no candidate, tag, message text or address can reach the log. WHAT A CONTROLLER MAY ADD: one plain
    // phrase, handed to the floor with `$request->attributes->set('audit.floor.with', ['detail' => ...])`,
    // for example `(subject "Interview invitation": 3 sent, 1 not sent, 0 failed)`. The sentences below read it and say nothing more when it is not handed (no controller hands it today).
    // The e-mail sentence says "asked for an e-mail to be sent", not "sent": whether a mail goes out depends on the organisation's mail gate and on the mail server, and the floor cannot see
    // that (the same rule as `talent.assessment_invited`). The recruiter sentence says "changed", because the same route also takes a recruiter away.
    'recruitment.applications_recruiter_assigned' => $application + ['label' => 'Recruiter changed in bulk', 'changes' => false, 'summary' => '{actor} changed the recruiter of several candidates at once {with:detail}'],
    'recruitment.applications_tags_changed' => $application + ['label' => 'Tags changed in bulk', 'changes' => false, 'summary' => '{actor} changed the tags of several candidates at once {with:detail}'],
    'recruitment.applications_bulk_emailed' => $application + ['label' => 'Bulk e-mail to candidates', 'changes' => false, 'summary' => '{actor} asked for an e-mail to be sent to several candidates at once {with:detail}'],

    // ---- closure run, 24 Dec 2026 (I1): routes that wrote only the generic line ----------------------------------------------------------------------------------------------
    // Re-issuing a candidate's link kills the old one (the stored hash is overwritten), which is why it is worth a line. The LINK is a secret that only the answer carries: the floor reads
    // neither the answer's link nor the candidate's address, so neither can reach the log. The sentence says "issued", not "e-mailed": whether a mail goes out depends on the organisation's
    // mail gate and on the mail server, and the floor cannot see that (the same rule as `talent.assessment_invited`).
    'recruitment.offer_link_issued' => $offer + ['label' => 'Offer link issued', 'changes' => false, 'summary' => '{actor} issued a new link for the candidate to answer the offer for {subject} (an earlier link, if there was one, no longer works)'],

    'recruitment.interview_panel_created' => $panel + ['label' => 'Interview panel created', 'summary' => '{actor} created the interview panel {subject}', 'fields' => $panelFields],
    'recruitment.interview_panel_updated' => $panel + ['label' => 'Interview panel changed', 'summary' => '{actor} changed the interview panel {subject}', 'fields' => $panelFields],
    'recruitment.interview_panel_removed' => $panel + ['label' => 'Interview panel removed', 'changes' => false, 'summary' => '{actor} removed the interview panel {subject}'],

    // The AI verdict on a candidate: its NUMBERS and its three-step ratings are tracked; its words (skill gaps, strengths, the recommendation and the model's own analysis) never are. The record
    // holds no name, so the sentence says "a candidate" (the candidate is the record's `candidate_id`, which the log does not turn into an id on a screen).
    'recruitment.screening_result_saved' => $aiScreening + ['label' => 'AI screening result saved', 'summary' => '{actor} saved an AI screening result for a candidate', 'fields' => [
        'competency_match' => ['label' => 'Competency match', 'type' => 'number'],
        'cultural_fit' => ['label' => 'Cultural fit'],
        'predicted_success' => ['label' => 'Predicted success'],
        'overall_fit_score' => ['label' => 'Overall fit score', 'type' => 'number'],
        'ranking_score' => ['label' => 'Ranking score', 'type' => 'number'],
    ]],

    'recruitment.resume_screening_created' => $cvScreening + ['label' => 'CV screening recorded', 'summary' => '{actor} recorded a screening of a CV', 'fields' => $cvScreeningFields],
    'recruitment.resume_screening_updated' => $cvScreening + ['label' => 'CV screening changed', 'summary' => '{actor} changed a screening of a CV', 'fields' => $cvScreeningFields],
    'recruitment.resume_screening_removed' => $cvScreening + ['label' => 'CV screening removed', 'changes' => false, 'summary' => '{actor} removed a screening of a CV'],

    // ---- BEGIN interviewer programme, wave 2, slice S4 (26 Dec 2026): scorecards and who owes one -----------------------------------------------------------------------------------------
    // One line says WHAT happened to a scorecard or a person on an interview, never what a scorecard SAID (a rating, a comment, a recommendation are a hiring judgement about a person). Each is
    // written by App\Services\Talent\InterviewScorecardService inside the transaction of the change (the participant's id travels as a fact), except `scorecard_saved`, which only declares the
    // draft route: a draft is saved over and over, and it changes nothing the floor tracks (the interview's status), so it writes NOTHING. The interview is the subject.
    'recruitment.scorecard_saved' => $interview + ['label' => 'Interview scorecard saved', 'summary' => '{actor} saved an interview scorecard', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.scorecard_submitted' => $interview + ['label' => 'Interview scorecard submitted', 'summary' => '{actor} submitted an interview scorecard', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.scorecard_amended' => $interview + ['label' => 'Interview scorecard changed after it was submitted', 'summary' => '{actor} changed an interview scorecard after submitting it', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.scorecard_sent_back' => $interview + ['label' => 'Interview scorecard sent back', 'summary' => '{actor} sent an interview scorecard back to its author', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.interviewer_did_not_attend' => $interview + ['label' => 'Interviewer did not attend', 'summary' => '{actor} said they did not attend an interview', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.interviewer_attended' => $interview + ['label' => 'Interviewer attended after all', 'summary' => '{actor} said they did attend an interview after all', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.interviewer_waived' => $interview + ['label' => 'Interviewer excused from feedback', 'summary' => '{actor} excused an interviewer from giving feedback', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.interviewer_resolved' => $interview + ['label' => 'Interviewer asked for feedback again', 'summary' => '{actor} asked an interviewer for a scorecard again', 'fields' => ['status' => $interviewFields['status']]],
    // The hand-run backfill of the people on interviews made before scorecards were tracked (php artisan talent:interviewers-backfill). Written once per run that changed something, by the system.
    'recruitment.interviewers_backfilled' => $interview + ['label' => 'Interview panels brought up to date', 'changes' => false, 'summary' => 'The panels of past interviews were brought up to date {with:detail}'],
    // ---- END interviewer programme, wave 2, slice S4 --------------------------------------------------------------------------------------------------------------------------------------------

    // ---- BEGIN interviewer programme, wave 3, slice S5 (26 Dec 2026): outside guest interviewers ------------------------------------------------------------------------------------------------
    // The lines say WHAT happened to a guest's access and by NAME which guest; never their e-mail address and never the passcode (the passcode is derived and is in no line, no fact and no log).
    // Five are the HR actions (written by App\Services\Talent\InterviewGuestLinks in the request; the routes are declared and track only the interview's status, so the floor stays silent for them),
    // and two are the guest's own, written with no signed-in person: the sentence starts with the guest's name, as an offer answered by a candidate does. The reveal is a line EVERY time it is read.
    'recruitment.guest_interviewer_added' => $interview + ['label' => 'Guest interviewer added', 'summary' => '{actor} added the guest interviewer {with:guest|a guest} to an interview and issued their access', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.guest_access_viewed' => $interview + ['label' => 'Guest access details viewed', 'summary' => '{actor} viewed the access details (the Interview ID and the passcode) of the guest interviewer {with:guest|a guest}', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.guest_access_regenerated' => $interview + ['label' => 'Guest access made new', 'summary' => '{actor} made new access details for the guest interviewer {with:guest|a guest} (the old passcode no longer works)', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.guest_access_revoked' => $interview + ['label' => 'Guest access switched off', 'summary' => '{actor} switched off the access of the guest interviewer {with:guest|a guest}', 'fields' => ['status' => $interviewFields['status']]],
    'recruitment.guest_access_emailed' => $interview + ['label' => 'Guest access e-mailed', 'summary' => '{actor} e-mailed the access details to the guest interviewer {with:guest|a guest}', 'fields' => ['status' => $interviewFields['status']]],
    // The guest's OWN lines (no staff token: the floor cannot see them, the code writes them): the brief opened (at most once a day for one guest) and the lock after five wrong passcodes.
    'recruitment.guest_opened_brief' => $interview + ['label' => 'Guest interviewer opened the brief', 'changes' => false, 'summary' => '{with:guest|A guest interviewer} opened the brief of an interview using the Interview ID and passcode they were sent'],
    'recruitment.guest_access_locked' => $interview + ['label' => 'Guest access locked', 'changes' => false, 'summary' => 'The access of the guest interviewer {with:guest|a guest} was locked for a while after too many wrong passcodes'],
    // ---- END interviewer programme, wave 3, slice S5 --------------------------------------------------------------------------------------------------------------------------------------------------

    // ---- BEGIN interviewer programme, wave 3, slice S6 (26 Dec 2026): reminders and notices -------------------------------------------------------------------------------------------------
    // `interviewer_reminded` is HR's "Remind" button (written by App\Services\Talent\InterviewReminders::nudge, only when a reminder really went; the participant's number and its kind are the facts,
    // never a name or an address). The two `talent.` types are the EVENTS the notice dispatcher reads (App\Services\Talent\InterviewNotices), one for each person told, written by the system with the
    // interview as the subject and the plain headline or the "how long ago" as the only words; they are filed under Recruitment > Interviews so the log reads them with the rest of the interview.
    'recruitment.interviewer_reminded' => $interview + ['label' => 'Interviewer reminded to give feedback', 'summary' => '{actor} reminded an interviewer to give their scorecard', 'fields' => ['status' => $interviewFields['status']]],
    'talent.interview_panel_notice' => ['tier' => 'activity'] + $interview + ['label' => 'Interviewer told about an interview', 'changes' => false, 'summary' => 'An interviewer was told: {with:headline|an interview changed}'],
    'talent.interview_feedback_due' => ['tier' => 'activity'] + $interview + ['label' => 'Interviewer reminded that a scorecard is waiting', 'changes' => false, 'summary' => 'An interviewer was reminded that their scorecard is waiting ({with:ended_label|a while ago})'],
    // ---- END interviewer programme, wave 3, slice S6 --------------------------------------------------------------------------------------------------------------------------------------------------

    // ---- BEGIN interviewer programme, wave 4, slice S8B (26 Dec 2026): resumes, erasure and retention -------------------------------------------------------------------------------------
    // `candidate_resume_opened` is HR's signed link to a resume (App\Http\Controllers\Api\Talent\ApplicationResumeLinkController writes it, once for every address handed out): the sentence says THAT a
    // resume was opened and by whom, never whose (the application's number is the line's record). `candidate_erased` is `php artisan talent:candidate-erase` (and `talent:candidate-retention`, which
    // erases through it): one line for each application erased, written by App\Services\Talent\CandidateEraser inside the transaction of the change, carrying the application's number, the
    // reason given and the COUNTS of what was removed; never a name, an address, a number or a word the candidate wrote. `resumes_made_private` is `php artisan talent:resumes-private --apply`: one line
    // for each run that changed something, with counts only. The audit ledger itself is append-only and is not touched by an erasure.
    'recruitment.candidate_resume_opened' => $application + ['label' => 'Candidate resume opened', 'changes' => false, 'summary' => '{actor} opened the resume of a candidate'],
    'recruitment.candidate_erased' => $application + ['label' => 'Candidate personal data erased', 'changes' => false, 'summary' => '{actor} erased the personal data of a candidate {with:detail}'],
    'recruitment.resumes_made_private' => $application + ['label' => 'Resume files made private', 'changes' => false, 'summary' => '{actor} made resume files private {with:detail}'],
    // ---- END interviewer programme, wave 4, slice S8B --------------------------------------------------------------------------------------------------------------------------------------------

    // ---- BEGIN interviewer programme, wave 4, slice S7B-BE (26 Dec 2026): more time for a candidate -------------------------------------------------------------------------------------
    // `assessment_time_extended` is HR's "Give more time" on a test a candidate is sitting (`POST api/talent/assessment/sittings/{id}/extend`). The sitting has no name of its own and the line must not
    // carry the candidate's, so the sentence says WHO gave HOW MANY minutes on WHICH test and WHY (the reason HR typed, up to 200 characters); the line's record is the sitting's number. Written by
    // App\Http\Controllers\Api\Talent\TalentAssessmentPlanController::extend inside the request, only for an extension that was made (a refusal writes nothing). Filed with the assessments of Recruitment.
    'recruitment.assessment_time_extended' => ['module' => 'recruitment', 'sub_module' => 'Assessments', 'tier' => 'business', 'subject' => 'candidate_assessment'] + ['label' => 'Test time extended', 'changes' => false, 'summary' => '{actor} gave a candidate {with:minutes|some} more minutes on {with:test|a test}: {with:reason|no reason given}'],
    // ---- END interviewer programme, wave 4, slice S7B-BE ----------------------------------------------------------------------------------------------------------------------------------------

    // ---- offer letter templates (Administration > Templates, 22 Dec 2026) -----------------------------------------------------------------------------------------------------
    // The letter text is a field whose value is never stored (see $templateLetter). Archiving and restoring record the status before and after; saving the same values again, or archiving what is
    // already archived, changes nothing the floor tracks and so writes nothing. The order in the list is tracked so that a change of ONLY the order is not lost.
    'recruitment.offer_template_created' => $template + ['label' => 'Offer letter template created', 'summary' => '{actor} created the offer letter template {subject}', 'fields' => [
        'title' => ['label' => 'Title'],
        'status' => $templateStatus,
        'html_content' => $templateLetter,
    ]],
    'recruitment.offer_template_updated' => $template + ['label' => 'Offer letter template changed', 'summary' => '{actor} changed the offer letter template {subject}', 'fields' => [
        'title' => ['label' => 'Title'],
        'html_content' => $templateLetter,
        'sort_order' => ['label' => 'Order in the list', 'type' => 'number'],
    ]],
    'recruitment.offer_template_archived' => $template + ['label' => 'Offer letter template archived', 'summary' => '{actor} archived the offer letter template {subject}', 'fields' => ['status' => $templateStatus]],
    'recruitment.offer_template_restored' => $template + ['label' => 'Offer letter template restored', 'summary' => '{actor} restored the offer letter template {subject}', 'fields' => ['status' => $templateStatus]],
];
