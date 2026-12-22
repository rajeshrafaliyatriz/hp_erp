<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Build a safe JSON response for an unexpected API failure.
 *
 * The exception is still reported to the server log for diagnosis. Its message
 * must not be copied into a production response: database errors can contain
 * SQL, table names, usernames, host names and query bindings.
 */
final class ApiFailure
{
    /**
     * @param array<string, mixed> $extra
     */
    public static function response(Throwable $exception, string $message, int $status = 500, array $extra = []): JsonResponse
    {
        report($exception);

        return response()->json(array_merge([
            'status' => false,
            'message' => $message,
        ], $extra), $status);
    }
}
