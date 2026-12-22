<?php

use App\Http\Controllers\Api\Audit\AuditController;
use Illuminate\Support\Facades\Route;

/*
 * THE AUDIT LOG API. Required from the end of routes/api.php, so it is served under /api/audit/...
 * Contract: docs/platform-services/audit-log/CONTRACT.md section 4.
 *
 * The central list, one event, the filter facets, the export and the health strip need the Audit menu right (the same right that opened the old Settings > Audit screen,
 * matrix-enforced by `platformright`). The history of ONE record and "my activity" need only a token: each decides inside what that person may see (Visibility), and "mine"
 * takes no subject at all, so it cannot be made to return anyone else's events.
 */
Route::prefix('audit')->group(function () {
    Route::middleware(['api.token', 'platformright:/settings?s=audit,view'])->group(function () {
        Route::get('/events', [AuditController::class, 'events']);
        Route::get('/events/{id}', [AuditController::class, 'show'])->whereNumber('id');
        Route::get('/facets', [AuditController::class, 'facets']);
        Route::get('/export', [AuditController::class, 'export']);
        Route::get('/health', [AuditController::class, 'health']);
    });

    Route::middleware('api.token')->group(function () {
        Route::get('/history', [AuditController::class, 'history']);
        Route::get('/history/{id}', [AuditController::class, 'showHistory'])->whereNumber('id');
        Route::get('/mine', [AuditController::class, 'mine']);
        Route::get('/mine/{id}', [AuditController::class, 'showMine'])->whereNumber('id');
    });
});
