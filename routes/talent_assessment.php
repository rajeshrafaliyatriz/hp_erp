<?php

use App\Http\Controllers\Api\Talent\CandidateReportController;
use App\Http\Controllers\Api\Talent\TalentAssessmentPlanController;
use Illuminate\Support\Facades\Route;

/*
 * Talent hiring: the candidate report, the shortlist decision and the round-wise tests (26 Dec 2026).
 * Plan: docs/talent-management/_evidence/2026-12-26-interviewer/PLAN-approved-2026-12-26.md (Appendix B has the route table).
 *
 * Loaded by App\Providers\TalentHiringRoutesServiceProvider, so routes/api.php needs no edit. This file is outside the `api` routing file, so it declares its own prefix and the `api`
 * middleware group, like routes/employee_record.php. EVERY route names its own gate (`api.token`, `profile:admin,hr,recruiter`, ...): the group adds nothing else.
 *
 * Owned by slice S1 (candidate pack, shortlist verdict, HR report) and later S3 (papers, sittings) and S7 (ranking). Routes here:
 *   GET   api/talent/applications/{id}/report               profile:admin,hr,recruiter   the whole picture of a candidate (CandidatePack, HR audience)
 *   POST  api/talent/applications/{id}/shortlist            profile:admin,hr,recruiter   decide (advance / hold / decline) or clear (null), with a reason
 *   GET   api/talent/assessment/blueprints/{id}/paper       profile:admin,hr,recruiter   the paper of a test (slice S3)
 *   POST  api/talent/assessment/blueprints/{id}/paper       profile:admin,hr,recruiter   save the paper HR wrote as a draft, or generate a competency test's paper
 *   POST  api/talent/assessment/blueprints/{id}/paper/publish  profile:admin,hr,recruiter   publish it: the one paper every candidate of the test sits
 *   POST  api/talent/assessment/blueprints/{id}/copy-plan   profile:admin,hr,recruiter   copy a role's plan and its papers to another role
 *   POST  api/talent/assessment/blueprints/{id}/pause       profile:admin,hr,recruiter   pause a test, or resume it
 *   POST  api/talent/assessment/blueprints/reorder          profile:admin,hr,recruiter   put a role's tests in a new order (locked once candidates were sent any)
 *   POST  api/talent/assessment/sittings/{id}/re-evaluate   profile:admin,hr,recruiter   decide a finished sitting again with the rule frozen on it
 *   (the blueprints, the invitation, the results list and the candidate's own page stay in routes/api.php: the tests are the same routes with more in them)
 *
 * `profile:` resolves the caller from the token itself (a missing or bad token is 401, a role that is not admin, HR or recruiter is 403), exactly as the neighbouring recruiter routes of
 * routes/api.php do, which add no `api.token` of their own. The organisation is the token owner's: the controllers never read it from the request.
 */
Route::prefix('api')
    ->middleware('api')
    ->group(function () {
        // slice S1: the candidate report and the shortlist decision
        Route::get('talent/applications/{id}/report', [CandidateReportController::class, 'report'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');
        Route::post('talent/applications/{id}/shortlist', [CandidateReportController::class, 'shortlist'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');

        // slice S3: the plan of tests of a role and their papers. They sit under `blueprints/` so the menu-rights rule that covers the blueprints covers them (config/menu_rights_enforcement.php).
        Route::get('talent/assessment/blueprints/{id}/paper', [TalentAssessmentPlanController::class, 'paper'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');
        Route::post('talent/assessment/blueprints/{id}/paper', [TalentAssessmentPlanController::class, 'savePaper'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');
        Route::post('talent/assessment/blueprints/{id}/paper/publish', [TalentAssessmentPlanController::class, 'publishPaper'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');
        Route::post('talent/assessment/blueprints/{id}/copy-plan', [TalentAssessmentPlanController::class, 'copyPlan'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');
        Route::post('talent/assessment/blueprints/{id}/pause', [TalentAssessmentPlanController::class, 'pause'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');
        Route::post('talent/assessment/blueprints/reorder', [TalentAssessmentPlanController::class, 'reorder'])
            ->middleware('profile:admin,hr,recruiter');
        Route::post('talent/assessment/sittings/{id}/re-evaluate', [TalentAssessmentPlanController::class, 'reevaluate'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');
    });
