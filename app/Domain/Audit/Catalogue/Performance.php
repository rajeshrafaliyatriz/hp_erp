<?php

/**
 * Talent Management > Performance: review cycles, reviews, goals, appraisals, compensation revisions, bonus awards, calibration sessions, notes, attachments and saved views.
 *
 * Written by the coverage floor from the route declarations in `../Routes/Performance.php`; no controller was changed (the performance controllers are open in other sessions).
 * The controllers also write an OLD per-module trail (`s_performance_activity_log`) through `logPerformanceActivity()`: that table reaches the unified log only by a manual backfill, so
 * every change route is declared here and the unified log gets a real event now. The old trail is untouched.
 *
 * PAY IS NEVER SHOWN. `current_ctc`, `proposed_ctc` and `pct_of_ctc` are hidden by the platform's classifier because of their names; `amount`, `increment_amount` and `increment_pct` carry
 * `class => changed_only` here, so the log says "changed (value hidden)". Free text written about a person (review comments, note bodies, remarks, meeting notes) is hidden the same way.
 * Ratings, stages, statuses, designations and grades are shown: they are the decisions an auditor needs to follow.
 */

$cycle = ['module' => 'performance', 'sub_module' => 'Review cycles', 'tier' => 'business', 'subject' => 'performance_cycle'];
$review = ['module' => 'performance', 'sub_module' => 'Reviews', 'tier' => 'business', 'subject' => 'performance_review'];
$appraisal = ['module' => 'performance', 'sub_module' => 'Appraisals', 'tier' => 'business', 'subject' => 'performance_appraisal'];
$compensation = ['module' => 'performance', 'sub_module' => 'Compensation', 'tier' => 'business', 'subject' => 'performance_compensation'];
$bonus = ['module' => 'performance', 'sub_module' => 'Bonus', 'tier' => 'business', 'subject' => 'performance_bonus'];
$calibration = ['module' => 'performance', 'sub_module' => 'Calibration', 'tier' => 'business', 'subject' => 'performance_calibration_session'];
$note = ['module' => 'performance', 'sub_module' => 'Review notes', 'tier' => 'business', 'subject' => 'performance_note'];
$attachment = ['module' => 'performance', 'sub_module' => 'Review attachments', 'tier' => 'business', 'subject' => 'performance_attachment'];
$savedView = ['module' => 'performance', 'sub_module' => 'Saved views', 'tier' => 'activity', 'subject' => 'performance_saved_view'];
$goal = ['module' => 'performance', 'sub_module' => 'Goals', 'tier' => 'business', 'subject' => 'performance_goal'];

$person = fn (string $label, string $kind = 'assignment') => ['label' => $label, 'type' => 'reference', 'ref' => 'user', 'kind' => $kind];

