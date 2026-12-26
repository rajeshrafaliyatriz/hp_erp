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
        // slice S2 adds its routes here
    });
