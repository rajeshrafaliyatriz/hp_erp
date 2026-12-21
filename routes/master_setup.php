<?php

use App\Http\Controllers\Api\MasterSetup\MasterSetupController;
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
