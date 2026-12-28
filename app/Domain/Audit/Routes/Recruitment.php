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
// The hiring roles a team member is given a role from (Administration > Hiring team > Manage roles, 25 Dec 2026). The organisation column keeps another organisation's role out of this one's log.
$teamRole = ['table' => 'talent_team_roles', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$blueprint = ['table' => 'talent_assessment_blueprints', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$feedback = ['table' => 'talent_evaluation_form', 'tenant' => 'sub_institute_id', 'label' => []];

// The offer letter templates of Administration > Templates (22 Dec 2026). The organisation column is what keeps another organisation's template out of this one's log.
$template = ['table' => 'talent_offer_templates', 'tenant' => 'sub_institute_id', 'label' => ['title']];

// Closure run, 24 Dec 2026 (I1). A screening result and a CV screening hold no name of their own (the candidate is behind `candidate_id` / `application_id`), so the sentence says "a candidate" and
// "a CV"; the organisation column is what keeps another organisation's record out of this one's log.
$panel = ['table' => 'talent_interview_panel', 'tenant' => 'sub_institute_id', 'label' => ['panel_name']];
$aiScreening = ['table' => 'talent_screening_results', 'tenant' => 'sub_institute_id', 'label' => []];
$cvScreening = ['table' => 'talent_resume_screenings', 'tenant' => 'sub_institute_id', 'label' => []];

return [
    'POST api/job-postings' => $posting + ['type' => 'recruitment.job_posting_created', 'create' => true],
    'PUT api/job-postings/{job_posting}' => $posting + ['type' => 'recruitment.job_posting_updated'],
    'DELETE api/job-postings/{job_posting}' => $posting + ['type' => 'recruitment.job_posting_deleted'],
    'POST api/job-postings/{id}/decision' => $posting + ['type' => 'recruitment.requisition_decided'],

    'POST api/job-applications' => $application + ['type' => 'recruitment.application_created', 'create' => true],
    'PUT api/job-applications/{job_application}' => $application + ['type' => 'recruitment.application_updated'],
    'POST api/job-applications/{id}/status' => $application + ['type' => 'recruitment.application_stage_changed'],
    'DELETE api/job-applications/{job_application}' => $application + ['type' => 'recruitment.application_deleted'],
    // The shortlist decision after the tests (interviewer programme, 26 Dec 2026). ShortlistVerdict writes the typed line itself, inside the transaction of the change; the declaration lists the
    // route with its type, so the floor reads the same record and stays silent for the request that wrote its own line. The body (the reason) is never read.
    'POST api/talent/applications/{id}/shortlist' => $application + ['type' => 'recruitment.shortlist_decided'],

    'POST api/interview-schedules' => $interview + ['type' => 'recruitment.interview_scheduled', 'create' => true],
    'PUT api/interview-schedules/{interview_schedule}' => $interview + ['type' => 'recruitment.interview_updated'],
    'DELETE api/interview-schedules/{interview_schedule}' => $interview + ['type' => 'recruitment.interview_deleted'],
    'POST api/interviews/{id}/decision' => $interview + ['type' => 'recruitment.interview_decided'],
    // Finish run, 24 Dec 2026 (D2): the cancel of an interview that has not started. The floor reads the record's status before and after (Scheduled to Cancelled) inside the caller's own
    // organisation and nothing of the request: the reason HR typed, and the candidate, never reach the log. A refused cancel (422), another organisation's interview (404) writes nothing.
    'POST api/interview-schedules/{id}/cancel' => $interview + ['type' => 'recruitment.interview_cancelled'],

    'POST api/talent-offers' => $offer + ['type' => 'recruitment.offer_created', 'create' => true],
    'POST api/talent-offers/{id}/decision' => $offer + ['type' => 'recruitment.offer_decided'],
    'POST api/talent-offers/{id}/accept' => $offer + ['type' => 'recruitment.offer_accepted'],
    'POST api/talent-offers/{id}/reject' => $offer + ['type' => 'recruitment.offer_rejected'],

    'POST api/talent/hiring-team' => $team + ['type' => 'recruitment.hiring_team_added', 'create' => true],
    'PUT api/talent/hiring-team/{id}' => $team + ['type' => 'recruitment.hiring_team_changed'],
    'DELETE api/talent/hiring-team/{id}' => $team + ['type' => 'recruitment.hiring_team_removed'],
    // A role is switched off, never deleted, so there is no DELETE. A rename and a change of flags or of the linked system role are the same PUT.
    'POST api/talent/hiring-roles' => $teamRole + ['type' => 'recruitment.hiring_role_created', 'create' => true],
    'PUT api/talent/hiring-roles/{id}' => $teamRole + ['type' => 'recruitment.hiring_role_updated'],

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

    // Closure run, 24 Dec 2026 (I1): the staff routes that still wrote only the generic floor line. NOT declared on purpose: every GET of the same controllers (the panel list and its people,
    // a candidate's screening result, the CV screenings of an application) reads and saves nothing.
    //
    // The candidate's link: re-issuing it kills the old one. The floor reads the offer (named by its position) and nothing of the answer, so the new LINK and the candidate's address never reach the log.
    'POST api/talent-offers/{id}/candidate-link' => $offer + ['type' => 'recruitment.offer_link_issued'],
    // The interview update that names its record in the BODY (`id`), not in the path: the floor reads no record for it (no route parameter), so the event says who changed an interview and when, with
    // the same type as the sibling route `PUT api/interview-schedules/{interview_schedule}`. Nothing of the request is kept (the notes and the feedback are free text).
    'PUT api/interview-schedules' => ['type' => 'recruitment.interview_updated'],
    'POST api/interview-panel/store' => $panel + ['type' => 'recruitment.interview_panel_created', 'create' => true],
    'PUT api/interview-panel/update/{id}' => $panel + ['type' => 'recruitment.interview_panel_updated'],
    'DELETE api/interview-panel/delete/{id}' => $panel + ['type' => 'recruitment.interview_panel_removed'],
    'POST api/talent-screening-results' => $aiScreening + ['type' => 'recruitment.screening_result_saved', 'create' => true],
    'POST api/talent/resume-screenings' => $cvScreening + ['type' => 'recruitment.resume_screening_created', 'create' => true],
    'PUT api/talent/resume-screenings/{id}' => $cvScreening + ['type' => 'recruitment.resume_screening_updated'],
    'DELETE api/talent/resume-screenings/{id}' => $cvScreening + ['type' => 'recruitment.resume_screening_removed'],

    // ---- BEGIN interviewer programme, wave 2, slice S4 (26 Dec 2026): scorecards, attendance and who owes feedback ---------------------------------------------------------------------------------
    // The employee door's writes belong to a controller under `Api\Me\MyTalent`, which the floor files under Talent General, so each says `module => recruitment` itself. Every one is declared
    // against the INTERVIEW and tracks its `status` and nothing else: a draft that is saved again, an autosave, a submit that changes nothing, an attendance answer that is already the answer,
    // change no field the floor tracks and so write NOTHING. The things that matter (a scorecard submitted, changed after it was submitted, sent back, an interviewer excused or asked again,
    // "I did not attend") are typed lines the service writes ITSELF in the transaction of the change (App\Services\Talent\InterviewScorecardService), and the floor stays silent for a request that
    // wrote its own. What was written in a scorecard, a comment or a rating is never in any line: it is a hiring judgement about a person.
    'PUT api/me/talent/interviews/{id}/scorecard' => $interview + ['type' => 'recruitment.scorecard_saved', 'module' => 'recruitment'],
    'POST api/me/talent/interviews/{id}/scorecard/submit' => $interview + ['type' => 'recruitment.scorecard_submitted', 'module' => 'recruitment'],
    'POST api/me/talent/interviews/{id}/attendance' => $interview + ['type' => 'recruitment.interviewer_did_not_attend', 'module' => 'recruitment'],
    'POST api/interview-schedules/{id}/participants/{pid}/send-back' => $interview + ['type' => 'recruitment.scorecard_sent_back'],
    'POST api/interview-schedules/{id}/participants/{pid}/waive' => $interview + ['type' => 'recruitment.interviewer_waived'],
    'POST api/interview-schedules/{id}/participants/{pid}/resolve' => $interview + ['type' => 'recruitment.interviewer_resolved'],
    // ---- END interviewer programme, wave 2, slice S4 --------------------------------------------------------------------------------------------------------------------------------------------------

    // ---- BEGIN interviewer programme, wave 3, slice S5 (26 Dec 2026): outside guest interviewers -----------------------------------------------------------------------------------------------------
    // The five HR routes of the guest door. Each is declared against the INTERVIEW and tracks its `status` and nothing else, so the floor writes NOTHING for them: the typed line is written by
    // App\Services\Talent\InterviewGuestLinks inside the request (who, to which guest by NAME; never the e-mail, never the passcode), and the floor stays silent for a request that wrote its own.
    // The reveal of the passcode is a read sent as POST, and it is a line EVERY time. The guest's own routes (`api/interview-guest/*`) carry no bearer token and are invisible to the floor: they are
    // not listed; the guest controller writes "a guest opened the brief" (once a day) and the lock itself, and the scorecard service writes every scorecard line.
    'POST api/interview-schedules/{id}/guests' => $interview + ['type' => 'recruitment.guest_interviewer_added'],
    'POST api/interview-schedules/{id}/participants/{pid}/access' => $interview + ['type' => 'recruitment.guest_access_viewed'],
    'POST api/interview-schedules/{id}/participants/{pid}/regenerate' => $interview + ['type' => 'recruitment.guest_access_regenerated'],
    'POST api/interview-schedules/{id}/participants/{pid}/revoke' => $interview + ['type' => 'recruitment.guest_access_revoked'],
    'POST api/interview-schedules/{id}/participants/{pid}/resend' => $interview + ['type' => 'recruitment.guest_access_emailed'],
    // ---- END interviewer programme, wave 3, slice S5 --------------------------------------------------------------------------------------------------------------------------------------------------

    // ---- BEGIN interviewer programme, wave 3, slice S6 (26 Dec 2026): HR's "Remind" ------------------------------------------------------------------------------------------------------------
    // Declared against the INTERVIEW and tracking its `status` and nothing else, like the other participant actions: a reminder changes no field the floor tracks, so the floor writes NOTHING and the
    // typed line `recruitment.interviewer_reminded` is written by App\Services\Talent\InterviewReminders::nudge, ONLY when a reminder really went (a refusal, a closed mail gate and the six-hour wait leave no line).
    'POST api/interview-schedules/{id}/participants/{pid}/remind' => $interview + ['type' => 'recruitment.interviewer_reminded'],
    // ---- END interviewer programme, wave 3, slice S6 --------------------------------------------------------------------------------------------------------------------------------------------------

    // ---- BEGIN interviewer programme, wave 4, slice S8B (26 Dec 2026): HR's link to a resume --------------------------------------------------------------------------------------------------
    // HR's signed link is a READ (a GET): the coverage floor records change methods only, so it never sees this request, and the controller writes the typed line ITSELF
    // (App\Http\Controllers\Api\Talent\ApplicationResumeLinkController: who, which application's number, never a name or an address), and only when an address was really handed out. The declaration
    // names the route with its type so the two audit files and the route table agree (a test reads it). The three hand-run commands (`talent:candidate-erase`, `talent:candidate-retention`,
    // `talent:resumes-private`) are not routes: each writes its own typed line (`recruitment.candidate_erased`, `recruitment.resumes_made_private`) and has no declaration.
    'GET api/talent/applications/{id}/resume-link' => ['type' => 'recruitment.candidate_resume_opened'],
    // ---- END interviewer programme, wave 4, slice S8B --------------------------------------------------------------------------------------------------------------------------------------------

    // ---- BEGIN interviewer programme, wave 4, slice S7B-BE (26 Dec 2026): more time for a candidate -----------------------------------------------------------------------------------------
    // `POST api/talent/assessment/sittings/{id}/extend`: the id in the path is a SITTING, which has no name of its own and must not lend the line the candidate's, so no record is read: the controller
    // writes the typed line itself (App\Http\Controllers\Api\Talent\TalentAssessmentPlanController::extend: who, which sitting's number, the minutes, the reason HR typed) and the floor stays silent for a
    // request that wrote its own. A refused request (404, 409, 422) writes nothing at all.
    'POST api/talent/assessment/sittings/{id}/extend' => ['type' => 'recruitment.assessment_time_extended'],
    // ---- END interviewer programme, wave 4, slice S7B-BE ----------------------------------------------------------------------------------------------------------------------------------------

    // Offer letter templates (22 Dec 2026). NOT declared on purpose: `POST api/talent/admin/offer-templates/preview` makes a preview and saves nothing.
    'POST api/talent/admin/offer-templates' => $template + ['type' => 'recruitment.offer_template_created', 'create' => true],
    'PUT api/talent/admin/offer-templates/{id}' => $template + ['type' => 'recruitment.offer_template_updated'],
    'POST api/talent/admin/offer-templates/{id}/archive' => $template + ['type' => 'recruitment.offer_template_archived'],
    'POST api/talent/admin/offer-templates/{id}/restore' => $template + ['type' => 'recruitment.offer_template_restored'],
];
