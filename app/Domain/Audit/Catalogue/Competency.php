<?php

/**
 * Capability Intelligence (audit module `competency`): the library, frameworks, assessments, development plans, career paths, certifications, approvals, execution models and the settings.
 *
 * Written by the coverage floor from the route declarations in `../Routes/Competency.php`; no controller was changed. Many of these controllers ALSO write a row to the old per-module
 * trail table `s_competency_activity_log` (via `logCompetencyActivity`); that table reaches the central log only through the manual `audit:backfill` copy, so a route declared here gives
 * the unified log a real event at once. A route whose controller already writes its own event through `EventRecorder` (competency definitions, frameworks, role/task/course maps,
 * learning assignments, mapping-review decisions, the competency create/update) is NOT declared: the floor stays silent for it.
 *
 * Settings routes (engine switches, evidence rules, plan rules, weights) store one key/value row per setting, not one row per route, so they are declared with no table: the event says
 * who changed which settings screen and when, without values (`changes => false`).
 */

$library = ['module' => 'competency', 'sub_module' => 'Competency library', 'tier' => 'business'];
$skill = ['module' => 'competency', 'sub_module' => 'Skill library', 'tier' => 'business', 'subject' => 'skill'];
$jobrole = ['module' => 'competency', 'sub_module' => 'Job roles', 'tier' => 'business', 'subject' => 'jobrole'];
$jobTask = ['module' => 'competency', 'sub_module' => 'Job role tasks', 'tier' => 'business', 'subject' => 'jobrole_task'];
$kasa = ['module' => 'competency', 'sub_module' => 'Knowledge, ability, attitude and behaviour', 'tier' => 'business', 'subject' => 'kasa_item'];
$invisible = ['module' => 'competency', 'sub_module' => 'Invisible library', 'tier' => 'business', 'subject' => 'invisible_entry'];
$category = ['module' => 'competency', 'sub_module' => 'Library categories', 'tier' => 'business', 'subject' => 'library_category'];
$taxonomy = ['module' => 'competency', 'sub_module' => 'Competency groups', 'tier' => 'business', 'subject' => 'competency_group'];
$framework = ['module' => 'competency', 'sub_module' => 'Frameworks', 'tier' => 'business', 'subject' => 'framework'];
$assessment = ['module' => 'competency', 'sub_module' => 'Assessments', 'tier' => 'business', 'subject' => 'assessment'];
$cycle = ['module' => 'competency', 'sub_module' => 'Assessment cycles', 'tier' => 'business', 'subject' => 'assessment_cycle'];
$plan = ['module' => 'competency', 'sub_module' => 'Development plans', 'tier' => 'business', 'subject' => 'development_plan'];
$planAction = ['module' => 'competency', 'sub_module' => 'Development plans', 'tier' => 'business', 'subject' => 'development_plan_action'];
$path = ['module' => 'competency', 'sub_module' => 'Career paths', 'tier' => 'business', 'subject' => 'career_path'];
$cert = ['module' => 'competency', 'sub_module' => 'Certifications', 'tier' => 'business', 'subject' => 'certification'];
$certRule = ['module' => 'competency', 'sub_module' => 'Certification requirements', 'tier' => 'business', 'subject' => 'certification_requirement'];
$approval = ['module' => 'competency', 'sub_module' => 'Approvals', 'tier' => 'business', 'subject' => 'approval'];
$profile = ['module' => 'competency', 'sub_module' => 'Employee profiles', 'tier' => 'business', 'subject' => 'employee_profile'];
$evidence = ['module' => 'competency', 'sub_module' => 'Employee profiles', 'tier' => 'business', 'subject' => 'evidence'];
$review = ['module' => 'competency', 'sub_module' => 'Mapping reviews', 'tier' => 'business', 'subject' => 'mapping_review'];
$eso = ['module' => 'competency', 'sub_module' => 'Execution models', 'tier' => 'business', 'subject' => 'execution_model'];
$studio = ['module' => 'competency', 'sub_module' => 'Studio', 'tier' => 'business', 'subject' => 'proficiency_level'];
$settings = ['module' => 'competency', 'sub_module' => 'Settings', 'tier' => 'business', 'subject' => 'competency_settings', 'changes' => false];
$request = ['module' => 'competency', 'sub_module' => 'Course requests', 'tier' => 'business', 'subject' => 'course_request'];
$map = ['module' => 'competency', 'sub_module' => 'Role mapping', 'tier' => 'business', 'subject' => 'role_competency_map'];
$ratings = ['module' => 'competency', 'sub_module' => 'Ratings', 'tier' => 'business', 'subject' => 'rating'];
$aiTest = ['module' => 'competency', 'sub_module' => 'AI assessments', 'tier' => 'business', 'subject' => 'assessment_test'];
$assignedCourse = ['module' => 'competency', 'sub_module' => 'Learning assignments', 'tier' => 'business', 'subject' => 'learning_assignment'];

