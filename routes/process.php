<?php

use App\Domain\Process\Authority\ProcessScopeAuthority;
use App\Http\Controllers\Platform\ProcessBuilder\CatalogController;
use App\Http\Controllers\Platform\ProcessBuilder\DefinitionController;
use App\Http\Controllers\Platform\ProcessBuilder\GroupController;
use App\Http\Controllers\Platform\ProcessBuilder\RunController;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use App\Http\Middleware\AiRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Process builder API (Docs/platform-services/process-builder/CONTRACT.md sections 5 and 6)
|--------------------------------------------------------------------------
|
| Required once, at the END of routes/platform.php (registered bare in bootstrap/app.php, like every Platform Services file), so it declares its own prefix and its own
| middleware stack, the same one the older Platform Services routes use and for the same reasons (see the long note at the top of routes/platform.php): AiAuth validates the
| Sanctum token, AiRateLimit:platform throttles per person in the Platform Services bucket, AiContextHydrator turns the token into the scope a controller reads. The
| organisation is never read from the request.
|
| TWO KINDS OF ROUTE, and the difference is the point:
|
|   DEFINITIONS (the first four blocks) are gated by ONE RIGHT PER VERB, never `view` for a write (WS-025: a view-only holder could write). A person passes a gate with ANY ONE
|   of three rows: the Process builder's own row, the module's Platform Services row (`?module=` picks it; blank means any of the seven), or the Department Management row.
|   What a person may do to WHICH process is then decided inside the controller by the process's place (ProcessScopeAuthority), so the gate is only the first door.
|
|   RUNS (the last block) are TOKEN ONLY. The people who do a run's work are ordinary employees who hold no Platform Services row at all; what they may do is decided in
|   ProcessScopeAuthority by their part in the run (assignee, starter, department head, a holder of Edit, an administrator), and what they may not see is "not found".
|
| Static paths (`catalog`, `import-preview`, `startable`, `runs`, `queue`, `groups`) are declared before the `{id}` ones, and every `{id}` is a number, so none is ever
| captured as an id.
*/
Route::prefix('api/platform/process-builder')
    ->middleware(['api', AiAuth::class, AiRateLimit::class . ':platform', AiContextHydrator::class])
    ->group(function () {

        $gate = static fn (string $verb): string => ProcessScopeAuthority::gate($verb);

        // ─── view ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('view'))->group(function () {
            Route::get('/catalog', [CatalogController::class, 'index'])->name('process-builder.catalog');
            Route::get('/processes', [DefinitionController::class, 'index']);
            Route::get('/processes/{id}', [DefinitionController::class, 'show'])->whereNumber('id');
            Route::post('/processes/{id}/validate', [DefinitionController::class, 'validateProcess'])->whereNumber('id');
            Route::get('/processes/{id}/versions', [DefinitionController::class, 'versions'])->whereNumber('id');
            Route::get('/groups', [GroupController::class, 'index']);
        });

        // ─── add ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('add'))->group(function () {
            Route::post('/processes', [DefinitionController::class, 'store']);
            Route::post('/import-preview', [DefinitionController::class, 'importPreview']);
            Route::post('/processes/{id}/duplicate', [DefinitionController::class, 'duplicate'])->whereNumber('id');
            Route::post('/groups', [GroupController::class, 'store']);
        });

        // ─── edit ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('edit'))->group(function () {
            Route::put('/processes/{id}', [DefinitionController::class, 'update'])->whereNumber('id');
            Route::put('/processes/{id}/graph', [DefinitionController::class, 'graph'])->whereNumber('id');
            Route::post('/processes/{id}/publish', [DefinitionController::class, 'publish'])->whereNumber('id');
            Route::post('/processes/{id}/versions/{version}/restore', [DefinitionController::class, 'restore'])->whereNumber(['id', 'version']);
            Route::put('/groups/{id}', [GroupController::class, 'update'])->whereNumber('id');
        });

        // ─── delete ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        Route::middleware($gate('delete'))->group(function () {
            Route::delete('/processes/{id}', [DefinitionController::class, 'destroy'])->whereNumber('id');
            Route::delete('/groups/{id}', [GroupController::class, 'destroy'])->whereNumber('id');
        });

        // ─── token only: starting and working a run ────────────────────────────────────────────────────────────────────────────────────────────────
        Route::get('/startable', [RunController::class, 'startable']);
        Route::get('/runs', [RunController::class, 'index']);
        Route::get('/runs/{id}', [RunController::class, 'show'])->whereNumber('id');
        Route::get('/queue', [RunController::class, 'queue']);
        Route::post('/processes/{id}/runs', [RunController::class, 'start'])->whereNumber('id');

        $node = '[A-Za-z0-9_.:\-]{1,36}';
        Route::post('/runs/{id}/steps/{node}/complete', [RunController::class, 'complete'])->whereNumber('id')->where('node', $node);
        Route::post('/runs/{id}/steps/{node}/claim', [RunController::class, 'claim'])->whereNumber('id')->where('node', $node);
        Route::post('/runs/{id}/steps/{node}/skip', [RunController::class, 'skip'])->whereNumber('id')->where('node', $node);
        Route::post('/runs/{id}/steps/{node}/reassign', [RunController::class, 'reassign'])->whereNumber('id')->where('node', $node);
        Route::post('/runs/{id}/cancel', [RunController::class, 'cancel'])->whereNumber('id');
    });
