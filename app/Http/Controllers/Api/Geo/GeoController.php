<?php

namespace App\Http\Controllers\Api\Geo;

use App\Domain\Geo\GeoCatalog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The pickers' reads (routes/geo.php): zones, the states of a country (optionally of one zone) and the cities of one state, searched on the server and bounded.
 * Every answer is `{status: 1, data, meta: {available}}`; when the tables are not there yet `available` is false and `data` is empty, so a screen hides its bar instead of failing.
 */
class GeoController extends Controller
{
    public function zones(): JsonResponse
    {
        return response()->json(['status' => 1, 'data' => GeoCatalog::shared()->zones(), 'meta' => ['available' => GeoCatalog::ready()]]);
    }

    public function states(Request $request): JsonResponse
    {
        $country = strtoupper((string) $request->query('country', 'IN'));
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return response()->json(['status' => 0, 'message' => 'country must be a two-letter country code.'], 422);
        }
        $zone = $request->query('zone');

        return response()->json(['status' => 1, 'data' => GeoCatalog::shared()->states($country, is_string($zone) && $zone !== '' ? $zone : null), 'meta' => ['available' => GeoCatalog::ready()]]);
    }

    public function cities(Request $request): JsonResponse
    {
        $stateId = (string) $request->query('state_id', '');
        if (! ctype_digit($stateId) || (int) $stateId <= 0) {
            return response()->json(['status' => 0, 'message' => 'state_id must be a state id.'], 422);
        }
        $limit = (int) $request->query('limit', 50);
        $out = GeoCatalog::shared()->cities((int) $stateId, (string) $request->query('q', ''), $limit > 0 ? $limit : 50);

        return response()->json(['status' => 1, 'data' => $out['items'], 'meta' => ['available' => GeoCatalog::ready(), 'total' => $out['total'], 'truncated' => $out['truncated']]]);
    }
}