$skillFields = [
    'title' => ['label' => 'Title'], 'description' => ['label' => 'Description'], 'category' => ['label' => 'Category'], 'sub_category' => ['label' => 'Sub-category'],
    'micro_category' => ['label' => 'Micro-category'], 'department' => ['label' => 'Department'], 'skill_code' => ['label' => 'Code'],
    'skill_status' => ['label' => 'Skill status', 'type' => 'status'], 'skill_importance' => ['label' => 'Importance'], 'competency_type' => ['label' => 'Competency type'],
    'status' => ['label' => 'Status', 'type' => 'status'], 'approve_status' => ['label' => 'Approval', 'type' => 'status'],
];
$jobroleFields = [
    'jobrole' => ['label' => 'Job role'], 'description' => ['label' => 'Description'], 'department' => ['label' => 'Department'], 'sub_department' => ['label' => 'Sub-department'],
    'job_level' => ['label' => 'Level'], 'jobrole_category' => ['label' => 'Category'], 'status' => ['label' => 'Status', 'type' => 'status'],
];
$jobTaskFields = [
    'task' => ['label' => 'Task'], 'jobrole' => ['label' => 'Job role'], 'task_category' => ['label' => 'Category'], 'task_type' => ['label' => 'Task type'],
    'critical_work_function' => ['label' => 'Critical work function'], 'sector' => ['label' => 'Sector'], 'track' => ['label' => 'Track'],
];
$invisibleFields = [
    'type' => ['label' => 'Kind'], 'title' => ['label' => 'Title'], 'description' => ['label' => 'Description'], 'difficulty_level' => ['label' => 'Difficulty'], 'tags' => ['label' => 'Tags'],
];
$competencyFields = [
    'name' => ['label' => 'Name'], 'code' => ['label' => 'Code'], 'description' => ['label' => 'Description'], 'competency_type' => ['label' => 'Competency type'],
    'criticality' => ['label' => 'Criticality'], 'status' => ['label' => 'Status', 'type' => 'status'], 'approve_status' => ['label' => 'Approval', 'type' => 'status'],
];
$frameworkFields = [
    'name' => ['label' => 'Name'], 'description' => ['label' => 'Description'], 'version' => ['label' => 'Version'], 'status' => ['label' => 'Status', 'type' => 'status'],
    'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'],
    'jobrole_id' => ['label' => 'Job role', 'type' => 'reference', 'ref' => 'jobrole', 'kind' => 'relationship'],
];
$cycleFields = [
    'name' => ['label' => 'Name'], 'type' => ['label' => 'Type'], 'description' => ['label' => 'Description'], 'start_date' => ['label' => 'Starts', 'type' => 'date'],
    'end_date' => ['label' => 'Ends', 'type' => 'date'], 'status' => ['label' => 'Status', 'type' => 'status'],
];
$assessmentFields = [
    'title' => ['label' => 'Title'], 'user_id' => ['label' => 'Employee', 'type' => 'reference', 'ref' => 'user', 'kind' => 'relationship'],
    'assessor_id' => ['label' => 'Assessor', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'], 'status' => ['label' => 'Status', 'type' => 'status'],
    'review_status' => ['label' => 'Review', 'type' => 'status'], 'score' => ['label' => 'Score', 'type' => 'number'], 'due_date' => ['label' => 'Due', 'type' => 'date'],
];
$planFields = [
    'title' => ['label' => 'Title'], 'objective' => ['label' => 'Objective'], 'user_id' => ['label' => 'Employee', 'type' => 'reference', 'ref' => 'user', 'kind' => 'relationship'],
    'status' => ['label' => 'Status', 'type' => 'status'], 'progress' => ['label' => 'Progress (%)', 'type' => 'number'], 'start_date' => ['label' => 'Starts', 'type' => 'date'],
    'due_date' => ['label' => 'Due', 'type' => 'date'], 'approver_id' => ['label' => 'Approver', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
    'mentor_id' => ['label' => 'Mentor', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'], 'approval_status' => ['label' => 'Approval', 'type' => 'status'],
    'decision_reason' => ['label' => 'Decision reason'], 'target_level' => ['label' => 'Target level', 'type' => 'number'],
];
$planActionFields = [
    'title' => ['label' => 'Title'], 'action_type' => ['label' => 'Kind'], 'status' => ['label' => 'Status', 'type' => 'status'],
    'owner_id' => ['label' => 'Owner', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'], 'due_date' => ['label' => 'Due', 'type' => 'date'],
    'target_level' => ['label' => 'Target level', 'type' => 'number'],
];
$pathFields = [
    'name' => ['label' => 'Name'], 'description' => ['label' => 'Description'], 'department' => ['label' => 'Department'], 'job_family' => ['label' => 'Job family'],
    'status' => ['label' => 'Status', 'type' => 'status'],
];
$certFields = [
    'name' => ['label' => 'Certification'], 'user_id' => ['label' => 'Employee', 'type' => 'reference', 'ref' => 'user', 'kind' => 'relationship'], 'issuing_body' => ['label' => 'Issued by'],
    'certification_type' => ['label' => 'Type'], 'status' => ['label' => 'Status', 'type' => 'status'], 'verification_status' => ['label' => 'Verification', 'type' => 'status'],
    'verified_by' => ['label' => 'Verified by', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'], 'issued_date' => ['label' => 'Issued', 'type' => 'date'],
    'expiry_date' => ['label' => 'Expires', 'type' => 'date'],
];
$certRuleFields = [
    'name' => ['label' => 'Requirement'], 'certification_type' => ['label' => 'Type'], 'issuing_body' => ['label' => 'Issued by'], 'is_mandatory' => ['label' => 'Mandatory', 'type' => 'bool'],
    'validity_months' => ['label' => 'Valid for (months)', 'type' => 'number'], 'renewal_reminder_days' => ['label' => 'Reminder (days)', 'type' => 'number'],
    'grace_period_days' => ['label' => 'Grace period (days)', 'type' => 'number'], 'status' => ['label' => 'Status', 'type' => 'status'],
    'jobrole_id' => ['label' => 'Job role', 'type' => 'reference', 'ref' => 'jobrole', 'kind' => 'relationship'],
];
$esoFields = [
    'title' => ['label' => 'Title'], 'scope' => ['label' => 'Scope'], 'status' => ['label' => 'Status', 'type' => 'status'], 'version' => ['label' => 'Version', 'type' => 'number'],
    'execution_mode' => ['label' => 'Execution mode'], 'objective' => ['label' => 'Objective'],
];

return [
    // ---- the competency library (competency table) --------------------------------------------------------------------------------------------------------------------------
    'competency.library_competency_removed' => $library + ['subject' => 'competency', 'label' => 'Competency removed', 'changes' => false, 'summary' => '{actor} removed the competency {subject} from the library'],
    'competency.library_competency_archive_changed' => $library + [
        'subject' => 'competency', 'label' => 'Competency archived or restored', 'summary' => '{actor} archived or restored the competency {subject}',
        'fields' => ['approve_status' => ['label' => 'Approval', 'type' => 'status']],
    ],
    'competency.library_competency_copied' => $library + [
        'subject' => 'competency', 'label' => 'Competency copied', 'summary' => '{actor} made a copy of a competency: {subject}', 'fields' => $competencyFields,
    ],
    'competency.library_competencies_imported' => $library + ['subject' => 'competency', 'label' => 'Competencies imported', 'changes' => false, 'summary' => '{actor} imported competencies into the library'],

    // ---- skills, job roles, job role tasks, KASA items, invisible library -------------------------------------------------------------------------------------------------------
    'competency.skill_created' => $skill + ['label' => 'Skill added', 'summary' => '{actor} added the skill {subject} to the library', 'fields' => $skillFields],
    'competency.skill_updated' => $skill + ['label' => 'Skill changed', 'summary' => '{actor} changed the skill {subject}', 'fields' => $skillFields],
    'competency.skill_removed' => $skill + ['label' => 'Skill removed', 'changes' => false, 'summary' => '{actor} removed the skill {subject} from the library'],
    'competency.skill_archive_changed' => $skill + ['label' => 'Skill archived or restored', 'summary' => '{actor} archived or restored the skill {subject}', 'fields' => ['approve_status' => $skillFields['approve_status']]],

    'competency.jobrole_created' => $jobrole + ['label' => 'Job role added', 'summary' => '{actor} added the job role {subject} to the library', 'fields' => $jobroleFields],
    'competency.jobrole_updated' => $jobrole + ['label' => 'Job role changed', 'summary' => '{actor} changed the job role {subject}', 'fields' => $jobroleFields],
    'competency.jobrole_removed' => $jobrole + ['label' => 'Job role removed', 'changes' => false, 'summary' => '{actor} removed the job role {subject} from the library'],

    'competency.jobrole_task_created' => $jobTask + ['label' => 'Job role task added', 'summary' => '{actor} added the job role task {subject}', 'fields' => $jobTaskFields],
    'competency.jobrole_task_updated' => $jobTask + ['label' => 'Job role task changed', 'summary' => '{actor} changed the job role task {subject}', 'fields' => $jobTaskFields],
    'competency.jobrole_task_removed' => $jobTask + ['label' => 'Job role task removed', 'changes' => false, 'summary' => '{actor} removed the job role task {subject}'],

    // a knowledge, ability, attitude or behaviour item: four tables behind one route, so no values are read
    'competency.kasa_item_created' => $kasa + ['label' => 'Library item added', 'changes' => false, 'summary' => '{actor} added a knowledge, ability, attitude or behaviour item to the library'],
    'competency.kasa_item_updated' => $kasa + ['label' => 'Library item changed', 'changes' => false, 'summary' => '{actor} changed a knowledge, ability, attitude or behaviour item'],
    'competency.kasa_item_removed' => $kasa + ['label' => 'Library item removed', 'changes' => false, 'summary' => '{actor} removed a knowledge, ability, attitude or behaviour item'],

    'competency.invisible_entry_created' => $invisible + ['label' => 'Invisible library entry added', 'summary' => '{actor} added the invisible library entry {subject}', 'fields' => $invisibleFields],
    'competency.invisible_entry_updated' => $invisible + ['label' => 'Invisible library entry changed', 'summary' => '{actor} changed the invisible library entry {subject}', 'fields' => $invisibleFields],
    'competency.invisible_entry_removed' => $invisible + ['label' => 'Invisible library entry removed', 'changes' => false, 'summary' => '{actor} removed the invisible library entry {subject}'],

    // a category of the library is named by a text, not by an id: no record is read
    'competency.library_category_added' => $category + ['label' => 'Library category added', 'changes' => false, 'summary' => '{actor} added a library category'],
    'competency.library_category_changed' => $category + ['label' => 'Library category renamed', 'changes' => false, 'summary' => '{actor} renamed a library category'],
    'competency.library_category_removed' => $category + ['label' => 'Library category removed', 'changes' => false, 'summary' => '{actor} removed a library category'],

    // the competency groups and categories (competency_taxonomy)
    'competency.group_added' => $taxonomy + ['label' => 'Competency group added', 'summary' => '{actor} added the competency group {subject}', 'fields' => ['name' => ['label' => 'Name']]],
    'competency.group_changed' => $taxonomy + ['label' => 'Competency group renamed', 'summary' => '{actor} changed the competency group {subject}', 'fields' => ['name' => ['label' => 'Name']]],
    'competency.group_removed' => $taxonomy + ['label' => 'Competency group removed', 'changes' => false, 'summary' => '{actor} removed the competency group {subject}'],
    'competency.group_assigned' => $taxonomy + ['label' => 'Competencies filed in a group', 'changes' => false, 'summary' => '{actor} filed competencies in a competency group'],

    // ---- frameworks --------------------------------------------------------------------------------------------------------------------------------------------------------
    'competency.framework_removed' => $framework + ['label' => 'Framework removed', 'changes' => false, 'summary' => '{actor} removed the framework {subject}'],
    'competency.framework_adopted' => $framework + ['label' => 'Framework adopted', 'changes' => false, 'summary' => '{actor} adopted the framework {subject} for its job role'],
    'competency.framework_weights_changed' => $framework + ['label' => 'Framework weights changed', 'changes' => false, 'summary' => '{actor} changed the category weights of the framework {subject}'],

    // ---- assessments and cycles ---------------------------------------------------------------------------------------------------------------------------------------------
    'competency.assessment_scheduled' => $assessment + ['label' => 'Assessment scheduled', 'summary' => '{actor} scheduled the assessment {subject}', 'fields' => $assessmentFields],
    'competency.assessment_reviewed' => $assessment + [
        'label' => 'Assessment reviewed', 'summary' => '{actor} reviewed the assessment {subject}',
        'fields' => ['status' => $assessmentFields['status'], 'review_status' => $assessmentFields['review_status'], 'score' => $assessmentFields['score']],
    ],
    'competency.assessment_removed' => $assessment + ['label' => 'Assessment removed', 'changes' => false, 'summary' => '{actor} removed the assessment {subject}'],
    'competency.cycle_created' => $cycle + ['label' => 'Assessment cycle added', 'summary' => '{actor} added the assessment cycle {subject}', 'fields' => $cycleFields],
    'competency.cycle_updated' => $cycle + ['label' => 'Assessment cycle changed', 'summary' => '{actor} changed the assessment cycle {subject}', 'fields' => $cycleFields],

    // ---- development plans ---------------------------------------------------------------------------------------------------------------------------------------------------
    'competency.plan_created' => $plan + ['label' => 'Development plan added', 'summary' => '{actor} added the development plan {subject}', 'fields' => $planFields],
    'competency.plan_updated' => $plan + ['label' => 'Development plan changed', 'summary' => '{actor} changed the development plan {subject}', 'fields' => $planFields],
    'competency.plan_removed' => $plan + ['label' => 'Development plan removed', 'changes' => false, 'summary' => '{actor} removed the development plan {subject}'],
    'competency.plan_decided' => $plan + [
        'label' => 'Development plan approved or rejected', 'summary' => '{actor} decided the development plan {subject}',
        'fields' => ['approval_status' => $planFields['approval_status'], 'decision_reason' => $planFields['decision_reason']],
    ],
    'competency.plan_closed' => $plan + [
        'label' => 'Development plan closed', 'summary' => '{actor} closed the development plan {subject}',
        'fields' => ['status' => $planFields['status'], 'progress' => $planFields['progress']],
    ],
    'competency.plan_action_created' => $planAction + ['label' => 'Plan action added', 'summary' => '{actor} added the plan action {subject}', 'fields' => $planActionFields],
    'competency.plan_action_updated' => $planAction + ['label' => 'Plan action changed', 'summary' => '{actor} changed the plan action {subject}', 'fields' => $planActionFields],
    'competency.plan_action_removed' => $planAction + ['label' => 'Plan action removed', 'changes' => false, 'summary' => '{actor} removed the plan action {subject}'],

    // ---- career paths ---------------------------------------------------------------------------------------------------------------------------------------------------------
    'competency.career_path_created' => $path + ['label' => 'Career path added', 'summary' => '{actor} added the career path {subject}', 'fields' => $pathFields],
    'competency.career_path_updated' => $path + ['label' => 'Career path changed', 'summary' => '{actor} changed the career path {subject}', 'fields' => $pathFields],
    'competency.career_path_removed' => $path + ['label' => 'Career path removed', 'changes' => false, 'summary' => '{actor} removed the career path {subject}'],

    // ---- certifications and their requirements -------------------------------------------------------------------------------------------------------------------------------
    'competency.certification_created' => $cert + ['label' => 'Certification added', 'summary' => '{actor} added the certification {subject}', 'fields' => $certFields],
    'competency.certification_updated' => $cert + ['label' => 'Certification changed', 'summary' => '{actor} changed the certification {subject}', 'fields' => $certFields],
    'competency.certification_removed' => $cert + ['label' => 'Certification removed', 'changes' => false, 'summary' => '{actor} removed the certification {subject}'],
    'competency.certification_document_changed' => $cert + ['label' => 'Certification document changed', 'changes' => false, 'summary' => '{actor} added or removed a document of the certification {subject}'],
    'competency.certification_note_added' => $cert + ['label' => 'Certification note added', 'tier' => 'activity', 'changes' => false, 'summary' => '{actor} added a note to the certification {subject}'],
    'competency.certifications_bulk_changed' => $cert + ['label' => 'Certifications changed in bulk', 'changes' => false, 'summary' => '{actor} changed several certifications at once'],
    'competency.certification_requirement_created' => $certRule + ['label' => 'Certification requirement added', 'summary' => '{actor} added the certification requirement {subject}', 'fields' => $certRuleFields],
    'competency.certification_requirement_updated' => $certRule + ['label' => 'Certification requirement changed', 'summary' => '{actor} changed the certification requirement {subject}', 'fields' => $certRuleFields],
    'competency.certification_requirement_removed' => $certRule + ['label' => 'Certification requirement removed', 'changes' => false, 'summary' => '{actor} removed the certification requirement {subject}'],

    // ---- approvals --------------------------------------------------------------------------------------------------------------------------------------------------------------
    'competency.approval_submitted' => $approval + [
        'label' => 'Submitted for approval', 'summary' => '{actor} submitted {subject} for approval',
        'fields' => ['subject_type' => ['label' => 'Kind'], 'status' => ['label' => 'Status', 'type' => 'status'], 'note' => ['label' => 'Note']],
    ],
    'competency.approvals_bulk_approved' => $approval + ['label' => 'Approvals granted in bulk', 'changes' => false, 'summary' => '{actor} approved several existing competencies at once'],

    // ---- employee profiles ----------------------------------------------------------------------------------------------------------------------------------------------------
    // the person is the record (read from tbluser for the name), so no field values: the skill rows live in another table
    'competency.profile_skill_added' => $profile + ['label' => 'Skill added to a profile', 'changes' => false, 'summary' => '{actor} added a skill to the profile of {subject}'],
    'competency.profile_skill_updated' => $profile + ['label' => 'Skill of a profile changed', 'changes' => false, 'summary' => '{actor} changed a skill in the profile of {subject}'],
    'competency.profile_note_saved' => $profile + ['label' => 'Profile note saved', 'changes' => false, 'summary' => '{actor} saved a note on the profile of {subject}'],
    'competency.evidence_added' => $evidence + ['label' => 'Evidence added', 'summary' => '{actor} added the evidence {subject}', 'fields' => ['title' => ['label' => 'Title'], 'evidence_type' => ['label' => 'Kind'], 'status' => ['label' => 'Status', 'type' => 'status']]],
    'competency.evidence_removed' => $evidence + ['label' => 'Evidence removed', 'changes' => false, 'summary' => '{actor} removed the evidence {subject}'],

    // ---- mapping reviews and role mapping -------------------------------------------------------------------------------------------------------------------------------------
    'competency.mapping_review_submitted' => $review + [
        'label' => 'Mapping submitted for review', 'summary' => '{actor} submitted the competency mapping of {subject} for review',
        'fields' => ['status' => ['label' => 'Status', 'type' => 'status'], 'changes_count' => ['label' => 'Changes', 'type' => 'number'], 'note' => ['label' => 'Note']],
    ],
    'competency.role_map_removed' => $map + ['label' => 'Role competency removed', 'changes' => false, 'summary' => '{actor} removed a competency from a job role'],

    // ---- execution models (eso) ----------------------------------------------------------------------------------------------------------------------------------------------------
    'competency.eso_created' => $eso + ['label' => 'Execution model added', 'summary' => '{actor} added the execution model {subject}', 'fields' => $esoFields],
    'competency.eso_updated' => $eso + ['label' => 'Execution model changed', 'summary' => '{actor} changed the execution model {subject}', 'fields' => $esoFields],
    'competency.eso_status_changed' => $eso + [
        'label' => 'Execution model status changed', 'summary' => '{actor} moved the execution model {subject} to another status',
        'fields' => ['status' => $esoFields['status'], 'version' => $esoFields['version']],
    ],
    'competency.eso_removed' => $eso + ['label' => 'Execution model removed', 'changes' => false, 'summary' => '{actor} removed the execution model {subject}'],

    // ---- studio: the proficiency scale ----------------------------------------------------------------------------------------------------------------------------------------------
    'competency.proficiency_level_created' => $studio + [
        'label' => 'Proficiency level added', 'summary' => '{actor} added the proficiency level {subject}',
        'fields' => ['proficiency_level' => ['label' => 'Level'], 'type_description' => ['label' => 'Name'], 'description' => ['label' => 'Description']],
    ],
    'competency.proficiency_level_updated' => $studio + [
        'label' => 'Proficiency level changed', 'summary' => '{actor} changed the proficiency level {subject}',
        'fields' => ['proficiency_level' => ['label' => 'Level'], 'type_description' => ['label' => 'Name'], 'description' => ['label' => 'Description']],
    ],
    'competency.proficiency_level_removed' => $studio + ['label' => 'Proficiency level removed', 'changes' => false, 'summary' => '{actor} removed the proficiency level {subject}'],

    // ---- settings (key/value rows: no record to read) ------------------------------------------------------------------------------------------------------------------------------------
    'competency.engine_settings_changed' => $settings + ['label' => 'Capability engine switches changed', 'summary' => '{actor} changed the capability engine switches'],
    'competency.evidence_settings_changed' => $settings + ['label' => 'Evidence rules changed', 'summary' => '{actor} changed the evidence rules'],
    'competency.plan_settings_changed' => $settings + ['label' => 'Development plan rules changed', 'summary' => '{actor} changed the development plan rules'],
    'competency.group_weights_changed' => $settings + ['label' => 'Group weights changed', 'summary' => '{actor} changed the competency group weights'],
    'competency.approval_settings_changed' => $settings + ['label' => 'Approval rules changed', 'summary' => '{actor} changed the approval rules'],
    'competency.assessment_settings_changed' => $settings + ['label' => 'Assessment settings changed', 'summary' => '{actor} changed the assessment cycle settings'],
    'competency.studio_settings_changed' => $settings + ['label' => 'Studio settings changed', 'summary' => '{actor} changed the weighting or remediation settings in the studio'],

    // ---- course requests, ratings, imports and the AI assessments ---------------------------------------------------------------------------------------------------------------------
    'competency.course_request_dismissed' => $request + [
        'label' => 'Course request dismissed', 'summary' => '{actor} dismissed the course request {subject}',
        'fields' => ['status' => ['label' => 'Status', 'type' => 'status'], 'dismissed_reason' => ['label' => 'Reason']],
    ],
    'competency.course_request_reopened' => $request + [
        'label' => 'Course request reopened', 'summary' => '{actor} reopened the course request {subject}',
        'fields' => ['status' => ['label' => 'Status', 'type' => 'status']],
    ],
    'competency.ratings_changed' => $ratings + ['label' => 'Competency ratings changed', 'changes' => false, 'summary' => '{actor} changed competency ratings'],
    'competency.catalogue_adopted' => $library + ['subject' => 'competency', 'label' => 'Catalogue competencies adopted', 'changes' => false, 'summary' => '{actor} adopted competencies from the platform catalogue'],
    'competency.framework_imported' => $framework + ['label' => 'Framework imported', 'changes' => false, 'summary' => '{actor} imported a framework'],
    'competency.ai_test_published' => $aiTest + ['label' => 'AI assessment published', 'changes' => false, 'summary' => '{actor} published an AI assessment'],
    'competency.ai_test_assigned' => $aiTest + ['label' => 'AI assessment assigned', 'changes' => false, 'summary' => '{actor} assigned the assessment {subject} to people'],
    'competency.role_skills_promoted' => $library + ['subject' => 'skill', 'label' => 'Role skill references promoted', 'changes' => false, 'summary' => '{actor} promoted role skill references into the library'],
    'competency.skill_library_item_created' => $skill + ['label' => 'Skill library entry added', 'changes' => false, 'summary' => '{actor} added an entry to the skill library'],
    'competency.skill_library_item_updated' => $skill + ['label' => 'Skill library entry changed', 'changes' => false, 'summary' => '{actor} changed an entry of the skill library'],
    'competency.skill_library_item_removed' => $skill + ['label' => 'Skill library entry removed', 'changes' => false, 'summary' => '{actor} removed an entry from the skill library'],

    // ---- routes whose controller writes an event of its own ONLY SOMETIMES (found by the oracle: a competency created without a framework left only the floor's generic line). The floor
    //      writes these only when the controller wrote nothing, so a controller that does write its event is never doubled. ------------------------------------------------------------------
    'competency.library_competency_created' => $library + ['subject' => 'competency', 'label' => 'Competency added', 'summary' => '{actor} added the competency {subject}', 'fields' => $competencyFields],
    'competency.library_competency_updated' => $library + ['subject' => 'competency', 'label' => 'Competency changed', 'summary' => '{actor} changed the competency {subject}', 'fields' => $competencyFields],
    'competency.library_competency_levels_changed' => $library + ['subject' => 'competency', 'label' => 'Competency levels changed', 'changes' => false, 'summary' => '{actor} changed the proficiency levels of the competency {subject}'],
    'competency.framework_created' => $framework + ['label' => 'Framework added', 'summary' => '{actor} added the framework {subject}', 'fields' => $frameworkFields],
    'competency.framework_updated' => $framework + ['label' => 'Framework changed', 'summary' => '{actor} changed the framework {subject}', 'fields' => $frameworkFields],
    'competency.framework_copied' => $framework + ['label' => 'Framework copied', 'summary' => '{actor} made a copy of a framework: {subject}', 'fields' => $frameworkFields],
    'competency.framework_competency_added' => $framework + ['label' => 'Competency added to a framework', 'changes' => false, 'summary' => '{actor} added a competency to the framework {subject}'],
    'competency.framework_competency_removed' => $framework + ['label' => 'Competency removed from a framework', 'changes' => false, 'summary' => '{actor} removed a competency from the framework {subject}'],
    'competency.approval_decided' => $approval + [
        'label' => 'Approval decided', 'summary' => '{actor} decided the approval of {subject}',
        'fields' => ['status' => ['label' => 'Decision', 'type' => 'status'], 'reviewer_id' => ['label' => 'Reviewer', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'], 'note' => ['label' => 'Note']],
    ],
    'competency.mapping_review_decided' => $review + [
        'label' => 'Mapping review decided', 'summary' => '{actor} decided the competency mapping review of {subject}',
        'fields' => ['status' => ['label' => 'Decision', 'type' => 'status'], 'reviewer_id' => ['label' => 'Reviewer', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'], 'note' => ['label' => 'Note']],
    ],
    'competency.mapping_reviews_bulk_decided' => $review + ['label' => 'Mapping reviews decided in bulk', 'changes' => false, 'summary' => '{actor} approved several competency mapping reviews at once'],
    'competency.learning_assignment_created' => $assignedCourse + ['label' => 'Courses assigned for a competency', 'changes' => false, 'summary' => '{actor} assigned courses to people for a competency'],
    'competency.learning_assignment_updated' => $assignedCourse + [
        'label' => 'Learning assignment changed', 'summary' => '{actor} changed the learning assignment of {subject}',
        'fields' => ['due_date' => ['label' => 'Due', 'type' => 'date'], 'status' => ['label' => 'Status', 'type' => 'status']],
    ],
    'competency.learning_assignment_removed' => $assignedCourse + ['label' => 'Learning assignment removed', 'changes' => false, 'summary' => '{actor} removed the learning assignment of {subject}'],
    'competency.role_map_saved' => $map + ['label' => 'Role competencies saved', 'changes' => false, 'summary' => '{actor} changed the competencies required by a job role'],
    'competency.role_cell_saved' => $map + ['label' => 'Role skill level saved', 'changes' => false, 'summary' => '{actor} set the required level of a skill in a job role'],
    'competency.role_cell_removed' => $map + ['label' => 'Role skill level removed', 'changes' => false, 'summary' => '{actor} removed a skill from a job role'],
    'competency.task_map_saved' => $map + ['label' => 'Task competencies saved', 'changes' => false, 'summary' => '{actor} changed the competencies a job role task builds'],
    'competency.task_map_removed' => $map + ['label' => 'Task competency removed', 'changes' => false, 'summary' => '{actor} removed a competency from a job role task'],
    'competency.course_map_saved' => $map + ['label' => 'Course competencies saved', 'changes' => false, 'summary' => '{actor} changed the competencies a course builds'],
    'competency.course_map_appended' => $map + ['label' => 'Course competency added', 'changes' => false, 'summary' => '{actor} added a competency to a course'],
    'competency.course_map_removed' => $map + ['label' => 'Course competency removed', 'changes' => false, 'summary' => '{actor} removed a competency from a course'],
    'competency.task_execution_reviewed' => $eso + ['subject' => 'task_execution', 'label' => 'Task execution mode reviewed', 'changes' => false, 'summary' => '{actor} reviewed how a job role task is executed'],
    'competency.jobrole_merged' => $jobrole + ['label' => 'Job roles merged', 'changes' => false, 'summary' => '{actor} merged the job role {subject} into another'],

    // ---- event types written by the existing `EventRecorder` calls of these controllers. Without an entry here their first word (`framework`, `learning_assignment`, `jobrole_competency_map` ...) is read as
    //      the MODULE, so the oracle found them in a module called "framework" that no module view contains. The entry only fixes the module, the screen and the sentence; the writer is unchanged.
    //      They carry no before/after of their own, so they stay `partial`. -------------------------------------------------------------------------------------------------------------------------------
    'framework.changed' => $framework + ['label' => 'Framework saved', 'summary' => '{actor} saved the framework {with:name}'],
    'framework_item.changed' => $framework + ['label' => 'Framework competencies changed', 'summary' => '{actor} changed the competencies of a framework'],
    'competency_proficiency_level.changed' => $library + ['subject' => 'competency', 'label' => 'Competency levels changed', 'summary' => '{actor} changed the proficiency levels of a competency'],
    'role_mapping_review.changed' => $review + ['label' => 'Mapping review changed', 'summary' => '{actor} changed a competency mapping review'],
    'jobrole_competency_map.changed' => $map + ['label' => 'Role competencies changed', 'summary' => '{actor} changed the competencies required by a job role'],
    'jobrole_task_competency_map.changed' => $map + ['label' => 'Task competencies changed', 'summary' => '{actor} changed the competencies a job role task builds'],
    'jobrole_skill_map.changed' => $map + ['label' => 'Role skills changed', 'summary' => '{actor} changed the skills of a job role'],
    'course_competency_map.changed' => $map + ['label' => 'Course competencies changed', 'summary' => '{actor} changed the competencies a course builds'],
    'competency_kasba_rating.changed' => $ratings + ['label' => 'Competency rating changed', 'summary' => '{actor} rated a competency'],
    'competency_approval.changed' => $approval + ['label' => 'Competency approval decided', 'summary' => '{actor} decided a competency approval'],
    'jobrole.merged' => $jobrole + ['label' => 'Job roles merged', 'summary' => '{actor} merged job roles'],
    'jobrole.changed' => $jobrole + ['label' => 'Job role changed', 'summary' => '{actor} changed a job role'],
    'learning_assignment.changed' => $assignedCourse + ['label' => 'Learning assignment changed', 'summary' => '{actor} changed a learning assignment'],
];
