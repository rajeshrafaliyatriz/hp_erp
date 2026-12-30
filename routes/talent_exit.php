<?php

use App\Http\Controllers\Api\Offboarding\ExitAccessController;
use App\Http\Controllers\Api\Offboarding\FinalDuesController;
use Illuminate\Support\Facades\Route;

/*
 * THE TWO DOORS OF AN EXIT (S2 / E, 30 Dec 2026). Contract: Docs/week-2026-12-28/evidence-s2/e-contract.md.
 *
 * Loaded by App\Providers\TalentHiringRoutesServiceProvider, so routes/api.php needs no edit. This file is outside the `api` routing file, so it declares its own prefix and the `api`
 * middleware group. The two gates are the ones the rest of the exit case uses (routes/api.php, `offboarding`): reads at `subject:hr_elevated` (HR, an executive, an auditor), writes at the narrower
 * `subject:record_owners`. Every route names its own gate; the group adds nothing else.
 *
 *   GET   api/offboarding/cases/{id}/access                    hr_elevated      the card: both doors and what each button may do
 *   GET   api/offboarding/cases/{id}/handover                  hr_elevated      what is still with the person (tasks, reports, interviews, approvals)
 *   POST  api/offboarding/cases/{id}/access/close-work         record_owners    Door 1
 *   POST  api/offboarding/cases/{id}/access/switch-off-login   record_owners    Door 2
 *   POST  api/offboarding/cases/{id}/access/restore            record_owners    put both back, for an exit that was withdrawn
 *   GET   api/offboarding/cases/{id}/final-dues                record_owners    the draft final dues (S2 / D): read-only, HR's only
 */
Route::prefix('api')
    ->middleware('api')
    ->group(function () {
        Route::prefix('offboarding')->middleware('subject:hr_elevated')->group(function () {
            Route::get('/cases/{id}/access', [ExitAccessController::class, 'show'])->whereNumber('id');
            Route::get('/cases/{id}/handover', [ExitAccessController::class, 'handover'])->whereNumber('id');

            Route::middleware('subject:record_owners')->group(function () {
                // The draft final dues (S2 / D): read-only, and HR's only (a person's money), so it sits in the narrower tier although it is a GET.
                Route::get('/cases/{id}/final-dues', [FinalDuesController::class, 'show'])->whereNumber('id');
                Route::post('/cases/{id}/access/close-work', [ExitAccessController::class, 'closeWork'])->whereNumber('id');
                Route::post('/cases/{id}/access/switch-off-login', [ExitAccessController::class, 'switchOffLogin'])->whereNumber('id');
                Route::post('/cases/{id}/access/restore', [ExitAccessController::class, 'restore'])->whereNumber('id');
            });
        });
    });
