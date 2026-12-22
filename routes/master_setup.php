<?php

use App\Http\Controllers\Api\Leave\LeaveEncashmentApiController;
use App\Http\Controllers\Api\MasterSetup\MasterSetupController;
use App\Http\Controllers\Api\Offboarding\NoticeDefaultController;
use App\Http\Controllers\Api\TaskManagement\SlaDefaultController;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use App\Http\Middleware\AiRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Master Setup API (Platform Services > Master Setup)
|--------------------------------------------------------------------------
|
| docs/platform-services/master-setup/PLAN-APPROVED-2026-12-21.md, Part 4. The same stack as routes/fields.php and routes/communication.php, for the same reasons: the token decides who is
| calling and the rights matrix decides what they may do. Registered by `MasterSetupServiceProvider`, so the shared route files (`routes/platform.php`, `bootstrap/app.php`) are not touched.
|
| ONE API for the central page and for every module slice: `?module=` only filters the list. The gate below is only the DOOR: with no `?module=` it admits a holder of the verb on ANY module
| row, so every controller asks `MasterSetupRights` again for the area the request is about. The organisation is read from the token's owner, never from a header or an input.
*/

// THE ONLY PLACE THE GATE IS WRITTEN: the hidden Master setup row, or the Platform Services row of a module (`?module=`; blank means any of the seven).
$gate = static fn (string $verb): string => 'platformright:' . (string) config('master_setup.rights.module_template', '/platform-services/workflow?module={module}')
    . '|' . (string) config('master_setup.rights.link', '/platform-services/master-setup') . ',' . $verb;

Route::prefix('api/platform/master-setup')
    ->middleware(['api', AiAuth::class, AiRateLimit::class . ':platform', AiContextHydrator::class])
    ->group(function () use ($gate) {

        Route::middleware($gate('view'))->group(function () {
            Route::get('/areas', [MasterSetupController::class, 'areas']);
            Route::get('/areas/{key}', [MasterSetupController::class, 'show'])->where('key', '[a-z0-9._-]+');
            Route::get('/areas/{key}/history', [MasterSetupController::class, 'history'])->where('key', '[a-z0-9._-]+');
            Route::get('/areas/{key}/impact', [MasterSetupController::class, 'impact'])->where('key', '[a-z0-9._-]+');
            Route::get('/areas/{key}/resolve', [MasterSetupController::class, 'resolve'])->where('key', '[a-z0-9._-]+');
            Route::post('/areas/{key}/preview', [MasterSetupController::class, 'preview'])->where('key', '[a-z0-9._-]+');
            Route::get('/areas/{key}/live-preview', [MasterSetupController::class, 'livePreview'])->where('key', '[a-z0-9._-]+');
            Route::get('/people', [MasterSetupController::class, 'people']);
        });

        Route::middleware($gate('edit'))->group(function () {
            Route::post('/areas/{key}/versions', [MasterSetupController::class, 'save'])->where('key', '[a-z0-9._-]+');
            Route::post('/areas/{key}/turn-on', [MasterSetupController::class, 'turnOn'])->where('key', '[a-z0-9._-]+');
            Route::post('/areas/{key}/turn-off', [MasterSetupController::class, 'turnOff'])->where('key', '[a-z0-9._-]+');
        });
    });

/*
|--------------------------------------------------------------------------
| Cashing in leave days (Track 5B, 22 Dec 2026): /api/leave/encashments
|--------------------------------------------------------------------------
|
| The same model as `/api/leave/requests` (routes/api.php, `Route::prefix('leave')`): the `api` group only, and the controller itself resolves the caller from the token, reads the
| organisation from the token's owner and asks the leave roles' `approve_leave` right and scope. It lives here, in Master Setup's own route file, so no shared route file is touched.
| The controller's existence is what turns the three encashment settings of the Leave policy on (`LeaveEncashment::wired()`).
*/
Route::prefix('api/leave/encashments')
    ->middleware('api')
    ->group(function () {
        Route::get('/options', [LeaveEncashmentApiController::class, 'options']);
        Route::get('/', [LeaveEncashmentApiController::class, 'index']);
        Route::post('/', [LeaveEncashmentApiController::class, 'store']);
        Route::post('/{id}/decision', [LeaveEncashmentApiController::class, 'decision'])->whereNumber('id');
        Route::post('/{id}/cancel', [LeaveEncashmentApiController::class, 'cancel'])->whereNumber('id');
    });

/*
|--------------------------------------------------------------------------
| The notice period of one person (Track 6B, 22 Dec 2026): GET /api/offboarding/notice-default
|--------------------------------------------------------------------------
|
| What Master Setup > Probation and notice says about one person who gives notice on one day: the days, the last working day and the level it came from. It is an Offboarding READ, so it
| carries the gate of the other offboarding reads in routes/api.php (`subject:hr_elevated`); it is declared HERE, with the area it belongs to, so the shared route file is not touched.
| The controller resolves the caller and the organisation from the token and answers "not found" for a person of another organisation. Its existence is what turns the area's
| notice setting on (`NoticeDefaultController::show` is the reader the registry names).
*/
Route::prefix('api/offboarding')
    ->middleware(['api', 'subject:hr_elevated'])
    ->group(function () {
        Route::get('/notice-default', [NoticeDefaultController::class, 'show'])->name('offboarding.notice-default');
    });

/*
|--------------------------------------------------------------------------
| The due time of one priority for one person (Track 7B, 22 Dec 2026): GET /api/task-management/sla-default
|--------------------------------------------------------------------------
|
| What Master Setup > Task priorities and deadlines says about ONE priority for ONE person at one moment: the working hours it is given, the due date and time a task made then would get,
| and the level of the organisation it came from. The Create Task modal asks it when a priority is picked, so the date it shows before the task is made is the one the task gets (the same
| `TaskSla` call fills a new task in). It is a Task Management READ, so it carries the middleware of the other reads under `/task-management` in routes/api.php (`task.sanitize`, no
| role gate: `GET /task-management/priorities` is the same); it is declared HERE, with the area it belongs to, because routes/api.php is a shared file. The controller resolves the caller and
| the organisation from the token and answers "not found" for a person of another organisation. Its existence is one of the readers the area names.
*/
Route::prefix('api/task-management')
    ->middleware(['api', 'task.sanitize'])
    ->group(function () {
        Route::get('/sla-default', [SlaDefaultController::class, 'show'])->name('task-management.sla-default');
    });
