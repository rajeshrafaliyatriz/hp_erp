<?php

use App\Http\Controllers\Platform\CommunicationAccountController;
use App\Http\Controllers\Platform\CommunicationMessageController;
use App\Http\Controllers\Platform\CommunicationOverviewController;
use App\Http\Controllers\Platform\CommunicationPreferenceController;
use App\Http\Controllers\Platform\CommunicationSendController;
use App\Http\Controllers\Platform\CommunicationTemplateController;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use App\Http\Middleware\AiRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Communication API (Platform Services > Communication)
|--------------------------------------------------------------------------
|
| Docs/platform-services/communication/CONTRACT.md sections 9, 9a and 9b. The same stack as routes/platform.php, for the same reasons (read the long comment there): the token
| decides who is calling, the rights matrix decides what they may do, and every controller reads the organisation from the scope the middleware built and never from input.
|
| Registered bare in bootstrap/app.php (one `Route::group([], base_path('routes/communication.php'))` line, like routes/platform.php): these routes are reached by the
| token-authenticated frontend and a session guard would 401 them.
|
| ONE RIGHT PER VERB, on the Platform Services row of the module (`?module=` picks it; blank means any of the seven) OR on the row of Communication itself
| (`/platform-services/communication`, a hidden leaf granted to Administrators, decision D15; the same shape as `/platform-services/my-workflows` for the Workflows API): view
| reads, add creates and sends, edit changes, tests and retries, delete removes. The module rows seed add, edit and delete as 0 and the matrix has no administrator bypass, which
| is why the second row exists. What a person may do to WHICH record is then decided again inside the services (the organisation from the token, the module of the record), and a
| record of another organisation is always "not found", never "not allowed".
*/

// THE ONLY PLACE THE GATE IS WRITTEN. `Rights` (the `can {}` of every row) reads it back from the route being served, so changing it here changes both.
$gate = static fn (string $verb): string => 'platformright:/platform-services/workflow?module={module}|/platform-services/communication,' . $verb;

Route::prefix('api/platform/communication')
    ->middleware(['api', AiAuth::class, AiRateLimit::class . ':platform', AiContextHydrator::class])
    ->group(function () use ($gate) {

        // ── view: every read ─────────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('view'))->group(function () {
            Route::get('/overview', [CommunicationOverviewController::class, 'overview']);
            Route::get('/rules', [CommunicationOverviewController::class, 'rules']);
            Route::get('/accounts', [CommunicationAccountController::class, 'index']);
            Route::get('/message-types', [CommunicationTemplateController::class, 'types']);
            Route::get('/templates/{type}', [CommunicationTemplateController::class, 'show']);
            Route::get('/messages', [CommunicationMessageController::class, 'index']);
            Route::get('/messages/{id}', [CommunicationMessageController::class, 'show'])->whereNumber('id');
        });

        // ── add: make something new, or send ─────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('add'))->group(function () {
            Route::post('/accounts', [CommunicationAccountController::class, 'store']);
            Route::post('/explain', [CommunicationSendController::class, 'explain']);
            Route::post('/send', [CommunicationSendController::class, 'send']);
        });

        // ── edit: change, test, retry, and the rules ─────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('edit'))->group(function () {
            Route::put('/rules', [CommunicationOverviewController::class, 'saveRules']);
            Route::put('/accounts/{key}', [CommunicationAccountController::class, 'update']);
            Route::post('/accounts/{key}/test', [CommunicationAccountController::class, 'test']);
            Route::put('/templates/{type}/{channel}', [CommunicationTemplateController::class, 'save']);
            Route::post('/templates/{type}/{channel}/preview', [CommunicationTemplateController::class, 'preview']);
            Route::post('/templates/{type}/{channel}/test', [CommunicationTemplateController::class, 'test']);
            Route::post('/messages/{id}/retry', [CommunicationMessageController::class, 'retry'])->whereNumber('id');
        });

        // ── delete: remove ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('delete'))->group(function () {
            Route::delete('/accounts/{key}', [CommunicationAccountController::class, 'destroy']);
            Route::delete('/templates/{type}/{channel}', [CommunicationTemplateController::class, 'reset']);
        });
    });

/*
| SELF-SERVICE: what the SIGNED-IN PERSON chooses to receive, by kind of message and by way of sending. Not under /api/platform and not rights-gated, exactly like the other
| /api/account/* routes in routes/api.php: `api.token` only, because the subject is always the token's owner and there is no id a caller could change to reach somebody else.
| The controller answers the existing account envelope ({status, message, data}), not the platform one.
*/
Route::prefix('api/account')
    ->middleware(['api', 'api.token'])
    ->group(function () {
        Route::get('/communication', [CommunicationPreferenceController::class, 'show']);
        Route::put('/communication', [CommunicationPreferenceController::class, 'update']);
    });
