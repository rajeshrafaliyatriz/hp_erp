<?php

use App\Http\Controllers\Api\Organization\SisterCompanyController;
use Illuminate\Support\Facades\Route;

/*
 * The sister companies of the Organisation Profile, one at a time by id (23 Dec 2026; docs/organization-management/CONTRACT.md section 6). Loaded by
 * App\Providers\OrgProfileServiceProvider, so routes/api.php needs no edit. Declares its own prefix and middleware, like routes/geo.php: a token, and an administrator or HR.
 *
 *   POST   /api/organization/sister-companies        add       -> 201 {status, message, data: {item}}
 *   POST   /api/organization/sister-companies/{id}   change    -> 200 {status, message, data: {item}}   (multipart; every key optional; remove_logo=1 clears the logo)
 *   DELETE /api/organization/sister-companies/{id}   remove    -> 200 {status, message}                  (409 with the names of what still uses it)
 *
 * The id is read by the controller, not constrained here: a value that is not a whole number is answered like any id that does not exist (404 in the usual envelope).
 */
Route::prefix('api/organization')
    ->middleware(['api', 'api.token', 'profile:admin,hr'])
    ->group(function () {
        Route::post('/sister-companies', [SisterCompanyController::class, 'store']);
        Route::post('/sister-companies/{id}', [SisterCompanyController::class, 'update']);
        Route::delete('/sister-companies/{id}', [SisterCompanyController::class, 'destroy']);
    });
