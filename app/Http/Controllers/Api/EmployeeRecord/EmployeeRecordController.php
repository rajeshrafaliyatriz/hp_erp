<?php

namespace App\Http\Controllers\Api\EmployeeRecord;

use App\Domain\EmployeeRecord\Access;
use App\Domain\EmployeeRecord\Grant;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The base of every Employee record route (routes/employee_record.php; docs/organization-management/CONTRACT.md, sections 3 and 4).
 *
 * Two things are decided here once, so no route can forget them:
 *   - who is asking and which person they may see or change: `guard()` takes the caller and the organisation from the TOKEN (ResolvesApiIdentity) and asks Access;
 *   - the envelope: a success is `{status: 1, message, data}`, a refusal is `{status: 0, message}` with one plain sentence (a validation refusal adds `errors`, the field map).
 */
abstract class EmployeeRecordController extends Controller
{
    use ResolvesApiIdentity;

    public const NOT_READY_MESSAGE = 'This feature is not ready on this server yet.';

    /**
     * The grant for this caller and this person, or the refusal to return as it is.
     *
     * @param mixed $personId the `{id}` of the route (anything that is not a whole number is a person that does not exist)
     */
    protected function guard(Request $request, $personId, string $mode = Access::READ): Grant|JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $grant = Access::for($identity, $this->wholeNumber($personId), $mode);

        return $grant->allowed ? $grant : $grant->refusal();
    }

    protected function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 1, 'message' => $message, 'data' => $data], $status);
    }

    /** @param array<string, list<string>> $errors the field map of a validation refusal */
    protected function refuse(string $message, int $status, array $errors = []): JsonResponse
    {
        return response()->json($errors === [] ? ['status' => 0, 'message' => $message] : ['status' => 0, 'message' => $message, 'errors' => $errors], $status);
    }

    /** A write that needs a table or a column this host has not got yet (its migration has not been applied): one plain sentence, never a database error. */
    protected function notReady(): JsonResponse
    {
        return $this->refuse(self::NOT_READY_MESSAGE, 409);
    }

    /** A route argument as a whole number: "12" is 12; "12abc", "-3" and "" are 0 (no such record). */
    protected function wholeNumber(mixed $value): int
    {
        $text = (string) $value;

        return ctype_digit($text) && strlen($text) <= 18 ? (int) $text : 0;
    }
}
