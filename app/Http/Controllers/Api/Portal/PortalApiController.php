<?php

namespace App\Http\Controllers\Api\Portal;

use App\Domain\CustomerPortal\Auth\PortalSession;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The portal API's answers: the repository's {status, message, data}, never kept by a cache (they hold a customer's data or a session token). Anything a
 * customer may not see answers 404 and nothing more (docs/customer-portal/CONTRACT.md section 3).
 */
abstract class PortalApiController extends Controller
{
    protected function ok(string $message, mixed $data = null, int $code = 200): JsonResponse
    {
        return response()->json(['status' => 1, 'message' => $message, 'data' => $data], $code, ['Cache-Control' => 'no-store, private']);
    }

    protected function fail(string $message, int $code = 422): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message], $code, ['Cache-Control' => 'no-store, private']);
    }

    protected function notFound(): JsonResponse
    {
        return $this->fail('Not found.', 404);
    }

    protected function who(Request $request): PortalSession
    {
        return PortalSession::of($request);
    }

    /**
     * A password field exactly as it was typed. The framework trims every input except the one literally called "password", which would make the same
     * password differ between the screen that sets it and the one that checks it.
     */
    protected function secret(Request $request, string $key): string
    {
        $body = $request->isJson() ? json_decode((string) $request->getContent(), true) : null;

        if (is_array($body) && isset($body[$key]) && is_string($body[$key])) {
            return $body[$key];
        }

        return (string) $request->input($key);
    }
}