$approval = ['draft' => 'Draft', 'pending_approval' => 'Pending approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'paid' => 'Paid'];

$cycleStatus = ['label' => 'Status', 'type' => 'status', 'map' => ['draft' => 'Draft', 'active' => 'Active', 'calibration' => 'In calibration', 'closed' => 'Closed']];
$cycleFields = [
    'name' => ['label' => 'Cycle name'],
    'code' => ['label' => 'Code'],
    'cycle_type' => ['label' => 'Cycle type', 'type' => 'status', 'map' => ['annual' => 'Annual', 'half_yearly' => 'Half-yearly', 'quarterly' => 'Quarterly', 'probation' => 'Probation', 'project' => 'Project']],
    'period_start' => ['label' => 'Period start', 'type' => 'date'],
    'period_end' => ['label' => 'Period end', 'type' => 'date'],
    'self_review_due' => ['label' => 'Self review due', 'type' => 'date'],
    'manager_review_due' => ['label' => 'Manager review due', 'type' => 'date'],
    'calibration_due' => ['label' => 'Calibration due', 'type' => 'date'],
    'final_review_due' => ['label' => 'Final review due', 'type' => 'date'],
    'status' => $cycleStatus,
    'rating_scale_max' => ['label' => 'Rating scale (highest)', 'type' => 'number'],
];

$reviewStage = ['label' => 'Stage', 'type' => 'status', 'map' => [
    'self_review' => 'Self review', 'manager_review' => 'Manager review', 'calibration' => 'Calibration', 'final_review' => 'Final review', 'completed' => 'Completed',
]];
$reviewStatus = ['label' => 'Status', 'type' => 'status', 'map' => ['pending' => 'Pending', 'in_progress' => 'In progress', 'completed' => 'Completed']];

$appraisalStatus = ['label' => 'Status', 'type' => 'status', 'map' => $approval];
$appraisalFields = [
    'final_rating' => ['label' => 'Final rating', 'type' => 'number'],
    'recommendation' => ['label' => 'Recommendation', 'type' => 'status', 'map' => [
        'promote' => 'Promote', 'retain' => 'Retain', 'pip' => 'Performance improvement plan', 'exit' => 'Exit', 'lateral_move' => 'Lateral move',
    ]],
    'current_designation' => ['label' => 'Current designation'],
    'proposed_designation' => ['label' => 'Proposed designation'],
    'current_grade' => ['label' => 'Current grade'],
    'proposed_grade' => ['label' => 'Proposed grade'],
    'effective_date' => ['label' => 'Effective date', 'type' => 'date'],
    'status' => $appraisalStatus,
    'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
];

$compensationFields = [
    'currency' => ['label' => 'Currency'],
    'current_ctc' => ['label' => 'Current pay', 'type' => 'money'],
    'proposed_ctc' => ['label' => 'Proposed pay', 'type' => 'money'],
    'increment_amount' => ['label' => 'Increment amount', 'type' => 'money', 'class' => 'changed_only'],
    'increment_pct' => ['label' => 'Increment percent', 'type' => 'number', 'class' => 'changed_only'],
    'revision_type' => ['label' => 'Revision type', 'type' => 'status', 'map' => [
        'merit' => 'Merit', 'promotion' => 'Promotion', 'market_correction' => 'Market correction', 'retention' => 'Retention', 'probation_confirmation' => 'Probation confirmation',
    ]],
    'effective_date' => ['label' => 'Effective date', 'type' => 'date'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => $approval],
    'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
];

$bonusFields = [
    'bonus_type' => ['label' => 'Bonus type', 'type' => 'status', 'map' => [
        'performance' => 'Performance', 'retention' => 'Retention', 'spot' => 'Spot', 'festival' => 'Festival', 'referral' => 'Referral', 'project' => 'Project',
    ]],
    'currency' => ['label' => 'Currency'],
    'amount' => ['label' => 'Amount', 'type' => 'money', 'class' => 'changed_only'],
    'pct_of_ctc' => ['label' => 'Percent of pay', 'type' => 'number'],
    'payout_month' => ['label' => 'Payout month'],
    'payout_date' => ['label' => 'Payout date', 'type' => 'date'],
    'status' => ['label' => 'Status', 'type' => 'status', 'map' => $approval],
    'remarks' => ['label' => 'Remarks', 'class' => 'changed_only'],
];

$calibrationStatus = ['label' => 'Status', 'type' => 'status', 'map' => ['scheduled' => 'Scheduled', 'in_progress' => 'In progress', 'completed' => 'Completed', 'locked' => 'Locked']];
$calibrationFields = [
    'name' => ['label' => 'Session'],
    'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'],
    'facilitator_id' => $person('Facilitator'),
    'scheduled_at' => ['label' => 'Scheduled for', 'type' => 'datetime'],
    'status' => $calibrationStatus,
    'notes' => ['label' => 'Notes', 'class' => 'changed_only'],
];

$noteFields = [
    'note_type' => ['label' => 'Kind', 'type' => 'status', 'map' => ['comment' => 'Comment', 'note' => 'Note']],
    'visibility' => ['label' => 'Visible to', 'type' => 'status', 'map' => ['all' => 'Everyone', 'manager' => 'Manager', 'hr' => 'HR', 'private' => 'Author only']],
    'body' => ['label' => 'Text', 'class' => 'changed_only'],
];

