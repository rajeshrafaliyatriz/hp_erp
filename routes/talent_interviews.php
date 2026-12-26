<?php

use Illuminate\Support\Facades\Route;

/*
 * Talent hiring: the interviewer portal (26 Dec 2026).
 * Plan: docs/talent-management/_evidence/2026-12-26-interviewer/PLAN-approved-2026-12-26.md (Appendix B has the route table).
 *
 * Loaded by App\Providers\TalentHiringRoutesServiceProvider, so routes/api.php needs no edit. This file is outside the `api` routing file, so it declares its own prefix and the `api`
 * middleware group, like routes/employee_record.php. EVERY route names its own gate: the group adds nothing else.
 *
 * Owned by slice S2 ("My interviews", employees, `api.token` only) and later S4 (scorecard), S5 (the outside-guest door, public, POST only) and S6 (notices).
 * Routes planned here for S2:
 *   GET   api/me/talent/interviews                          api.token
 *   GET   api/me/talent/interviews/{id}                     api.token
 *   GET   api/me/talent/interviews/{id}/resume-link         api.token + ThrottleByTokenOwner
 */
Route::prefix('api')
    ->middleware('api')
    ->group(function () {
        // "My interviews" (slice S2, wave 1): an employee's OWN interviews, read-only. api.token and nothing else on purpose, like the other `me/talent` routes in routes/api.php: no role gate,
        // because "I am on this panel" is the right and it is decided per interview inside InterviewBrief (an interview that is not the caller's, or does not exist, is the same 404).
        // The resume link is a GET on purpose: it changes nothing, so it needs no audit declaration, and the signed address it answers is never logged. It is limited to 20 requests in
        // 10 minutes per person, keyed on the owner of the token and never on the office address (ThrottleByTokenOwner).
        Route::middleware('api.token')->prefix('me/talent/interviews')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\Me\MyTalentInterviewsController::class, 'index']);
            Route::get('/{id}', [\App\Http\Controllers\Api\Me\MyTalentInterviewsController::class, 'show'])->whereNumber('id');
            Route::get('/{id}/resume-link', [\App\Http\Controllers\Api\Me\MyTalentInterviewsController::class, 'resumeLink'])->whereNumber('id')
                ->middleware(\App\Http\Middleware\ThrottleByTokenOwner::class . ':interview-resume,20,10');
        });
    });
