<?php

use Illuminate\Support\Facades\Route;

/*
 * Talent hiring: the interviewer portal (26 Dec 2026).
 * Plan: docs/talent-management/_evidence/2026-12-26-interviewer/PLAN-approved-2026-12-26.md (Appendix B has the route table).
 *
 * Loaded by App\Providers\TalentHiringRoutesServiceProvider, so routes/api.php needs no edit. This file is outside the `api` routing file, so it declares its own prefix and the `api`
 * middleware group, like routes/employee_record.php. EVERY route names its own gate: the group adds nothing else.
 *
 * Owned by slice S2 ("My interviews", employees, `api.token` only) and S4 (scorecard, the HR debrief), later S5 (the outside-guest door, public, POST only) and S6 (notices).
 *   GET   api/me/talent/interviews                          api.token                                     S2
 *   GET   api/me/talent/interviews/{id}                     api.token                                     S2
 *   GET   api/me/talent/interviews/{id}/resume-link         api.token + ThrottleByTokenOwner              S2
 *   PUT   api/me/talent/interviews/{id}/scorecard           api.token + ThrottleByTokenOwner (120 / 1)    S4
 *   POST  api/me/talent/interviews/{id}/scorecard/submit    api.token + ThrottleByTokenOwner (10 / 10)    S4
 *   POST  api/me/talent/interviews/{id}/attendance          api.token + ThrottleByTokenOwner (10 / 10)    S4
 *   GET   api/interview-schedules/{id}/brief                profile:admin,hr,recruiter                    S4
 *   POST  api/interview-schedules/{id}/participants/{pid}/{send-back|waive|resolve}   profile:admin,hr,recruiter   S4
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

            // The person's own scorecard (slice S4, wave 2). "I am on this panel" is still the whole right, decided per interview inside InterviewBrief, and the not-yours answer is the same 404.
            // The limits are per PERSON (the owner of the token), never per office address: a draft autosaves often (120 a minute), a submit or an attendance answer is rare (10 in 10 minutes;
            // the two share one bucket on purpose, so neither can be used to wear out the other's allowance).
            Route::put('/{id}/scorecard', [\App\Http\Controllers\Api\Me\MyTalentInterviewsController::class, 'saveScorecard'])->whereNumber('id')
                ->middleware(\App\Http\Middleware\ThrottleByTokenOwner::class . ':interview-scorecard,120,1');
            Route::post('/{id}/scorecard/submit', [\App\Http\Controllers\Api\Me\MyTalentInterviewsController::class, 'submitScorecard'])->whereNumber('id')
                ->middleware(\App\Http\Middleware\ThrottleByTokenOwner::class . ':interview-submit,10,10');
            Route::post('/{id}/attendance', [\App\Http\Controllers\Api\Me\MyTalentInterviewsController::class, 'attendance'])->whereNumber('id')
                ->middleware(\App\Http\Middleware\ThrottleByTokenOwner::class . ':interview-submit,10,10');
        });

        // The HR side of the same interviews (slice S4): the debrief, and what HR may do about one person's scorecard. The same gate as every other interview route of the Interviews tab
        // (routes/api.php: `profile:admin,hr,recruiter`). Three separate routes, not one with an {action}, so each carries its own audit declaration and its own typed line.
        Route::middleware('profile:admin,hr,recruiter')->prefix('interview-schedules')->group(function () {
            Route::get('/{id}/brief', [\App\Http\Controllers\talent\InterviewDebriefController::class, 'brief'])->whereNumber('id');
            Route::post('/{id}/participants/{pid}/send-back', [\App\Http\Controllers\talent\InterviewDebriefController::class, 'sendBack'])->whereNumber('id')->whereNumber('pid');
            Route::post('/{id}/participants/{pid}/waive', [\App\Http\Controllers\talent\InterviewDebriefController::class, 'waive'])->whereNumber('id')->whereNumber('pid');
            Route::post('/{id}/participants/{pid}/resolve', [\App\Http\Controllers\talent\InterviewDebriefController::class, 'resolve'])->whereNumber('id')->whereNumber('pid');
        });
    });

