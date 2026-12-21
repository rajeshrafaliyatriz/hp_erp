<?php

/**
 * Learning (LMS, audit module `lms`): courses, assessments, lessons, vendors and trainers, integrations, live sessions, simulations, enrolment requests and the AI course builder.
 *
 * Written by the coverage floor from the route declarations in `../Routes/Lms.php`; no controller was changed. The LMS controllers that already write their own event (`LmsAudit`,
 * `EventRecorder`: enrolments, roles and users of the LMS governance screen, attendance, status overrides, team reminders and course requests, course publishing) are NOT declared.
 * Columns that hold a secret or a free-text body (an integration's `config`, a discussion `message`, a lesson body) are not listed, so they are never compared.
 * Learner telemetry (saving lesson progress, quiz attempts) is left to the generic floor line: it fires every few seconds and is not a business change.
 */

$course = ['module' => 'lms', 'sub_module' => 'Courses', 'tier' => 'business', 'subject' => 'course'];
$assessment = ['module' => 'lms', 'sub_module' => 'Assessments', 'tier' => 'business', 'subject' => 'assessment'];
$question = ['module' => 'lms', 'sub_module' => 'Assessments', 'tier' => 'business', 'subject' => 'assessment_question'];
$chapter = ['module' => 'lms', 'sub_module' => 'Course content', 'tier' => 'business', 'subject' => 'chapter'];
$lesson = ['module' => 'lms', 'sub_module' => 'Course content', 'tier' => 'business', 'subject' => 'lesson'];
$discussion = ['module' => 'lms', 'sub_module' => 'Discussions', 'tier' => 'activity', 'subject' => 'discussion'];
$note = ['module' => 'lms', 'sub_module' => 'Learner notes', 'tier' => 'activity', 'subject' => 'learner_note', 'changes' => false];
$certificate = ['module' => 'lms', 'sub_module' => 'Certificates', 'tier' => 'business', 'subject' => 'certificate'];
$vendor = ['module' => 'lms', 'sub_module' => 'Vendors', 'tier' => 'business', 'subject' => 'vendor'];
$trainer = ['module' => 'lms', 'sub_module' => 'Trainers', 'tier' => 'business', 'subject' => 'trainer'];
$integration = ['module' => 'lms', 'sub_module' => 'Integrations', 'tier' => 'business', 'subject' => 'integration'];
$session = ['module' => 'lms', 'sub_module' => 'Live sessions', 'tier' => 'business', 'subject' => 'session'];
$simulation = ['module' => 'lms', 'sub_module' => 'Simulations', 'tier' => 'business', 'subject' => 'simulation'];
$assignment = ['module' => 'lms', 'sub_module' => 'Assignments and enrolment requests', 'tier' => 'business', 'subject' => 'assignment'];
$builder = ['module' => 'lms', 'sub_module' => 'AI course builder', 'tier' => 'business', 'subject' => 'ai_course'];

