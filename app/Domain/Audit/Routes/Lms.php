<?php

/**
 * Learning (LMS): the change routes the coverage floor reads the record for (see Floor/RouteDeclarations.php for what each key means).
 * The events are the types of `../Catalogue/Lms.php`. No controller is edited.
 *
 * NOT declared on purpose: routes whose controller already writes its own event (enrolments `api/enroll`, the governance roles and users and permissions, session attendance,
 * assignment status overrides, team reminders and course requests, course publish and refresher); learner telemetry (saving lesson progress, quiz start and submit), which fires every
 * few seconds and stays on the generic floor line.
 */

$course = ['table' => 'sub_std_map', 'tenant' => 'sub_institute_id', 'label' => ['display_name']];
$assessment = ['table' => 'question_paper', 'tenant' => 'sub_institute_id', 'label' => ['paper_name']];
$question = ['table' => 'lms_question_master', 'tenant' => 'sub_institute_id', 'label' => ['question_title']];
$chapter = ['table' => 'chapter_master', 'tenant' => 'sub_institute_id', 'label' => ['chapter_name']];
$lesson = ['table' => 'content_master', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$discussion = ['table' => 'lms_course_discussions', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$vendor = ['table' => 'lms_vendors', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$trainer = ['table' => 'lms_trainers', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$integration = ['table' => 'lms_integrations', 'tenant' => 'sub_institute_id', 'label' => ['display_name']];
$session = ['table' => 'lms_virtual_classroom', 'tenant' => 'sub_institute_id', 'label' => ['room_name']];
$simulation = ['table' => 'g2g_simulation', 'tenant' => 'sub_institute_id', 'label' => ['title']];

return [
    // ---- courses ---------------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/lms/courses' => $course + ['type' => 'lms.course_created', 'create' => true],
    'PUT api/lms/courses/{id}' => $course + ['type' => 'lms.course_updated'],
    'DELETE api/lms/courses/{id}' => $course + ['type' => 'lms.course_removed'],
    'POST api/lms/courses/bulk' => ['type' => 'lms.courses_bulk_changed'],
    'POST api/lms/courses/{id}/audience' => $course + ['type' => 'lms.course_audience_assigned'],
    'POST api/lms/learning/courses/{courseId}/complete' => $course + ['param' => 'courseId', 'type' => 'lms.course_completed'],
    'POST api/employee/course-suggestions' => ['type' => 'lms.course_suggested'],

    // ---- assessments and questions -----------------------------------------------------------------------------------------------------------------------------------------
    'POST api/lms/assessments' => $assessment + ['type' => 'lms.assessment_created', 'create' => true],
    'PUT api/lms/assessments/{id}' => $assessment + ['type' => 'lms.assessment_updated'],
    'DELETE api/lms/assessments/{id}' => $assessment + ['type' => 'lms.assessment_removed'],
    'POST api/lms/assessments/{id}/questions' => $question + ['type' => 'lms.question_created', 'create' => true],
    'PUT api/lms/assessments/{id}/questions/{questionId}' => $question + ['param' => 'questionId', 'type' => 'lms.question_updated'],
    'DELETE api/lms/assessments/{id}/questions/{questionId}' => $question + ['param' => 'questionId', 'type' => 'lms.question_removed'],
    'POST api/lms/assessments/{id}/questions/generate' => $assessment + ['type' => 'lms.questions_generated'],

    // ---- chapters, lessons, discussions, notes, certificates --------------------------------------------------------------------------------------------------------------------
    'POST api/lms/learning/chapters' => $chapter + ['type' => 'lms.chapter_created', 'create' => true],
    'PUT api/lms/learning/chapters/{id}' => $chapter + ['type' => 'lms.chapter_updated'],
    'DELETE api/lms/learning/chapters/{id}' => $chapter + ['type' => 'lms.chapter_removed'],
    'POST api/lms/learning/content' => $lesson + ['type' => 'lms.lesson_created', 'create' => true],
    'PUT api/lms/learning/content/{id}' => $lesson + ['type' => 'lms.lesson_updated'],
    'DELETE api/lms/learning/content/{id}' => $lesson + ['type' => 'lms.lesson_removed'],
    'POST api/lms/learning/content/upload' => ['type' => 'lms.lesson_uploaded'],
    'POST api/lms/learning/discussions' => $discussion + ['type' => 'lms.discussion_created', 'create' => true],
    'POST api/lms/learning/discussions/{id}/replies' => $discussion + ['type' => 'lms.discussion_replied'],
    'DELETE api/lms/learning/discussions/{id}' => $discussion + ['type' => 'lms.discussion_removed'],
    'POST api/lms/learning/notes' => ['type' => 'lms.note_created'],
    'PUT api/lms/learning/notes/{id}' => ['type' => 'lms.note_updated'],
    'DELETE api/lms/learning/notes/{id}' => ['type' => 'lms.note_removed'],
    'POST api/lms/learning/certificates' => ['type' => 'lms.certificate_issued'],
    'POST api/lms/learning/certificates/{id}/reissue' => ['table' => 'lms_certificates', 'tenant' => 'sub_institute_id', 'label' => ['name'], 'type' => 'lms.certificate_reissued'],

    // ---- vendors, trainers, integrations ----------------------------------------------------------------------------------------------------------------------------------------
    'POST api/lms/governance/vendors' => $vendor + ['type' => 'lms.vendor_created', 'create' => true],
    'PUT api/lms/governance/vendors/{id}' => $vendor + ['type' => 'lms.vendor_updated'],
    'DELETE api/lms/governance/vendors/{id}' => $vendor + ['type' => 'lms.vendor_removed'],
    'POST api/lms/governance/trainers' => $trainer + ['type' => 'lms.trainer_created', 'create' => true],
    'PUT api/lms/governance/trainers/{id}' => $trainer + ['type' => 'lms.trainer_updated'],
    'DELETE api/lms/governance/trainers/{id}' => $trainer + ['type' => 'lms.trainer_removed'],
    'POST api/lms/governance/integrations' => $integration + ['type' => 'lms.integration_created', 'create' => true],
    'PUT api/lms/governance/integrations/{id}' => $integration + ['type' => 'lms.integration_updated'],
    'DELETE api/lms/governance/integrations/{id}' => $integration + ['type' => 'lms.integration_removed'],

    // ---- live sessions (attendance writes its own event) -------------------------------------------------------------------------------------------------------------------------------
    'POST api/lms/sessions' => $session + ['type' => 'lms.session_created', 'create' => true],
    'PUT api/lms/sessions/{id}' => $session + ['type' => 'lms.session_updated'],
    'DELETE api/lms/sessions/{id}' => $session + ['type' => 'lms.session_removed'],
    'POST api/lms/sessions/{id}/register' => $session + ['type' => 'lms.session_registration_added'],
    'DELETE api/lms/sessions/{id}/register' => $session + ['type' => 'lms.session_registration_cancelled'],

    // ---- simulations --------------------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/lms/simulations' => $simulation + ['type' => 'lms.simulation_created', 'create' => true],
    'PUT api/lms/simulations/{id}' => $simulation + ['type' => 'lms.simulation_updated'],
    'DELETE api/lms/simulations/{id}' => $simulation + ['type' => 'lms.simulation_removed'],
    'POST api/lms/simulations/{id}/restore' => $simulation + ['type' => 'lms.simulation_restored'],
    'POST api/lms/simulations/{id}/enable' => ['type' => 'lms.simulation_switched'],
    'POST api/lms/simulations/{id}/disable' => ['type' => 'lms.simulation_switched'],
    'POST api/lms/simulations/assets' => ['type' => 'lms.simulation_asset_uploaded'],

    // ---- assignments and enrolment requests (status overrides write their own event) ------------------------------------------------------------------------------------------------------
    'POST api/lmsAssignment' => ['type' => 'lms.assignments_assigned'],
    'POST api/lmsAssignment/import' => ['type' => 'lms.assignments_imported'],
    'POST api/lmsAssignment/request' => ['type' => 'lms.enrolment_requested'],
    'POST api/lmsAssignment/review/{id}' => ['table' => 'lms_assignments', 'tenant' => 'sub_institute_id', 'label' => [], 'label_ref' => ['user_id' => 'user'], 'type' => 'lms.enrolment_reviewed'],
    'POST api/lmsAssignment/bulkReview' => ['type' => 'lms.enrolments_bulk_reviewed'],

    // ---- the AI course builder -----------------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/lms/ai/outline' => ['type' => 'lms.ai_outline_generated'],
    'POST api/lms/ai/presentation' => ['type' => 'lms.ai_presentation_generated'],
    'POST api/lms/ai/outlines/{id}/publish' => ['type' => 'lms.ai_course_published'],
    'POST api/save-generated-course' => ['type' => 'lms.ai_course_saved'],
];