return [
    // ---- review cycles ------------------------------------------------------------------------------------------------------------------------------------------------
    'performance.cycle_created' => $cycle + ['label' => 'Review cycle created', 'summary' => '{actor} created the review cycle {subject}', 'fields' => $cycleFields],
    'performance.cycle_updated' => $cycle + ['label' => 'Review cycle changed', 'summary' => '{actor} changed the review cycle {subject}', 'fields' => $cycleFields],
    'performance.cycle_launched' => $cycle + ['label' => 'Review cycle launched', 'summary' => '{actor} launched the review cycle {subject}', 'fields' => [
        'status' => $cycleStatus,
        'launched_at' => ['label' => 'Launched at', 'type' => 'datetime'],
    ]],
    'performance.cycle_closed' => $cycle + ['label' => 'Review cycle closed', 'summary' => '{actor} closed the review cycle {subject}', 'fields' => [
        'status' => $cycleStatus,
        'closed_at' => ['label' => 'Closed at', 'type' => 'datetime'],
    ]],
    // The way back from `performance.cycle_closed` (25 Dec 2026): the status goes from Closed back to Active and the closing time is cleared.
    'performance.cycle_reopened' => $cycle + ['label' => 'Review cycle reopened', 'summary' => '{actor} reopened the review cycle {subject}', 'fields' => [
        'status' => $cycleStatus,
        'closed_at' => ['label' => 'Closed at', 'type' => 'datetime'],
    ]],
    'performance.cycle_deleted' => $cycle + ['label' => 'Review cycle deleted', 'changes' => false, 'summary' => '{actor} deleted the review cycle {subject}'],

    // ---- reviews: one per employee per cycle -------------------------------------------------------------------------------------------------------------------------
    'performance.review_updated' => $review + ['label' => 'Performance review changed', 'summary' => '{actor} changed the review of {subject}', 'fields' => [
        'self_rating' => ['label' => 'Self rating', 'type' => 'number'],
        'manager_rating' => ['label' => 'Manager rating', 'type' => 'number'],
        'calibrated_rating' => ['label' => 'Calibrated rating', 'type' => 'number'],
        'overall_rating' => ['label' => 'Overall rating', 'type' => 'number'],
        'potential_rating' => ['label' => 'Potential rating', 'type' => 'number'],
        'self_comments' => ['label' => 'Self comments', 'class' => 'changed_only'],
        'manager_comments' => ['label' => 'Manager comments', 'class' => 'changed_only'],
        'due_date' => ['label' => 'Due date', 'type' => 'date'],
        'manager_id' => $person('Manager'),
        'status' => $reviewStatus,
        'is_draft' => ['label' => 'Draft', 'type' => 'bool'],
    ]],
    'performance.review_advanced' => $review + ['label' => 'Review moved to another stage', 'summary' => '{actor} moved the review of {subject} to {new:stage|another stage}', 'fields' => [
        'stage' => $reviewStage,
        'status' => $reviewStatus,
        'overall_rating' => ['label' => 'Overall rating', 'type' => 'number'],
    ]],
    // The person a review is about hands their saved self-review to their manager (23 Dec 2026): the same step as `review_advanced` from the self-review stage, in its own words. The overall rating is
    // NOT tracked here on purpose: it is held back from the person while the review is unfinished, and their own activity list would show it.
    'performance.self_review_sent' => $review + ['label' => 'Self-review sent to the manager', 'summary' => '{actor} sent their self-review to their manager', 'fields' => [
        'stage' => $reviewStage,
        'status' => $reviewStatus,
        'self_submitted_at' => ['label' => 'Sent at', 'type' => 'datetime'],
    ]],
    // The OTHER door to the same step (24 Dec 2026, closure run): somebody who is not the person (HR, a department head, the manager) moves the review from the self-review stage to the manager's
    // with `advance`. Its own type because the sentence above says the ACTOR sent THEIR OWN self-review, which would be false here. The controller records it with Audit::event in the same
    // transaction as the move (so the coverage floor stays silent for that step and the log holds this one line), and it is also what tells the manager (NotificationDispatcher). It tracks
    // everything the floor's `performance.review_advanced` line tracked for this step (stage, status, and the overall rating the move fills from the self rating), plus when the self-review
    // was sent: the line this one replaces must not know less. (`self_review_sent` leaves the rating out: the person sees their own activity, and the rating is held back from them.)
    'performance.self_review_passed_on' => $review + ['label' => 'Self-review passed on to the manager', 'summary' => '{actor} passed the self-review of {subject} on to the manager', 'fields' => [
        'stage' => $reviewStage,
        'status' => $reviewStatus,
        'overall_rating' => ['label' => 'Overall rating', 'type' => 'number'],
        'self_submitted_at' => ['label' => 'Sent at', 'type' => 'datetime'],
    ]],
    // Records the reminder on the review; the controller sends nothing (it says so itself: no mail transport is wired to the module).
    'performance.review_reminder' => array_replace($review, ['tier' => 'activity']) + ['label' => 'Review reminder recorded', 'summary' => '{actor} recorded a reminder on the review of {subject}', 'fields' => [
        'last_reminder_at' => ['label' => 'Last reminder', 'type' => 'datetime'],
    ]],
    'performance.review_removed' => $review + ['label' => 'Employee removed from a review cycle', 'changes' => false, 'summary' => '{actor} removed {subject} from the review cycle'],
    // A bulk action (advance, remind, assign manager, set due date, complete) names no single record and its kind is in the request body.
    'performance.reviews_bulk' => $review + ['label' => 'Bulk action on reviews', 'changes' => false, 'summary' => '{actor} applied a bulk action to performance reviews'],

    // ---- goals: the controller writes its own event for create, edit and delete (EventRecorder), so no route is declared; this entry gives that event its place and its words ----
    'performance_goal.changed' => $goal + ['label' => 'Goal saved or removed', 'changes' => false, 'summary' => '{actor} saved or removed the goal {with:title|}'],

    // ---- appraisals ---------------------------------------------------------------------------------------------------------------------------------------------------
    'performance.appraisal_created' => $appraisal + ['label' => 'Appraisal created', 'summary' => '{actor} created the appraisal of {subject}', 'fields' => $appraisalFields],
    'performance.appraisal_updated' => $appraisal + ['label' => 'Appraisal changed', 'summary' => '{actor} changed the appraisal of {subject}', 'fields' => $appraisalFields],
    'performance.appraisal_decided' => $appraisal + ['label' => 'Appraisal submitted, approved or rejected', 'summary' => '{actor} moved the appraisal of {subject} to {new:status|a new status}', 'fields' => [
        'status' => $appraisalStatus,
        'approver_id' => $person('Decided by'),
        'approved_at' => ['label' => 'Decided at', 'type' => 'datetime'],
    ]],
    'performance.appraisal_deleted' => $appraisal + ['label' => 'Appraisal deleted', 'changes' => false, 'summary' => '{actor} deleted the appraisal of {subject}'],
    'performance.appraisals_bulk' => $appraisal + ['label' => 'Bulk decision on appraisals', 'changes' => false, 'summary' => '{actor} applied a bulk decision to appraisals'],

    // ---- compensation revisions (pay values are hidden) ---------------------------------------------------------------------------------------------------------------------
    'performance.compensation_created' => $compensation + ['label' => 'Compensation revision proposed', 'summary' => '{actor} proposed a compensation revision for {subject}', 'fields' => $compensationFields],
    'performance.compensation_updated' => $compensation + ['label' => 'Compensation revision changed', 'summary' => '{actor} changed the compensation revision of {subject}', 'fields' => $compensationFields],
    'performance.compensation_decided' => $compensation + ['label' => 'Compensation revision submitted, approved or rejected', 'summary' => '{actor} moved the compensation revision of {subject} to {new:status|a new status}', 'fields' => [
        'status' => ['label' => 'Status', 'type' => 'status', 'map' => $approval],
        'approver_id' => $person('Decided by'),
        'approved_at' => ['label' => 'Decided at', 'type' => 'datetime'],
    ]],
    'performance.compensation_deleted' => $compensation + ['label' => 'Compensation revision deleted', 'changes' => false, 'summary' => '{actor} deleted the compensation revision of {subject}'],
    'performance.compensation_bulk' => $compensation + ['label' => 'Bulk decision on compensation revisions', 'changes' => false, 'summary' => '{actor} applied a bulk decision to compensation revisions'],

    // ---- bonus awards (amounts are hidden) ----------------------------------------------------------------------------------------------------------------------------------
    'performance.bonus_created' => $bonus + ['label' => 'Bonus proposed', 'summary' => '{actor} proposed a bonus for {subject}', 'fields' => $bonusFields],
    'performance.bonus_updated' => $bonus + ['label' => 'Bonus changed', 'summary' => '{actor} changed the bonus of {subject}', 'fields' => $bonusFields],
    'performance.bonus_decided' => $bonus + ['label' => 'Bonus submitted, approved, rejected or paid', 'summary' => '{actor} moved the bonus of {subject} to {new:status|a new status}', 'fields' => [
        'status' => ['label' => 'Status', 'type' => 'status', 'map' => $approval],
        'approver_id' => $person('Decided by'),
        'approved_at' => ['label' => 'Decided at', 'type' => 'datetime'],
        'payout_date' => ['label' => 'Payout date', 'type' => 'date'],
    ]],
    'performance.bonus_deleted' => $bonus + ['label' => 'Bonus deleted', 'changes' => false, 'summary' => '{actor} deleted the bonus of {subject}'],
    'performance.bonus_bulk' => $bonus + ['label' => 'Bulk decision on bonuses', 'changes' => false, 'summary' => '{actor} applied a bulk decision to bonuses'],

    // ---- calibration sessions -----------------------------------------------------------------------------------------------------------------------------------------
    'performance.calibration_created' => $calibration + ['label' => 'Calibration session created', 'summary' => '{actor} created the calibration session {subject}', 'fields' => $calibrationFields],
    'performance.calibration_updated' => $calibration + ['label' => 'Calibration session changed', 'summary' => '{actor} changed the calibration session {subject}', 'fields' => $calibrationFields],
    // The ratings land on the REVIEWS (many rows), not on the session row: the event says that ratings were saved in this session, by whom and when.
    'performance.calibration_ratings_saved' => $calibration + ['label' => 'Calibrated ratings saved', 'changes' => false, 'summary' => '{actor} saved calibrated ratings in the calibration session {subject}'],
    'performance.calibration_locked' => $calibration + ['label' => 'Calibration session locked', 'summary' => '{actor} locked the calibration session {subject}', 'fields' => [
        'status' => $calibrationStatus,
        'locked_at' => ['label' => 'Locked at', 'type' => 'datetime'],
    ]],
    'performance.calibration_deleted' => $calibration + ['label' => 'Calibration session deleted', 'changes' => false, 'summary' => '{actor} deleted the calibration session {subject}'],

    // ---- notes and attachments on a review (the text of a note is never copied) ---------------------------------------------------------------------------------------------
    'performance.note_added' => $note + ['label' => 'Review note added', 'summary' => '{actor} added a note on the review of {subject}', 'fields' => $noteFields],
    'performance.note_updated' => $note + ['label' => 'Review note edited', 'summary' => '{actor} edited a note on the review of {subject}', 'fields' => $noteFields],
    'performance.note_deleted' => $note + ['label' => 'Review note deleted', 'changes' => false, 'summary' => '{actor} deleted a note on the review of {subject}'],
    'performance.attachment_added' => $attachment + ['label' => 'Review attachment added', 'summary' => '{actor} attached {subject} to a review', 'fields' => [
        'title' => ['label' => 'Title'],
        'file_name' => ['label' => 'File'],
        'document_type' => ['label' => 'Kind of document', 'type' => 'status', 'map' => [
            'goal_evidence' => 'Goal evidence', 'review_document' => 'Review document', 'appraisal_letter' => 'Appraisal letter', 'other' => 'Other',
        ]],
    ]],
    'performance.attachment_deleted' => $attachment + ['label' => 'Review attachment removed', 'changes' => false, 'summary' => '{actor} removed the review attachment {subject}'],

    // ---- saved views: a person's own filters, shared or not ----------------------------------------------------------------------------------------------------------------
    'performance.saved_view_created' => $savedView + ['label' => 'Saved view created', 'summary' => '{actor} saved the view {subject}', 'fields' => [
        'name' => ['label' => 'Name'],
        'tab' => ['label' => 'Tab'],
        'is_shared' => ['label' => 'Shared with the team', 'type' => 'bool'],
        'is_default' => ['label' => 'Default view', 'type' => 'bool'],
    ]],
    'performance.saved_view_updated' => $savedView + ['label' => 'Saved view changed', 'summary' => '{actor} changed the saved view {subject}', 'fields' => [
        'name' => ['label' => 'Name'],
        'is_shared' => ['label' => 'Shared with the team', 'type' => 'bool'],
        'is_default' => ['label' => 'Default view', 'type' => 'bool'],
    ]],
    'performance.saved_view_deleted' => $savedView + ['label' => 'Saved view deleted', 'changes' => false, 'summary' => '{actor} deleted the saved view {subject}'],
];
