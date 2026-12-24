<?php

use App\Http\Controllers\Api\EmployeeRecord\CertificatesController;
use App\Http\Controllers\Api\EmployeeRecord\EmergencyContactController;
use App\Http\Controllers\Api\EmployeeRecord\HistoryController;
use App\Http\Controllers\Api\EmployeeRecord\OptionsController;
use App\Http\Controllers\Api\EmployeeRecord\ReportingController;
use App\Http\Controllers\Api\EmployeeRecord\ResponsibilityController;
use Illuminate\Support\Facades\Route;

/*
 * The Employee record (23 Dec 2026; docs/organization-management/CONTRACT.md, section 4): the routes behind the Employee Details drawer. Loaded by App\Providers\EmployeeRecordServiceProvider,
 * so routes/api.php needs no edit; declares its own prefix and middleware, like routes/geo.php.
 *
 * Every route needs a token (`api.token`). Who may see or change which person is decided in the controllers by App\Domain\EmployeeRecord\Access, from the token, never from the request.
 * The routes that change a person's record add the `profile:admin,hr` middleware, except the emergency contacts: a person may keep their own, so the controller allows the person
 * themselves as well as admin and HR.
 *
 *   GET    api/employee-record/options                                       the fixed lists (relationships, calling codes, reporting methods, limits)
 *   GET    api/employee-record/{id}/emergency-contacts                       the contacts of a person
 *   POST   api/employee-record/{id}/emergency-contacts                       add one (admin, HR or the person)
 *   PUT    api/employee-record/{id}/emergency-contacts/{contactId}           change one
 *   DELETE api/employee-record/{id}/emergency-contacts/{contactId}           remove one
 *   GET    api/employee-record/{id}/responsibility                           the level, the seven levels and the responsibilities of a person
 *   PUT    api/employee-record/{id}/level                                    set or clear the level (admin, HR)
 *   POST   api/employee-record/{id}/responsibilities                         add one (admin, HR)
 *   PUT    api/employee-record/{id}/responsibilities/{rid}                   change one (admin, HR)
 *   DELETE api/employee-record/{id}/responsibilities/{rid}                   remove one (admin, HR)
 *   GET    api/employee-record/{id}/reporting                                the manager, the method, the managers above, the people who report to the person
 *   GET    api/employee-record/{id}/certificates                             the certificates of a person: Learning, credentials and Library files, as one list
 *   GET    api/employee-record/{id}/history                                  what changed on the record, newest first, 30 a page (`?cursor=`, `?group=`)
 */
Route::prefix('api/employee-record')
    ->middleware(['api', 'api.token'])
    ->group(function () {
        Route::get('/options', [OptionsController::class, 'show']);

        Route::get('/{id}/emergency-contacts', [EmergencyContactController::class, 'index']);
        Route::post('/{id}/emergency-contacts', [EmergencyContactController::class, 'store']);
        Route::put('/{id}/emergency-contacts/{contactId}', [EmergencyContactController::class, 'update']);
        Route::delete('/{id}/emergency-contacts/{contactId}', [EmergencyContactController::class, 'destroy']);

        Route::get('/{id}/responsibility', [ResponsibilityController::class, 'show']);

        Route::get('/{id}/reporting', [ReportingController::class, 'show']);

        Route::get('/{id}/certificates', [CertificatesController::class, 'show']);

        Route::get('/{id}/history', [HistoryController::class, 'show']);

        Route::middleware('profile:admin,hr')->group(function () {
            Route::put('/{id}/level', [ResponsibilityController::class, 'setLevel']);
            Route::post('/{id}/responsibilities', [ResponsibilityController::class, 'store']);
            Route::put('/{id}/responsibilities/{rid}', [ResponsibilityController::class, 'update']);
            Route::delete('/{id}/responsibilities/{rid}', [ResponsibilityController::class, 'destroy']);
        });
    });
