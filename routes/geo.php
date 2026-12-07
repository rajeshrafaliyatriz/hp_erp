<?php

use App\Http\Controllers\Api\Geo\GeoController;
use Illuminate\Support\Facades\Route;

/*
 * The Region (zone) > State > City pickers (1 Dec 2026; Docs/agentic-crm/briefs/GEO-CONTRACT.md, part C). Reference data that is the same for every organisation, so a signed-in token is all
 * that is asked (no menu right, no tenant scope). Declares its own prefix and middleware, so it is registered bare in bootstrap/app.php like routes/product_master.php.
 *
 *   GET /api/geo/zones                                  [{code, name}]
 *   GET /api/geo/states?country=IN&zone=north           [{id, code, name, kind, zone, zone_name}]
 *   GET /api/geo/cities?state_id=12&q=ahm&limit=50      [{id, name, source_id}] + meta {total, truncated}
 */
Route::prefix('api/geo')
    ->middleware(['api', 'api.token'])
    ->group(function () {
        Route::get('/zones', [GeoController::class, 'zones']);
        Route::get('/states', [GeoController::class, 'states']);
        Route::get('/cities', [GeoController::class, 'cities']);
    });
