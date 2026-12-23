<?php

use App\Http\Controllers\Platform\HelpGuideController;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use App\Http\Middleware\AiRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Help Guide / Support API (Platform Services > Help Guide)
|--------------------------------------------------------------------------
|
| Docs/platform-services/help-guide/02-CONTRACT.md section 4. The same stack as routes/platform.php and routes/communication.php, for the same reasons (read the long comment in
| routes/platform.php): the token decides who is calling, the rights matrix decides what they may do, and the controller reads the organisation and the person from the scope the
| middleware built and never from input.
|
| Registered bare in bootstrap/app.php (one `Route::group([], base_path('routes/help_guides.php'))` line, like routes/communication.php): these routes are reached by the
| token-authenticated frontend and a session guard would 401 them.
|
| ONE RIGHT PER VERB, on the hidden row of the screen itself (`/platform-services/help-guide`, see the migration 2027_01_21_090200_add_help_guide_menu_row):
|   view    reads, and records what a reader did (open, "was this useful", a search that found nothing)
|   add     places a guide
|   edit    changes a placement, and reads the insights
|   delete  takes a guide off
| The row is granted `view` to every profile and add / edit / delete to administrators; other roles opt in through Role and Permissions. What a person may READ is then decided again,
| guide by guide, in App\Services\Help\HelpGuideAccess; what they may WRITE, in HelpGuideEntries. A guide that may not be read is "not found", never "not allowed".
|
| These write routes carry their own per-verb gate, so they are NOT in config/menu_rights_enforcement.php (that file judges writes whose route has no gate of its own, and names
| `/module/...` rows only); tests/Feature/Help/HelpGuideRoutesTest pins that every write route here has its gate.
|
| There is no route that takes a document id. The PDF is `GET /{entry}/file`, through the placement.
*/

$gate = static fn (string $verb): string => 'platformright:/platform-services/help-guide,' . $verb;

Route::prefix('api/platform/help-guides')
    ->middleware(['api', AiAuth::class, AiRateLimit::class . ':platform', AiContextHydrator::class])
    ->group(function () use ($gate) {

        // ── view ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('view'))->group(function () {
            Route::get('/', [HelpGuideController::class, 'index']);
            Route::post('/events', [HelpGuideController::class, 'event']);
            Route::get('/{entry}', [HelpGuideController::class, 'show'])->whereNumber('entry');
            Route::get('/{entry}/file', [HelpGuideController::class, 'file'])->whereNumber('entry');
        });

        // ── edit: the author's reading, and changing a placement ──────────────────────────────────────────────────────────────────────
        Route::middleware($gate('edit'))->group(function () {
            Route::get('/insights', [HelpGuideController::class, 'insights']);
            Route::put('/entries/{entry}', [HelpGuideController::class, 'update'])->whereNumber('entry');
        });

        // ── add: place a guide ────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('add'))->group(function () {
            Route::post('/entries', [HelpGuideController::class, 'store']);
        });

        // ── delete: take a guide off ──────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('delete'))->group(function () {
            Route::delete('/entries/{entry}', [HelpGuideController::class, 'destroy'])->whereNumber('entry');
        });
    });
