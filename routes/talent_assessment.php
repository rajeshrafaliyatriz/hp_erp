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

        // ---- BEGIN Talent interviewer programme, wave 4, slice S7A: the ranking and the comparison (26 Dec 2026) ----
        //   GET  api/talent/assessment/ranking?job_id=<posting>   profile:admin,hr,recruiter   the candidates of ONE posting ranked by the composite of their tests
        //   GET  api/talent/assessment/compare?ids=1,2,3          profile:admin,hr,recruiter   two to five candidates of ONE posting side by side
        // Both only READ (nothing to audit, no menu right to judge); an interviewer is never given either (the interviewer's pack carries no composite and no rank).
        Route::get('talent/assessment/ranking', [\App\Http\Controllers\Api\Talent\CandidateRankingController::class, 'ranking'])
            ->middleware('profile:admin,hr,recruiter');
        Route::get('talent/assessment/compare', [\App\Http\Controllers\Api\Talent\CandidateRankingController::class, 'compare'])
            ->middleware('profile:admin,hr,recruiter');
        // ---- END Talent interviewer programme, wave 4, slice S7A ----

        // ---- BEGIN Talent interviewer programme, wave 4, slice S8B: HR's signed link to a resume (26 Dec 2026) ----
        //   GET  api/talent/applications/{id}/resume-link   profile:admin,hr,recruiter   `{url, expires_at, file_name}`: an address that works for 5 minutes, made on the server (audited)
        // It READS, so no menu right is judged here (config/menu_rights_enforcement.php lists writes); the gate is the role, the organisation is the token's.
        Route::get('talent/applications/{id}/resume-link', [\App\Http\Controllers\Api\Talent\ApplicationResumeLinkController::class, 'show'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');
        // ---- END Talent interviewer programme, wave 4, slice S8B ----

        // ---- BEGIN Talent interviewer programme, wave 4, slice S7B-BE: the timer, the integrity hints and "give more time" (26 Dec 2026) ----
        //   POST api/candidate-assessment/{token}/start            public   the Start button: opens the attempt and writes the deadline ONCE (the real start plus the limit)
        //   POST api/candidate-assessment/{token}/signal           public   the page lost focus / something was pasted: a hint for HR, never a verdict
        //   POST api/talent/assessment/sittings/{id}/extend        profile:admin,hr,recruiter   give a candidate more time (audited, typed); the menu-rights rule of `sittings/*` judges it as an Edit
        // The two candidate routes are public like the three in routes/api.php beside them: the 64-character link IS the authorisation, so there is NO `api.token`; each has its OWN named throttle (the third
        // parameter), so no two of the five share a bucket (the page load, the autosave and the submit used to, and a candidate was refused at Submit).
        Route::post('candidate-assessment/{token}/start', [\App\Http\Controllers\talent\CandidateAssessmentResponseController::class, 'start'])
            ->where('token', '[A-Za-z0-9]{64}')
            ->middleware('throttle:20,1,candidate-assessment-start');
        Route::post('candidate-assessment/{token}/signal', [\App\Http\Controllers\talent\CandidateAssessmentResponseController::class, 'signal'])
            ->where('token', '[A-Za-z0-9]{64}')
            ->middleware('throttle:60,1,candidate-assessment-signal');
        Route::post('talent/assessment/sittings/{id}/extend', [TalentAssessmentPlanController::class, 'extend'])
            ->whereNumber('id')
            ->middleware('profile:admin,hr,recruiter');
        // ---- END Talent interviewer programme, wave 4, slice S7B-BE ----
    });
