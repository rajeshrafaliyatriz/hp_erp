<?php

use App\Http\Controllers\Api\Talent\CandidateReportController;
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
    });