$courseFields = [
    'display_name' => ['label' => 'Course name'], 'short_name' => ['label' => 'Short name'], 'subject_code' => ['label' => 'Code'], 'subject_type' => ['label' => 'Type'],
    'subject_category' => ['label' => 'Category'], 'sort_order' => ['label' => 'Order', 'type' => 'number'],
    'certificate_validity_months' => ['label' => 'Certificate valid for (months)', 'type' => 'number'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => [0 => 'Draft', 1 => 'Live']],
];
$assessmentFields = [
    'paper_name' => ['label' => 'Assessment'], 'total_marks' => ['label' => 'Total marks', 'type' => 'number'], 'total_ques' => ['label' => 'Questions', 'type' => 'number'],
    'time_allowed' => ['label' => 'Time allowed', 'type' => 'number'], 'attempt_allowed' => ['label' => 'Attempts allowed'], 'exam_type' => ['label' => 'Kind'],
    'open_date' => ['label' => 'Opens', 'type' => 'datetime'], 'close_date' => ['label' => 'Closes', 'type' => 'datetime'],
];
$questionFields = ['question_title' => ['label' => 'Question'], 'points' => ['label' => 'Points', 'type' => 'number']];
$chapterFields = ['chapter_name' => ['label' => 'Chapter'], 'chapter_desc' => ['label' => 'Description'], 'sort_order' => ['label' => 'Order', 'type' => 'number']];
$lessonFields = [
    'title' => ['label' => 'Lesson'], 'file_type' => ['label' => 'Kind'], 'content_category' => ['label' => 'Category'], 'sort_order' => ['label' => 'Order', 'type' => 'number'],
];
$vendorFields = [
    'name' => ['label' => 'Vendor'], 'vendor_code' => ['label' => 'Code'], 'contact_person' => ['label' => 'Contact person'], 'service_type' => ['label' => 'Service'],
    'contract_start' => ['label' => 'Contract starts', 'type' => 'date'], 'contract_end' => ['label' => 'Contract ends', 'type' => 'date'],
    'contract_value' => ['label' => 'Contract value', 'type' => 'money'], 'currency' => ['label' => 'Currency'], 'status' => ['label' => 'Active', 'type' => 'bool'],
];
$trainerFields = [
    'name' => ['label' => 'Trainer'], 'trainer_type' => ['label' => 'Kind'], 'specialisation' => ['label' => 'Specialisation'], 'hourly_rate' => ['label' => 'Hourly rate', 'type' => 'money'],
    'currency' => ['label' => 'Currency'], 'status' => ['label' => 'Active', 'type' => 'bool'],
    'user_id' => ['label' => 'Linked person', 'type' => 'reference', 'ref' => 'user', 'kind' => 'relationship'],
];
// `config` of an integration holds connection settings and keys: never listed, so never compared
$integrationFields = [
    'provider' => ['label' => 'Provider'], 'display_name' => ['label' => 'Name'], 'category' => ['label' => 'Category'], 'status' => ['label' => 'Status', 'type' => 'status'],
];
$sessionFields = [
    'room_name' => ['label' => 'Session'], 'session_type' => ['label' => 'Kind'], 'trainer_name' => ['label' => 'Trainer'], 'venue' => ['label' => 'Venue'],
    'seats_total' => ['label' => 'Seats', 'type' => 'number'], 'event_date' => ['label' => 'Date', 'type' => 'date'], 'from_time' => ['label' => 'From'], 'to_time' => ['label' => 'To'],
    'status' => ['label' => 'Status', 'type' => 'status'],
];
$simulationFields = [
    'title' => ['label' => 'Simulation'], 'category' => ['label' => 'Category'], 'difficulty' => ['label' => 'Difficulty'], 'minutes' => ['label' => 'Minutes', 'type' => 'number'],
    'status' => ['label' => 'Status', 'type' => 'status'], 'sort_order' => ['label' => 'Order', 'type' => 'number'],
];

