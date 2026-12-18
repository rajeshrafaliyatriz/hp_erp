<?php

use App\Http\Controllers\Api\Fields\FieldCatalogueController;
use App\Http\Controllers\Api\Fields\FieldDefinitionController;
use App\Http\Controllers\Api\Fields\FieldValueController;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use App\Http\Middleware\AiRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Field settings API (Platform Services > Field settings)
|--------------------------------------------------------------------------
|
| Docs/platform-services/field-settings/CONTRACT.md sections 5 and 9. The same stack as routes/platform.php and routes/communication.php, for the same reasons: the token decides who is
| calling and the rights matrix decides what they may do. Registered by `FieldsServiceProvider`, so that the shared route files (`routes/platform.php`, `bootstrap/app.php`) are not touched.
|
| TWO KINDS OF ROUTE.
|
|  - DEFINITIONS (the editor): one right per verb, on the hidden Field settings row (`config('fields.rights.link')`, granted to administrators) OR on the Platform Services row of a module
|    (`?module=` picks it; blank means any of the seven), exactly as `/api/platform/communication` is gated. That gate is only the DOOR: with no `?module=` it admits a holder of the
|    verb on ANY module row, so every controller asks `FieldRights` again for the record the field is on (finding FS-022).
|
|  - ANSWERS (a form, a list): NO Platform Services right at all. Whoever may edit an employee fills in that employee's fields, and an HR person does not hold a right to Field settings.
|    Who may see or change which record, and which field, is decided inside `ValueStore`.
|
| EVERY ROUTE reads the organisation from the token's owner, never from a header or an input (rule R5): see `ActorFactory`.
*/

// THE ONLY PLACE THE GATE IS WRITTEN. `FieldRights` asks the same two rows of the same matrix.
$gate = static fn (string $verb): string => 'platformright:' . (string) config('fields.rights.module_template', '/platform-services/workflow?module={module}')
    . '|' . (string) config('fields.rights.link', '/platform-services/fields-configuration') . ',' . $verb;

Route::prefix('api/platform/field-settings')
    ->middleware(['api', AiAuth::class, AiRateLimit::class . ':platform', AiContextHydrator::class])
    ->group(function () use ($gate) {

        // ── definitions: view ────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('view'))->group(function () {
            Route::get('/catalogue', [FieldCatalogueController::class, 'catalogue']);
            Route::get('/forms/{entity}', [FieldCatalogueController::class, 'form']);
            Route::get('/fields/{id}/impact', [FieldDefinitionController::class, 'impact'])->whereNumber('id');
        });

        // ── definitions: add ─────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('add'))->group(function () {
            Route::post('/fields', [FieldDefinitionController::class, 'store']);
        });

        // ── definitions: edit (change, hide, show, order, offer, switch on or off) ───────────────────────────────────────────────────
        Route::middleware($gate('edit'))->group(function () {
            Route::put('/fields/{id}', [FieldDefinitionController::class, 'update'])->whereNumber('id');
            Route::post('/fields/{id}/hide', [FieldDefinitionController::class, 'hide'])->whereNumber('id');
            Route::post('/fields/{id}/show', [FieldDefinitionController::class, 'show'])->whereNumber('id');
            Route::post('/fields/{id}/move', [FieldDefinitionController::class, 'move'])->whereNumber('id');
            Route::post('/fields/{id}/offer', [FieldDefinitionController::class, 'offer'])->whereNumber('id');
            Route::post('/fields/{id}/withdraw', [FieldDefinitionController::class, 'withdraw'])->whereNumber('id');
            Route::post('/fields/{id}/org-state', [FieldDefinitionController::class, 'orgState'])->whereNumber('id');
        });

        // ── answers: the record's own rule decides, never a Platform Services right ───────────────────────────────────────────────
        Route::get('/resolve/{entity}/{surface}', [FieldValueController::class, 'resolve']);
        Route::get('/values/{entity}', [FieldValueController::class, 'batch']);
        Route::get('/values/{entity}/{id}', [FieldValueController::class, 'record'])->whereNumber('id');
        Route::post('/values/{entity}/{id}', [FieldValueController::class, 'save'])->whereNumber('id');
    });
