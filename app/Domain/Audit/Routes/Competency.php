<?php

/**
 * Capability Intelligence: the change routes the coverage floor reads the record for (see Floor/RouteDeclarations.php for what each key means).
 * The events are the types of `../Catalogue/Competency.php`. No controller is edited.
 *
 * The floor writes a declared type only when the controller wrote NO event of its own, so a route whose controller records an event through `EventRecorder` is declared too: either its own
 * event wins (the floor stays silent) or, where that call is conditional (a competency created without a framework), the floor fills the gap. The oracle showed the second case.
 * Left to the generic floor line (no safe table to read, or they call a paid AI model): the AI assessment author/generate/start/submit/mark/score/decide routes, the task-execution classify
 * route and the employee skill upsert by skill.
 */

$skill = ['table' => 's_users_skills', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$jobrole = ['table' => 's_user_jobrole', 'tenant' => 'sub_institute_id', 'label' => ['jobrole']];
$jobTask = ['table' => 's_user_jobrole_task', 'tenant' => 'sub_institute_id', 'label' => ['task']];
$invisible = ['table' => 's_invisible_library', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$competency = ['table' => 'competency', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$framework = ['table' => 's_competency_frameworks', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$assessment = ['table' => 's_competency_assessments', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$cycle = ['table' => 's_competency_assessment_cycles', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$plan = ['table' => 's_competency_development_plans', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$planAction = ['table' => 's_competency_plan_actions', 'tenant' => 'sub_institute_id', 'label' => ['title'], 'param' => 'actionId'];
$path = ['table' => 's_competency_career_paths', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$cert = ['table' => 's_competency_certifications', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$certRule = ['table' => 's_competency_certification_requirements', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$eso = ['table' => 'eso', 'tenant' => 'sub_institute_id', 'label' => ['title']];
$level = ['table' => 's_proficiency_levels', 'tenant' => 'sub_institute_id', 'label' => ['type_description']];
$group = ['table' => 'competency_taxonomy', 'tenant' => 'sub_institute_id', 'label' => ['name']];
$person = ['table' => 'tbluser', 'tenant' => 'sub_institute_id', 'label' => ['first_name', 'last_name']];
$courseRequest = ['table' => 'capability_course_requests', 'tenant' => 'sub_institute_id', 'label' => ['competency_name']];

return [
    // ---- the competency library ---------------------------------------------------------------------------------------------------------------------------------------------------
    'DELETE api/competency-library/competency/{id}' => $competency + ['type' => 'competency.library_competency_removed'],
    'PUT api/competency-library/competency/{id}/archive' => $competency + ['type' => 'competency.library_competency_archive_changed'],
    'POST api/competency-library/competency/{id}/clone' => $competency + ['type' => 'competency.library_competency_copied', 'create' => true],
    'POST api/competency-library/competency-import' => ['type' => 'competency.library_competencies_imported'],
    'POST api/competency/catalogue-adopt/commit' => ['type' => 'competency.catalogue_adopted'],
    'POST api/competency/framework-import/commit' => ['type' => 'competency.framework_imported'],
    'POST api/competency/role-skill-references/promote' => ['type' => 'competency.role_skills_promoted'],

    // ---- skills, job roles, tasks, KASA items, the invisible library ---------------------------------------------------------------------------------------------------------------
    'POST api/competency/library/skills' => $skill + ['type' => 'competency.skill_created', 'create' => true],
    'PUT api/competency/library/skills/{id}' => $skill + ['type' => 'competency.skill_updated'],
    'DELETE api/competency/library/skills/{id}' => $skill + ['type' => 'competency.skill_removed'],
    'POST api/competency/competencies' => $skill + ['type' => 'competency.skill_created', 'create' => true],
    'DELETE api/competency/competencies/{id}' => $skill + ['type' => 'competency.skill_removed'],

    'POST api/competency/library/jobroles' => $jobrole + ['type' => 'competency.jobrole_created', 'create' => true],
    'PUT api/competency/library/jobroles/{id}' => $jobrole + ['type' => 'competency.jobrole_updated'],
    'DELETE api/competency/library/jobroles/{id}' => $jobrole + ['type' => 'competency.jobrole_removed'],

    'POST api/competency/library/jobrole-tasks' => $jobTask + ['type' => 'competency.jobrole_task_created', 'create' => true],
    'PUT api/competency/library/jobrole-tasks/{id}' => $jobTask + ['type' => 'competency.jobrole_task_updated'],
    'DELETE api/competency/library/jobrole-tasks/{id}' => $jobTask + ['type' => 'competency.jobrole_task_removed'],

    'POST api/competency/library/kasa/{type}' => ['type' => 'competency.kasa_item_created'],
    'PUT api/competency/library/kasa/{type}/{id}' => ['type' => 'competency.kasa_item_updated'],
    'DELETE api/competency/library/kasa/{type}/{id}' => ['type' => 'competency.kasa_item_removed'],

    'POST api/competency/library/invisible' => $invisible + ['type' => 'competency.invisible_entry_created', 'create' => true],
    'POST api/competency/library/invisible/{id}/clone' => $invisible + ['type' => 'competency.invisible_entry_created', 'create' => true],
    'PUT api/competency/library/invisible/{id}' => $invisible + ['type' => 'competency.invisible_entry_updated'],
    'DELETE api/competency/library/invisible/{id}' => $invisible + ['type' => 'competency.invisible_entry_removed'],

    'POST api/competency/library/taxonomy/{type}' => ['type' => 'competency.library_category_added'],
    'PUT api/competency/library/taxonomy/{type}' => ['type' => 'competency.library_category_changed'],
    'DELETE api/competency/library/taxonomy/{type}' => ['type' => 'competency.library_category_removed'],

    // the older libraries screens (token in the body): skill library entries, categories of job roles and tasks, the skill rows
    'POST api/skill_library' => ['type' => 'competency.skill_library_item_created'],
    'PUT api/skill_library/{skill_library}' => ['type' => 'competency.skill_library_item_updated'],
    'DELETE api/skill_library/{skill_library}' => ['type' => 'competency.skill_library_item_removed'],
    'POST api/jobrole-skill/store' => ['type' => 'competency.skill_library_item_created'],
    'POST api/skill_library/competency' => $skill + ['type' => 'competency.skill_created', 'create' => true],
    'PUT api/skill_library/competency/{id}' => $skill + ['type' => 'competency.skill_updated'],
    'PUT api/skill_library/competency/{id}/archive' => $skill + ['type' => 'competency.skill_archive_changed'],
    'POST api/skill_library/competency/{id}/clone' => $skill + ['type' => 'competency.skill_created', 'create' => true],
    'DELETE api/skill_library/competency/{id}' => $skill + ['type' => 'competency.skill_removed'],
    'POST api/skills' => $skill + ['type' => 'competency.skill_created', 'create' => true],
    'PUT api/skills/{skill}' => $skill + ['type' => 'competency.skill_updated'],
    'DELETE api/skills/{skill}' => $skill + ['type' => 'competency.skill_removed'],
    'POST api/job-role-tasks' => ['type' => 'competency.library_category_added'],
    'PUT api/job-role-tasks/{job_role_task}' => ['type' => 'competency.library_category_changed'],
    'DELETE api/job-role-tasks/{job_role_task}' => ['type' => 'competency.library_category_removed'],
    'PUT api/jobroletexonomies/{jobroletexonomy}' => ['type' => 'competency.library_category_changed'],
    'DELETE api/jobroletexonomies/{jobroletexonomy}' => ['type' => 'competency.library_category_removed'],

    // ---- competency groups (the taxonomy) ----------------------------------------------------------------------------------------------------------------------------------------
    'POST api/competency/competency-taxonomy/nodes' => $group + ['type' => 'competency.group_added', 'create' => true],
    'PUT api/competency/competency-taxonomy/nodes/{id}' => $group + ['type' => 'competency.group_changed'],
    'DELETE api/competency/competency-taxonomy/nodes/{id}' => $group + ['type' => 'competency.group_removed'],
    'POST api/competency/competency-taxonomy/assign' => ['type' => 'competency.group_assigned'],

    // ---- frameworks (create, update, clone and items write their own events) -------------------------------------------------------------------------------------------------------
    'DELETE api/competency/frameworks/{id}' => $framework + ['type' => 'competency.framework_removed'],
    'POST api/competency/frameworks/{id}/adopt' => $framework + ['type' => 'competency.framework_adopted'],
    'PUT api/competency/frameworks/{id}/weights' => $framework + ['type' => 'competency.framework_weights_changed'],

    // ---- assessments and cycles ----------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/competency/assessments' => $assessment + ['type' => 'competency.assessment_scheduled', 'create' => true],
    'DELETE api/competency/assessments/{id}' => $assessment + ['type' => 'competency.assessment_removed'],
    'PUT api/competency/assessment-cycles/assessments/{id}/review' => $assessment + ['type' => 'competency.assessment_reviewed'],
    'POST api/competency/assessment-cycles' => $cycle + ['type' => 'competency.cycle_created', 'create' => true],
    'PUT api/competency/assessment-cycles/{id}' => $cycle + ['type' => 'competency.cycle_updated'],

    // ---- development plans ----------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/competency/development-plans' => $plan + ['type' => 'competency.plan_created', 'create' => true],
    'PUT api/competency/development-plans/{id}' => $plan + ['type' => 'competency.plan_updated'],
    'DELETE api/competency/development-plans/{id}' => $plan + ['type' => 'competency.plan_removed'],
    'POST api/competency/development-plans/{id}/decision' => $plan + ['type' => 'competency.plan_decided'],
    'POST api/competency/development-plans/{id}/close' => $plan + ['type' => 'competency.plan_closed'],
    'POST api/competency/development-plans/{id}/actions' => $planAction + ['type' => 'competency.plan_action_created', 'create' => true],
    'PUT api/competency/development-plans/{id}/actions/{actionId}' => $planAction + ['type' => 'competency.plan_action_updated'],
    'DELETE api/competency/development-plans/{id}/actions/{actionId}' => $planAction + ['type' => 'competency.plan_action_removed'],

    // ---- career paths --------------------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/competency/career-paths' => $path + ['type' => 'competency.career_path_created', 'create' => true],
    'PUT api/competency/career-paths/{id}' => $path + ['type' => 'competency.career_path_updated'],
    'DELETE api/competency/career-paths/{id}' => $path + ['type' => 'competency.career_path_removed'],

    // ---- certifications and their requirements -------------------------------------------------------------------------------------------------------------------------------------
    'POST api/competency/certifications' => $cert + ['type' => 'competency.certification_created', 'create' => true],
    'PUT api/competency/certifications/{id}' => $cert + ['type' => 'competency.certification_updated'],
    'DELETE api/competency/certifications/{id}' => $cert + ['type' => 'competency.certification_removed'],
    'POST api/competency/certifications/bulk' => ['type' => 'competency.certifications_bulk_changed'],
    'POST api/competency/certifications/{id}/documents' => $cert + ['type' => 'competency.certification_document_changed'],
    'DELETE api/competency/certifications/{id}/documents/{documentId}' => $cert + ['type' => 'competency.certification_document_changed'],
    'POST api/competency/certifications/{id}/notes' => $cert + ['type' => 'competency.certification_note_added'],
    'POST api/competency/my-certifications' => $cert + ['type' => 'competency.certification_created', 'create' => true],
    'PUT api/competency/my-certifications/{id}' => $cert + ['type' => 'competency.certification_updated'],
    'DELETE api/competency/my-certifications/{id}' => $cert + ['type' => 'competency.certification_removed'],
    'POST api/competency/my-certifications/{id}/documents' => $cert + ['type' => 'competency.certification_document_changed'],
    'POST api/competency/certification-requirements' => $certRule + ['type' => 'competency.certification_requirement_created', 'create' => true],
    'PUT api/competency/certification-requirements/{id}' => $certRule + ['type' => 'competency.certification_requirement_updated'],
    'DELETE api/competency/certification-requirements/{id}' => $certRule + ['type' => 'competency.certification_requirement_removed'],

    // ---- approvals (the decision itself writes its own event) --------------------------------------------------------------------------------------------------------------------
    'POST api/competency/approvals' => ['table' => 's_competency_approvals', 'tenant' => 'sub_institute_id', 'label' => ['subject_name'], 'type' => 'competency.approval_submitted', 'create' => true],
    'POST api/competency/approvals/approve-existing' => ['type' => 'competency.approvals_bulk_approved'],
    'PUT api/competency/approvals/settings' => ['type' => 'competency.approval_settings_changed'],

    // ---- employee profiles: the person is the record (the id in the path is the employee) -------------------------------------------------------------------------------------------
    'POST api/competency/employee-profiles/{id}/skills' => $person + ['type' => 'competency.profile_skill_added'],
    'PUT api/competency/employee-profiles/{id}/skills/{matrixId}' => $person + ['type' => 'competency.profile_skill_updated'],
    'PUT api/competency/employee-profiles/{id}/notes' => $person + ['type' => 'competency.profile_note_saved'],
    'POST api/competency/employee-profiles/{id}/evidence' => ['table' => 's_competency_evidence', 'tenant' => 'sub_institute_id', 'label' => ['title'], 'type' => 'competency.evidence_added', 'create' => true],
    'DELETE api/competency/employee-profiles/{id}/evidence/{evidenceId}' => ['table' => 's_competency_evidence', 'tenant' => 'sub_institute_id', 'label' => ['title'], 'param' => 'evidenceId', 'type' => 'competency.evidence_removed'],

    // ---- mapping reviews: the submission (decisions write their own events) --------------------------------------------------------------------------------------------------------
    'POST api/competency/mapping-reviews' => ['table' => 's_competency_mapping_reviews', 'tenant' => 'sub_institute_id', 'label' => ['jobrole'], 'type' => 'competency.mapping_review_submitted', 'create' => true],
    'DELETE api/competency/role-map/{id}' => ['table' => 'jobrole_competency_map', 'tenant' => 'sub_institute_id', 'label' => [], 'label_ref' => ['jobrole_id' => 'jobrole'], 'type' => 'competency.role_map_removed'],

    // ---- execution models ------------------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/competency/eso' => $eso + ['type' => 'competency.eso_created', 'create' => true],
    'PUT api/competency/eso/{id}' => $eso + ['type' => 'competency.eso_updated'],
    'POST api/competency/eso/{id}/status' => $eso + ['type' => 'competency.eso_status_changed'],
    'DELETE api/competency/eso/{id}' => $eso + ['type' => 'competency.eso_removed'],

    // ---- studio ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/competency/studio/proficiency-scale' => $level + ['type' => 'competency.proficiency_level_created', 'create' => true],
    'PUT api/competency/studio/proficiency-scale/{id}' => $level + ['type' => 'competency.proficiency_level_updated'],
    'DELETE api/competency/studio/proficiency-scale/{id}' => $level + ['type' => 'competency.proficiency_level_removed'],
    'PUT api/competency/studio/weights' => ['type' => 'competency.studio_settings_changed'],
    'PUT api/competency/studio/weighting-config' => ['type' => 'competency.studio_settings_changed'],
    'PUT api/competency/studio/remediation-config' => ['type' => 'competency.studio_settings_changed'],

    // ---- settings: key/value rows, no record to read ------------------------------------------------------------------------------------------------------------------------------------------
    'PUT api/competency/engine-settings' => ['type' => 'competency.engine_settings_changed'],
    'PUT api/competency/evidence-settings' => ['type' => 'competency.evidence_settings_changed'],
    'PUT api/competency/plan-settings' => ['type' => 'competency.plan_settings_changed'],
    'PUT api/competency/group-weights' => ['type' => 'competency.group_weights_changed'],
    'PUT api/competency/assessment-cycles/configuration' => ['type' => 'competency.assessment_settings_changed'],

    // ---- course requests, ratings and the AI assessments ----------------------------------------------------------------------------------------------------------------------------------
    'POST api/competency/course-requests/{id}/dismiss' => $courseRequest + ['type' => 'competency.course_request_dismissed'],
    'POST api/competency/course-requests/{id}/reopen' => $courseRequest + ['type' => 'competency.course_request_reopened'],
    'POST api/competency/kasba-rating' => ['type' => 'competency.ratings_changed'],
    'POST api/competency/kasba-rating/by-item' => ['type' => 'competency.ratings_changed'],
    'DELETE api/competency/kasba-rating' => ['type' => 'competency.ratings_changed'],
    'POST api/competency/my-rating' => ['type' => 'competency.ratings_changed'],
    'DELETE api/competency/my-rating' => ['type' => 'competency.ratings_changed'],
    'POST api/competency/ai-assessment/publish' => ['type' => 'competency.ai_test_published'],
    'POST api/competency/ai-assessment/tests/{id}/assign' => ['table' => 'competency_assessment_test', 'tenant' => 'sub_institute_id', 'label' => ['title'], 'type' => 'competency.ai_test_assigned'],

    // ---- routes whose controller writes its own event only SOMETIMES (the oracle found a competency created without a framework left only the generic floor line). The floor writes
    //      a declared type only when the controller wrote nothing, so a controller that does write its event is never doubled. ---------------------------------------------------------------------
    'POST api/competency-library/competency' => $competency + ['type' => 'competency.library_competency_created', 'create' => true],
    'PUT api/competency-library/competency/{id}' => $competency + ['type' => 'competency.library_competency_updated'],
    'PUT api/competency-library/competency/{id}/levels' => $competency + ['type' => 'competency.library_competency_levels_changed'],
    'POST api/competency/definitions' => $competency + ['type' => 'competency.library_competency_created', 'create' => true],
    'POST api/competency/frameworks' => $framework + ['type' => 'competency.framework_created', 'create' => true],
    'PUT api/competency/frameworks/{id}' => $framework + ['type' => 'competency.framework_updated'],
    'POST api/competency/frameworks/{id}/clone' => $framework + ['type' => 'competency.framework_copied', 'create' => true],
    'POST api/competency/frameworks/{id}/items' => $framework + ['type' => 'competency.framework_competency_added'],
    'DELETE api/competency/frameworks/{id}/items/{itemId}' => $framework + ['type' => 'competency.framework_competency_removed'],
    'PUT api/competency/approvals/{id}' => ['table' => 's_competency_approvals', 'tenant' => 'sub_institute_id', 'label' => ['subject_name'], 'type' => 'competency.approval_decided'],
    'POST api/competency/approvals/bulk-approve' => ['type' => 'competency.approvals_bulk_approved'],
    'PUT api/competency/mapping-reviews/{id}' => ['table' => 's_competency_mapping_reviews', 'tenant' => 'sub_institute_id', 'label' => ['jobrole'], 'type' => 'competency.mapping_review_decided'],
    'POST api/competency/mapping-reviews/bulk-approve' => ['type' => 'competency.mapping_reviews_bulk_decided'],
    'POST api/competency/learning-assignments' => ['type' => 'competency.learning_assignment_created'],
    'PUT api/competency/learning-assignments/{id}' => ['table' => 'lms_assignments', 'tenant' => 'sub_institute_id', 'label' => [], 'label_ref' => ['user_id' => 'user'], 'type' => 'competency.learning_assignment_updated'],
    'DELETE api/competency/learning-assignments/{id}' => ['table' => 'lms_assignments', 'tenant' => 'sub_institute_id', 'label' => [], 'label_ref' => ['user_id' => 'user'], 'type' => 'competency.learning_assignment_removed'],
    'POST api/competency/role-map' => ['type' => 'competency.role_map_saved'],
    'PUT api/competency/role-mapping/cell' => ['type' => 'competency.role_cell_saved'],
    'DELETE api/competency/role-mapping/cell' => ['type' => 'competency.role_cell_removed'],
    'POST api/competency/task-map' => ['type' => 'competency.task_map_saved'],
    'DELETE api/competency/task-map/{id}' => ['type' => 'competency.task_map_removed'],
    'POST api/competency/course-map' => ['type' => 'competency.course_map_saved'],
    'POST api/competency/course-map/append' => ['type' => 'competency.course_map_appended'],
    'DELETE api/competency/course-map/{id}' => ['type' => 'competency.course_map_removed'],
    'POST api/competency/task-execution/review' => ['type' => 'competency.task_execution_reviewed'],
    'POST api/competency/library/jobroles/{id}/merge' => $jobrole + ['type' => 'competency.jobrole_merged'],
    'POST api/jobroletexonomies' => ['type' => 'competency.library_category_added'],
];