return [
    // ---- courses ----------------------------------------------------------------------------------------------------------------------------------------------------------------
    'lms.course_created' => $course + ['label' => 'Course added', 'summary' => '{actor} added the course {subject}', 'fields' => $courseFields],
    'lms.course_updated' => $course + ['label' => 'Course changed', 'summary' => '{actor} changed the course {subject}', 'fields' => $courseFields],
    'lms.course_removed' => $course + ['label' => 'Course removed', 'changes' => false, 'summary' => '{actor} removed the course {subject}'],
    'lms.courses_bulk_changed' => $course + ['label' => 'Courses changed in bulk', 'changes' => false, 'summary' => '{actor} changed several courses at once'],
    'lms.course_audience_assigned' => $course + ['label' => 'Course assigned to an audience', 'changes' => false, 'summary' => '{actor} assigned the course {subject} to an audience'],
    'lms.course_completed' => $course + ['label' => 'Course completed', 'tier' => 'activity', 'changes' => false, 'summary' => '{actor} marked the course {subject} as complete'],
    'lms.course_suggested' => $course + ['label' => 'Course suggested', 'changes' => false, 'summary' => '{actor} saved a course suggestion for an employee'],

    // ---- assessments and their questions ------------------------------------------------------------------------------------------------------------------------------------------
    'lms.assessment_created' => $assessment + ['label' => 'Assessment added', 'summary' => '{actor} added the assessment {subject}', 'fields' => $assessmentFields],
    'lms.assessment_updated' => $assessment + ['label' => 'Assessment changed', 'summary' => '{actor} changed the assessment {subject}', 'fields' => $assessmentFields],
    'lms.assessment_removed' => $assessment + ['label' => 'Assessment removed', 'changes' => false, 'summary' => '{actor} removed the assessment {subject}'],
    'lms.question_created' => $question + ['label' => 'Question added', 'summary' => '{actor} added the question {subject}', 'fields' => $questionFields],
    'lms.question_updated' => $question + ['label' => 'Question changed', 'summary' => '{actor} changed the question {subject}', 'fields' => $questionFields],
    'lms.question_removed' => $question + ['label' => 'Question removed', 'changes' => false, 'summary' => '{actor} removed the question {subject}'],
    'lms.questions_generated' => $question + ['label' => 'Questions generated', 'changes' => false, 'summary' => '{actor} generated assessment questions with AI'],

    // ---- chapters, lessons, discussions, notes, certificates ------------------------------------------------------------------------------------------------------------------------
    'lms.chapter_created' => $chapter + ['label' => 'Chapter added', 'summary' => '{actor} added the chapter {subject}', 'fields' => $chapterFields],
    'lms.chapter_updated' => $chapter + ['label' => 'Chapter changed', 'summary' => '{actor} changed the chapter {subject}', 'fields' => $chapterFields],
    'lms.chapter_removed' => $chapter + ['label' => 'Chapter removed', 'changes' => false, 'summary' => '{actor} removed the chapter {subject}'],
    'lms.lesson_created' => $lesson + ['label' => 'Lesson added', 'summary' => '{actor} added the lesson {subject}', 'fields' => $lessonFields],
    'lms.lesson_updated' => $lesson + ['label' => 'Lesson changed', 'summary' => '{actor} changed the lesson {subject}', 'fields' => $lessonFields],
    'lms.lesson_removed' => $lesson + ['label' => 'Lesson removed', 'changes' => false, 'summary' => '{actor} removed the lesson {subject}'],
    'lms.lesson_uploaded' => $lesson + ['label' => 'Lesson file uploaded', 'changes' => false, 'summary' => '{actor} uploaded a lesson file'],
    'lms.discussion_created' => $discussion + ['label' => 'Discussion started', 'summary' => '{actor} started the discussion {subject}', 'fields' => ['title' => ['label' => 'Title'], 'is_resolved' => ['label' => 'Resolved', 'type' => 'bool']]],
    'lms.discussion_replied' => $discussion + ['label' => 'Discussion reply', 'changes' => false, 'summary' => '{actor} replied to the discussion {subject}'],
    'lms.discussion_removed' => $discussion + ['label' => 'Discussion removed', 'changes' => false, 'summary' => '{actor} removed the discussion {subject}'],
    'lms.note_created' => $note + ['label' => 'Learner note added', 'summary' => '{actor} added a note to a lesson'],
    'lms.note_updated' => $note + ['label' => 'Learner note changed', 'summary' => '{actor} changed a note on a lesson'],
    'lms.note_removed' => $note + ['label' => 'Learner note removed', 'summary' => '{actor} removed a note from a lesson'],
    'lms.certificate_issued' => $certificate + ['label' => 'Certificate issued', 'changes' => false, 'summary' => '{actor} issued a certificate'],
    'lms.certificate_reissued' => $certificate + ['label' => 'Certificate reissued', 'summary' => '{actor} reissued the certificate {subject}', 'fields' => ['status' => ['label' => 'Status', 'type' => 'status']]],

    // ---- vendors, trainers, integrations --------------------------------------------------------------------------------------------------------------------------------------------
    'lms.vendor_created' => $vendor + ['label' => 'Vendor added', 'summary' => '{actor} added the vendor {subject}', 'fields' => $vendorFields],
    'lms.vendor_updated' => $vendor + ['label' => 'Vendor changed', 'summary' => '{actor} changed the vendor {subject}', 'fields' => $vendorFields],
    'lms.vendor_removed' => $vendor + ['label' => 'Vendor removed', 'changes' => false, 'summary' => '{actor} removed the vendor {subject}'],
    'lms.trainer_created' => $trainer + ['label' => 'Trainer added', 'summary' => '{actor} added the trainer {subject}', 'fields' => $trainerFields],
    'lms.trainer_updated' => $trainer + ['label' => 'Trainer changed', 'summary' => '{actor} changed the trainer {subject}', 'fields' => $trainerFields],
    'lms.trainer_removed' => $trainer + ['label' => 'Trainer removed', 'changes' => false, 'summary' => '{actor} removed the trainer {subject}'],
    'lms.integration_created' => $integration + ['label' => 'Integration added', 'summary' => '{actor} added the integration {subject}', 'fields' => $integrationFields],
    'lms.integration_updated' => $integration + ['label' => 'Integration changed', 'summary' => '{actor} changed the integration {subject}', 'fields' => $integrationFields],
    'lms.integration_removed' => $integration + ['label' => 'Integration removed', 'changes' => false, 'summary' => '{actor} removed the integration {subject}'],

    // ---- live sessions ---------------------------------------------------------------------------------------------------------------------------------------------------------------
    'lms.session_created' => $session + ['label' => 'Session scheduled', 'summary' => '{actor} scheduled the session {subject}', 'fields' => $sessionFields],
    'lms.session_updated' => $session + ['label' => 'Session changed', 'summary' => '{actor} changed the session {subject}', 'fields' => $sessionFields],
    'lms.session_removed' => $session + ['label' => 'Session removed', 'changes' => false, 'summary' => '{actor} removed the session {subject}'],
    'lms.session_registration_added' => $session + ['label' => 'Registered for a session', 'changes' => false, 'summary' => '{actor} registered a person for the session {subject}'],
    'lms.session_registration_cancelled' => $session + ['label' => 'Session registration cancelled', 'changes' => false, 'summary' => '{actor} cancelled a registration for the session {subject}'],

    // ---- simulations ---------------------------------------------------------------------------------------------------------------------------------------------------------------------
    'lms.simulation_created' => $simulation + ['label' => 'Simulation added', 'summary' => '{actor} added the simulation {subject}', 'fields' => $simulationFields],
    'lms.simulation_updated' => $simulation + ['label' => 'Simulation changed', 'summary' => '{actor} changed the simulation {subject}', 'fields' => $simulationFields],
    'lms.simulation_removed' => $simulation + ['label' => 'Simulation removed', 'changes' => false, 'summary' => '{actor} removed the simulation {subject}'],
    'lms.simulation_restored' => $simulation + ['label' => 'Simulation restored', 'changes' => false, 'summary' => '{actor} restored the simulation {subject}'],
    'lms.simulation_switched' => $simulation + ['label' => 'Simulation switched on or off', 'changes' => false, 'summary' => '{actor} switched a platform simulation on or off for the organisation'],
    'lms.simulation_asset_uploaded' => $simulation + ['label' => 'Simulation file uploaded', 'tier' => 'activity', 'changes' => false, 'summary' => '{actor} uploaded a simulation file'],

    // ---- assignments and enrolment requests ----------------------------------------------------------------------------------------------------------------------------------------------
    'lms.assignments_assigned' => $assignment + ['label' => 'Courses assigned', 'changes' => false, 'summary' => '{actor} assigned a course to learners'],
    'lms.assignments_imported' => $assignment + ['label' => 'Assignments imported', 'changes' => false, 'summary' => '{actor} imported course assignments'],
    'lms.enrolment_requested' => $assignment + ['label' => 'Enrolment requested', 'changes' => false, 'summary' => '{actor} asked to be enrolled in a course'],
    'lms.enrolment_reviewed' => $assignment + [
        'label' => 'Enrolment request decided', 'summary' => '{actor} decided the enrolment request of {subject}',
        'fields' => ['approval_status' => ['label' => 'Decision', 'type' => 'status', 'map' => ['approved' => 'Approved', 'pending' => 'Pending', 'rejected' => 'Rejected']], 'review_note' => ['label' => 'Note']],
    ],
    'lms.enrolments_bulk_reviewed' => $assignment + ['label' => 'Enrolment requests decided in bulk', 'changes' => false, 'summary' => '{actor} decided several enrolment requests at once'],

    // ---- the AI course builder -----------------------------------------------------------------------------------------------------------------------------------------------------------------
    'lms.ai_outline_generated' => $builder + ['label' => 'AI course outline generated', 'tier' => 'activity', 'changes' => false, 'summary' => '{actor} generated a course outline with AI'],
    'lms.ai_presentation_generated' => $builder + ['label' => 'AI presentation generated', 'tier' => 'activity', 'changes' => false, 'summary' => '{actor} generated a course presentation with AI'],
    'lms.ai_course_published' => $builder + ['label' => 'AI course published', 'changes' => false, 'summary' => '{actor} turned an AI course outline into a course'],
    'lms.ai_course_saved' => $builder + ['label' => 'AI course saved', 'changes' => false, 'summary' => '{actor} saved an AI-generated course'],

    // ---- an event the session controller already writes through `EventRecorder`. Its first word (`training_attendance`) was read as the MODULE, so the module view of Learning could never hold it.
    //      The entry only fixes the module, the screen and the sentence; the writer is unchanged. It carries no before/after of its own, so it stays `partial`.
    'training_attendance.changed' => $session + ['label' => 'Session attendance marked', 'summary' => '{actor} marked the attendance of a live session'],
];
