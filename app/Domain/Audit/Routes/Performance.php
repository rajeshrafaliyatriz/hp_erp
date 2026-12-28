<?php

/**
 * Talent Management > Performance: the change routes of cycles, reviews, appraisals, compensation, bonus, calibration, notes, attachments and saved views (see
 * Floor/RouteDeclarations.php). Types: `../Catalogue/Performance.php`. No controller is edited.
 *
 * NOT declared on purpose: POST/PUT/DELETE api/performance/goals... - PerformanceGoalController writes its own `performance_goal.changed` event (EventRecorder) for all three, so the
 * floor stays silent for them; the catalogue gives that event its place and its words.
 */

$tenant = 'sub_institute_id';

$cycle = ['table' => 's_performance_cycles', 'tenant' => $tenant, 'label' => ['name']];
$review = ['table' => 's_performance_reviews', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['user_id' => 'user']];
$appraisal = ['table' => 's_performance_appraisals', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['user_id' => 'user']];
$compensation = ['table' => 's_performance_compensation_revisions', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['user_id' => 'user']];
$bonus = ['table' => 's_performance_bonus_awards', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['user_id' => 'user']];
$calibration = ['table' => 's_performance_calibration_sessions', 'tenant' => $tenant, 'label' => ['name']];
$note = ['table' => 's_performance_notes', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['user_id' => 'user']];
$attachment = ['table' => 's_performance_attachments', 'tenant' => $tenant, 'label' => ['file_name']];
$savedView = ['table' => 's_performance_saved_views', 'tenant' => $tenant, 'label' => ['name']];

return [
    // ---- review cycles ---------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/performance/cycles' => $cycle + ['type' => 'performance.cycle_created', 'create' => true],
    'PUT api/performance/cycles/{id}' => $cycle + ['type' => 'performance.cycle_updated'],
    'POST api/performance/cycles/{id}/launch' => $cycle + ['type' => 'performance.cycle_launched'],
    'POST api/performance/cycles/{id}/close' => $cycle + ['type' => 'performance.cycle_closed'],
    // The way back from `close` (25 Dec 2026): a closed cycle refuses every content write until HR or an administrator reopens it.
    'POST api/performance/cycles/{id}/reopen' => $cycle + ['type' => 'performance.cycle_reopened'],
    'DELETE api/performance/cycles/{id}' => $cycle + ['type' => 'performance.cycle_deleted'],

    // ---- reviews ---------------------------------------------------------------------------------------------------------------------------------------------------------
    'PUT api/performance/reviews/{id}' => $review + ['type' => 'performance.review_updated'],
    'POST api/performance/reviews/{id}/advance' => $review + ['type' => 'performance.review_advanced'],
    // The person a review is about sends their own saved self-review to their manager (23 Dec 2026). A second press changes nothing the log tracks and so writes nothing.
    'POST api/performance/reviews/{id}/send-to-manager' => $review + ['type' => 'performance.self_review_sent'],
    'POST api/performance/reviews/{id}/reminder' => $review + ['type' => 'performance.review_reminder'],
    'DELETE api/performance/reviews/{id}' => $review + ['type' => 'performance.review_removed'],
    // No single record (a list of review ids in the body) and so no table: the event says who ran a bulk action and when.
    'POST api/performance/reviews/bulk' => ['type' => 'performance.reviews_bulk'],

    // ---- appraisals ------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/performance/appraisals' => $appraisal + ['type' => 'performance.appraisal_created', 'create' => true],
    'PUT api/performance/appraisals/{id}' => $appraisal + ['type' => 'performance.appraisal_updated'],
    'PUT api/performance/appraisals/{id}/decision' => $appraisal + ['type' => 'performance.appraisal_decided'],
    'DELETE api/performance/appraisals/{id}' => $appraisal + ['type' => 'performance.appraisal_deleted'],
    'POST api/performance/appraisals/bulk' => ['type' => 'performance.appraisals_bulk'],

    // ---- compensation revisions ------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/performance/compensation' => $compensation + ['type' => 'performance.compensation_created', 'create' => true],
    'PUT api/performance/compensation/{id}' => $compensation + ['type' => 'performance.compensation_updated'],
    'PUT api/performance/compensation/{id}/decision' => $compensation + ['type' => 'performance.compensation_decided'],
    'DELETE api/performance/compensation/{id}' => $compensation + ['type' => 'performance.compensation_deleted'],
    'POST api/performance/compensation/bulk' => ['type' => 'performance.compensation_bulk'],

    // ---- bonus awards ----------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/performance/bonus' => $bonus + ['type' => 'performance.bonus_created', 'create' => true],
    'PUT api/performance/bonus/{id}' => $bonus + ['type' => 'performance.bonus_updated'],
    'PUT api/performance/bonus/{id}/decision' => $bonus + ['type' => 'performance.bonus_decided'],
    'DELETE api/performance/bonus/{id}' => $bonus + ['type' => 'performance.bonus_deleted'],
    'POST api/performance/bonus/bulk' => ['type' => 'performance.bonus_bulk'],

    // ---- calibration sessions --------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/performance/calibration-sessions' => $calibration + ['type' => 'performance.calibration_created', 'create' => true],
    'PUT api/performance/calibration-sessions/{id}' => $calibration + ['type' => 'performance.calibration_updated'],
    'PUT api/performance/calibration-sessions/{id}/calibrate' => $calibration + ['type' => 'performance.calibration_ratings_saved'],
    'POST api/performance/calibration-sessions/{id}/lock' => $calibration + ['type' => 'performance.calibration_locked'],
    'DELETE api/performance/calibration-sessions/{id}' => $calibration + ['type' => 'performance.calibration_deleted'],

    // ---- notes and attachments on a review -------------------------------------------------------------------------------------------------------------------------------
    'POST api/performance/reviews/{reviewId}/notes' => $note + ['type' => 'performance.note_added', 'create' => true],
    'PUT api/performance/notes/{id}' => $note + ['type' => 'performance.note_updated'],
    'DELETE api/performance/notes/{id}' => $note + ['type' => 'performance.note_deleted'],
    'POST api/performance/reviews/{reviewId}/attachments' => $attachment + ['type' => 'performance.attachment_added', 'create' => true],
    'DELETE api/performance/attachments/{id}' => $attachment + ['type' => 'performance.attachment_deleted'],

    // ---- saved views -----------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/performance/saved-views' => $savedView + ['type' => 'performance.saved_view_created', 'create' => true],
    'PUT api/performance/saved-views/{id}' => $savedView + ['type' => 'performance.saved_view_updated'],
    'DELETE api/performance/saved-views/{id}' => $savedView + ['type' => 'performance.saved_view_deleted'],
];
